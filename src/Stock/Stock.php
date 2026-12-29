<?php declare(strict_types=1);

namespace Conciar\Shopware\Stock;

use Conciar\Shopware\Catalogue\Links;
use Conciar\Shopware\Connection\Account;
use Conciar\Shopware\Connection\Api;
use Conciar\Shopware\Connection\ApiException;
use Conciar\Shopware\Connection\State;
use Conciar\Shopware\Order\OrderBook;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Conciar counts, for the till and the shop together. Here stock is set to what Conciar has available,
 * minus what orders took that Conciar hasn't heard of yet, plus corrections it hasn't heard of yet.
 */
class Stock
{
    /** True while this plugin itself changes products. */
    public static bool $ours = false;

    public function __construct(
        private readonly Connection $db,
        private readonly Api $api,
        private readonly Account $account,
        private readonly State $state,
        private readonly Links $links,
        private readonly Corrections $corrections,
        private readonly OrderBook $orders,
        #[Autowire(service: 'product.repository')] private readonly EntityRepository $products,
    ) {
    }

    /**
     * Reads what changed since the last time. Corrections and orders must have been sent first:
     * without them Conciar's numbers would undo what happened here.
     *
     * @throws ApiException
     */
    public function pull(): void
    {
        $cursor = (string) $this->state->get('stock_cursor');
        for ($page = 0; $page < 100; ++$page) {
            $held = $this->held();
            $answer = $this->api->get('stock', ['limit' => 200] + ($cursor !== '' ? ['after' => $cursor] : []));
            $this->apply($answer['stock'], $held);
            $cursor = (string) $answer['next'];
            $this->state->set('stock_cursor', $cursor);
            if (!$answer['more']) {
                return;
            }
        }
    }

    /**
     * The stock of these products now, for a cart: something may have been sold at the till a moment ago.
     *
     * @param list<string> $productIds
     *
     * @throws ApiException
     */
    public function refresh(array $productIds, float $timeout): void
    {
        $items = [];
        foreach ($this->links->idsFor($productIds) as $ids) {
            $items[] = isset($ids['conciar_variant_id']) ? 'variant:' . $ids['conciar_variant_id'] : 'product:' . $ids['conciar_id'];
        }
        if ($items === []) {
            return;
        }
        $held = $this->held();
        $answer = $this->api->get('stock', ['items' => \array_slice($items, 0, 200)], $timeout);
        $this->apply($answer['stock'], $held);
    }

    /** @return array<string, int> units per product Conciar still counts as available but that are gone here */
    public function held(): array
    {
        $held = $this->ordered();
        foreach ($this->corrections->pending() as $productId => $delta) {
            $held[$productId] = ($held[$productId] ?? 0) - $delta;
        }

        return $held;
    }

    /** @return array<string, int> units per product that orders took here and Conciar doesn't have yet */
    public function ordered(): array
    {
        return $this->orders->held($this->account->settings()['orders'] && $this->account->has('orders'));
    }

    /**
     * @param list<array{type: string, id: int, available: ?int}> $rows
     * @param array<string, int> $heldBefore held() from before the rows were read
     */
    public function apply(array $rows, array $heldBefore): void
    {
        $available = ['product' => [], 'variant' => []];
        foreach ($rows as $row) {
            if ($row['available'] !== null) { // null: Conciar doesn't count this item
                $available[$row['type']][(int) $row['id']] = (int) $row['available'];
            }
        }
        if ($available['product'] === [] && $available['variant'] === []) {
            return;
        }

        $products = $this->db->fetchAllAssociative(
            'SELECT LOWER(HEX(p.id)) AS id, l.conciar_id, l.conciar_variant_id, l.sold_out, p.stock, p.is_closeout
             FROM conciar_link l INNER JOIN product p ON p.id = l.product_id AND p.version_id = :live
             WHERE ((l.conciar_variant_id = 0 AND l.conciar_id IN (:products)) OR l.conciar_variant_id IN (:variants))
               AND NOT EXISTS (SELECT 1 FROM product c WHERE c.parent_id = p.id AND c.version_id = p.version_id)',
            ['live' => Uuid::fromHexToBytes(\Shopware\Core\Defaults::LIVE_VERSION), 'products' => array_keys($available['product']) ?: [0], 'variants' => array_keys($available['variant']) ?: [-1]],
            ['products' => ArrayParameterType::INTEGER, 'variants' => ArrayParameterType::INTEGER],
        );

        $held = $this->held();
        $write = [];
        foreach ($products as $p) {
            $count = $p['conciar_variant_id'] ? $available['variant'][(int) $p['conciar_variant_id']] : $available['product'][(int) $p['conciar_id']];
            // An order placed or sent in between can be in either count: the lower stock is the safe one.
            $stock = $p['sold_out'] ? 0 : max(0, $count - max($held[$p['id']] ?? 0, $heldBefore[$p['id']] ?? 0));
            if ((int) $p['stock'] !== $stock || !$p['is_closeout']) {
                $write[] = ['id' => $p['id'], 'stock' => $stock, 'isCloseout' => true];
            }
        }
        $this->write($write);
    }

    /** @param list<array<string, mixed>> $products */
    public function write(array $products): void
    {
        foreach (array_chunk($products, 100) as $chunk) {
            self::quietly(fn () => $this->products->upsert($chunk, Context::createDefaultContext()));
        }
    }

    /** Runs something that changes products without telling Conciar about it. */
    public static function quietly(callable $change): mixed
    {
        $before = self::$ours;
        self::$ours = true;
        try {
            return $change();
        } finally {
            self::$ours = $before;
        }
    }
}
