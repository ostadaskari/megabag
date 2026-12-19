<?php 
require_once("../db/db.php");
// Check if a session has already been started before starting a new one.
// This prevents the "Ignoring session_start()" notice.
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
// Restrict to logged-in users with role 'user'
if (!isset($_SESSION['user_id']) || ($_SESSION['role'] !== 'admin' && $_SESSION['role'] !== 'manager' && $_SESSION['role'] !== 'user')) {
    header("Location: ../auth/login.php");
    exit;
}

// دریافت لیست دسته‌بندی‌ها با MySQLi
$categories = [];
$categoryLoadError = false;
$query = "SELECT id, name, parent_id, slug FROM categories ORDER BY name ASC";
try {
    $result = $conn->query($query);
    $categories = $result->fetch_all(MYSQLI_ASSOC);
} catch (Throwable $e) {
    $categoryLoadError = true;
    error_log('Filter search categories could not be loaded.');
}
$selectedCategoryId = filter_var($_GET['category_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;


include("../../design/views/user/filter_search_view.php");
