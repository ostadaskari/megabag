<?php
require_once '../db/db.php';
require_once '../auth/csrf.php';
require_once __DIR__ . '/store_inventory_guard.php';

if (session_status() === PHP_SESSION_NONE) session_start();
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'] ?? '', ['admin', 'manager'], true)) {
    header('Location: ../auth/login.php');
    exit;
}

function store_fulfillment_fail(string $message): void
{
    header('Location: ../auth/dashboard.php?page=store_fulfillment&error=' . urlencode($message));
    exit;
}

$errors = [];
$success = $_GET['success'] ?? '';
if (!empty($_GET['error'])) $errors[] = $_GET['error'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validate_csrf_token($_POST['csrf_token'] ?? '')) store_fulfillment_fail('Invalid or missing CSRF token.');
    $storeOrderId = (int) ($_POST['store_order_id'] ?? 0);
    $reservationId = (int) ($_POST['reservation_id'] ?? 0);
    $idempotencyKey = trim((string) ($_POST['idempotency_key'] ?? ''));
    $rawAllocations = $_POST['allocations'] ?? [];
    if ($storeOrderId < 1 || $reservationId < 1 || !preg_match('/^[a-f0-9]{32}$/', $idempotencyKey) || !is_array($rawAllocations)) {
        store_fulfillment_fail('Invalid fulfillment submission.');
    }

    try {
        $conn->begin_transaction();
        $existing = $conn->prepare('SELECT id, store_order_id, reservation_id FROM store_fulfillments WHERE idempotency_key = ?');
        $existing->bind_param('s', $idempotencyKey);
        $existing->execute();
        $existingRow = $existing->get_result()->fetch_assoc();
        $existing->close();
        if ($existingRow && ((int) $existingRow['store_order_id'] !== $storeOrderId || (int) $existingRow['reservation_id'] !== $reservationId)) {
            throw new RuntimeException('This idempotency key belongs to a different order.');
        }
        if ($existingRow) {
            $conn->commit();
            header('Location: ../auth/dashboard.php?page=store_fulfillment&success=' . urlencode('This fulfillment was already committed.'));
            exit;
        }

        $orderStmt = $conn->prepare('SELECT id, external_order_id, order_number, payment_state, payment_decision_state, order_state FROM store_orders WHERE id = ? FOR UPDATE');
        $orderStmt->bind_param('i', $storeOrderId);
        $orderStmt->execute();
        $storeOrder = $orderStmt->get_result()->fetch_assoc();
        $orderStmt->close();
        if (!$storeOrder) throw new RuntimeException('Store order not found.');
        if ($storeOrder['payment_state'] !== 'paid' || $storeOrder['payment_decision_state'] !== 'paid') {
            throw new RuntimeException('Only a payment-confirmed online order can be fulfilled. COD fulfillment remains disabled until its business/payment policy is wired.');
        }

        $reservationStmt = $conn->prepare('SELECT id, state FROM store_reservations WHERE id = ? AND store_order_id = ? FOR UPDATE');
        $reservationStmt->bind_param('ii', $reservationId, $storeOrderId);
        $reservationStmt->execute();
        $reservation = $reservationStmt->get_result()->fetch_assoc();
        $reservationStmt->close();
        if (!$reservation || !in_array($reservation['state'], ['paid', 'partially_fulfilled'], true)) {
            throw new RuntimeException('The order has no active paid reservation to fulfill.');
        }

        $itemStmt = $conn->prepare("SELECT sri.id, sri.store_order_item_id, sri.product_id, sri.qty_remaining, soi.agreed_qty, soi.fulfilled_qty, soi.unfulfilled_qty
            FROM store_reservation_items sri
            JOIN store_order_items soi ON soi.id = sri.store_order_item_id
            WHERE sri.reservation_id = ? AND sri.state = 'active'
            ORDER BY sri.product_id, sri.id FOR UPDATE");
        $itemStmt->bind_param('i', $reservationId);
        $itemStmt->execute();
        $itemResult = $itemStmt->get_result();
        $reservationItems = [];
        while ($item = $itemResult->fetch_assoc()) $reservationItems[(int) $item['id']] = $item;
        $itemStmt->close();
        if (!$reservationItems) throw new RuntimeException('The reservation has no remaining quantity.');
        foreach ($reservationItems as $item) {
            $agreedRemaining = max(0, (int) $item['agreed_qty'] - (int) $item['fulfilled_qty']);
            if ((int) $item['qty_remaining'] !== $agreedRemaining || (int) $item['unfulfilled_qty'] !== $agreedRemaining) {
                throw new RuntimeException('Order, agreement, and reservation quantities are out of sync; manual reconciliation is required.');
            }
        }

        $normalized = [];
        $lotIds = [];
        $qtyByReservationItem = [];
        foreach ($rawAllocations as $reservationItemId => $allocationRows) {
            $reservationItemId = (int) $reservationItemId;
            if (!isset($reservationItems[$reservationItemId]) || !is_array($allocationRows)) throw new RuntimeException('An allocation references an item outside this reservation.');
            $lotIdsForItem = $allocationRows['lot_id'] ?? [];
            $qtysForItem = $allocationRows['qty'] ?? [];
            if (!is_array($lotIdsForItem) || !is_array($qtysForItem) || count($lotIdsForItem) !== count($qtysForItem)) throw new RuntimeException('Invalid lot allocation rows.');
            foreach ($lotIdsForItem as $index => $lotIdRaw) {
                $lotId = (int) $lotIdRaw;
                $qty = (int) ($qtysForItem[$index] ?? 0);
                if ($lotId < 1 || $qty < 1) throw new RuntimeException('Each lot allocation needs a lot and a positive quantity.');
                $allocationKey = $reservationItemId . ':' . $lotId;
                if (isset($normalized[$allocationKey])) $normalized[$allocationKey]['qty'] += $qty;
                else $normalized[$allocationKey] = ['reservation_item_id' => $reservationItemId, 'lot_id' => $lotId, 'qty' => $qty];
                $lotIds[] = $lotId;
                $qtyByReservationItem[$reservationItemId] = ($qtyByReservationItem[$reservationItemId] ?? 0) + $qty;
            }
        }
        foreach ($reservationItems as $itemId => $item) {
            if ((int) ($qtyByReservationItem[$itemId] ?? 0) > (int) $item['qty_remaining']) {
                throw new RuntimeException('A lot allocation exceeds the remaining reserved quantity for an order item.');
            }
        }
        $normalized = array_values($normalized);
        if (!$normalized) throw new RuntimeException('No lot allocations were submitted.');
        if (array_sum($qtyByReservationItem) < 1) throw new RuntimeException('At least one positive fulfillment quantity is required.');

        $productIds = array_map(fn ($item) => (int) $item['product_id'], array_values($reservationItems));
        store_lock_products($conn, $productIds);
        $lotIds = array_values(array_unique($lotIds));
        sort($lotIds, SORT_NUMERIC);
        $lockedLots = [];
        $lotStmt = $conn->prepare('SELECT id, product_id, qty_available, `lock`, display_lock FROM product_lots WHERE id = ? FOR UPDATE');
        foreach ($lotIds as $lotId) {
            $lotStmt->bind_param('i', $lotId);
            if (!$lotStmt->execute() || !($lot = $lotStmt->get_result()->fetch_assoc())) throw new RuntimeException('A selected lot no longer exists.');
            $lockedLots[$lotId] = $lot;
        }
        $lotStmt->close();

        $qtyByLot = [];
        $fulfillByProduct = [];
        $eligibleByProduct = [];
        foreach ($normalized as $allocation) {
            $item = $reservationItems[$allocation['reservation_item_id']];
            $lot = $lockedLots[$allocation['lot_id']];
            if ((int) $lot['product_id'] !== (int) $item['product_id']) throw new RuntimeException('A selected lot belongs to a different product.');
            if ((int) $lot['lock'] === 1 || (int) $lot['display_lock'] === 1) throw new RuntimeException('A selected lot is locked or hidden from sellable stock.');
            $qtyByLot[$allocation['lot_id']] = ($qtyByLot[$allocation['lot_id']] ?? 0) + $allocation['qty'];
            $productId = (int) $item['product_id'];
            $fulfillByProduct[$productId] = ($fulfillByProduct[$productId] ?? 0) + $allocation['qty'];
            if ((int) $lot['display_lock'] === 0) $eligibleByProduct[$productId] = ($eligibleByProduct[$productId] ?? 0) + $allocation['qty'];
        }
        foreach ($qtyByLot as $lotId => $qty) {
            if ((int) $lockedLots[$lotId]['qty_available'] < $qty) throw new RuntimeException('Selected lots cannot fulfill the full order quantity.');
        }
        foreach ($fulfillByProduct as $productId => $fulfilledQty) {
            $eligibleAfter = store_eligible_physical_qty($conn, (int) $productId) - (int) ($eligibleByProduct[$productId] ?? 0);
            $reservedAfter = store_active_reserved_qty($conn, (int) $productId) - $fulfilledQty;
            if ($eligibleAfter < $reservedAfter) throw new RuntimeException('Inventory is already below the active reservation total; fulfillment was not committed.');
        }

        $operatorId = (int) $_SESSION['user_id'];
        $fulfillment = $conn->prepare("INSERT INTO store_fulfillments (store_order_id, reservation_id, idempotency_key, state, operator_id, notes, committed_at, created_at) VALUES (?, ?, ?, 'committed', ?, ?, NOW(), NOW())");
        $notes = trim((string) ($_POST['notes'] ?? ''));
        $fulfillment->bind_param('iisis', $storeOrderId, $reservationId, $idempotencyKey, $operatorId, $notes);
        if (!$fulfillment->execute()) throw new RuntimeException('Unable to create fulfillment record.');
        $fulfillmentId = (int) $conn->insert_id;
        $fulfillment->close();

        $insertFulfillmentItem = $conn->prepare('INSERT INTO store_fulfillment_items (fulfillment_id, store_order_item_id, reservation_item_id, product_id, qty_fulfilled) VALUES (?, ?, ?, ?, ?)');
        $insertAllocation = $conn->prepare('INSERT INTO store_fulfillment_lot_allocations (fulfillment_item_id, product_lot_id, qty_issued) VALUES (?, ?, ?)');
        $insertIssue = $conn->prepare('INSERT INTO stock_issues (product_lot_id, user_id, issued_to, qty_issued, remarks, store_fulfillment_allocation_id) VALUES (?, ?, ?, ?, ?, ?)');
        $updateAllocationIssue = $conn->prepare('UPDATE store_fulfillment_lot_allocations SET stock_issue_id = ? WHERE id = ?');
        $updateLot = $conn->prepare('UPDATE product_lots SET qty_available = qty_available - ? WHERE id = ? AND qty_available >= ?');
        $updateProduct = $conn->prepare('UPDATE products SET qty = GREATEST(0, qty - ?) WHERE id = ?');
        $updateReservationItem = $conn->prepare('UPDATE store_reservation_items SET qty_fulfilled = qty_fulfilled + ?, qty_remaining = qty_remaining - ?, state = ? WHERE id = ? AND qty_remaining >= ?');
        $updateOrderItem = $conn->prepare("UPDATE store_order_items SET fulfilled_qty = fulfilled_qty + ?, unfulfilled_qty = GREATEST(0, agreed_qty - fulfilled_qty) WHERE id = ?");
        $itemRecordByReservationId = [];
        foreach ($reservationItems as $reservationItemId => $item) {
            $qty = (int) ($qtyByReservationItem[$reservationItemId] ?? 0);
            if ($qty === 0) continue;
            $storeOrderItemId = (int) $item['store_order_item_id'];
            $productId = (int) $item['product_id'];
            $insertFulfillmentItem->bind_param('iiiii', $fulfillmentId, $storeOrderItemId, $reservationItemId, $productId, $qty);
            if (!$insertFulfillmentItem->execute()) throw new RuntimeException('Unable to record fulfilled order item.');
            $itemRecordByReservationId[$reservationItemId] = (int) $conn->insert_id;
            $itemState = $qty === (int) $item['qty_remaining'] ? 'fulfilled' : 'active';
            $updateReservationItem->bind_param('iisii', $qty, $qty, $itemState, $reservationItemId, $qty);
            if (!$updateReservationItem->execute() || $updateReservationItem->affected_rows !== 1) throw new RuntimeException('Reservation quantity changed during fulfillment.');
            $updateOrderItem->bind_param('ii', $qty, $storeOrderItemId);
            if (!$updateOrderItem->execute()) throw new RuntimeException('Unable to update fulfilled order quantity.');

            $event = $conn->prepare("INSERT INTO store_reservation_events (reservation_id, reservation_item_id, event_key, event_type, qty_delta, from_state, to_state, reason, actor_type, actor_id, external_reference, created_at) VALUES (?, ?, ?, 'fulfilled', ?, ?, ?, ?, 'megabag', ?, ?, NOW())");
            $eventKey = 'fulfillment:' . $idempotencyKey . ':item:' . $reservationItemId;
            $delta = -$qty;
            $fromState = 'active';
            $toState = $itemState;
            $reason = 'Physical warehouse fulfillment committed.';
            $externalReference = (string) $storeOrder['external_order_id'];
            $event->bind_param('iisisssis', $reservationId, $reservationItemId, $eventKey, $delta, $fromState, $toState, $reason, $operatorId, $externalReference);
            if (!$event->execute()) throw new RuntimeException('Unable to record reservation quantity transition.');
            $event->close();
        }
        $insertFulfillmentItem->close();
        $updateReservationItem->close();
        $updateOrderItem->close();

        foreach ($normalized as $allocation) {
            $fulfillmentItemId = $itemRecordByReservationId[$allocation['reservation_item_id']];
            $lotId = $allocation['lot_id'];
            $qty = $allocation['qty'];
            $productId = (int) $lockedLots[$lotId]['product_id'];
            $insertAllocation->bind_param('iii', $fulfillmentItemId, $lotId, $qty);
            if (!$insertAllocation->execute()) throw new RuntimeException('Unable to record lot allocation.');
            $allocationId = (int) $conn->insert_id;
            $remarks = 'ShirazChip order ' . $storeOrder['order_number'] . ', fulfillment ' . $fulfillmentId;
            $insertIssue->bind_param('iiiisi', $lotId, $operatorId, $operatorId, $qty, $remarks, $allocationId);
            if (!$insertIssue->execute()) throw new RuntimeException('Unable to create traceable warehouse issue.');
            $issueId = (int) $conn->insert_id;
            $updateAllocationIssue->bind_param('ii', $issueId, $allocationId);
            if (!$updateAllocationIssue->execute()) throw new RuntimeException('Unable to link the warehouse issue to its lot allocation.');
            $updateLot->bind_param('iii', $qty, $lotId, $qty);
            if (!$updateLot->execute() || $updateLot->affected_rows !== 1) throw new RuntimeException('Physical stock changed during fulfillment.');
            $updateProduct->bind_param('ii', $qty, $productId);
            if (!$updateProduct->execute()) throw new RuntimeException('Unable to update the product quantity snapshot.');
        }
        $insertAllocation->close();
        $insertIssue->close();
        $updateAllocationIssue->close();
        $updateLot->close();
        $updateProduct->close();

        $remainingStmt = $conn->prepare("SELECT COUNT(*) AS remaining_count FROM store_reservation_items WHERE reservation_id = ? AND state = 'active' AND qty_remaining > 0");
        $remainingStmt->bind_param('i', $reservationId);
        $remainingStmt->execute();
        $remainingCount = (int) $remainingStmt->get_result()->fetch_assoc()['remaining_count'];
        $remainingStmt->close();
        $complete = $remainingCount === 0;
        $state = $complete ? 'fulfilled' : 'partially_fulfilled';
        $reservationUpdate = $conn->prepare('UPDATE store_reservations SET state = ?, fulfilled_at = IF(? = 1, NOW(), NULL), updated_at = NOW() WHERE id = ?');
        $completeFlag = $complete ? 1 : 0;
        $reservationUpdate->bind_param('sii', $state, $completeFlag, $reservationId);
        if (!$reservationUpdate->execute()) throw new RuntimeException('Unable to complete reservation state transition.');
        $reservationUpdate->close();
        $orderState = $complete ? 'fulfilled' : 'partially_fulfilled';
        $orderUpdate = $conn->prepare('UPDATE store_orders SET order_state = ?, fulfilled_at = IF(? = 1, NOW(), NULL), laravel_sync_state = \'pending\', last_sync_error = NULL, last_synced_at = NOW() WHERE id = ?');
        $orderUpdate->bind_param('sii', $orderState, $completeFlag, $storeOrderId);
        if (!$orderUpdate->execute()) throw new RuntimeException('Unable to update warehouse order state.');
        $orderUpdate->close();

        $headerEvent = $conn->prepare('INSERT INTO store_reservation_events (reservation_id, event_key, event_type, qty_delta, from_state, to_state, reason, actor_type, actor_id, external_reference, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, \'megabag\', ?, ?, NOW())');
        $headerEventKey = 'fulfillment:' . $idempotencyKey . ':header';
        $headerEventType = $complete ? 'fulfilled' : 'partially_fulfilled';
        $headerDelta = -array_sum($qtyByReservationItem);
        $headerFrom = (string) $reservation['state'];
        $headerTo = $state;
        $headerReason = $complete ? 'Order reservation fully fulfilled.' : 'Partial quantity fulfilled; remaining quantity stays reserved.';
        $externalOrderReference = (string) $storeOrder['external_order_id'];
        $headerEvent->bind_param('ississsis', $reservationId, $headerEventKey, $headerEventType, $headerDelta, $headerFrom, $headerTo, $headerReason, $operatorId, $externalOrderReference);
        if (!$headerEvent->execute()) throw new RuntimeException('Unable to record reservation state transition.');
        $headerEvent->close();

        $audit = $conn->prepare('INSERT INTO store_operational_audits (event_key, actor_id, event_type, entity_type, entity_id, reason, created_at) VALUES (?, ?, ?, \'store_order\', ?, ?, NOW())');
        $auditKey = 'store-fulfillment:' . $idempotencyKey;
        $auditEventType = $complete ? 'order_fulfilled' : 'order_partially_fulfilled';
        $audit->bind_param('sisis', $auditKey, $operatorId, $auditEventType, $storeOrderId, $notes);
        if (!$audit->execute()) throw new RuntimeException('Unable to record fulfillment audit event.');
        $audit->close();

        $conn->commit();
        header('Location: ../auth/dashboard.php?page=store_fulfillment&success=' . urlencode($complete ? 'The order was completely fulfilled.' : 'The partial fulfillment was committed; the remaining quantity remains reserved.'));
        exit;
    } catch (Throwable $e) {
        $conn->rollback();
        $existing = $conn->prepare('SELECT id, store_order_id, reservation_id FROM store_fulfillments WHERE idempotency_key = ?');
        $existing->bind_param('s', $idempotencyKey);
        $existing->execute();
        $existingRow = $existing->get_result()->fetch_assoc();
        $existing->close();
        if ($existingRow && (int) $existingRow['store_order_id'] === $storeOrderId && (int) $existingRow['reservation_id'] === $reservationId) {
            header('Location: ../auth/dashboard.php?page=store_fulfillment&success=' . urlencode('This fulfillment was already committed.'));
            exit;
        }
        error_log('Store order fulfillment failed: ' . $e->getMessage());
        store_fulfillment_fail($e->getMessage());
    }
}

$orders = [];
$ordersResult = $conn->query("SELECT so.id, so.external_order_id, so.order_number, so.payment_state, so.order_state, so.created_at,
        sr.id AS reservation_id, sr.state AS reservation_state,
        (SELECT COUNT(*) FROM store_order_items soi WHERE soi.store_order_id = so.id) AS item_count,
        (SELECT COALESCE(SUM(soi.agreed_qty), 0) FROM store_order_items soi WHERE soi.store_order_id = so.id) AS requested_qty,
        (SELECT COALESCE(SUM(soi.fulfilled_qty), 0) FROM store_order_items soi WHERE soi.store_order_id = so.id) AS fulfilled_qty,
        (SELECT COALESCE(SUM(sri.qty_remaining), 0) FROM store_reservation_items sri WHERE sri.reservation_id = sr.id AND sri.state = 'active') AS remaining_qty
    FROM store_orders so JOIN store_reservations sr ON sr.store_order_id = so.id
    WHERE so.payment_state = 'paid' AND so.payment_decision_state = 'paid' AND sr.state IN ('paid', 'partially_fulfilled')
    ORDER BY so.created_at ASC");
while ($row = $ordersResult->fetch_assoc()) $orders[] = $row;

$selectedOrder = null;
$items = [];
$fulfillmentIdempotencyKey = bin2hex(random_bytes(16));
$selectedId = (int) ($_GET['order_id'] ?? 0);
if ($selectedId > 0) {
    $orderStmt = $conn->prepare("SELECT so.id, so.external_order_id, so.order_number, so.created_at, sr.id AS reservation_id, sr.state AS reservation_state
        FROM store_orders so JOIN store_reservations sr ON sr.store_order_id = so.id
        WHERE so.id = ? AND so.payment_state = 'paid' AND so.payment_decision_state = 'paid' AND sr.state IN ('paid', 'partially_fulfilled')");
    $orderStmt->bind_param('i', $selectedId);
    $orderStmt->execute();
    $selectedOrder = $orderStmt->get_result()->fetch_assoc();
    $orderStmt->close();
    if ($selectedOrder) {
        $itemStmt = $conn->prepare("SELECT sri.id AS reservation_item_id, sri.product_id, sri.qty_reserved, sri.qty_fulfilled, sri.qty_remaining, soi.agreed_qty, soi.fulfilled_qty AS order_fulfilled_qty, soi.part_number_snapshot
            FROM store_reservation_items sri JOIN store_order_items soi ON soi.id = sri.store_order_item_id
            WHERE sri.reservation_id = ? AND sri.state = 'active' AND sri.qty_remaining > 0 ORDER BY sri.product_id, sri.id");
        $itemStmt->bind_param('i', $selectedOrder['reservation_id']);
        $itemStmt->execute();
        $itemResult = $itemStmt->get_result();
        while ($item = $itemResult->fetch_assoc()) {
            $lotStmt = $conn->prepare('SELECT id, x_code, qty_available FROM product_lots WHERE product_id = ? AND `lock` = 0 AND display_lock = 0 AND qty_available > 0 ORDER BY id');
            $lotStmt->bind_param('i', $item['product_id']);
            $lotStmt->execute();
            $item['lots'] = $lotStmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $lotStmt->close();
            $items[] = $item;
        }
        $itemStmt->close();
        $snapshotParts = array_map(static fn ($item) => (int) $item['reservation_item_id'] . ':' . (int) $item['qty_remaining'], $items);
        $fulfillmentIdempotencyKey = substr(hash('sha256', $selectedOrder['id'] . ':' . $selectedOrder['reservation_id'] . ':' . implode('|', $snapshotParts)), 0, 32);
    }
}

include '../../design/views/manager/store_fulfillment_view.php';
