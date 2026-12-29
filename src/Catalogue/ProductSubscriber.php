<?php declare(strict_types=1);

namespace Conciar\Shopware\Catalogue;

use Conciar\Shopware\Connection\Account;
use Conciar\Shopware\Stock\Corrections;
use Conciar\Shopware\Stock\Stock;
use Conciar\Shopware\Sync\Queue;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWriteEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\UpdateCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteCommand;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/** Notices products and stock changed here: in the administration, by an import or through the API. */
class ProductSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly Account $account,
        private readonly Links $links,
        private readonly Corrections $corrections,
        private readonly Stock $stock,
        private readonly Queue $queue,
        private readonly Connection $db,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            EntityWriteEvent::class => 'stock',
            EntityWrittenContainerEvent::class => 'products',
        ];
    }

    /** Orders don't come this way: Shopware writes the stock they take directly. */
    public function stock(EntityWriteEvent $event): void
    {
        if (Stock::$ours || $event->getContext()->getVersionId() !== Defaults::LIVE_VERSION) {
            return;
        }
        $new = [];
        foreach ($event->getCommandsForEntity('product') as $command) {
            if ($command instanceof WriteCommand && $command instanceof UpdateCommand && isset($command->getPayload()['stock'])) {
                $new[Uuid::fromBytesToHex($command->getPrimaryKey()['id'])] = (int) $command->getPayload()['stock'];
            }
        }
        if ($new === [] || $this->account->owner() === '' || !($linked = $this->links->idsFor(array_keys($new)))) {
            return;
        }

        $old = $this->db->fetchAllKeyValue(
            'SELECT LOWER(HEX(id)), stock FROM product WHERE version_id = ? AND id IN (?)
               AND NOT EXISTS (SELECT 1 FROM product c WHERE c.parent_id = product.id AND c.version_id = product.version_id)',
            [Uuid::fromHexToBytes(Defaults::LIVE_VERSION), Uuid::fromHexToBytesList(array_keys($linked))],
            [1 => ArrayParameterType::BINARY],
        );
        $event->addSuccess(function () use ($old, $new): void {
            $deltas = [];
            foreach ($old as $id => $stock) {
                if ($delta = $new[$id] - (int) $stock) {
                    $deltas[$id] = $delta;
                }
            }
            if ($deltas === []) {
                return;
            }
            $ordered = $this->stock->ordered();
            foreach ($deltas as $id => $delta) {
                $this->corrections->add($id, $delta, $new[$id] + ($ordered[$id] ?? 0));
            }
            $this->queue->soon(Queue::CHANGES);
        });
    }

    public function products(EntityWrittenContainerEvent $event): void
    {
        if (Stock::$ours || $event->getContext()->getVersionId() !== Defaults::LIVE_VERSION) {
            return;
        }
        $ids = [];
        foreach (['product', 'product_translation', 'product_price', 'product_media', 'product_category'] as $entity) {
            foreach ($event->getEventByEntityName($entity)?->getWriteResults() ?? [] as $result) {
                $key = $result->getPrimaryKey();
                $id = $entity === 'product' ? $key : ($result->getPayload()['productId'] ?? (\is_array($key) ? $key['productId'] ?? null : null));
                if (\is_string($id)) {
                    $ids[$id] = true;
                }
            }
        }
        if ($ids === [] || $this->account->owner() !== 'shopware') {
            return;
        }
        foreach (array_chunk(array_keys($ids), 500) as $chunk) {
            // A variant is sent with its product. A deleted product has no row; its link says what it was.
            $this->db->executeStatement(
                'INSERT INTO conciar_change (product_id)
                 SELECT DISTINCT id FROM (
                    SELECT IFNULL(parent_id, id) AS id FROM product WHERE version_id = ? AND id IN (?)
                    UNION SELECT product_id FROM conciar_link WHERE product_id IN (?) AND conciar_variant_id = 0
                 ) changed WHERE id NOT IN (SELECT product_id FROM conciar_change)',
                [Uuid::fromHexToBytes(Defaults::LIVE_VERSION), Uuid::fromHexToBytesList($chunk), Uuid::fromHexToBytesList($chunk)],
                [1 => ArrayParameterType::BINARY, 2 => ArrayParameterType::BINARY],
            );
        }
        $this->queue->soon(Queue::CHANGES);
    }
}
