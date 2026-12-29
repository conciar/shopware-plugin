<?php declare(strict_types=1);

namespace Conciar\Shopware\Catalogue;

use Conciar\Shopware\Connection\Account;
use Conciar\Shopware\Connection\Api;
use Conciar\Shopware\Connection\ApiException;
use Conciar\Shopware\Connection\State;
use Conciar\Shopware\Stock\Stock;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Pricing\PriceCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Products to Conciar, when this shop owns them. The first time a product goes there, its stock goes along. */
class Exporter
{
    private const PAGE = 10;

    public function __construct(
        private readonly Connection $db,
        private readonly Api $api,
        private readonly Account $account,
        private readonly State $state,
        private readonly Links $links,
        private readonly Images $images,
        private readonly Stock $stock,
        private readonly LoggerInterface $logger,
        #[Autowire(service: 'product.repository')] private readonly EntityRepository $products,
    ) {
    }

    /**
     * One page of a run through all products.
     *
     * @return string|null where the next page starts, null when the run is complete
     *
     * @throws ApiException
     */
    public function page(?string $after): ?string
    {
        $ids = $this->db->fetchFirstColumn(
            'SELECT LOWER(HEX(id)) FROM product WHERE version_id = ? AND parent_id IS NULL AND id > ? ORDER BY id LIMIT ' . self::PAGE,
            [Uuid::fromHexToBytes(Defaults::LIVE_VERSION), $after ? Uuid::fromHexToBytes($after) : ''],
        );
        $problems = $this->send($ids);
        $this->state->set('product_problems', \array_slice([...($after ? (array) $this->state->get('product_problems') : []), ...$problems], 0, 20));

        if (\count($ids) === self::PAGE) {
            return end($ids);
        }
        while ($gone = $this->deleted()) {
            $this->retire($gone);
        }

        return null;
    }

    /** What changed here since the last time. @throws ApiException */
    public function flush(): void
    {
        while ($rows = $this->db->fetchAllKeyValue('SELECT id, LOWER(HEX(product_id)) FROM conciar_change ORDER BY id LIMIT ' . self::PAGE)) {
            if ($this->account->owner() === 'shopware') {
                $ids = array_values(array_unique($rows));
                $this->send($ids);
                if ($gone = $this->deleted($ids)) {
                    $this->retire($gone);
                }
            }
            $this->db->executeStatement('DELETE FROM conciar_change WHERE id IN (?)', [array_keys($rows)], [ArrayParameterType::INTEGER]);
        }
    }

    /**
     * @param list<string> $ids
     *
     * @return list<array{name: string, message: string}> products Conciar did not take
     */
    private function send(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $links = $this->links->rows($ids);
        $problems = [];
        $payload = [];
        $hashes = [];
        // Read before the products: an order placed in between then gives a count that is too low, not too high.
        $held = $this->stock->held();
        foreach ($this->load($ids) as $product) {
            try {
                $data = $this->describe($product, $links[$product->getId()] ?? null, $held);
            } catch (\RuntimeException $e) {
                $problems[] = ['name' => (string) $product->getTranslation('name'), 'message' => $e->getMessage()];

                continue;
            }
            $compare = $data;
            unset($compare['stock'], $compare['conciar_id']);
            foreach ($compare['variants'] ?? [] as $i => $_) {
                unset($compare['variants'][$i]['stock'], $compare['variants'][$i]['conciar_id']);
            }
            $hash = md5(json_encode($compare, \JSON_THROW_ON_ERROR));
            if (($links[$product->getId()]['hash'] ?? null) !== $hash) {
                $payload[$product->getId()] = $data;
                $hashes[$product->getId()] = $hash;
            }
        }
        if ($payload === []) {
            return $problems;
        }

        try {
            $answers = $this->api->post('products', ['products' => array_values($payload)], 120)['products'];
        } catch (ApiException $e) {
            if (!$e->refused()) {
                throw $e;
            }
            if (\count($payload) > 1) {
                // One of them is not accepted; the others are.
                return array_merge($problems, ...array_map(fn (string $id) => $this->send([$id]), array_keys($payload)));
            }
            $this->logger->error('Conciar refused product ' . array_key_first($payload) . ': ' . $e->getMessage());

            return [...$problems, ['name' => reset($payload)['name'], 'message' => $e->getMessage()]];
        }

        foreach ($answers as $answer) {
            if ($answer['conciar_id'] === null) {
                continue; // Not sold here and unknown there.
            }
            $id = $answer['external_id'];
            $complete = true;
            foreach ($answer['missing_images'] as $mediaId) {
                try {
                    [$file, $name] = $this->images->read($mediaId);
                    $this->api->upload("products/{$answer['conciar_id']}/images", ['external_id' => $mediaId, 'position' => array_search($mediaId, $payload[$id]['images'], true)], $file, $name);
                } catch (ApiException $e) {
                    if (!$e->refused()) {
                        $complete = false; // Without the hash the next run sends it again.
                    }
                    $this->logger->warning("Picture $mediaId did not reach Conciar: " . $e->getMessage());
                } catch (\Throwable $e) {
                    $this->logger->warning("Picture $mediaId could not be read: " . $e->getMessage());
                }
            }
            foreach ($answer['variants'] as $variant) {
                $this->links->save($variant['external_id'], $answer['conciar_id'], $variant['conciar_id']);
            }
            $this->links->save($id, $answer['conciar_id'], 0, ['name' => $payload[$id]['name'], 'hash' => $complete ? $hashes[$id] : null]);
            foreach ($answer['warnings'] ?? [] as $warning) {
                $problems[] = ['name' => $payload[$id]['name'], 'message' => (string) $warning];
            }
        }

        return $problems;
    }

    private function load(array $ids): ProductCollection
    {
        $criteria = new Criteria($ids);
        $criteria->addAssociations(['tax', 'manufacturer', 'categories', 'translations.language.translationCode', 'downloads', 'children.options.group']);
        $context = Context::createDefaultContext();
        $context->setConsiderInheritance(false);

        /** @var ProductCollection */
        return $this->products->search($criteria, $context)->getEntities();
    }

    /** @param array<string, int> $held see Stock::held() */
    private function describe(ProductEntity $product, ?array $link, array $held): array
    {
        $name = trim(strip_tags((string) $product->getTranslation('name')));
        $translations = [];
        foreach ($product->getTranslations() ?? [] as $t) {
            $locale = $t->getLanguage()?->getTranslationCode()?->getCode();
            if ($locale && (trim((string) $t->getName()) !== '' || $t->getDescription())) {
                $translations[$locale] = ['name' => $t->getName() === null ? null : mb_substr($t->getName(), 0, 255), 'description' => self::text($t->getDescription())];
            }
        }

        $data = [
            'external_id' => $product->getId(),
            'conciar_id' => $link ? (int) $link['conciar_id'] : null,
            'sku' => mb_substr($product->getProductNumber(), 0, 100),
            'barcode' => self::cut($product->getEan(), 50),
            'name' => mb_substr($name !== '' ? $name : $product->getProductNumber(), 0, 255),
            'description' => self::text($product->getTranslation('description')),
            'translations' => $translations ?: null,
            'manufacturer' => self::cut($product->getManufacturer()?->getTranslation('name'), 191),
            'digital' => (bool) $product->getDownloads()?->count(),
            'weight_grams' => self::whole($product->getWeight() === null ? null : $product->getWeight() * 1000),
            'length_mm' => self::whole($product->getLength()),
            'width_mm' => self::whole($product->getWidth()),
            'height_mm' => self::whole($product->getHeight()),
            'tax_rate' => $product->getTax()?->getTaxRate(),
            ...$this->selling($product->getPrice()),
            'active' => (bool) $product->getActive(),
            'categories' => $this->paths($product),
            'images' => $this->images->of($product->getId()),
        ];

        $children = $product->getChildren();
        if (!$children?->count()) {
            return $data + $this->stock($product, $held);
        }

        $data['variants'] = [];
        foreach ($children as $child) {
            $options = [];
            foreach ($child->getOptions() ?? [] as $option) {
                $options[] = ['name' => mb_substr((string) $option->getGroup()?->getTranslation('name'), 0, 100), 'value' => mb_substr((string) $option->getTranslation('name'), 0, 191)];
            }
            usort($options, static fn (array $a, array $b) => $a['name'] <=> $b['name']);
            $data['variants'][] = [
                'external_id' => $child->getId(),
                'sku' => mb_substr($child->getProductNumber(), 0, 100),
                'barcode' => self::cut($child->getEan(), 50),
                ...$this->selling($child->getPrice()),
                'active' => $child->getActive() ?? true, // null: like its product
                'options' => $options,
            ] + $this->stock($child, $held, $product);
        }
        if (\count($data['variants']) > 500) {
            throw new \RuntimeException('It has more than 500 variants.');
        }
        usort($data['variants'], static fn (array $a, array $b) => $a['external_id'] <=> $b['external_id']);

        return $data;
    }

    /**
     * The count Conciar starts with. What orders took that it doesn't have yet is still in it: Conciar
     * takes that off when it gets the order. Changes by hand it doesn't have yet are not: they follow.
     *
     * Stock is only a count where someone counts: 0 on a product that may be oversold means nothing.
     *
     * @param array<string, int> $held
     */
    private function stock(ProductEntity $product, array $held, ?ProductEntity $parent = null): array
    {
        $closeout = $product->getIsCloseout() ?? $parent?->getIsCloseout() ?? false;

        $stock = $product->getStock() + ($held[$product->getId()] ?? 0);

        return $closeout || $stock > 0 ? ['stock' => $stock] : [];
    }

    /** The price a customer pays, in the currency of the Conciar business. */
    private function selling(?PriceCollection $prices): array
    {
        $iso = $this->account->get()['organization']['currency'];
        $currency = $this->db->fetchAssociative('SELECT LOWER(HEX(id)) AS id, factor FROM currency WHERE iso_code = ?', [$iso]);
        if (!$currency) {
            throw new \RuntimeException("Your Conciar prices are in $iso. Add that currency to this shop first.");
        }
        $own = $prices?->getCurrencyPrice($currency['id'], false);
        $price = $own ?? $prices?->getCurrencyPrice(Defaults::CURRENCY);
        $factor = $own ? 1.0 : (float) $currency['factor'];
        $gross = $price ? round($price->getGross() * $factor, 2) : null;
        $list = $price?->getListPrice() ? round($price->getListPrice()->getGross() * $factor, 2) : null;

        return ['price' => $gross, 'compare_price' => $list > $gross ? $list : null];
    }

    /** @return list<list<string>> category names from the top down, without the main navigation itself */
    private function paths(ProductEntity $product): array
    {
        $paths = [];
        foreach ($product->getCategories() ?? [] as $category) {
            $names = array_values(array_filter(\array_slice($category->getPlainBreadcrumb(), 1)));
            if ($names) {
                $paths[] = array_map(static fn (string $n) => mb_substr($n, 0, 191), \array_slice($names, 0, 10));
            }
        }
        sort($paths);

        return \array_slice($paths, 0, 50);
    }

    // ------------------------------------------------------------------ deleted products

    /** Links of products deleted here. @return array<string, array<string, mixed>> */
    private function deleted(?array $ids = null): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT LOWER(HEX(l.product_id)) AS product_id, l.conciar_id, l.name FROM conciar_link l
             LEFT JOIN product p ON p.id = l.product_id AND p.version_id = ?
             WHERE p.id IS NULL AND l.conciar_variant_id = 0 ' . ($ids ? 'AND l.product_id IN (?)' : '') . ' LIMIT 25',
            [Uuid::fromHexToBytes(Defaults::LIVE_VERSION), ...($ids ? [Uuid::fromHexToBytesList($ids)] : [])],
            $ids ? [1 => ArrayParameterType::BINARY] : [],
        );

        return array_column($rows, null, 'product_id');
    }

    /** They stop being sold in Conciar; past orders there keep pointing at them. */
    private function retire(array $links): void
    {
        $this->api->post('products', ['products' => array_values(array_map(static fn (array $l) => [
            'external_id' => $l['product_id'], 'conciar_id' => (int) $l['conciar_id'], 'name' => $l['name'] ?: '-', 'active' => false,
        ], $links))]);
        $this->db->executeStatement('DELETE FROM conciar_link WHERE conciar_id IN (?)', [array_column($links, 'conciar_id')], [ArrayParameterType::INTEGER]);
    }

    private static function whole(?float $value): ?int
    {
        return $value === null ? null : max(0, (int) round($value));
    }

    private static function cut(?string $value, int $length): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $length);
    }

    private static function text(?string $html): ?string
    {
        return $html === null || mb_strlen($html) > 60000 ? null : $html;
    }
}
