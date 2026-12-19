<?php

// The caller supplies the connection settings from its private db.php.
try {
    $conn = @new mysqli($host, $user, $pass, $dbname);
    if ($conn->connect_errno) {
        throw new RuntimeException('MySQL connection unavailable.', $conn->connect_errno);
    }
} catch (Throwable $e) {
    error_log('MegaBag database connection unavailable. Code: ' . (int) $e->getCode());
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, "Database temporarily unavailable.\n");
        exit(1);
    }
    http_response_code(503);
    $script = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
    $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
    if (str_contains($script, '/ajax/') || str_contains($script, '/api/') || str_contains($accept, 'application/json')) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => 'Database temporarily unavailable. Please try again later.']);
    } else {
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Service temporarily unavailable. Please try again later.';
    }
    exit;
}
