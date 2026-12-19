<?php
require_once '../db/db.php';
require_once '../auth/csrf.php';

if (session_status() === PHP_SESSION_NONE) session_start();
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'] ?? '', ['admin', 'manager'], true)) {
    http_response_code(403);
    exit('You are not authorized to review store reservations.');
}

$staleMinutes = max(1, (int) (getenv('STORE_RESERVATION_STALE_MINUTES') ?: 60));
$errors = [];
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validate_csrf_token($_POST['csrf_token'] ?? '')) {
        http_response_code(400);
        exit('Invalid or missing CSRF token.');
    }
    $reservationId = (int) ($_POST['reservation_id'] ?? 0);
    $orderId = (int) ($_POST['external_order_id'] ?? 0);
    $action = (string) ($_POST['action'] ?? 'release');
    $reason = trim((string) ($_POST['reason'] ?? ''));
    if ($reservationId < 1 || $orderId < 1 || mb_strlen($reason) < 10) {
        $errors[] = 'A valid reservation and a detailed release reason are required.';
    } elseif (!in_array($action, ['release', 'resolve_paid'], true)) {
        $errors[] = 'Unsupported reservation action.';
    } else {
        try {
            // Re-read MegaBag state immediately before contacting the coordinator.
            if ($action === 'resolve_paid') {
                $fresh = $conn->prepare("SELECT so.id FROM store_orders so JOIN store_reservations sr ON sr.store_order_id = so.id
                    WHERE sr.id = ? AND so.external_order_id = ? AND so.payment_state = 'conflict'");
                $fresh->bind_param('ii', $reservationId, $orderId);
            } else {
                $fresh = $conn->prepare("SELECT so.id FROM store_orders so JOIN store_reservations sr ON sr.store_order_id = so.id
                    WHERE sr.id = ? AND so.external_order_id = ? AND sr.state = 'held'
                      AND sr.created_at <= DATE_SUB(NOW(), INTERVAL ? MINUTE)");
                $fresh->bind_param('iii', $reservationId, $orderId, $staleMinutes);
            }
            if (!$fresh->execute() || !$fresh->get_result()->fetch_assoc()) {
                throw new RuntimeException('Order or reservation state changed; refresh the list and review again.');
            }
            $fresh->close();

            $endpointAction = $action === 'resolve_paid' ? 'resolve-paid-conflict' : 'manual-release';
            $endpoint = rtrim((string) getenv('STORE_COORDINATOR_URL'), '/') . '/api/internal/store-orders/' . $endpointAction;
            $token = (string) getenv('STORE_COORDINATOR_TOKEN');
            if (!filter_var($endpoint, FILTER_VALIDATE_URL) || $token === '') {
                throw new RuntimeException('The secure ShirazChip coordinator connection is not configured.');
            }
            $payload = json_encode([
                'order_id' => $orderId,
                'reservation_id' => $reservationId,
                'operator_id' => (int) $_SESSION['user_id'],
                'operator_name' => (string) ($_SESSION['username'] ?? 'operator'),
                'reason' => $reason,
                'confirm_uncertain' => 'yes', 'confirm_resolution' => 'yes',
                'idempotency_key' => hash('sha256', 'manual-release:' . $orderId . ':' . $reservationId . ':' . trim((string) ($_POST['idempotency_key'] ?? ''))),
            ], JSON_UNESCAPED_UNICODE);
            $context = stream_context_create(['http' => [
                'method' => 'POST', 'timeout' => 25, 'ignore_errors' => true,
                'header' => "Content-Type: application/json\r\nAuthorization: Bearer " . $token . "\r\n",
                'content' => $payload,
            ]]);
            $response = @file_get_contents($endpoint, false, $context);
            $statusLine = $http_response_header[0] ?? '';
            preg_match('/\s(\d{3})\s/', $statusLine, $matches);
            $statusCode = (int) ($matches[1] ?? 0);
            $body = is_string($response) ? json_decode($response, true) : null;
            if ($statusCode === 200) {
                if ($action === 'resolve_paid') $success = 'Verified payment conflict was audited and fulfillment is enabled only for the committed active reservation.';
                else $success = ($body['status'] ?? '') === 'released_after_gateway_failure'
                        ? 'Gateway-confirmed failure released the reservation.'
                        : 'Manual override release was committed and audited.';
            } elseif ($statusCode === 202) {
                $success = 'Decision was accepted for retry. The reservation remains protected until MegaBag confirms the commit.';
            } elseif ($statusCode === 409) {
                $errors[] = ($body['status'] ?? '') === 'stock_or_warehouse_unavailable'
                    ? 'Replacement stock could not be reserved. The case remains open for refund review. No refund was marked complete.'
                    : 'The operation was stopped because the payment or reservation requires conflict review.';
            } else {
                $errors[] = 'The coordinator did not confirm release. No local inventory was changed.';
            }
        } catch (Throwable $e) {
            error_log('Store reservation manual review failed. Code: ' . (int) $e->getCode());
            $errors[] = 'The review could not be completed. Refresh the list and try again.';
        }
    }
}

$stmt = $conn->prepare("SELECT so.id AS store_order_id, so.external_order_id, so.order_number, so.customer_name,
        so.original_total, so.payment_state, so.payment_attempt_state, so.last_payment_check_at, so.last_payment_error, so.created_at AS order_created_at,
        sr.id AS reservation_id, sr.state AS reservation_state, sr.created_at AS reservation_created_at, sr.release_reason,
        sr.last_reconciled_at, TIMESTAMPDIFF(MINUTE, sr.created_at, NOW()) AS waiting_minutes,
        COALESCE(SUM(CASE WHEN sri.state = 'active' THEN sri.qty_reserved ELSE 0 END), 0) AS reserved_qty,
        COALESCE(SUM(CASE WHEN sri.state = 'active' THEN sri.qty_remaining ELSE 0 END), 0) AS remaining_qty,
        (SELECT sre.event_type FROM store_reservation_events sre WHERE sre.reservation_id = sr.id ORDER BY sre.id DESC LIMIT 1) AS last_event_type,
        (SELECT sre.created_at FROM store_reservation_events sre WHERE sre.reservation_id = sr.id ORDER BY sre.id DESC LIMIT 1) AS last_event_at
    FROM store_orders so JOIN store_reservations sr ON sr.store_order_id = so.id
    LEFT JOIN store_reservation_items sri ON sri.reservation_id = sr.id
    WHERE sr.state = 'held' AND so.payment_state IN ('pending', 'uncertain', 'manual_review')
      AND sr.created_at <= DATE_SUB(NOW(), INTERVAL ? MINUTE)
    GROUP BY so.id, so.external_order_id, so.order_number, so.customer_name, so.original_total, so.payment_state,
        so.payment_attempt_state, so.last_payment_check_at, so.last_payment_error, so.created_at, sr.id, sr.state, sr.created_at, sr.release_reason, sr.last_reconciled_at
    ORDER BY sr.created_at ASC");
$stmt->bind_param('i', $staleMinutes);
$stmt->execute();
$reservations = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();
foreach ($reservations as &$reservationRow) {
    $itemStmt = $conn->prepare("SELECT soi.part_number_snapshot, sri.qty_reserved, sri.qty_fulfilled, sri.qty_released, sri.qty_canceled, sri.qty_remaining
        FROM store_reservation_items sri JOIN store_order_items soi ON soi.id = sri.store_order_item_id
        WHERE sri.reservation_id = ? AND sri.state = 'active' AND sri.qty_remaining > 0 ORDER BY sri.product_id, sri.id");
    $itemStmt->bind_param('i', $reservationRow['reservation_id']);
    $itemStmt->execute();
    $reservationRow['items'] = $itemStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $itemStmt->close();
}
unset($reservationRow);

$conflictResult = $conn->query("SELECT so.external_order_id, so.order_number, so.customer_name, so.original_total, so.last_sync_error,
        sr.id AS reservation_id, sr.state AS reservation_state, sr.release_reason, sr.created_at
    FROM store_orders so LEFT JOIN store_reservations sr ON sr.store_order_id = so.id
        AND sr.generation = (SELECT MAX(sr2.generation) FROM store_reservations sr2 WHERE sr2.store_order_id = so.id)
    WHERE so.payment_state = 'conflict' OR so.order_state = 'payment_conflict'
    ORDER BY so.updated_at DESC");
$conflicts = $conflictResult ? $conflictResult->fetch_all(MYSQLI_ASSOC) : [];

include '../../design/views/manager/store_reservations_view.php';
