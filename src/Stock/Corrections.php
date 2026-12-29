<?php declare(strict_types=1);

namespace Conciar\Shopware\Stock;

use Conciar\Shopware\Catalogue\Links;
use Conciar\Shopware\Connection\Api;
use Conciar\Shopware\Connection\ApiException;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Uuid\Uuid;
use Conciar\Shopware\Connection\Key;

/** Stock someone changed by hand here, until Conciar has it. */
class Corrections
{
    public function __construct(
        private readonly Connection $db,
        private readonly Links $links,
        private readonly Api $api,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** @param int $quantity what Conciar starts with if it doesn't count this product yet: open orders not taken off */
    public function add(string $productId, int $delta, int $quantity): void
    {
        $this->db->insert('conciar_correction', [
            'uuid' => Key::random(), // Conciar counts each of these once, however often it is sent.
            'product_id' => Uuid::fromHexToBytes($productId),
            'delta' => $delta,
            'quantity' => $quantity,
        ]);
    }

    /** @return array<string, int> what Conciar doesn't know yet, by product id */
    public function pending(): array
    {
        return array_map('intval', $this->db->fetchAllKeyValue('SELECT LOWER(HEX(product_id)), SUM(delta) FROM conciar_correction GROUP BY product_id'));
    }

    public function clear(): void
    {
        $this->db->executeStatement('DELETE FROM conciar_correction');
    }

    /** @throws ApiException when Conciar can't take them now */
    public function flush(): void
    {
        while ($rows = $this->db->fetchAllAssociative('SELECT *, LOWER(HEX(product_id)) AS product_id FROM conciar_correction ORDER BY id LIMIT 100')) {
            $ids = $this->links->idsFor(array_column($rows, 'product_id'));
            $adjustments = [];
            foreach ($rows as $row) {
                if (isset($ids[$row['product_id']])) {
                    $adjustments[] = $ids[$row['product_id']] + ['key' => $row['uuid'], 'delta' => (int) $row['delta'], 'quantity' => (int) $row['quantity']];
                }
            }
            try {
                if ($adjustments) {
                    $this->api->post('stock', ['adjustments' => $adjustments]);
                }
            } catch (ApiException $e) {
                if (!$e->refused()) {
                    throw $e;
                }
                $this->logger->error('Conciar refused a stock correction: ' . $e->getMessage());
            }
            $this->db->executeStatement('DELETE FROM conciar_correction WHERE id IN (?)', [array_column($rows, 'id')], [ArrayParameterType::INTEGER]);
        }
    }
}
