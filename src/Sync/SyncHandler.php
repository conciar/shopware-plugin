<?php declare(strict_types=1);

namespace Conciar\Shopware\Sync;

use Conciar\Shopware\Connection\ApiException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
class SyncHandler
{
    public function __construct(private readonly Sync $sync, private readonly Queue $queue, private readonly LoggerInterface $logger)
    {
    }

    public function __invoke(SyncMessage $message): void
    {
        try {
            if ($message->what === Queue::CHANGES) {
                $this->sync->sendChanges();

                return;
            }
            $next = $this->sync->productsPage((string) $message->run, $message->after);
            if ($next !== null) {
                $this->queue->now(new SyncMessage(Queue::PRODUCTS, $message->run, $next));
            }
        } catch (ApiException $e) {
            // The scheduled tasks try again: changes within minutes, products within the hour.
            $this->logger->warning('Conciar sync stopped: ' . $e->getMessage());
        }
    }
}
