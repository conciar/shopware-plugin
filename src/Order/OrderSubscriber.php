<?php declare(strict_types=1);

namespace Conciar\Shopware\Order;

use Conciar\Shopware\Connection\Account;
use Conciar\Shopware\Connection\State;
use Conciar\Shopware\Sync\Queue;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/** Notices new and changed orders: payments, states, refunds, and what a merchant edits. */
class OrderSubscriber implements EventSubscriberInterface
{
    /** Entity => how to get from it to its order. */
    private const TABLES = [
        'order_line_item' => 'SELECT order_id FROM order_line_item WHERE id IN (?)',
        'order_transaction' => 'SELECT order_id FROM order_transaction WHERE id IN (?)',
        'order_delivery' => 'SELECT order_id FROM order_delivery WHERE id IN (?)',
        'order_customer' => 'SELECT order_id FROM order_customer WHERE id IN (?)',
        'order_address' => 'SELECT order_id FROM order_address WHERE id IN (?)',
        'order_transaction_capture_refund' => 'SELECT t.order_id FROM order_transaction_capture_refund r
            INNER JOIN order_transaction_capture c ON c.id = r.capture_id INNER JOIN order_transaction t ON t.id = c.order_transaction_id WHERE r.id IN (?)',
    ];

    public function __construct(
        private readonly Account $account,
        private readonly State $state,
        private readonly OrderBook $orders,
        private readonly Queue $queue,
        private readonly Connection $db,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [EntityWrittenContainerEvent::class => 'written'];
    }

    public function written(EntityWrittenContainerEvent $event): void
    {
        if ($event->getContext()->getVersionId() !== Defaults::LIVE_VERSION) {
            return; // A draft in the administration; saving it writes the live order.
        }
        $orders = array_filter($event->getPrimaryKeys('order'), 'is_string');
        foreach (self::TABLES as $entity => $sql) {
            $ids = array_filter($event->getPrimaryKeys($entity), 'is_string');
            if ($ids) {
                $orders = [...$orders, ...array_map(Uuid::fromBytesToHex(...), array_filter($this->db->fetchFirstColumn($sql, [Uuid::fromHexToBytesList(array_values($ids))], [ArrayParameterType::BINARY])))];
            }
        }
        if ($orders === [] || !$this->account->connected()) {
            return;
        }
        if ($this->orders->changed(array_values(array_unique($orders)), (int) $this->state->get('connected_at'))) {
            $this->queue->soon(Queue::CHANGES);
        }
    }
}
