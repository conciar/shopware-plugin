<?php declare(strict_types=1);

namespace Conciar\Shopware\Catalogue;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Uuid\Uuid;

/** Which product here is which one in Conciar (table conciar_link). Ids of this shop are hex. */
class Links
{
    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * @param list<string> $productIds
     *
     * @return array<string, array{conciar_id: int, conciar_variant_id?: int}> by product id, as the API takes it
     */
    public function idsFor(array $productIds): array
    {
        $ids = [];
        foreach ($this->rows($productIds) as $productId => $row) {
            $ids[$productId] = ['conciar_id' => (int) $row['conciar_id']]
                + ($row['conciar_variant_id'] ? ['conciar_variant_id' => (int) $row['conciar_variant_id']] : []);
        }

        return $ids;
    }

    /** @return array<string, array<string, mixed>> rows by product id */
    public function rows(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }
        $rows = $this->db->fetchAllAssociative(
            'SELECT *, LOWER(HEX(product_id)) AS product_id FROM conciar_link WHERE product_id IN (?)',
            [Uuid::fromHexToBytesList(array_values(array_unique($productIds)))],
            [ArrayParameterType::BINARY],
        );

        return array_column($rows, null, 'product_id');
    }

    /** The link of a Conciar item. */
    public function find(int $conciarId, int $variantId = 0): ?array
    {
        return $this->db->fetchAssociative(
            'SELECT *, LOWER(HEX(product_id)) AS product_id FROM conciar_link WHERE conciar_id = ? AND conciar_variant_id = ?',
            [$conciarId, $variantId],
        ) ?: null;
    }

    /** @param array{name?: ?string, hash?: ?string, run?: ?string, switched_off?: int, sold_out?: int, data?: ?array} $more */
    public function save(string $productId, int $conciarId, int $variantId = 0, array $more = []): void
    {
        if (\array_key_exists('data', $more) && $more['data'] !== null) {
            $more['data'] = json_encode($more['data'], \JSON_THROW_ON_ERROR);
        }
        // One product here for one there: a link that says otherwise is older.
        $this->db->executeStatement(
            'DELETE FROM conciar_link WHERE conciar_id = ? AND conciar_variant_id = ? AND product_id != ?',
            [$conciarId, $variantId, Uuid::fromHexToBytes($productId)],
        );

        $values = ['conciar_id' => $conciarId, 'conciar_variant_id' => $variantId] + $more;
        $columns = array_keys($values);
        $this->db->executeStatement(
            'INSERT INTO conciar_link (product_id, ' . implode(', ', $columns) . ') VALUES (:product_id, :' . implode(', :', $columns) . ')
             ON DUPLICATE KEY UPDATE ' . implode(', ', array_map(static fn (string $c) => "$c = :$c", $columns)),
            $values + ['product_id' => Uuid::fromHexToBytes($productId)],
        );
    }

    /** @param list<string> $productIds */
    public function delete(array $productIds): void
    {
        $this->db->executeStatement('DELETE FROM conciar_link WHERE product_id IN (?)', [Uuid::fromHexToBytesList($productIds)], [ArrayParameterType::BINARY]);
    }

    public function clear(): void
    {
        $this->db->executeStatement('DELETE FROM conciar_link');
        $this->db->executeStatement('DELETE FROM conciar_change');
    }

    /** Products, not counting variants. */
    public function count(): int
    {
        return (int) $this->db->fetchOne('SELECT COUNT(*) FROM conciar_link WHERE conciar_variant_id = 0');
    }
}
