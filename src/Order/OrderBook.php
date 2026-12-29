<?php declare(strict_types=1);

namespace Conciar\Shopware\Order;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * The orders Conciar gets (table conciar_order): those placed since the shop was connected, and those
 * that were waiting for payment then.
 */
class OrderBook
{
    /** Someone paid, or the merchant went on with the order without it (invoice, bank transfer). */
    public const READY = "(EXISTS (SELECT 1 FROM order_transaction t INNER JOIN state_machine_state ts ON ts.id = t.state_id
            WHERE t.order_id = o.id AND t.order_version_id = o.version_id AND t.version_id = o.version_id
              AND ts.technical_name IN ('paid', 'paid_partially', 'authorized', 'refunded', 'refunded_partially'))
        OR s.technical_name IN ('in_progress', 'completed') OR o.amount_total <= 0
        OR EXISTS (SELECT 1 FROM order_delivery d INNER JOIN state_machine_state ds ON ds.id = d.state_id
            WHERE d.order_id = o.id AND d.order_version_id = o.version_id AND d.version_id = o.version_id AND ds.technical_name IN ('shipped', 'shipped_partially')))";

    public function __construct(private readonly Connection $db)
    {
    }

    /** These orders changed; ones from before the shop was connected are left alone. @param list<string> $orderIds */
    public function changed(array $orderIds, int $connectedAt): bool
    {
        return $this->db->executeStatement(
            'INSERT INTO conciar_order (order_id)
             SELECT o.id FROM `order` o LEFT JOIN conciar_order c ON c.order_id = o.id
             WHERE o.version_id = :live AND o.id IN (:ids) AND (c.order_id IS NOT NULL OR o.created_at >= :since)
             ON DUPLICATE KEY UPDATE revision = conciar_order.revision + 1',
            ['live' => self::live(), 'ids' => Uuid::fromHexToBytesList($orderIds), 'since' => gmdate('Y-m-d H:i:s', $connectedAt)],
            ['ids' => ArrayParameterType::BINARY],
        ) > 0;
    }

    /** On connecting: unpaid orders that already lowered stock, and orders placed while disconnected. */
    public function adopt(int $connectedAt): void
    {
        $this->db->executeStatement(
            "INSERT IGNORE INTO conciar_order (order_id)
             SELECT o.id FROM `order` o INNER JOIN state_machine_state s ON s.id = o.state_id
             WHERE o.version_id = :live AND (o.created_at >= :since OR (s.technical_name = 'open' AND o.created_at >= :recent AND NOT " . self::READY . '))',
            ['live' => self::live(), 'since' => gmdate('Y-m-d H:i:s', $connectedAt), 'recent' => gmdate('Y-m-d H:i:s', $connectedAt - 60 * 86400)],
        );
    }

    /**
     * Units per product that orders took from stock here and Conciar doesn't have yet. Shopware lowers
     * stock when an order is placed and gives it back when it is cancelled.
     *
     * @param bool $sending whether paid orders go to Conciar; if not, its count stands for them too
     *
     * @return array<string, int>
     */
    public function held(bool $sending): array
    {
        return array_map('intval', $this->db->fetchAllKeyValue(
            "SELECT LOWER(HEX(i.referenced)), SUM(i.quantity) FROM (
                SELECT li.product_id AS referenced, li.quantity FROM conciar_order c
                INNER JOIN `order` o ON o.id = c.order_id AND o.version_id = :live
                INNER JOIN state_machine_state s ON s.id = o.state_id
                INNER JOIN order_line_item li ON li.order_id = o.id AND li.version_id = o.version_id
                WHERE c.reference IS NULL AND s.technical_name != 'cancelled' AND li.type = 'product' AND li.product_id IS NOT NULL"
                . ($sending ? '' : ' AND NOT ' . self::READY) . '
             ) i GROUP BY i.referenced',
            ['live' => self::live()],
        ));
    }

    /** @return list<array<string, mixed>> orders with something Conciar doesn't have, that can be sent */
    public function waiting(int $limit): array
    {
        return $this->db->fetchAllAssociative(
            "SELECT LOWER(HEX(c.order_id)) AS id, c.revision, c.hash, c.reference, (o.id IS NULL) AS deleted
             FROM conciar_order c LEFT JOIN `order` o ON o.id = c.order_id AND o.version_id = :live LEFT JOIN state_machine_state s ON s.id = o.state_id
             WHERE c.revision > c.sent_revision AND (o.id IS NULL OR c.reference IS NOT NULL OR (s.technical_name != 'cancelled' AND " . self::READY . "))
             ORDER BY o.auto_increment LIMIT $limit",
            ['live' => self::live()],
        );
    }

    public function sent(string $orderId, int $revision, ?string $hash, ?string $reference): void
    {
        $this->db->executeStatement(
            'UPDATE conciar_order SET sent_revision = ?, hash = ?, reference = ?, error = NULL WHERE order_id = ?',
            [$revision, $hash, $reference, Uuid::fromHexToBytes($orderId)],
        );
    }

    public function refused(string $orderId, int $revision, string $error): void
    {
        $this->db->executeStatement('UPDATE conciar_order SET sent_revision = ?, error = ? WHERE order_id = ?', [$revision, mb_substr($error, 0, 500), Uuid::fromHexToBytes($orderId)]);
    }

    /** Send refused orders once more. */
    public function retry(): void
    {
        $this->db->executeStatement('UPDATE conciar_order SET revision = revision + 1, error = NULL WHERE error IS NOT NULL');
    }

    public function forget(string $orderId): void
    {
        $this->db->executeStatement('DELETE FROM conciar_order WHERE order_id = ?', [Uuid::fromHexToBytes($orderId)]);
    }

    public function clear(): void
    {
        $this->db->executeStatement('DELETE FROM conciar_order');
    }

    /** @return list<int>|null shipments from Conciar this order already has; null when Conciar doesn't know the order */
    public function shipments(string $orderId): ?array
    {
        $row = $this->db->fetchAssociative('SELECT shipments FROM conciar_order WHERE order_id = ? AND reference IS NOT NULL', [Uuid::fromHexToBytes($orderId)]);

        return $row ? (json_decode((string) $row['shipments'], true) ?: []) : null;
    }

    /** @param list<int> $shipments */
    public function saveShipments(string $orderId, array $shipments): void
    {
        $this->db->executeStatement('UPDATE conciar_order SET shipments = ? WHERE order_id = ?', [json_encode($shipments), Uuid::fromHexToBytes($orderId)]);
    }

    /** @return array{sent: int, waiting: int, errors: list<array{id: string, number: string, message: string}>} */
    public function summary(): array
    {
        $errors = $this->db->fetchAllAssociative(
            'SELECT LOWER(HEX(c.order_id)) AS id, o.order_number AS number, c.error AS message FROM conciar_order c
             INNER JOIN `order` o ON o.id = c.order_id AND o.version_id = ? WHERE c.error IS NOT NULL ORDER BY o.auto_increment DESC LIMIT 20',
            [self::live()],
        );

        return [
            'sent' => (int) $this->db->fetchOne('SELECT COUNT(*) FROM conciar_order WHERE reference IS NOT NULL'),
            'waiting' => \count($this->waiting(1000)),
            'errors' => $errors,
        ];
    }

    private static function live(): string
    {
        return Uuid::fromHexToBytes(Defaults::LIVE_VERSION);
    }
}
