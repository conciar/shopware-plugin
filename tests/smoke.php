<?php
/*
 * Uses the installed plugin the way a merchant and a customer do, through Shopware's own APIs.
 * Runs inside the shop's container; see tests/smoke.sh.
 */
const SHOP = 'http://localhost';

function call(string $method, string $path, ?array $body = null, array $headers = [], int $expect = 200): array
{
    global $answerHeaders;
    $answerHeaders = [];
    $curl = curl_init(SHOP . $path);
    curl_setopt_array($curl, [
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120,
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json', ...$headers],
        CURLOPT_HEADERFUNCTION => static function ($c, string $line) use (&$answerHeaders): int {
            [$name, $value] = explode(':', $line, 2) + [1 => ''];
            $answerHeaders[strtolower($name)] = trim($value);

            return strlen($line);
        },
    ] + ($body === null ? [] : [CURLOPT_POSTFIELDS => json_encode($body ?: new stdClass())]));
    $text = (string) curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    if (intdiv($status, 100) !== intdiv($expect, 100)) {
        fail("$method $path answered $status: " . substr($text, 0, 1500));
    }

    return json_decode($text, true) ?? [];
}

function fail(string $message): never
{
    fwrite(STDERR, "FAILED  $message\n");
    exit(1);
}

function same(mixed $expected, mixed $actual, string $what): void
{
    if ($expected !== $actual) {
        fail("$what: expected " . json_encode($expected) . ', got ' . json_encode($actual));
    }
    echo "ok  $what\n";
}

function console(string $command): void
{
    exec("cd /var/www/html && php bin/console $command 2>&1", $output, $status);
    $status === 0 || fail("$command:\n" . implode("\n", $output));
}

$db = new PDO('mysql:host=127.0.0.1;dbname=shopware;charset=utf8mb4', 'root', 'root');
$value = static fn (string $sql) => $db->query($sql)->fetchColumn();

if (($argv[1] ?? '') === 'gone') {
    same(false, $value("SHOW TABLES LIKE 'conciar\\_%'"), 'no tables left');
    same(1, (int) $value("SELECT COUNT(*) FROM product WHERE product_number = 'TEST-MUG'"), 'products stay');
    exit;
}

$admin = ['Authorization: Bearer ' . call('POST', '/api/oauth/token', ['grant_type' => 'password', 'client_id' => 'administration', 'scopes' => 'write', 'username' => 'admin', 'password' => 'shopware'])['access_token']];
$status = static fn () => call('GET', '/api/_action/conciar/status', null, $admin);

call('GET', '/api/_action/conciar/status', null, [], 401);
same(['connected' => false], $status(), 'not connected yet, and only for admins');
parse_str(parse_url(call('POST', '/api/_action/conciar/connect', [], $admin)['url'], PHP_URL_QUERY), $query);
same('S256', $query['code_challenge_method'], 'sign-in with PKCE');
call('GET', '/api/conciar/callback?code=c&state=' . $query['state'], null, [], 302);
same(true, str_contains($answerHeaders['location'], '#/conciar/connection/index?state='), 'Conciar sends the merchant back to the administration');
call('POST', '/api/_action/conciar/finish', ['code' => 'c', 'state' => 'other'], $admin, 422);
call('POST', '/api/_action/conciar/finish', ['code' => 'c', 'state' => $query['state']], $admin);
same('Test <Shop>', $status()['account']['organization']['name'], 'connected');
same(0, (int) $value("SELECT COUNT(*) FROM conciar_state WHERE value LIKE '%test-refresh%'"), 'tokens are not stored readable');

call('POST', '/api/_action/conciar/settings', ['owner' => 'conciar', 'orders' => true, 'vouchers' => true, 'channels' => [], 'category' => null, 'sales_channel_id' => null, 'shipping_method_id' => null], $admin);
console('conciar:sync --products');
same([], $status()['products']['problems'], 'products without problems');
$stock = static fn () => (int) $value("SELECT stock FROM product WHERE product_number = 'TEST-MUG'");
same(8, $stock(), 'the product with its stock');

$id = static fn (string $sql) => strtolower((string) $value($sql));
$mug = $id("SELECT HEX(id) FROM product WHERE product_number = 'TEST-MUG'");
$shop = ['sw-access-key: ' . $value("SELECT access_key FROM sales_channel WHERE type_id = UNHEX('8A243080F92E4C719546314B577CF82B') LIMIT 1")];
$address = ['countryId' => $id("SELECT HEX(id) FROM country WHERE iso = 'NL'"), 'street' => 'Damrak 1', 'zipcode' => '1012 LG', 'city' => 'Amsterdam', 'firstName' => 'Ada', 'lastName' => 'Byron', 'salutationId' => $id('SELECT HEX(id) FROM salutation LIMIT 1')];
call('POST', '/store-api/account/register', ['guest' => true, 'email' => 'ada@example.test', 'firstName' => 'Ada', 'lastName' => 'Byron', 'salutationId' => $address['salutationId'], 'acceptedDataProtection' => true,
    'storefrontUrl' => $value("SELECT url FROM sales_channel_domain WHERE url LIKE 'http%' LIMIT 1"), 'billingAddress' => $address], $shop);
$shop[] = 'sw-context-token: ' . trim(explode(',', $answerHeaders['sw-context-token'])[0]);
$add = static fn (array $item) => call('POST', '/store-api/checkout/cart/line-item', ['items' => [$item]], $shop);
$add(['type' => 'product', 'id' => $mug, 'referencedId' => $mug, 'quantity' => 2]);
$add(['type' => 'promotion', 'referencedId' => 'ten']);
$cart = $add(['type' => 'promotion', 'referencedId' => 'nope']);
same(true, str_contains(json_encode($cart['errors']), 'conciar-unknown'), 'an unknown code is refused');
$cart = call('GET', '/store-api/checkout/cart', null, $shop);
$coupons = array_values(array_filter($cart['lineItems'], static fn (array $l) => $l['type'] === 'conciar-coupon'));
same([-2.42], array_map(static fn (array $l) => (float) $l['price']['totalPrice'], $coupons), 'a coupon from Conciar');

$order = call('POST', '/store-api/checkout/order', [], $shop);
same(6, $stock(), 'ordering lowers the stock');
$transaction = $id("SELECT HEX(id) FROM order_transaction WHERE order_id = UNHEX('{$order['id']}') LIMIT 1");
call('POST', "/api/_action/order_transaction/$transaction/state/paid", [], $admin);
console('conciar:sync');
$sent = json_decode(file_get_contents(sys_get_temp_dir() . '/conciar-test.json'), true);
same([$order['id']], array_keys($sent['orders']), 'the paid order is in Conciar');
$got = $sent['orders'][$order['id']];
same(['ada@example.test', 'Amsterdam'], [$got['customer']['email'], $got['billing_address']['city']], 'with the customer');
same($sent['reserved'][0], $got['reservation'], 'with the coupon it reserved');
same(round((float) $order['amountTotal'], 2), round(array_sum(array_column($got['lines'], 'total')), 2), 'for the same amount');
same(6, $stock(), 'the stock is the same in both');
console('conciar:sync');
same(['shipped', '["3STEST"]'], $db->query("SELECT s.technical_name, d.tracking_codes FROM order_delivery d JOIN state_machine_state s ON s.id = d.state_id WHERE d.order_id = UNHEX('{$order['id']}')")->fetch(PDO::FETCH_NUM), 'shipped in Conciar, shipped here with its tracking code');
$now = $status();
same([1, 0, [], null], [$now['orders']['sent'], $now['orders']['waiting'], $now['orders']['errors'], $now['problem']], 'nothing left to do');
