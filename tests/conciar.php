<?php
/*
 * A pretended Conciar for tests/smoke.php: `php -S 127.0.0.1:8095 tests/conciar.php`. It answers what
 * the real API answers for one small business, and keeps the orders it gets in a file.
 */
$file = sys_get_temp_dir() . '/conciar-test.json';
$state = json_decode((string) @file_get_contents($file), true) ?: ['orders' => [], 'reserved' => [], 'available' => 8];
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
    'images' => [], 'price' => 12.1, 'compare_price' => null, 'currency' => 'EUR', 'available' => $state['available'], 'out_of_stock' => false, 'variants' => [],
];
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
        'GET /shopware/v1/stock' => [200, ['stock' => [['type' => 'product', 'id' => 1, 'available' => $state['available']]], 'next' => 1, 'more' => false]],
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
        $state['available'] -= array_sum(array_column($body['lines'], 'stock_taken'));
    }
    $state['orders'][$body['external_id']] = $body;
} elseif ($path === 'POST /shopware/v1/vouchers/reserve') {
    $state['reserved'][] = $body['key'];
}
file_put_contents($file, json_encode($state));
http_response_code($answer[0]);
header('Content-Type: application/json');
echo json_encode($answer[1]);
