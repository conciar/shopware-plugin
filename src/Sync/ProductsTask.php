<?php declare(strict_types=1);

namespace Conciar\Shopware\Sync;

use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTask;

class ProductsTask extends ScheduledTask
{
    public static function getTaskName(): string
    {
        return 'conciar.products';
    }

    public static function getDefaultInterval(): int
    {
        return 3600;
    }
}
