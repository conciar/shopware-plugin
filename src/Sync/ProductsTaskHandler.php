<?php declare(strict_types=1);

namespace Conciar\Shopware\Sync;

use Conciar\Shopware\Connection\ApiException;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskHandler;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(handles: ProductsTask::class)]
class ProductsTaskHandler extends ScheduledTaskHandler
{
    public function __construct(
        #[Autowire(service: 'scheduled_task.repository')] EntityRepository $scheduledTaskRepository,
        private readonly LoggerInterface $logger,
        private readonly Sync $sync,
    ) {
        parent::__construct($scheduledTaskRepository, $logger);
    }

    public function run(): void
    {
        try {
            $this->sync->startProducts();
        } catch (ApiException $e) {
            $this->logger->warning('Conciar sync stopped: ' . $e->getMessage());
        }
    }
}
