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
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Products from Conciar, when Conciar owns them. A run goes through all pages and switches off what is
 * no longer there. Everything made here gets an id worked out from Conciar's, so doing it again, or
 * after the plugin was reinstalled, finds the same product.
 */
class Importer
{
    private const PAGE = 25;
    private const VISIBLE_EVERYWHERE = 30;

    /** @var array<string, mixed> */
    private array $cache = [];

    public function __construct(
        private readonly Connection $db,
        private readonly Api $api,
        private readonly Account $account,
        private readonly State $state,
        private readonly Links $links,
        private readonly Stock $stock,
        private readonly Images $images,
        private readonly LoggerInterface $logger,
        #[Autowire(service: 'product.repository')] private readonly EntityRepository $products,
        #[Autowire(service: 'product_category.repository')] private readonly EntityRepository $productCategories,
        #[Autowire(service: 'product_option.repository')] private readonly EntityRepository $productOptions,
        #[Autowire(service: 'product_configurator_setting.repository')] private readonly EntityRepository $configurator,
        #[Autowire(service: 'product_manufacturer.repository')] private readonly EntityRepository $manufacturers,
        #[Autowire(service: 'category.repository')] private readonly EntityRepository $categories,
        #[Autowire(service: 'property_group.repository')] private readonly EntityRepository $groups,
        #[Autowire(service: 'property_group_option.repository')] private readonly EntityRepository $options,
        #[Autowire(service: 'tax.repository')] private readonly EntityRepository $taxes,
    ) {
    }

    /**
     * One page of a run.
     *
     * @return string|null where the next page starts, null when the run is complete
     *
     * @throws ApiException
     */
    public function page(string $run, ?string $after): ?string
    {
        $this->cache = [];
        $held = $this->stock->held();
        $answer = $this->api->get('products', ['after' => (int) $after, 'limit' => self::PAGE], 60);
        $problems = $after ? (array) $this->state->get('product_problems') : [];

        $rows = [];
        foreach ($answer['products'] as $data) {
            try {
                Stock::quietly(fn () => $this->save($data, $run));
            } catch (\Throwable $e) {
                $this->logger->error('Conciar product ' . $data['id'] . ' could not be saved: ' . $e->getMessage(), ['exception' => $e]);
                $problems[] = ['name' => $data['name'], 'message' => mb_substr($e->getMessage(), 0, 300)];
                // It is still sold in Conciar, so the end of the run must not switch it off.
                $this->db->executeStatement('UPDATE conciar_link SET run = ? WHERE conciar_id = ?', [$run, $data['id']]);

                continue;
            }
            $rows[] = ['type' => 'product', 'id' => $data['id'], 'available' => $data['available']];
            foreach ($data['variants'] as $variant) {
                $rows[] = ['type' => 'variant', 'id' => $variant['id'], 'available' => $variant['available']];
            }
        }
        $this->stock->apply($rows, $held);
        $this->state->set('product_problems', \array_slice($problems, 0, 20));

        if ($answer['next'] !== null) {
            return (string) $answer['next'];
        }
        $this->switchOff($run);

        return null;
    }

    private function save(array $data, string $run): void
    {
        $settings = $this->account->settings();
        $link = $this->links->find($data['id']);
        $id = $link && $this->exists($link['product_id']) ? $link['product_id'] : null;
        $new = $id === null;
        $id ??= $this->bySku($data['sku']) ?? $this->id('product', $data['id']);
        $new = $new && !$this->exists($id);

        // What is available changes all the time and has its own way (Stock).
        $content = $data;
        unset($content['available']);
        $content['variants'] = array_map(static fn (array $v) => array_diff_key($v, ['available' => true]), $data['variants']);
        $hash = md5(json_encode([$content, $settings['channels'], $settings['category'], 1], \JSON_THROW_ON_ERROR));

        if (!$new && $link && $link['hash'] === $hash) {
            $this->db->executeStatement('UPDATE conciar_link SET run = ? WHERE conciar_id = ? AND run IS NOT NULL', [$run, $data['id']]);

            return;
        }

        $currency = $this->currency($data['currency']);
        $tax = $this->tax($data['tax_rate']);
        $variants = $this->variants($data['variants']);
        $channels = $settings['channels'] ?: $this->channels();
        $before = json_decode((string) ($link['data'] ?? ''), true) ?: [];
        $categories = $this->categoryIds($data['categories'], $settings['category'], $channels);
        $media = $this->images->fetch($data['images']);
        if (\count($media) < \count($data['images'])) {
            $hash = null; // A picture failed. Without a hash the next run tries it again.
        }
        $context = Context::createDefaultContext();

        $product = [
            'id' => $id,
            'productNumber' => $this->number($data['sku'], $data['id'], $id),
            'taxId' => $tax['id'],
            'price' => $this->price($data, $currency, $tax['rate']),
            'active' => $data['price'] !== null,
            'ean' => $data['barcode'],
            'weight' => $data['weight_grams'] === null ? null : $data['weight_grams'] / 1000,
            'length' => $data['length_mm'],
            'width' => $data['width_mm'],
            'height' => $data['height_mm'],
            'manufacturerId' => $this->manufacturer($data['manufacturer']),
            'translations' => $this->translations($data),
            'categories' => array_map(static fn (string $c) => ['id' => $c], $categories),
            'visibilities' => $this->visibilities($id, $channels),
            'media' => array_map(fn (string $m, int $i) => ['id' => Uuid::fromStringToHex($id . $m), 'mediaId' => $m, 'position' => $i], $media, array_keys($media)),
        ];
        if ($media) {
            $product['coverId'] = Uuid::fromStringToHex($id . $media[0]);
        }
        if ($new) {
            $product += ['stock' => 0, 'isCloseout' => $data['available'] !== null || $data['out_of_stock']];
        } elseif ($data['out_of_stock']) {
            $product += ['stock' => 0, 'isCloseout' => true];
        }

        $links = [[$id, 0, $data['out_of_stock']]];
        $used = [];
        $children = [];
        foreach ($variants as $variant) {
            $childId = $this->links->find($data['id'], $variant['id'])['product_id'] ?? null;
            $childNew = !$childId || !$this->exists($childId, $id);
            if ($childNew) {
                $childId = $this->bySku($variant['sku'], $id) ?? $this->id('variant', $variant['id']);
                $childNew = !$this->exists($childId, $id);
            }
            $used = [...$used, ...$variant['optionIds']];
            $child = [
                'id' => $childId,
                'parentId' => $id,
                'productNumber' => $this->number($variant['sku'], $data['id'] . '-' . $variant['id'], $childId),
                'price' => $variant['price'] === null ? null : $this->price($variant, $this->currency($variant['currency']), $tax['rate']),
                'ean' => $variant['barcode'],
                'active' => true,
                'options' => array_map(static fn (string $o) => ['id' => $o], $variant['optionIds']),
            ];
            if ($childNew) {
                $child += ['stock' => 0, 'isCloseout' => $variant['available'] !== null || $variant['out_of_stock']];
            } elseif ($variant['out_of_stock']) {
                $child += ['stock' => 0, 'isCloseout' => true];
            }
            $children[] = $child;
            $links[] = [$childId, $variant['id'], $variant['out_of_stock']];
        }
        $used = array_values(array_unique($used));
        $product['configuratorSettings'] = array_map(static fn (string $o) => ['id' => Uuid::fromStringToHex($id . $o), 'optionId' => $o], $used);
        if (!$new) {
            $this->clean($id, $before, $categories, $media, $used, $children, $context);
        }

        $this->products->upsert([$product], $context);
        foreach (array_chunk($children, 50) as $chunk) {
            $this->products->upsert($chunk, $context);
        }

        foreach ($links as [$productId, $variantId, $soldOut]) {
            $this->links->save($productId, $data['id'], $variantId, ['run' => $run, 'sold_out' => (int) $soldOut, 'switched_off' => 0]
                + ($variantId ? [] : ['name' => mb_substr($data['name'], 0, 255), 'hash' => $hash, 'data' => ['categories' => $categories, 'media' => $media]]));
        }
    }

    /** What an earlier save put on the product and Conciar no longer has. What the merchant added here stays. */
    private function clean(string $id, array $before, array $categories, array $media, array $options, array $children, Context $context): void
    {
        $gone = array_diff($before['categories'] ?? [], $categories);
        if ($gone) {
            $this->productCategories->delete(array_values(array_map(static fn (string $c) => ['productId' => $id, 'categoryId' => $c], $gone)), $context);
        }
        $this->images->detach($id, array_values(array_diff($before['media'] ?? [], $media)), $context);

        $live = Uuid::fromHexToBytes(Defaults::LIVE_VERSION);
        $settings = $this->db->fetchAllKeyValue('SELECT LOWER(HEX(property_group_option_id)), LOWER(HEX(id)) FROM product_configurator_setting WHERE product_id = ? AND product_version_id = ?', [Uuid::fromHexToBytes($id), $live]);
        // The same option under another id (made by the merchant) would clash with ours.
        $gone = array_filter($settings, static fn (string $setting, string $option) => !\in_array($option, $options, true) || $setting !== Uuid::fromStringToHex($id . $option), \ARRAY_FILTER_USE_BOTH);
        if ($gone) {
            $this->configurator->delete(array_values(array_map(static fn (string $s) => ['id' => $s], $gone)), $context);
        }

        $wanted = array_column($children, 'options', 'id');
        if ($wanted) {
            $gone = [];
            foreach ($this->db->fetchAllNumeric('SELECT LOWER(HEX(product_id)), LOWER(HEX(property_group_option_id)) FROM product_option WHERE product_id IN (?) AND product_version_id = ?', [Uuid::fromHexToBytesList(array_keys($wanted)), $live], [ArrayParameterType::BINARY]) as [$child, $option]) {
                if (!\in_array($option, array_column($wanted[$child], 'id'), true)) {
                    $gone[] = ['productId' => $child, 'optionId' => $option];
                }
            }
            if ($gone) {
                $this->productOptions->delete($gone, $context);
            }
        }
    }

    /** Products and variants this run did not see are no longer sold in Conciar. One that comes back is written in full. */
    private function switchOff(string $run): void
    {
        $ids = $this->db->fetchFirstColumn(
            'SELECT LOWER(HEX(l.product_id)) FROM conciar_link l INNER JOIN product p ON p.id = l.product_id AND p.version_id = ?
             WHERE l.switched_off = 0 AND l.run IS NOT NULL AND l.run != ? AND IFNULL(p.active, 1) = 1',
            [Uuid::fromHexToBytes(Defaults::LIVE_VERSION), $run],
        );
        $this->stock->write(array_map(static fn (string $id) => ['id' => $id, 'active' => false], $ids));
        foreach (array_chunk($ids, 500) as $chunk) {
            $this->db->executeStatement('UPDATE conciar_link SET switched_off = 1, hash = NULL WHERE product_id IN (?)', [Uuid::fromHexToBytesList($chunk)], [ArrayParameterType::BINARY]);
        }
        $this->db->executeStatement('DELETE l FROM conciar_link l LEFT JOIN product p ON p.id = l.product_id AND p.version_id = ? WHERE p.id IS NULL', [Uuid::fromHexToBytes(Defaults::LIVE_VERSION)]);
    }

    // ------------------------------------------------------------------ parts of a product

    private function id(string $kind, int|string $id): string
    {
        return Uuid::fromStringToHex('conciar-' . $this->account->get()['organization']['guid'] . '-' . $kind . '-' . $id);
    }

    private function exists(string $id, ?string $parentId = null): bool
    {
        return (bool) $this->db->fetchOne(
            'SELECT 1 FROM product WHERE id = ? AND version_id = ?' . ($parentId ? ' AND parent_id = ?' : ''),
            [Uuid::fromHexToBytes($id), Uuid::fromHexToBytes(Defaults::LIVE_VERSION), ...($parentId ? [Uuid::fromHexToBytes($parentId)] : [])],
        );
    }

    /** A product already here with this number, that no other Conciar product has. */
    private function bySku(?string $sku, ?string $parentId = null): ?string
    {
        if (trim((string) $sku) === '') {
            return null;
        }
        $id = $this->db->fetchOne(
            'SELECT LOWER(HEX(p.id)) FROM product p LEFT JOIN conciar_link l ON l.product_id = p.id
             WHERE p.version_id = ? AND p.product_number = ? AND l.product_id IS NULL AND ' . ($parentId ? 'p.parent_id = ?' : 'p.parent_id IS NULL'),
            [Uuid::fromHexToBytes(Defaults::LIVE_VERSION), $sku, ...($parentId ? [Uuid::fromHexToBytes($parentId)] : [])],
        );

        return $id ?: null;
    }

    /** Shopware wants a unique number for every product; Conciar doesn't. */
    private function number(?string $sku, int|string $conciarId, string $productId): string
    {
        $sku = trim((string) $sku);
        if ($sku !== '' && mb_strlen($sku) <= 64) {
            $has = $this->db->fetchOne('SELECT LOWER(HEX(id)) FROM product WHERE version_id = ? AND product_number = ?', [Uuid::fromHexToBytes(Defaults::LIVE_VERSION), $sku]);
            if (!$has || $has === $productId) {
                return $sku;
            }
        }

        return 'CNC-' . $conciarId;
    }

    /** @return array{id: string, factor: float} */
    private function currency(?string $iso): array
    {
        $this->cache['currencies'] ??= $this->db->fetchAllAssociativeIndexed('SELECT iso_code, LOWER(HEX(id)) AS id, factor FROM currency');
        if ($iso === null) {
            return ['id' => Defaults::CURRENCY, 'factor' => 1.0];
        }
        if (!isset($this->cache['currencies'][$iso])) {
            throw new \RuntimeException("Its price is in $iso, a currency this shop doesn't have.");
        }

        return ['id' => $this->cache['currencies'][$iso]['id'], 'factor' => (float) $this->cache['currencies'][$iso]['factor']];
    }

    /** Shopware always needs a price in the shop's own currency next to the one the product has. */
    private function price(array $data, array $currency, float $rate): array
    {
        $entry = static function (string $id, float $factor) use ($data, $rate): array {
            $amount = static fn (float $gross): array => ['gross' => $gross, 'net' => round($gross / (1 + $rate / 100), 8), 'linked' => true];
            $price = ['currencyId' => $id] + $amount(round((float) $data['price'] / $factor, 2));
            if ($data['compare_price'] !== null) {
                $price['listPrice'] = ['currencyId' => $id] + $amount(round((float) $data['compare_price'] / $factor, 2));
            }

            return $price;
        };

        return $currency['id'] === Defaults::CURRENCY
            ? [$entry(Defaults::CURRENCY, 1.0)]
            : [$entry(Defaults::CURRENCY, $currency['factor']), $entry($currency['id'], 1.0)];
    }

    /** @return array{id: string, rate: float} */
    private function tax(?float $rate): array
    {
        $default = $this->db->fetchOne("SELECT JSON_UNQUOTE(JSON_EXTRACT(configuration_value, '$._value')) FROM system_config WHERE configuration_key = 'core.tax.defaultTaxRate' AND sales_channel_id IS NULL");
        $found = $rate === null
            ? $this->db->fetchAssociative('SELECT LOWER(HEX(id)) AS id, tax_rate AS rate FROM tax ORDER BY LOWER(HEX(id)) = ? DESC, tax_rate DESC LIMIT 1', [(string) $default])
            : $this->db->fetchAssociative('SELECT LOWER(HEX(id)) AS id, tax_rate AS rate FROM tax WHERE ABS(tax_rate - ?) < 0.001 ORDER BY LOWER(HEX(id)) = ? DESC, position LIMIT 1', [$rate, (string) $default]);
        if ($found) {
            return ['id' => $found['id'], 'rate' => (float) $found['rate']];
        }

        $id = Uuid::fromStringToHex('conciar-tax-' . $rate);
        $this->taxes->upsert([['id' => $id, 'taxRate' => $rate ?? 0.0, 'name' => rtrim(rtrim(number_format($rate ?? 0.0, 2), '0'), '.') . ' %', 'position' => 100]], Context::createDefaultContext());

        return ['id' => $id, 'rate' => $rate ?? 0.0];
    }

    private function translations(array $data): array
    {
        $this->cache['languages'] ??= $this->db->fetchAllKeyValue('SELECT LOWER(HEX(l.id)), c.code FROM language l INNER JOIN locale c ON c.id = l.translation_code_id');
        $texts = (array) $data['translations'];
        $result = [];
        foreach ($this->cache['languages'] as $id => $code) {
            $text = $texts[$code] ?? $texts[strtok($code, '-')] ?? null;
            foreach ($text ? [] : array_keys($texts) as $locale) {
                if (strtok(str_replace('_', '-', (string) $locale), '-') === strtok($code, '-')) {
                    $text = $texts[$locale];
                }
            }
            if (!$text && $id === Defaults::LANGUAGE_SYSTEM) {
                $text = ['name' => $data['name'], 'description' => $data['description']];
            }
            if ($text) {
                $result[$id] = ['name' => mb_substr($text['name'], 0, 255), 'description' => $text['description']];
            }
        }

        return $result;
    }

    private function manufacturer(?string $name): ?string
    {
        $name = trim((string) $name);
        if ($name === '') {
            return null;
        }
        $id = $this->db->fetchOne('SELECT LOWER(HEX(product_manufacturer_id)) FROM product_manufacturer_translation WHERE name = ? AND product_manufacturer_version_id = ? LIMIT 1', [$name, Uuid::fromHexToBytes(Defaults::LIVE_VERSION)]);
        if (!$id) {
            $id = Uuid::fromStringToHex('conciar-manufacturer-' . mb_strtolower($name));
            $this->manufacturers->upsert([['id' => $id, 'name' => $name]], Context::createDefaultContext());
        }

        return $id;
    }

    /** The web shops of this installation. @return list<string> */
    private function channels(): array
    {
        return $this->db->fetchFirstColumn('SELECT LOWER(HEX(id)) FROM sales_channel WHERE type_id IN (?, ?)', [
            Uuid::fromHexToBytes(Defaults::SALES_CHANNEL_TYPE_STOREFRONT), Uuid::fromHexToBytes(Defaults::SALES_CHANNEL_TYPE_API),
        ]);
    }

    private function visibilities(string $productId, array $channels): array
    {
        $has = $this->db->fetchFirstColumn('SELECT LOWER(HEX(sales_channel_id)) FROM product_visibility WHERE product_id = ? AND product_version_id = ?', [Uuid::fromHexToBytes($productId), Uuid::fromHexToBytes(Defaults::LIVE_VERSION)]);

        return array_map(static fn (string $channel) => [
            'id' => Uuid::fromStringToHex($productId . $channel), 'salesChannelId' => $channel, 'visibility' => self::VISIBLE_EVERYWHERE,
        ], array_values(array_diff($channels, $has)));
    }

    /**
     * Conciar's category tree below the chosen category, or else below the first shop's main navigation.
     *
     * @param list<list<string>> $paths names from the top down
     *
     * @return list<string>
     */
    private function categoryIds(array $paths, ?string $below, array $channels): array
    {
        $live = Uuid::fromHexToBytes(Defaults::LIVE_VERSION);
        $root = $below && $this->db->fetchOne('SELECT 1 FROM category WHERE id = ? AND version_id = ?', [Uuid::fromHexToBytes($below), $live]) ? $below : null;
        $root ??= $channels ? $this->db->fetchOne('SELECT LOWER(HEX(navigation_category_id)) FROM sales_channel WHERE id = ?', [Uuid::fromHexToBytes($channels[0])]) : null;
        if (!$root) {
            return [];
        }

        $ids = [];
        foreach ($paths as $path) {
            $parent = $root;
            foreach ($path as $name) {
                $name = mb_substr($name, 0, 255);
                $key = 'category-' . $parent . $name;
                $this->cache[$key] ??= $this->db->fetchOne(
                    'SELECT LOWER(HEX(c.id)) FROM category c INNER JOIN category_translation t ON t.category_id = c.id AND t.category_version_id = c.version_id
                     WHERE c.parent_id = ? AND c.version_id = ? AND t.name = ? ORDER BY c.created_at LIMIT 1',
                    [Uuid::fromHexToBytes($parent), $live, $name],
                ) ?: $this->createCategory($parent, $name);
                $parent = $this->cache[$key];
            }
            $ids[] = $parent;
        }
        if ($ids === [] && $root === $below) {
            $ids = [$root];
        }

        return array_values(array_unique($ids));
    }

    private function createCategory(string $parent, string $name): string
    {
        $id = Uuid::fromStringToHex('conciar-category-' . $parent . $name);
        $last = $this->db->fetchOne(
            'SELECT LOWER(HEX(c.id)) FROM category c LEFT JOIN category n ON n.after_category_id = c.id AND n.parent_id = c.parent_id AND n.version_id = c.version_id
             WHERE c.parent_id = ? AND c.version_id = ? AND n.id IS NULL LIMIT 1',
            [Uuid::fromHexToBytes($parent), Uuid::fromHexToBytes(Defaults::LIVE_VERSION)],
        );
        $this->categories->upsert([['id' => $id, 'parentId' => $parent, 'afterCategoryId' => $last ?: null, 'name' => $name, 'active' => true, 'displayNestedProducts' => true, 'type' => 'page', 'productAssignmentType' => 'product']], Context::createDefaultContext());

        return $id;
    }

    /**
     * Variants with their property options here. Shopware tells variants apart by their options only,
     * so one without any, or with the same as another, can't be sold.
     */
    private function variants(array $variants): array
    {
        $result = [];
        foreach ($variants as $variant) {
            $ids = [];
            foreach ($variant['options'] as $option) {
                $group = $this->group((string) $option['name']);
                $ids[$group] = $this->option($group, (string) $option['value']);
            }
            $key = $ids;
            sort($key);
            $key = implode('', $key);
            if ($key === '') {
                throw new \RuntimeException('A variant has no options (size, colour), so customers could not choose it.');
            }
            if (isset($result[$key])) {
                throw new \RuntimeException('Two variants have the same options, so customers could not choose between them.');
            }
            $result[$key] = ['optionIds' => array_values($ids)] + $variant;
        }

        return array_values($result);
    }

    private function group(string $name): string
    {
        return $this->cache['group-' . $name] ??= $this->db->fetchOne('SELECT LOWER(HEX(property_group_id)) FROM property_group_translation WHERE name = ? LIMIT 1', [$name])
            ?: $this->create($this->groups, 'conciar-group-' . $name, ['name' => $name, 'sortingType' => 'position', 'displayType' => 'text']);
    }

    private function option(string $group, string $name): string
    {
        return $this->cache['option-' . $group . $name] ??= $this->db->fetchOne(
            'SELECT LOWER(HEX(o.id)) FROM property_group_option o INNER JOIN property_group_option_translation t ON t.property_group_option_id = o.id WHERE o.property_group_id = ? AND t.name = ? LIMIT 1',
            [Uuid::fromHexToBytes($group), $name],
        ) ?: $this->create($this->options, 'conciar-option-' . $group . $name, ['groupId' => $group, 'name' => $name, 'position' => 1 + (int) $this->db->fetchOne(
            'SELECT MAX(t.position) FROM property_group_option o INNER JOIN property_group_option_translation t ON t.property_group_option_id = o.id WHERE o.property_group_id = ?',
            [Uuid::fromHexToBytes($group)],
        )]);
    }

    private function create(EntityRepository $repository, string $seed, array $data): string
    {
        $id = Uuid::fromStringToHex($seed);
        $repository->upsert([['id' => $id] + $data], Context::createDefaultContext());

        return $id;
    }
}
