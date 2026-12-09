<?php

declare(strict_types=1);

function invoice_pricing_normalize_unit(mixed $unit): string
{
    return mb_strtolower(trim((string) $unit));
}

/**
 * Return the newest confirmed customer/product/unit price for each requested line.
 * A completed local invoice is eligible independently of QuickBooks sync.
 *
 * @param array<int, array{product_id:mixed,u_m:mixed}> $items
 * @return array<int, array<string, array<string, mixed>>>
 */
function invoice_pricing_find_latest(
    PDO $pdo,
    int $customerId,
    string $invoiceDate,
    array $items,
    int $excludeInvoiceId = 0
): array {
    if ($customerId < 1 || $invoiceDate === '') {
        return [];
    }

    $productIds = [];
    $requestedUnits = [];
    foreach ($items as $item) {
        $productId = filter_var($item['product_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $unit = invoice_pricing_normalize_unit($item['u_m'] ?? '');
        if (!$productId || $unit === '') {
            continue;
        }
        $productIds[(int) $productId] = (int) $productId;
        $requestedUnits[(int) $productId][$unit] = true;
    }
    if ($productIds === []) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($productIds), '?'));
    $sql = 'SELECT ii.product_id, ii.u_m, ii.price_each,
                   i.id AS source_invoice_id, i.invoice_number, i.invoice_date,
                   ii.id AS source_invoice_item_id
            FROM invoices AS i
            INNER JOIN invoice_items AS ii ON ii.invoice_id = i.id
            WHERE i.customer_id = ?
              AND i.finalized_at IS NOT NULL
              AND i.voided_at IS NULL
              AND i.invoice_date <= ?
              AND ii.price_each IS NOT NULL
              AND ii.price_each >= 0
              AND ii.product_id IN (' . $placeholders . ')';
    $params = [$customerId, $invoiceDate, ...array_values($productIds)];
    if ($excludeInvoiceId > 0) {
        $sql .= ' AND i.id <> ?';
        $params[] = $excludeInvoiceId;
    }
    $sql .= ' ORDER BY i.invoice_date DESC, i.id DESC, ii.id DESC';

    $query = $pdo->prepare($sql);
    $query->execute($params);
    $prices = [];
    while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
        $productId = (int) $row['product_id'];
        $unit = invoice_pricing_normalize_unit($row['u_m'] ?? '');
        if ($unit === '' || !isset($requestedUnits[$productId][$unit]) || isset($prices[$productId][$unit])) {
            continue;
        }

        $price = trim((string) $row['price_each']);
        if (!preg_match('/^\d{1,10}(?:\.\d{1,2})?$/D', $price)) {
            continue;
        }

        $prices[$productId][$unit] = [
            'price_each' => number_format((float) $price, 2, '.', ''),
            'source_invoice_id' => (int) $row['source_invoice_id'],
            'invoice_number' => (string) ($row['invoice_number'] ?? ''),
            'invoice_date' => (string) $row['invoice_date'],
            'source_invoice_item_id' => (int) $row['source_invoice_item_id'],
        ];
    }

    return $prices;
}

function invoice_pricing_for_line(array $prices, mixed $productId, mixed $unit): ?array
{
    $id = filter_var($productId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $normalizedUnit = invoice_pricing_normalize_unit($unit);
    if (!$id || $normalizedUnit === '') {
        return null;
    }

    $price = $prices[(int) $id][$normalizedUnit] ?? null;
    return is_array($price) ? $price : null;
}
