<?php
/*
 * A pretended Conciar for tests/smoke.php: `php -S 127.0.0.1:8095 tests/conciar.php`. It answers what
 * the real API answers for one small business, and keeps the orders it gets in a file.
 */
$file = sys_get_temp_dir() . '/conciar-test.json';
$state = json_decode((string) @file_get_contents($file), true) ?: ['orders' => [], 'reserved' => [], 'links' => [], 'stock' => ['product:1' => 8]];
$path = $_SERVER['REQUEST_METHOD'] . ' ' . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$body = json_decode(file_get_contents('php://input'), true) ?? [];
$account = [
    'organization' => ['guid' => 'test-guid', 'name' => 'Test <Shop>', 'currency' => 'EUR'],
    'connected_by' => 'merchant@example.test',
    'features' => ['catalogue' => true, 'orders' => true, 'shipments' => true, 'vouchers' => true],
    'sales_channel_id' => null, 'sales_channels' => [], 'shipping_method_id' => null, 'shipping_methods' => [],
];
$mug = [
    'id' => 1, 'sku' => 'TEST-MUG', 'barcode' => null, 'name' => 'Mug', 'description' => 'A mug', 'translations' => (object) [], 'manufacturer' => 'Royal',
    'digital' => false, 'weight_grams' => 300, 'length_mm' => null, 'width_mm' => null, 'height_mm' => null, 'tax_rate' => 21, 'categories' => [['Kitchen', 'Mugs']],
    'images' => [], 'price' => 12.1, 'compare_price' => null, 'currency' => 'EUR', 'available' => $state['stock']['product:1'], 'out_of_stock' => false, 'variants' => [],
];
// Takes over an item of a product the shop sends: its stock the first time the shop sends it.
$take = static function (string $type, array $item) use (&$state): int {
    $id = $state['links'][$item['external_id']] ?? null;
    if ($id === null) {
        $id = $state['links'][$item['external_id']] = $item['conciar_id'] ?? \count($state['links']) + 2;
        if (isset($item['stock'])) {
            $state['stock']["$type:$id"] = max(0, $item['stock']);
        }
    }

    return $id;
};
$products = static fn () => array_map(static fn (array $p) => [
    'external_id' => $p['external_id'],
    'conciar_id' => $take('product', array_diff_key($p, empty($p['variants']) ? [] : ['stock' => 1])),
    'variants' => array_map(static fn (array $v) => ['external_id' => $v['external_id'], 'conciar_id' => $take('variant', $v)], $p['variants'] ?? []),
    'missing_images' => [], 'warnings' => [],
], $body['products']);
$stock = static function () use (&$state): array {
    parse_str((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_QUERY), $query);
    $rows = [];
    foreach ($state['stock'] as $key => $available) {
        if (!isset($query['items']) || \in_array($key, $query['items'], true)) {
            [$type, $id] = explode(':', $key);
            $rows[] = ['type' => $type, 'id' => (int) $id, 'available' => $available];
        }
    }

    return $rows;
};
$codes = static fn () => array_map(static fn (string $code) => strtoupper($code) === 'TEN'
    ? ['code' => $code, 'kind' => 'coupon', 'valid' => true, 'reason' => null, 'message' => null, 'label' => 'TEN', 'lines' => null, 'shipping' => false, 'tax' => 'share',
        'amount' => round(array_sum(array_column($body['lines'], 'total')) * 0.1, 2)]
    : ['code' => $code, 'kind' => null, 'valid' => false, 'reason' => 'unknown', 'message' => 'Unknown', 'label' => null, 'amount' => 0, 'lines' => null, 'shipping' => false, 'tax' => 'none'], $body['codes']);

if ($path !== 'POST /shopware/v1/register' && $path !== 'POST /oauth/token' && ($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer test-access') {
    $answer = [401, ['message' => 'Unauthenticated.']];
} else {
    $answer = match ($path) {
        'POST /shopware/v1/register' => [200, ['client_id' => 'test-client']],
        'POST /oauth/token' => [200, ['access_token' => 'test-access', 'refresh_token' => 'test-refresh', 'expires_in' => 864000]],
        'GET /shopware/v1/connection', 'POST /shopware/v1/connection' => [200, $account],
        'DELETE /shopware/v1/connection' => [200, ['ok' => true]],
        'GET /shopware/v1/products' => [200, ['products' => [$mug], 'next' => null]],
        'POST /shopware/v1/products' => [200, ['products' => $products()]],
        'GET /shopware/v1/stock' => [200, ['stock' => $stock(), 'next' => 1, 'more' => false]],
        'POST /shopware/v1/stock' => [200, ['ok' => true]],
        'GET /shopware/v1/shipments' => [200, ['shipments' => array_values(array_map(static fn (array $o) => [
            'id' => 1, 'order_external_id' => $o['external_id'], 'tracking_number' => '3STEST', 'tracking_url' => 'https://track.example/3STEST', 'carrier' => 'PostNL', 'lines' => [], 'complete' => true,
        ], $state['orders'])), 'next' => 1, 'more' => false]],
        'POST /shopware/v1/vouchers/check' => [200, ['codes' => $codes()]],
        'POST /shopware/v1/vouchers/reserve' => [200, ['status' => 'reserved']],
        'POST /shopware/v1/vouchers/release' => [200, ['released' => true]],
        'POST /shopware/v1/orders' => [200, ['reference' => 'C-1', 'status' => 'paid']],
        default => [404, ['message' => "Not pretended: $path"]],
    };
}
if ($path === 'POST /shopware/v1/orders') {
    if (!isset($state['orders'][$body['external_id']])) {
        foreach ($body['lines'] as $line) {
            $key = isset($line['conciar_variant_id']) ? "variant:{$line['conciar_variant_id']}" : 'product:' . ($line['conciar_id'] ?? 0);
            if (isset($state['stock'][$key])) {
                $state['stock'][$key] -= $line['stock_taken'];
            }
        }
    }
    $state['orders'][$body['external_id']] = $body;
} elseif ($path === 'POST /shopware/v1/stock') {
    foreach ($body['adjustments'] as $a) {
        $key = isset($a['conciar_variant_id']) ? "variant:{$a['conciar_variant_id']}" : "product:{$a['conciar_id']}";
        // An item that wasn't counted here is from now on.
        $state['stock'][$key] = isset($state['stock'][$key]) ? $state['stock'][$key] + $a['delta'] : max(0, $a['quantity']);
    }
} elseif ($path === 'POST /shopware/v1/vouchers/reserve') {
    $state['reserved'][] = $body['key'];
}
file_put_contents($file, json_encode($state));
http_response_code($answer[0]);
header('Content-Type: application/json');
echo json_encode($answer[1]);
