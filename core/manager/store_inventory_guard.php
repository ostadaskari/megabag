<?php

/**
 * Shared inventory guard for legacy warehouse consumers.
 * Callers must already be inside a transaction and lock the product row first.
 */
function store_lock_products(mysqli $conn, array $productIds): void
{
    $ids = array_values(array_unique(array_map('intval', $productIds)));
    sort($ids, SORT_NUMERIC);
    $stmt = $conn->prepare('SELECT id FROM products WHERE id = ? FOR UPDATE');
    foreach ($ids as $id) {
        $stmt->bind_param('i', $id);
        if (!$stmt->execute() || !$stmt->get_result()->fetch_assoc()) {
            throw new RuntimeException('Product not found while locking inventory.');
        }
    }
    $stmt->close();
}

function store_active_reserved_qty(mysqli $conn, int $productId): int
{
    $stmt = $conn->prepare("SELECT COALESCE(SUM(sri.qty_remaining), 0) AS qty
        FROM store_reservation_items sri
        INNER JOIN store_reservations sr ON sr.id = sri.reservation_id
        WHERE sri.product_id = ? AND sri.state = 'active'
          AND sr.state IN ('held', 'paid', 'partially_fulfilled', 'cod_held')");
    $stmt->bind_param('i', $productId);
    if (!$stmt->execute()) {
        throw new RuntimeException('Unable to read active e-commerce reservations.');
    }
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return (int) ($row['qty'] ?? 0);
}

function store_eligible_physical_qty(mysqli $conn, int $productId): int
{
    $stmt = $conn->prepare('SELECT COALESCE(SUM(qty_available), 0) AS qty FROM product_lots WHERE product_id = ? AND `lock` = 0 AND display_lock = 0');
    $stmt->bind_param('i', $productId);
    if (!$stmt->execute()) {
        throw new RuntimeException('Unable to calculate eligible physical inventory.');
    }
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return (int) ($row['qty'] ?? 0);
}

function store_assert_unreserved_consumption(mysqli $conn, int $productId, int $quantity): void
{
    if ($quantity < 0) {
        throw new RuntimeException('Inventory consumption cannot be negative.');
    }
    $sellable = max(0, store_eligible_physical_qty($conn, $productId) - store_active_reserved_qty($conn, $productId));
    if ($quantity > $sellable) {
        throw new RuntimeException('This issue would consume stock reserved for online orders.');
    }
}
