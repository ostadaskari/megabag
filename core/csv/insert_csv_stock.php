<?php
require_once '../db/db.php';
require_once __DIR__ . '/../manager/store_inventory_guard.php';

if (session_status() === PHP_SESSION_NONE) session_start();
header('Content-Type: application/json');

$payload = json_decode(file_get_contents('php://input'), true);
$rows = $payload['rows'] ?? [];
$csvId = (int) ($payload['csv_id'] ?? 0);
$userId = (int) ($_SESSION['user_id'] ?? 0);
$role = $_SESSION['role'] ?? '';

if (!$userId || !in_array($role, ['admin', 'manager'], true) || !$csvId || !is_array($rows) || !$rows) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid import request']);
    exit;
}

try {
    $conn->begin_transaction();
    $csvStmt = $conn->prepare('SELECT status FROM uploaded_csvs WHERE id = ? AND user_id = ? FOR UPDATE');
    $csvStmt->bind_param('ii', $csvId, $userId);
    if (!$csvStmt->execute() || !($csvRecord = $csvStmt->get_result()->fetch_assoc())) {
        throw new RuntimeException('CSV upload not found for this user.');
    }
    $csvStmt->close();
    if ($csvRecord['status'] === 'processed') {
        $conn->commit();
        echo json_encode(['success' => true, 'already_processed' => true]);
        exit;
    }

    $normalized = [];
    foreach ($rows as $index => $row) {
        if (!is_array($row)) throw new RuntimeException('Invalid row ' . ($index + 1) . '.');
        $part = trim((string) ($row['part_number'] ?? ''));
        $qty = (int) ($row['qty'] ?? 0);
        $name = trim((string) ($row['name'] ?? ''));
        $mfg = trim((string) ($row['mfg'] ?? ''));
        $tag = trim((string) ($row['tag'] ?? ''));
        $remark = trim((string) ($row['remark'] ?? ''));
        $categoryId = (int) ($row['category_id'] ?? 0);
        if ($part === '' || $qty < 1 || $name === '') throw new RuntimeException('Missing or invalid fields on row ' . ($index + 1) . '.');
        $normalized[] = compact('part', 'qty', 'name', 'mfg', 'tag', 'remark', 'categoryId');
    }

    $productByPart = [];
    $findProduct = $conn->prepare('SELECT id FROM products WHERE part_number = ?');
    foreach ($normalized as $index => $row) {
        if (isset($productByPart[$row['part']])) continue;
        $findProduct->bind_param('s', $row['part']);
        if (!$findProduct->execute()) throw new RuntimeException('Unable to look up product on row ' . ($index + 1) . '.');
        $product = $findProduct->get_result()->fetch_assoc();
        if ($product) {
            $productByPart[$row['part']] = (int) $product['id'];
            continue;
        }
        if ($row['categoryId'] < 1) throw new RuntimeException('A category is required for new product ' . $row['part'] . '.');
        $initialQty = 0;
        $insertProduct = $conn->prepare('INSERT INTO products (name, mfg, user_id, part_number, tag, qty, category_id) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $insertProduct->bind_param('ssissii', $row['name'], $row['mfg'], $userId, $row['part'], $row['tag'], $initialQty, $row['categoryId']);
        if (!$insertProduct->execute()) throw new RuntimeException('Unable to create product ' . $row['part'] . '.');
        $productByPart[$row['part']] = (int) $conn->insert_id;
        $insertProduct->close();
    }
    $findProduct->close();

    store_lock_products($conn, array_values($productByPart));

    $insertLot = $conn->prepare('INSERT INTO product_lots (product_id, user_id, purchase_code, x_code, vrm_x_code, qty_received, qty_available, date_code, lot_location, project_name, `lock`) VALUES (?, ?, ?, ?, NULL, ?, ?, ?, NULL, NULL, 0)');
    $insertReceipt = $conn->prepare('INSERT INTO stock_receipts (product_lot_id, user_id, qty_received, remarks) VALUES (?, ?, ?, ?)');
    $updateProduct = $conn->prepare('UPDATE products SET qty = qty + ? WHERE id = ?');
    foreach ($normalized as $row) {
        $productId = $productByPart[$row['part']];
        $xCode = 'CSV' . strtoupper(bin2hex(random_bytes(6)));
        $purchaseCode = 'CSV-' . $xCode;
        $year = (int) date('Y');
        $qty = (int) $row['qty'];
        $insertLot->bind_param('iissiii', $productId, $userId, $purchaseCode, $xCode, $qty, $qty, $year);
        if (!$insertLot->execute()) throw new RuntimeException('Unable to create a physical stock lot for ' . $row['part'] . '.');
        $lotId = (int) $conn->insert_id;

        $insertReceipt->bind_param('iiis', $lotId, $userId, $qty, $row['remark']);
        if (!$insertReceipt->execute()) throw new RuntimeException('Unable to record stock receipt for ' . $row['part'] . '.');
        $updateProduct->bind_param('ii', $qty, $productId);
        if (!$updateProduct->execute()) throw new RuntimeException('Unable to update product quantity snapshot for ' . $row['part'] . '.');
    }
    $insertLot->close();
    $insertReceipt->close();
    $updateProduct->close();

    $markProcessed = $conn->prepare("UPDATE uploaded_csvs SET status = 'processed' WHERE id = ? AND user_id = ? AND status <> 'processed'");
    $markProcessed->bind_param('ii', $csvId, $userId);
    if (!$markProcessed->execute() || $markProcessed->affected_rows !== 1) throw new RuntimeException('CSV upload state changed during import.');
    $markProcessed->close();

    $conn->commit();
    echo json_encode(['success' => true]);
} catch (Throwable $exception) {
    $conn->rollback();
    error_log('CSV stock import failed: ' . $exception->getMessage());
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => $exception->getMessage()]);
}
