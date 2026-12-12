<?php
/**
 * Toggles the 'lock' status of a product lot.
 *
 * This script is called via an AJAX request from the frontend. It updates the `product_lots` table,
 * toggling the `lock` field from 0 to 1 or 1 to 0 based on its current value. It requires
 * a 'product_lot_id' to be passed in the POST request.
 *
 * @requires `db.php` for database connection.
 * @requires `check_manager.php` for manager/admin access control.
 */
require_once '../db/db.php';
require_once '../auth/check_manager.php';
require_once __DIR__ . '/../manager/store_inventory_guard.php';

// Set headers for JSON response
header('Content-Type: application/json');

// Check for POST request and the required lot ID
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_POST['product_lot_id'])) {
    echo json_encode(['success' => false, 'message' => 'Invalid request.']);
    exit;
}

$lotId = filter_input(INPUT_POST, 'product_lot_id', FILTER_VALIDATE_INT);

// Validate the lot ID
if (!$lotId) {
    echo json_encode(['success' => false, 'message' => 'Invalid product lot ID.']);
    exit;
}

try {
    // Start transaction for atomicity
    $conn->begin_transaction();

    // Product row is the common serialization lock used by storefront reservations and stock consumers.
    $stmt = $conn->prepare('SELECT product_id FROM product_lots WHERE id = ?');
    $stmt->bind_param("i", $lotId);
    $stmt->execute();
    $lotRef = $stmt->get_result()->fetch_assoc();
    if (!$lotRef) {
        throw new Exception("Product lot not found.");
    }
    store_lock_products($conn, [(int) $lotRef['product_id']]);

    // Lock and reread the lot only after locking the product row.
    $stmt = $conn->prepare("SELECT `lock`, qty_available, display_lock FROM product_lots WHERE id = ? FOR UPDATE");
    $stmt->bind_param("i", $lotId);
    $stmt->execute();
    $lotData = $stmt->get_result()->fetch_assoc();
    if (!$lotData) throw new Exception("Product lot not found.");

    $currentLockStatus = $lotData['lock'];
    $newLockStatus = $currentLockStatus == 1 ? 0 : 1;

    if ((int) $currentLockStatus === 0 && (int) $newLockStatus === 1 && (int) $lotData['display_lock'] === 0) {
        $eligible = store_eligible_physical_qty($conn, (int) $lotRef['product_id']);
        $reserved = store_active_reserved_qty($conn, (int) $lotRef['product_id']);
        if ($eligible - (int) $lotData['qty_available'] < $reserved) {
            throw new Exception('This lot cannot be locked while its eligible stock is needed by active e-commerce reservations.');
        }
    }

    // Locking a lot must also force display_lock on. Unlocking leaves display_lock unchanged.
    $updateStmt = $conn->prepare("UPDATE product_lots SET `lock` = ?, display_lock = CASE WHEN ? = 1 THEN 1 ELSE display_lock END WHERE id = ?");
    $updateStmt->bind_param("iii", $newLockStatus, $newLockStatus, $lotId);
    
    if (!$updateStmt->execute()) {
        throw new Exception("Failed to update lock status.");
    }
    
    // Commit the transaction
    $conn->commit();

    echo json_encode(['success' => true, 'message' => 'Lock status updated successfully.']);

} catch (Exception $e) {
    // Rollback the transaction on error
    $conn->rollback();
    error_log("Lock toggle failed for lot ID {$lotId}: " . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'An error occurred.']);
} finally {
    if (isset($stmt)) $stmt->close();
    if (isset($updateStmt)) $updateStmt->close();
    if ($conn) $conn->close();
}
?>
