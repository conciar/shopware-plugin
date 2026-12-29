<?php declare(strict_types=1);

namespace Conciar\Shopware\Sync;

use Conciar\Shopware\Catalogue\Exporter;
use Conciar\Shopware\Catalogue\Importer;
use Conciar\Shopware\Connection\Account;
use Conciar\Shopware\Connection\Api;
use Conciar\Shopware\Connection\ApiException;
use Conciar\Shopware\Connection\State;
use Conciar\Shopware\Order\OrderSender;
use Conciar\Shopware\Order\Shipments;
use Conciar\Shopware\Stock\Corrections;
use Conciar\Shopware\Stock\Stock;
use Conciar\Shopware\Voucher\Vouchers;
use Shopware\Core\Framework\Uuid\Uuid;

/** What runs in the background, in the order it has to. One process at a time. */
class Sync
{
    public function __construct(
        private readonly Account $account,
        private readonly Api $api,
        private readonly State $state,
        private readonly Corrections $corrections,
        private readonly OrderSender $orders,
        private readonly Stock $stock,
        private readonly Shipments $shipments,
        private readonly Exporter $exporter,
        private readonly Importer $importer,
        private readonly Vouchers $vouchers,
        private readonly Queue $queue,
    ) {
    }

    /** What changed here, to Conciar. @return bool false when another process is doing it @throws ApiException */
    public function sendChanges(): bool
    {
        if (!$this->account->connected()) {
            return false;
        }
        $lock = $this->state->lock('changes', 600);
        if (!$lock) {
            return false;
        }
        try {
            if ($this->account->owner() !== '') {
                $this->exporter->flush();
                $this->corrections->flush();
            }
            $this->orders->flush();
        } finally {
            $this->state->unlock('changes', $lock);
        }

        return true;
    }

    /** Every five minutes: everything both ways, except the catalogue. @throws ApiException */
    public function exchange(): void
    {
        if (!$this->account->connected()) {
            return;
        }
        $this->vouchers->cleanUp();
        if (!$this->sendChanges()) {
            return;
        }
        if ($this->account->owner() !== '') {
            $this->stock->pull();
        }
        $this->shipments->pull();
        $this->state->set('last_sync', time());
    }

    /** Start a run through all products; each page is a message of its own. */
    public function startProducts(): void
    {
        if ($this->account->owner() === '') {
            return;
        }
        $run = Uuid::randomHex();
        $this->state->set('run', ['id' => $run, 'at' => time(), 'done' => false]);
        $this->queue->now(new SyncMessage(Queue::PRODUCTS, $run));
    }

    /** One page of a run. A newer run replaces an older one. @throws ApiException */
    public function productsPage(string $run, ?string $after): ?string
    {
        $current = $this->state->get('run');
        $owner = $this->account->owner();
        if ($owner === '' || ($current['id'] ?? null) !== $run) {
            return null;
        }
        if ($after === null) {
            $this->sendChanges(); // Stock comes with the products, so Conciar must know our orders first.
        }
        $next = $owner === 'conciar' ? $this->importer->page($run, $after) : $this->exporter->page($after);
        $this->state->set('run', ['id' => $run, 'at' => time(), 'done' => $next === null]);

        return $next;
    }

    /** Whether a run is going on. One that stopped halfway doesn't count for longer than half an hour. */
    public function running(): bool
    {
        $run = $this->state->get('run');

        return $run && !$run['done'] && $run['at'] > time() - 1800;
    }

    public function daily(): void
    {
        if ($this->account->connected()) {
            $this->api->keepAlive();
            $this->account->refresh();
        }
    }
}
