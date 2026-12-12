<?php
require_once '../db/db.php';
require_once '../auth/csrf.php';
require_once __DIR__ . '/store_inventory_guard.php';

if (session_status() === PHP_SESSION_NONE) session_start();
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'] ?? '', ['admin', 'manager'], true)) {
    header('Location: ../auth/login.php');
    exit;
}

$errors = [];
$success = $_GET['success'] ?? '';
if (!empty($_GET['error'])) $errors[] = $_GET['error'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validate_csrf_token($_POST['csrf_token'] ?? '')) {
        http_response_code(400);
        exit('Invalid or missing CSRF token.');
    }

    $rawProducts = $_POST['products'] ?? [];
    $rows = [];
    $transactionStarted = false;
    try {
        if (!is_array($rawProducts) || !$rawProducts) throw new RuntimeException('At least one issue row is required.');

        foreach ($rawProducts as $index => $item) {
            $lotId = (int) ($item['product_lot_id'] ?? 0);
            $qty = (int) ($item['qty_issued'] ?? 0);
            $issuedTo = (int) ($item['issued_to_id'] ?? 0);
            if ($lotId < 1 || $qty < 1 || $issuedTo < 1) {
                throw new RuntimeException('Row #' . ($index + 1) . ' is missing a valid lot, quantity, or recipient.');
            }
            $rows[] = [
                'lot_id' => $lotId,
                'qty' => $qty,
                'issued_to' => $issuedTo,
                'remarks' => trim((string) ($item['remarks'] ?? '')),
            ];
        }

        $conn->begin_transaction();
        $transactionStarted = true;
        $lotMap = [];
        $lotIds = array_values(array_unique(array_column($rows, 'lot_id')));
        sort($lotIds, SORT_NUMERIC);
        $lotLookup = $conn->prepare('SELECT id, product_id FROM product_lots WHERE id = ?');
        foreach ($lotIds as $lotId) {
            $lotLookup->bind_param('i', $lotId);
            if (!$lotLookup->execute() || !($lot = $lotLookup->get_result()->fetch_assoc())) {
                throw new RuntimeException('A selected product lot no longer exists.');
            }
            $lotMap[$lotId] = (int) $lot['product_id'];
        }
        $lotLookup->close();

        store_lock_products($conn, array_values($lotMap));

        $lockedLots = [];
        $lotLock = $conn->prepare('SELECT product_id, qty_available, `lock`, display_lock FROM product_lots WHERE id = ? FOR UPDATE');
        foreach ($lotIds as $lotId) {
            $lotLock->bind_param('i', $lotId);
            if (!$lotLock->execute() || !($lot = $lotLock->get_result()->fetch_assoc())) {
                throw new RuntimeException('A selected product lot could not be locked.');
            }
            $lockedLots[$lotId] = $lot;
        }
        $lotLock->close();

        $eligibleConsumption = [];
        $lotConsumption = [];
        foreach ($rows as $row) {
            $lotId = $row['lot_id'];
            $lot = $lockedLots[$lotId];
            if ((int) $lot['lock'] === 1) throw new RuntimeException('A selected product lot is locked.');
            $productId = (int) $lot['product_id'];
            $lotConsumption[$lotId] = ($lotConsumption[$lotId] ?? 0) + $row['qty'];
            if ((int) $lot['display_lock'] === 0) {
                $eligibleConsumption[$productId] = ($eligibleConsumption[$productId] ?? 0) + $row['qty'];
            }
        }
        foreach ($eligibleConsumption as $productId => $qty) {
            store_assert_unreserved_consumption($conn, (int) $productId, (int) $qty);
        }
        foreach ($lotConsumption as $lotId => $qty) {
            if ((int) $lockedLots[$lotId]['qty_available'] < $qty) {
                throw new RuntimeException('A selected lot does not have enough physical stock.');
            }
        }

        $insertIssue = $conn->prepare('INSERT INTO stock_issues (product_lot_id, user_id, issued_to, qty_issued, remarks) VALUES (?, ?, ?, ?, ?)');
        $updateLot = $conn->prepare('UPDATE product_lots SET qty_available = qty_available - ? WHERE id = ? AND qty_available >= ?');
        $updateProduct = $conn->prepare('UPDATE products SET qty = GREATEST(0, qty - ?) WHERE id = ?');
        foreach ($rows as $row) {
            $lotId = $row['lot_id'];
            $productId = (int) $lockedLots[$lotId]['product_id'];
            $qty = $row['qty'];
            $userId = (int) $_SESSION['user_id'];
            $issuedTo = $row['issued_to'];
            $remarks = $row['remarks'];

            $insertIssue->bind_param('iiiis', $lotId, $userId, $issuedTo, $qty, $remarks);
            if (!$insertIssue->execute()) throw new RuntimeException('Unable to record the stock issue.');
            $updateLot->bind_param('iii', $qty, $lotId, $qty);
            if (!$updateLot->execute() || $updateLot->affected_rows !== 1) throw new RuntimeException('Physical lot quantity changed during issue.');
            $updateProduct->bind_param('ii', $qty, $productId);
            if (!$updateProduct->execute()) throw new RuntimeException('Unable to update the product quantity snapshot.');
        }
        $insertIssue->close();
        $updateLot->close();
        $updateProduct->close();
        $conn->commit();
        $transactionStarted = false;
        header('Location: ../auth/dashboard.php?page=stock_issue&success=' . urlencode('Stock issued successfully.'));
        exit;
    } catch (Throwable $e) {
        if ($transactionStarted) $conn->rollback();
        error_log('Stock issue rejected: ' . $e->getMessage());
        header('Location: ../auth/dashboard.php?page=stock_issue&error=' . urlencode($e->getMessage()));
        exit;
    }
}

include '../../design/views/manager/stock_issue_view.php';
