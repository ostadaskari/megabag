<?php
ini_set('session.gc_maxlifetime', 7500); // Match your 2 hours
session_start();
ob_start();

// Set the session timeout duration in seconds
$session_timeout = 7200;

// Update the last activity timestamp FIRST
$_SESSION['last_activity'] = time();

// NOW check for session inactivity
if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity'] > $session_timeout)) {
    // Session has expired, so we destroy it and redirect to the login page.
    session_unset();
    session_destroy();
    header("Location: ../auth/login.php");
    exit;
}

// Calculate remaining time using the UPDATED last_activity
$remaining_seconds = $session_timeout; // Fresh page load = full timeout
$remaining_minutes = floor($remaining_seconds / 60);
$remaining_seconds_display = $remaining_seconds % 60;
$expiry_time = date('H:i:s', $_SESSION['last_activity'] + $session_timeout);

// Check if user is logged in. If not, redirect to login page.
if (!isset($_SESSION['user_id'])) {
    header("Location: ../auth/login.php");
    exit;
}

// Reuse this connection in the included dashboard page.
require_once('../db/db.php');

// --- NEW BLOCK: Check if the user is blocked by admin ---
try {
    $user_id = $_SESSION['user_id'];
    $stmt = $conn->prepare("SELECT is_blocked FROM users WHERE id = ?");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $result = $stmt->get_result();
    $user_data = $result->fetch_assoc();

if ($user_data && $user_data['is_blocked'] == 1) {
    // User is blocked! Log out, destroy session, and redirect.
    session_unset();
    session_destroy();
    
    // Start a new session with a new ID
    session_start();
    session_regenerate_id(true);
    $_SESSION['blocked_by_admin'] = true;
    
    header("Location: ../auth/login.php");
    exit;
}

} catch (Exception $e) {
    // Log the error if the database query fails, but allow the user to continue if possible
    error_log("Database error during user block check: " . $e->getMessage());
}
// --------------------------------------------------------


// Update the last activity timestamp on every page load
$_SESSION['last_activity'] = time();


$msg = $_SESSION['msg'] ?? '';
$type = $_SESSION['type'] ?? 'info';
$username = $_SESSION['username'] ?? 'Guest';
$role = $_SESSION['role'] ?? 'user';

$page = $_GET['page'] ?? 'home';

// Allow only specific internal pages
$allowed_pages = [
    'home' => '../manager/home.php',
    'product_feature_values' => '../manager/product_feature_values.php', 
    'add_category_feature' => '../manager/add_category_feature.php', 
    'invite_users' => '../admin/invite_users.php',
    'manage_users' => '../admin/manage_users.php',
    'manage_categories' => '../manager/manage_categories.php',
    'receive_stock' => '../manager/receive_stock.php',
    'list_receipts' => '../manager/list_receipts.php',
    'print_receipt' => '../print/print_receipt.php',
    'edit_receipt' => '../manager/edit_receipt.php',
    'receive_csv' => '../csv/receive_csv.php',
    'stock_issue' => '../manager/stock_issue.php',
    'store_fulfillment' => '../manager/store_fulfillment.php',
    'store_reservations' => '../manager/store_reservations.php',
    'list_issues' => '../manager/list_issues.php',
    'create_product' => '../manager/create_product.php', 
    'create_project' => '../manager/create_project.php', 
    'edit_product' => '../manager/edit_product.php',
    'edit_project' => '../manager/edit_project.php',
    'edit_issue' => '../manager/edit_issue.php',
    'products_list' => '../manager/products_list.php',
    'projects_list' => '../manager/projects_list.php',
    'login_logs' => '../logs/login_logs.php',
    'bans' => '../logs/bans.php',
    'profile' => '../auth/profile.php',
    'session_refresh' => '../auth/session_refresh.php',
    'user_search_products' => '../user/user_search_products.php',
    'mouser_search' => '../user/mouser_search.php',
    'filter_search' => '../user/filter_search.php'
];

// Map `?page=...` to the actual core file
$content_file = isset($allowed_pages[$page]) ? $allowed_pages[$page] : null;

include('../../design/views/auth/dashboard_view.php');
ob_end_flush();
