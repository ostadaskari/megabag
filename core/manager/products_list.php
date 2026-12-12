<?php
require_once '../db/db.php';
require_once __DIR__ . '/store_inventory_guard.php';
// Check if a session has already been started before starting a new one.
// This prevents the "Ignoring session_start()" notice.
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// (ACL) Restrict access to admins/managers only  (access level )
if (!isset($_SESSION['user_id']) || ($_SESSION['role'] !== 'admin' && $_SESSION['role'] !== 'manager')) {
    header("Location: ../auth/login.php");
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $_POST['action'] === 'delete') {
    $productId = (int) $_POST['product_id'];
    $imageFiles = [];
    $pdfFiles = [];
    $conn->begin_transaction();
    try {
        store_lock_products($conn, [$productId]);
        $reserved = store_active_reserved_qty($conn, $productId);
        if ($reserved > 0) throw new RuntimeException('This product cannot be deleted while e-commerce quantities are reserved.');
        $storeHistory = $conn->prepare('SELECT COUNT(*) AS order_item_count FROM store_order_items WHERE product_id = ?');
        $storeHistory->bind_param('i', $productId);
        $storeHistory->execute();
        $hasStoreHistory = (int) $storeHistory->get_result()->fetch_assoc()['order_item_count'] > 0;
        $storeHistory->close();
        if ($hasStoreHistory) throw new RuntimeException('This product has store order history and cannot be deleted.');

        $imageStmt = $conn->prepare('SELECT file_name FROM images WHERE product_id = ?');
        $imageStmt->bind_param('i', $productId);
        $imageStmt->execute();
        $imageResult = $imageStmt->get_result();
        while ($row = $imageResult->fetch_assoc()) $imageFiles[] = '../../uploads/images/' . $row['file_name'];
        $imageStmt->close();

        $pdfStmt = $conn->prepare('SELECT file_name FROM pdfs WHERE product_id = ?');
        $pdfStmt->bind_param('i', $productId);
        $pdfStmt->execute();
        $pdfResult = $pdfStmt->get_result();
        while ($row = $pdfResult->fetch_assoc()) $pdfFiles[] = '../../uploads/pdfs/' . $row['file_name'];
        $pdfStmt->close();

        $deleteImages = $conn->prepare('DELETE FROM images WHERE product_id = ?');
        $deleteImages->bind_param('i', $productId);
        if (!$deleteImages->execute()) throw new RuntimeException('Unable to delete product image records.');
        $deleteImages->close();
        $deletePdfs = $conn->prepare('DELETE FROM pdfs WHERE product_id = ?');
        $deletePdfs->bind_param('i', $productId);
        if (!$deletePdfs->execute()) throw new RuntimeException('Unable to delete product PDF records.');
        $deletePdfs->close();
        $deleteProduct = $conn->prepare('DELETE FROM products WHERE id = ?');
        $deleteProduct->bind_param('i', $productId);
        if (!$deleteProduct->execute() || $deleteProduct->affected_rows !== 1) throw new RuntimeException('Unable to delete the product.');
        $deleteProduct->close();
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        header('Location: ../auth/dashboard.php?page=products_list&error=' . urlencode($e->getMessage()));
        exit;
    }

    foreach (array_merge($imageFiles, $pdfFiles) as $file) {
        if (is_file($file)) @unlink($file);
    }

    // Optionally show a success message
    echo "<script>
        Swal.fire({
            icon: 'success',
            title: 'Deleted!',
            text: 'Product deleted successfully.',
        }).then(() => window.location.reload());
    </script>";
    // Redirect to avoid re-submission
    header("Location: ../auth/dashboard.php?page=products_list");
    exit;
}

require_once '../../design/views/manager/products_list_view.php';
