<?php declare(strict_types=1);

namespace Conciar\Shopware\Order;

use Conciar\Shopware\Catalogue\Links;
use Conciar\Shopware\Connection\Account;
use Conciar\Shopware\Connection\Api;
use Conciar\Shopware\Connection\ApiException;
use Conciar\Shopware\Voucher\Vouchers;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;

/** Sends orders to Conciar, whole and as they are now, each time one changed. */
class OrderSender
{
    public function __construct(
        private readonly Connection $db,
        private readonly Api $api,
        private readonly Account $account,
        private readonly OrderBook $orders,
        private readonly Links $links,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** @throws ApiException when Conciar can't take them now */
    public function flush(): void
    {
        if (!$this->account->settings()['orders'] || !$this->account->has('orders')) {
            return;
        }
        while ($rows = $this->orders->waiting(50)) {
            foreach ($rows as $row) {
                if ($row['deleted']) {
                    $this->orders->forget($row['id']);

                    continue;
                }
                $data = $this->describe($row['id']);
                $hash = md5(json_encode($data, \JSON_THROW_ON_ERROR));
                if ($data['lines'] === [] || $hash === $row['hash']) {
                    $this->orders->sent($row['id'], (int) $row['revision'], $row['hash'], $row['reference']);

                    continue;
                }
                try {
                    $answer = $this->api->post('orders', $data);
                } catch (ApiException $e) {
                    if (!$e->refused()) {
                        throw $e;
                    }
                    $this->logger->error("Conciar refused order {$data['number']}: " . $e->getMessage());
                    $this->orders->refused($row['id'], (int) $row['revision'], $e->getMessage());

                    continue;
                }
                $this->orders->sent($row['id'], (int) $row['revision'], $hash, $answer['reference']);
            }
        }
    }

    /**
     * The order as Conciar's API takes it: what the customer pays, VAT included, whatever way the shop
     * shows its prices. Read with SQL, so it doesn't depend on the Shopware version.
     *
     * @return array<string, mixed>
     */
    public function describe(string $orderId): array
    {
        $key = ['id' => Uuid::fromHexToBytes($orderId), 'live' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)];
        $order = $this->db->fetchAssociative(
            'SELECT o.order_number, o.amount_total, o.price, o.customer_comment, o.billing_address_id, s.technical_name AS state, c.iso_code AS currency
             FROM `order` o INNER JOIN state_machine_state s ON s.id = o.state_id INNER JOIN currency c ON c.id = o.currency_id
             WHERE o.id = :id AND o.version_id = :live',
            $key,
        );
        $net = (json_decode((string) $order['price'], true)['taxStatus'] ?? 'gross') === 'net';
        $deliveries = $this->db->fetchAllAssociative(
            'SELECT LOWER(HEX(d.id)) AS id, d.shipping_costs, d.shipping_order_address_id AS address_id, s.technical_name AS state,
                    (SELECT t.name FROM shipping_method_translation t WHERE t.shipping_method_id = d.shipping_method_id ORDER BY t.language_id = o.language_id DESC, t.language_id = :system DESC LIMIT 1) AS method
             FROM order_delivery d INNER JOIN state_machine_state s ON s.id = d.state_id INNER JOIN `order` o ON o.id = d.order_id AND o.version_id = d.order_version_id
             WHERE d.order_id = :id AND d.version_id = :live ORDER BY d.created_at, d.id',
            $key + ['system' => Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM)],
        );

        $state = $this->state($order['state'], $deliveries, $key);
        [$lines, $reservation] = $this->lines($key, $net, $order['state'] !== 'cancelled');
        foreach ($deliveries as $d) {
            $amount = self::amount($d['shipping_costs'], $net);
            $lines[] = ['external_id' => $d['id'], 'kind' => $amount['total'] < 0 ? 'discount' : 'shipping', 'name' => $d['method'] ?: 'Shipping', 'qty' => 1] + $amount;
        }

        // Rounding per line can leave the sum a few cents off what was asked; the largest line takes it.
        $off = round((float) $order['amount_total'] - array_sum(array_column($lines, 'total')), 2);
        if ($lines && $off && abs($off) <= 0.05) {
            $totals = array_column($lines, 'total');
            $largest = array_search(max($totals), $totals, true);
            $lines[$largest]['total'] = round($lines[$largest]['total'] + $off, 2);
        }

        $customer = $this->db->fetchAssociative('SELECT email, first_name, last_name, company, vat_ids FROM order_customer WHERE order_id = :id AND version_id = :live', $key) ?: [];
        $billing = $this->address($order['billing_address_id']);
        $goods = array_filter($deliveries, static fn (array $d) => self::amount($d['shipping_costs'], $net)['total'] >= 0);
        $shipping = $goods ? $this->address(reset($goods)['address_id']) : null;

        return [
            'external_id' => $orderId,
            'number' => mb_substr((string) $order['order_number'], 0, 64),
            'currency' => $order['currency'],
            'state' => $state,
            'customer' => [
                'email' => filter_var($customer['email'] ?? '', \FILTER_VALIDATE_EMAIL) ?: null,
                'first_name' => self::cut($customer['first_name'] ?? null),
                'last_name' => self::cut($customer['last_name'] ?? null),
                'phone' => self::cut($billing['phone'] ?? null ?: $shipping['phone'] ?? null, 40),
                'company' => self::cut($customer['company'] ?? null ?: $billing['company'] ?? null),
                'vat_number' => self::cut((json_decode((string) ($customer['vat_ids'] ?? ''), true) ?: [])[0] ?? null, 50),
            ],
            'billing_address' => array_diff_key($billing ?? [], ['phone' => 1, 'company' => 1]) ?: null,
            'shipping_address' => array_diff_key($shipping ?? [], ['phone' => 1, 'company' => 1]) ?: null,
            'customer_note' => self::cut($order['customer_comment'], 2000),
            'reservation' => $reservation,
            'lines' => $lines,
        ];
    }

    private function state(string $orderState, array $deliveries, array $key): string
    {
        if ($orderState === 'cancelled') {
            return 'cancelled';
        }
        $payment = $this->db->fetchOne(
            "SELECT s.technical_name FROM order_transaction t INNER JOIN state_machine_state s ON s.id = t.state_id
             WHERE t.order_id = :id AND t.version_id = :live AND s.technical_name NOT IN ('cancelled', 'failed') ORDER BY t.created_at DESC LIMIT 1",
            $key,
        );
        if ($payment === 'refunded') {
            return 'refunded';
        }
        if ($orderState === 'completed') {
            return 'completed';
        }
        $states = array_unique(array_diff(array_column($deliveries, 'state'), ['cancelled']));

        return $states === ['shipped'] ? 'shipped' : 'paid';
    }

    /** @return array{0: list<array<string, mixed>>, 1: ?string} the lines, and the key of the coupons and gift cards taken for them */
    private function lines(array $key, bool $net, bool $stands): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT LOWER(HEX(id)) AS id, LOWER(HEX(parent_id)) AS parent_id, LOWER(HEX(product_id)) AS product_id, type, label, quantity, price, payload, total_price
             FROM order_line_item WHERE order_id = :id AND version_id = :live ORDER BY position, created_at, id',
            $key,
        );
        $refunded = $this->db->fetchAllKeyValue(
            "SELECT LOWER(HEX(p.order_line_item_id)), SUM(p.quantity) FROM order_transaction_capture_refund_position p
             INNER JOIN order_transaction_capture_refund r ON r.id = p.refund_id AND r.version_id = p.version_id
             INNER JOIN state_machine_state s ON s.id = r.state_id
             INNER JOIN order_line_item li ON li.id = p.order_line_item_id AND li.version_id = p.version_id
             WHERE li.order_id = :id AND p.version_id = :live AND s.technical_name = 'completed' GROUP BY p.order_line_item_id",
            $key,
        );
        $links = $this->links->idsFor(array_values(array_filter(array_column($rows, 'product_id'))));
        $lines = [];
        $reservation = null;

        foreach ($rows as $row) {
            $payload = json_decode((string) $row['payload'], true) ?: [];
            $isProduct = $row['type'] === 'product' && $row['product_id'];
            if ($row['parent_id'] && !$isProduct) {
                continue; // Its price is in its parent's.
            }
            $amount = $row['parent_id'] ? ['total' => 0.0, 'tax' => 0.0] : self::amount($row['price'], $net);
            $line = [
                'external_id' => $row['id'],
                'kind' => match (true) {
                    $row['type'] === Vouchers::COUPON => 'coupon',
                    $row['type'] === Vouchers::GIFT_CARD => 'gift_card',
                    \in_array($row['type'], ['promotion', 'discount', 'credit'], true), !$isProduct && $amount['total'] < 0 => 'discount',
                    default => 'product',
                },
                'name' => mb_substr(trim(strip_tags((string) $row['label'])) ?: '-', 0, 1000),
                'qty' => max(1, (int) $row['quantity']),
            ] + $amount;

            if ($isProduct) {
                $line['sku'] = self::cut($payload['productNumber'] ?? null, 100);
                $line['refunded_qty'] = min($line['qty'], (int) ($refunded[$row['id']] ?? 0));
                $line['stock_taken'] = $stands ? $line['qty'] : 0;
                $line += $links[$row['product_id']] ?? [];
            } elseif ($line['kind'] === 'coupon' || $line['kind'] === 'gift_card') {
                $line['sku'] = $payload['conciarCode'] ?? null; // Only coupons have it; a gift card's code is money.
                $reservation = $payload['conciarReservation'] ?? $reservation;
            }
            $lines[] = $line;
        }

        return [$lines, $reservation];
    }

    /** @return array{total: float, tax: float} of a stored price: VAT included, and the VAT in it */
    private static function amount(?string $json, bool $net): array
    {
        $price = json_decode((string) $json, true) ?: [];
        $tax = array_sum(array_column($price['calculatedTaxes'] ?? [], 'tax'));

        return ['total' => round((float) ($price['totalPrice'] ?? 0) + ($net ? $tax : 0), 2), 'tax' => round($tax, 2)];
    }

    /** @return array<string, ?string>|null */
    private function address(?string $id): ?array
    {
        $a = $id ? $this->db->fetchAssociative(
            'SELECT a.*, c.iso, (SELECT t.name FROM country_state_translation t WHERE t.country_state_id = a.country_state_id LIMIT 1) AS state_name
             FROM order_address a LEFT JOIN country c ON c.id = a.country_id WHERE a.id = ? AND a.version_id = ?',
            [$id, Uuid::fromHexToBytes(Defaults::LIVE_VERSION)],
        ) : null;

        return $a ? [
            'name' => self::cut($a['first_name'] . ' ' . $a['last_name']),
            'street' => self::cut($a['street']),
            'additional' => self::cut(implode(' ', array_filter([$a['additional_address_line1'], $a['additional_address_line2']]))),
            'zipcode' => self::cut($a['zipcode'], 50),
            'city' => self::cut($a['city']),
            'state' => self::cut($a['state_name']),
            'country' => $a['iso'] && \strlen($a['iso']) === 2 ? $a['iso'] : null,
            'phone' => self::cut($a['phone_number']),
            'company' => self::cut($a['company']),
        ] : null;
    }

    private static function cut(?string $value, int $length = 191): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $length);
    }
}
