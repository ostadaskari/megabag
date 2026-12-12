<?php
require_once '../db/db.php';

header('Content-Type: application/json');

$data = [];

// Check for an exact keyword first for the blur event
if (isset($_GET['exact_keyword']) && !empty($_GET['exact_keyword'])) {
    $keyword = $_GET['exact_keyword'];
    $stmt = $conn->prepare("
        SELECT pl.id, pl.x_code, pl.qty_available, p.part_number, pl.lock, pl.project_name,
            CASE
                WHEN pl.`lock` = 1 THEN 0
                WHEN pl.display_lock = 1 THEN pl.qty_available
                ELSE LEAST(pl.qty_available, GREATEST(0,
                    (SELECT COALESCE(SUM(eligible.qty_available), 0) FROM product_lots eligible WHERE eligible.product_id = p.id AND eligible.`lock` = 0 AND eligible.display_lock = 0)
                    -
                    (SELECT COALESCE(SUM(sri.qty_remaining), 0) FROM store_reservation_items sri JOIN store_reservations sr ON sr.id = sri.reservation_id WHERE sri.product_id = p.id AND sri.state = 'active' AND sr.state IN ('held', 'paid', 'partially_fulfilled', 'cod_held'))
                ))
            END AS issueable_qty
        FROM product_lots pl
        JOIN products p ON pl.product_id = p.id
        WHERE (pl.x_code = ? OR p.part_number = ?) AND pl.qty_available > 0
    ");
    $stmt->bind_param("ss", $keyword, $keyword);
    $stmt->execute();
    $result = $stmt->get_result();
    
    while ($row = $result->fetch_assoc()) {
        $data[] = [
            'id' => $row['id'],
            'x_code' => $row['x_code'],
            'part_number' => $row['part_number'],
            'qty_available' => $row['qty_available'],
            'issueable_qty' => $row['issueable_qty'],
            'lock' => $row['lock'],
            'project_name' => $row['project_name'],
        ];
    }
}
// Fall back to a fuzzy search for the input event
elseif (isset($_GET['keyword']) && !empty($_GET['keyword'])) {
    $keyword = $_GET['keyword'];
    $stmt = $conn->prepare("
        SELECT pl.id, pl.x_code, pl.qty_available, p.part_number, pl.lock, pl.project_name,
            CASE
                WHEN pl.`lock` = 1 THEN 0
                WHEN pl.display_lock = 1 THEN pl.qty_available
                ELSE LEAST(pl.qty_available, GREATEST(0,
                    (SELECT COALESCE(SUM(eligible.qty_available), 0) FROM product_lots eligible WHERE eligible.product_id = p.id AND eligible.`lock` = 0 AND eligible.display_lock = 0)
                    -
                    (SELECT COALESCE(SUM(sri.qty_remaining), 0) FROM store_reservation_items sri JOIN store_reservations sr ON sr.id = sri.reservation_id WHERE sri.product_id = p.id AND sri.state = 'active' AND sr.state IN ('held', 'paid', 'partially_fulfilled', 'cod_held'))
                ))
            END AS issueable_qty
        FROM product_lots pl
        JOIN products p ON pl.product_id = p.id
        WHERE (pl.x_code LIKE ? OR p.part_number LIKE ?) AND pl.qty_available > 0
    ");
    $search = "%" . $keyword . "%";
    $stmt->bind_param("ss", $search, $search);
    $stmt->execute();
    $result = $stmt->get_result();
    
    while ($row = $result->fetch_assoc()) {
        $data[] = [
            'id' => $row['id'],
            'x_code' => $row['x_code'],
            'part_number' => $row['part_number'],
            'qty_available' => $row['qty_available'],
            'issueable_qty' => $row['issueable_qty'],
            'lock' => $row['lock'],
            'project_name' => $row['project_name'],
        ];
    }
}

echo json_encode($data);
