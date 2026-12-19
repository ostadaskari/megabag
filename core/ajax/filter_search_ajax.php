<?php
require_once '../db/db.php';
require_once __DIR__ . '/../user/filter_numeric.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
header('Content-Type: application/json; charset=utf-8');

function filterSearchQuery(mysqli $conn, string $sql, string $types = '', array $params = []): array
{
    $stmt = $conn->prepare($sql);
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

function featureStoredValue($raw, string $dataType)
{
    $decoded = json_decode((string) $raw, true);
    if ($dataType === 'multiselect' && isset($decoded['values']) && is_array($decoded['values'])) {
        return $decoded['values'];
    }
    if (is_array($decoded) && array_key_exists('value', $decoded)) {
        return $decoded['value'];
    }
    return $decoded;
}

try {
    foreach ($_GET as $input) {
        if (!is_string($input)) throw new InvalidArgumentException('Invalid filter parameter.');
    }
    $categoryId = filter_var($_GET['category_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($categoryId === false || $categoryId === null) {
        http_response_code(400);
        echo json_encode(['error' => 'Choose a valid category.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $categoryRows = filterSearchQuery($conn, 'SELECT id, parent_id FROM categories');
    $parents = [];
    $children = [];
    foreach ($categoryRows as $row) {
        $id = (int) $row['id'];
        $parents[$id] = $row['parent_id'] === null ? null : (int) $row['parent_id'];
        if ($row['parent_id'] !== null) {
            $children[(int) $row['parent_id']][] = $id;
        }
    }
    if (!array_key_exists((int) $categoryId, $parents)) {
        http_response_code(404);
        echo json_encode(['error' => 'Category was not found.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $related = [(int) $categoryId => true];
    $cursor = (int) $categoryId;
    while (isset($parents[$cursor]) && $parents[$cursor] !== null && !isset($related[$parents[$cursor]])) {
        $cursor = $parents[$cursor];
        $related[$cursor] = true;
    }
    $queue = [(int) $categoryId];
    while ($queue) {
        $parentId = array_shift($queue);
        foreach ($children[$parentId] ?? [] as $childId) {
            if (!isset($related[$childId])) {
                $related[$childId] = true;
                $queue[] = $childId;
            }
        }
    }
    $categoryIds = array_keys($related);
    $categoryPlaceholders = implode(',', array_fill(0, count($categoryIds), '?'));
    $categoryTypes = str_repeat('i', count($categoryIds));

    $features = filterSearchQuery($conn,
        "SELECT DISTINCT f.id, f.name, f.data_type, f.unit, f.metadata
         FROM features f
         JOIN products p ON p.category_id IN ($categoryPlaceholders)
         JOIN product_feature_values pfv ON pfv.product_id = p.id AND pfv.feature_id = f.id
         WHERE f.category_id IN ($categoryPlaceholders)
           AND f.id > 0 AND TRIM(COALESCE(f.name, '')) <> ''
           AND f.data_type IN ('varchar(50)', 'TEXT', 'decimal(15,7)', 'boolean', 'multiselect', 'range')
         ORDER BY f.name, f.id",
        $categoryTypes . $categoryTypes,
        array_merge($categoryIds, $categoryIds));

    $featureById = [];
    foreach ($features as $feature) $featureById[(int) $feature['id']] = $feature;
    $optionsByFeature = [];
    $optionValues = filterSearchQuery($conn,
        "SELECT pfv.product_id, pfv.feature_id, pfv.value FROM product_feature_values pfv
         JOIN products p ON p.id = pfv.product_id
         WHERE p.category_id IN ($categoryPlaceholders)", $categoryTypes, $categoryIds);
    foreach ($optionValues as $entry) {
        $featureId = (int) $entry['feature_id'];
        if (!isset($featureById[$featureId])) continue;
        $stored = featureStoredValue($entry['value'], $featureById[$featureId]['data_type']);
        foreach (is_array($stored) ? $stored : [$stored] as $value) {
            if (!is_scalar($value) || trim((string) $value) === '') continue;
            $value = trim((string) $value);
            $key = mb_strtolower($value, 'UTF-8');
            $optionsByFeature[$featureId][$key] = $value;
        }
    }
    foreach ($features as &$feature) {
        $feature['units'] = searchFeatureUnits($feature);
        $feature['unit_dimensions'] = [];
        foreach ($feature['units'] as $unit) $feature['unit_dimensions'][$unit] = searchUnit($unit)[0];
        $feature['options'] = array_values($optionsByFeature[(int) $feature['id']] ?? []);
        sort($feature['options'], SORT_NATURAL | SORT_FLAG_CASE);
    }
    unset($feature);
    $features = array_values(array_filter($features, static fn(array $feature): bool => $feature['options'] !== []));
    $featureById = [];
    foreach ($features as $feature) $featureById[(int) $feature['id']] = $feature;

    $conditions = ["p.category_id IN ($categoryPlaceholders)"];
    $types = $categoryTypes;
    $params = $categoryIds;

    $search = trim((string) ($_GET['q'] ?? ''));
    if (mb_strlen($search, 'UTF-8') > 120) $search = mb_substr($search, 0, 120, 'UTF-8');
    if ($search !== '') {
        $conditions[] = '(p.part_number LIKE ? OR p.mfg LIKE ?)';
        $types .= 'ss';
        $params[] = '%' . $search . '%';
        $params[] = '%' . $search . '%';
    }

    foreach ($featureById as $featureId => $feature) {
        $key = 'feature_' . $featureId;
        if (in_array($feature['data_type'], ['decimal(15,7)', 'range'], true)) {
            $bounds = searchNumericBounds($feature, $_GET);
            if ($bounds) {
                $matches = [];
                foreach ($optionValues as $entry) {
                    if ((int) $entry['feature_id'] === $featureId && searchNumericMatches($feature, $entry['value'], $bounds)) {
                        $matches[(int) $entry['product_id']] = true;
                    }
                }
                if (!$matches) {
                    $conditions[] = '1 = 0';
                } else {
                    $conditions[] = 'p.id IN (' . implode(',', array_fill(0, count($matches), '?')) . ')';
                    $types .= str_repeat('i', count($matches));
                    array_push($params, ...array_keys($matches));
                }
            }
            continue;
        }
        $value = trim((string) ($_GET[$key] ?? ''));
        if ($value === '') continue;
        $alias = 'pfv_' . $featureId;
        $subquery = "EXISTS (SELECT 1 FROM product_feature_values $alias WHERE $alias.product_id = p.id AND $alias.feature_id = ? AND ";
        $types .= 'i';
        $params[] = $featureId;
        switch ($feature['data_type']) {
            case 'boolean':
                if (!in_array($value, ['true', 'false', '1', '0'], true)) { array_pop($params); $types = substr($types, 0, -1); continue 2; }
                $subquery .= "JSON_UNQUOTE(JSON_EXTRACT($alias.value, '$.value')) = ?";
                $types .= 's'; $params[] = in_array($value, ['true', '1'], true) ? 'true' : 'false';
                break;
            case 'multiselect':
            case 'varchar(50)':
            case 'TEXT':
                if (!in_array($value, $feature['options'], true)) { array_pop($params); $types = substr($types, 0, -1); continue 2; }
                $subquery .= $feature['data_type'] === 'multiselect'
                    ? "JSON_CONTAINS($alias.value, JSON_QUOTE(?), '$.values')"
                    : "TRIM(JSON_UNQUOTE(JSON_EXTRACT($alias.value, '$.value'))) = TRIM(?)";
                $types .= 's'; $params[] = $value;
                break;
            default:
                array_pop($params); $types = substr($types, 0, -1); continue 2;
        }
        $conditions[] = $subquery . ')';
    }

    $where = implode(' AND ', $conditions);
    $countRows = filterSearchQuery($conn, "SELECT COUNT(*) AS total FROM products p WHERE $where", $types, $params);
    $total = (int) ($countRows[0]['total'] ?? 0);
    $perPage = 12;
    $totalPages = max(1, (int) ceil($total / $perPage));
    $page = max(1, min($totalPages, (int) ($_GET['page'] ?? 1)));
    $sort = (string) ($_GET['sort'] ?? 'part_number');
    $orderBy = match ($sort) {
        'newest' => 'p.created_at DESC, p.id DESC',
        'quantity' => 'p.qty DESC, p.id DESC',
        default => 'p.part_number ASC, p.id ASC',
    };
    $offset = ($page - 1) * $perPage;
    $products = filterSearchQuery($conn, "SELECT p.* FROM products p WHERE $where ORDER BY $orderBy LIMIT ? OFFSET ?",
        $types . 'ii', array_merge($params, [$perPage, $offset]));

    if ($products) {
        $productIds = array_map(static fn($product) => (int) $product['id'], $products);
        $productPlaceholders = implode(',', array_fill(0, count($productIds), '?'));
        $productTypes = str_repeat('i', count($productIds));
        $valueRows = filterSearchQuery($conn,
            "SELECT pfv.product_id, pfv.value, f.name, f.data_type
             FROM product_feature_values pfv JOIN features f ON f.id = pfv.feature_id
             WHERE pfv.product_id IN ($productPlaceholders)", $productTypes, $productIds);
        $valuesByProduct = [];
        foreach ($valueRows as $entry) {
            $decoded = featureStoredValue($entry['value'], $entry['data_type']);
            $storedData = json_decode((string) $entry['value'], true);
            if ($entry['data_type'] === 'range') {
                try {
                    $low = searchNumericValue($storedData['min'] ?? null);
                    $high = searchNumericValue($storedData['max'] ?? null);
                    if ($low > $high) continue;
                } catch (InvalidArgumentException $e) { continue; }
                $decoded = $storedData['min'] . ' – ' . $storedData['max'];
            }
            if ($entry['data_type'] === 'decimal(15,7)') {
                try { searchNumericValue($decoded); } catch (InvalidArgumentException $e) { continue; }
            }
            $valuesByProduct[(int) $entry['product_id']][] = ['name' => $entry['name'],
                'value' => is_array($decoded) ? implode(', ', $decoded) : $decoded,
                'unit' => $storedData['unit'] ?? ''];
        }
        $lotRows = filterSearchQuery($conn, "SELECT * FROM product_lots WHERE product_id IN ($productPlaceholders)", $productTypes, $productIds);
        $lotsByProduct = [];
        foreach ($lotRows as $lot) $lotsByProduct[(int) $lot['product_id']][] = $lot;
        foreach ($products as &$product) {
            $product['features'] = $valuesByProduct[(int) $product['id']] ?? [];
            $product['lots'] = $lotsByProduct[(int) $product['id']] ?? [];
        }
        unset($product);
    }

    echo json_encode(['features' => $features, 'products' => $products,
        'pagination' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'total_pages' => $totalPages],
        'category_ids' => $categoryIds], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('Filter search failed. ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Search is temporarily unavailable.'], JSON_UNESCAPED_UNICODE);
}
