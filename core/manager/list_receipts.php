<?php
require_once '../db/db.php';
require_once __DIR__ . '/store_inventory_guard.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// ACL: Allow only manager or admin
if (!isset($_SESSION['user_id']) || ($_SESSION['role'] !== 'admin' && $_SESSION['role'] !== 'manager')) {
    header("Location: ../auth/login.php");
    exit;
}

// Handle delete action
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_receipt') {
    $receiptId = filter_input(INPUT_POST, 'receipt_id', FILTER_VALIDATE_INT); 

    if ($receiptId) { 
        try { 
            // شروع تراکنش دیتابیس
            $conn->begin_transaction();

            // Step 1: Get product_lot_id and qty_received from stock_receipts 
            $stmt = $conn->prepare("SELECT product_lot_id, qty_received FROM stock_receipts WHERE id = ? FOR UPDATE"); 
            $stmt->bind_param("i", $receiptId); 
            $stmt->execute(); 
            $result = $stmt->get_result(); 
            if ($result->num_rows === 0) { 
                throw new Exception("Receipt not found."); 
            } 
            $receiptData = $result->fetch_assoc(); 
            $lotId = $receiptData['product_lot_id']; 
            $qtyReceived = $receiptData['qty_received']; 
            $stmt->close(); 
             
            // Step 2: Get product_id from product_lots 
            $stmt = $conn->prepare("SELECT product_id FROM product_lots WHERE id = ?"); 
            $stmt->bind_param("i", $lotId); 
            $stmt->execute(); 
            $result = $stmt->get_result(); 
            if ($result->num_rows === 0) { 
                throw new Exception("Product lot not found."); 
            } 
            $lotData = $result->fetch_assoc(); 
            $productId = $lotData['product_id']; 
            $stmt->close(); 

            store_lock_products($conn, [(int) $productId]);
            $lotLock = $conn->prepare('SELECT qty_available, `lock`, display_lock FROM product_lots WHERE id = ? FOR UPDATE');
            $lotLock->bind_param('i', $lotId);
            $lotLock->execute();
            $lockedLot = $lotLock->get_result()->fetch_assoc();
            $lotLock->close();
            if (!$lockedLot) throw new Exception('Product lot not found.');

            $usageCheck = $conn->prepare('SELECT (SELECT COUNT(*) FROM stock_issues WHERE product_lot_id = ?) AS issue_count, (SELECT COUNT(*) FROM project_products WHERE product_lot_id = ?) AS project_count, (SELECT COUNT(*) FROM stock_receipts WHERE product_lot_id = ?) AS receipt_count');
            $usageCheck->bind_param('iii', $lotId, $lotId, $lotId);
            $usageCheck->execute();
            $usage = $usageCheck->get_result()->fetch_assoc();
            $usageCheck->close();
            if ((int) $usage['issue_count'] > 0 || (int) $usage['project_count'] > 0 || (int) $usage['receipt_count'] !== 1) {
                throw new Exception('This lot has linked stock history and cannot be deleted from ordinary receipt management.');
            }
            $eligible = store_eligible_physical_qty($conn, (int) $productId);
            $reserved = store_active_reserved_qty($conn, (int) $productId);
            $lotEligible = ((int) $lockedLot['lock'] === 0 && (int) $lockedLot['display_lock'] === 0) ? (int) $lockedLot['qty_available'] : 0;
            if ($eligible - $lotEligible < $reserved) {
                throw new Exception('Deleting this lot would reduce eligible stock below active e-commerce reservations.');
            }

            // Step 3: Update products table by subtracting the quantity 
            $update = $conn->prepare("UPDATE products SET qty = qty - ? WHERE id = ?"); 
            $update->bind_param("ii", $qtyReceived, $productId); 
            if (!$update->execute()) { 
                throw new Exception("Failed to update product quantity."); 
            } 
            $update->close(); 

            // Step 4: Delete from stock_receipts 
            $deleteReceipt = $conn->prepare("DELETE FROM stock_receipts WHERE id = ?"); 
            $deleteReceipt->bind_param("i", $receiptId); 
            if (!$deleteReceipt->execute()) { 
                throw new Exception("Failed to delete from stock_receipts."); 
            } 
            $deleteReceipt->close(); 

            // Step 5: Delete from product_lots 
            $deleteLot = $conn->prepare("DELETE FROM product_lots WHERE id = ?"); 
            $deleteLot->bind_param("i", $lotId); 
            if (!$deleteLot->execute()) { 
                throw new Exception("Failed to delete from product_lots."); 
            } 
            $deleteLot->close(); 

            // Commit transaction
            $conn->commit(); 
            header("Location: ../auth/dashboard.php?page=list_receipts&status=deleted"); 
            exit; 

        } catch (Exception $e) { 
            $conn->rollback(); 
            $errorMessage = urlencode($e->getMessage()); 
            error_log("Receipt deletion failed: " . $e->getMessage()); 
            header("Location: ../auth/dashboard.php?page=list_receipts&error=" . $errorMessage); 
            exit; 
        } finally { 
            if ($conn) { 
                $conn->close(); 
            } 
        } 
    } 
}

include '../../design/views/manager/receive_stock_list_view.php';
?>
