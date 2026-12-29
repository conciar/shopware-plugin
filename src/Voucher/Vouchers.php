<?php declare(strict_types=1);

namespace Conciar\Shopware\Voucher;

use Conciar\Shopware\Catalogue\Links;
use Conciar\Shopware\Connection\Account;
use Conciar\Shopware\Connection\Api;
use Conciar\Shopware\Connection\ApiException;
use Conciar\Shopware\Connection\Key;
use Doctrine\DBAL\Connection;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Asks Conciar what codes are worth for a cart, and takes them when the order is placed. */
class Vouchers
{
    public const COUPON = 'conciar-coupon';
    public const GIFT_CARD = 'conciar-gift-card';

    private const CACHE_SECONDS = 60;

    public function __construct(
        private readonly Api $api,
        private readonly Account $account,
        private readonly Links $links,
        private readonly Connection $db,
        private readonly LoggerInterface $logger,
        #[Autowire(service: 'cache.app')] private readonly CacheItemPoolInterface $cache,
    ) {
    }

    public function enabled(): bool
    {
        return $this->account->has('vouchers') && $this->account->settings()['vouchers'];
    }

    /** The same cart is worked out several times per page, so an answer counts for a minute. */
    public function check(array $request): array
    {
        $item = $this->cache->getItem(self::cacheKey($request));
        if ($item->isHit()) {
            return $item->get();
        }
        $codes = $this->api->post('vouchers/check', $request, 5)['codes'];
        $this->cache->save($item->set($codes)->expiresAfter(self::CACHE_SECONDS));

        return $codes;
    }

    /** Remember what the customer sees each code is worth. @param array<string, float> $amounts */
    public function shown(string $cartToken, array $amounts): void
    {
        $item = $this->cache->getItem('conciar-shown-' . md5($cartToken));
        if (!$item->isHit() || $item->get() != $amounts) {
            $this->cache->save($item->set($amounts)->expiresAfter(86400));
        }
    }

    /** Whether the codes are worth something else than the customer last saw. @param array<string, float> $amounts */
    public function differs(string $cartToken, array $amounts): bool
    {
        $item = $this->cache->getItem('conciar-shown-' . md5($cartToken));

        return $item->isHit() && $item->get() != $amounts;
    }

    /**
     * Take the coupons and the money.
     *
     * @param array<string, mixed> $request request() of the cart
     * @param list<float> $expected what the customer saw for each code
     *
     * @return string the key of the reservation
     *
     * @throws ApiException
     */
    public function reserve(array $request, array $expected): string
    {
        $this->cache->deleteItem(self::cacheKey($request)); // What was a balance before is not after this.
        $key = Key::random();
        // Noted before asking: if this process dies, the scheduled task gives everything back.
        $this->db->executeStatement('INSERT INTO conciar_reservation (id, created_at) VALUES (?, ?)', [$key, gmdate('Y-m-d H:i:s')]);
        try {
            $this->api->post('vouchers/reserve', $request + ['key' => $key, 'expected' => $expected], 10);
        } catch (ApiException $e) {
            $this->release($key);
            throw $e;
        }

        return $key;
    }

    /** Give a reservation back. When Conciar can't be reached the scheduled task tries again. */
    public function release(string $key): void
    {
        try {
            $this->api->post('vouchers/release', ['key' => $key], 10);
            $this->placed($key);
        } catch (ApiException $e) {
            $this->logger->warning("Conciar reservation $key could not be released yet: " . $e->getMessage());
        }
    }

    /** An order carries the reservation now; from here on Conciar follows the order. */
    public function placed(string $key): void
    {
        $this->db->executeStatement('DELETE FROM conciar_reservation WHERE id = ?', [$key]);
    }

    /** Reservations whose process stopped halfway. */
    public function cleanUp(): void
    {
        $keys = $this->db->fetchAllKeyValue('SELECT id, created_at FROM conciar_reservation WHERE created_at < ? LIMIT 100', [gmdate('Y-m-d H:i:s', time() - 600)]);
        foreach ($keys as $key => $since) {
            $ordered = $this->db->fetchOne(
                "SELECT 1 FROM order_line_item li INNER JOIN `order` o ON o.id = li.order_id AND o.version_id = li.order_version_id
                 WHERE o.created_at >= ? AND li.type IN (?, ?) AND JSON_UNQUOTE(JSON_EXTRACT(li.payload, '$.conciarReservation')) = ? LIMIT 1",
                [$since, self::COUPON, self::GIFT_CARD, $key],
            );
            $ordered ? $this->placed((string) $key) : $this->release((string) $key);
        }
    }

    /**
     * The cart as Conciar's vouchers/check takes it: amounts a customer pays, without our own lines.
     *
     * @param array<string, string> $codes
     *
     * @return array<string, mixed>
     */
    public function request(Cart $cart, SalesChannelContext $context, array $codes): array
    {
        $net = self::net($cart);
        $ids = [];
        foreach ($cart->getLineItems() as $item) {
            if ($item->getType() === LineItem::PRODUCT_LINE_ITEM_TYPE && Uuid::isValid((string) $item->getReferencedId())) {
                $ids[] = $item->getReferencedId();
            }
        }
        $links = $this->links->idsFor($ids);

        $lines = [];
        $discount = 0.0;
        $fees = 0.0;
        foreach ($cart->getLineItems() as $item) {
            if (self::ours($item) || !$item->getPrice()) {
                continue;
            }
            $total = self::gross($item->getPrice(), $net);
            if ($total < 0) {
                $discount += $total;
            } elseif ($item->isGood()) {
                $lines[] = [
                    'key' => $item->getId(),
                    'sku' => mb_substr((string) $item->getPayloadValue('productNumber'), 0, 100) ?: null,
                    'total' => $total,
                ] + ($links[(string) $item->getReferencedId()] ?? []);
            } else {
                $fees += $total;
            }
        }
        $shipping = 0.0;
        foreach ($cart->getDeliveries() as $delivery) {
            $shipping += self::gross($delivery->getShippingCosts(), $net); // A shipping discount is a negative one.
        }

        return [
            'codes' => array_values($codes),
            'currency' => $context->getCurrency()->getIsoCode(),
            'customer_email' => $context->getCustomer()?->getEmail(),
            'shipping' => max(0.0, round($shipping, 2)),
            'fees' => round($fees, 2),
            'discount' => round($discount, 2),
            'lines' => $lines,
        ];
    }

    public static function ours(LineItem $item): bool
    {
        return $item->getType() === self::COUPON || $item->getType() === self::GIFT_CARD;
    }

    /** Whether the cart's prices are without VAT (business customers). */
    public static function net(Cart $cart): bool
    {
        return $cart->getPrice()->getTaxStatus() === CartPrice::TAX_STATE_NET;
    }

    public static function gross(CalculatedPrice $price, bool $net): float
    {
        return round($price->getTotalPrice() + ($net ? $price->getCalculatedTaxes()->getAmount() : 0), 2);
    }

    private static function cacheKey(array $request): string
    {
        return 'conciar-voucher-' . md5(json_encode($request, \JSON_THROW_ON_ERROR));
    }
}
