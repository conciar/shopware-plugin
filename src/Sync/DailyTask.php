<?php declare(strict_types=1);

namespace Conciar\Shopware\Sync;

use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTask;

class DailyTask extends ScheduledTask
{
    public static function getTaskName(): string
    {
        return 'conciar.daily';
    }

    public static function getDefaultInterval(): int
    {
        return 86400;
    }
}
