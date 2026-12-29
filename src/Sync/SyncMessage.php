<?php declare(strict_types=1);

namespace Conciar\Shopware\Sync;

use Shopware\Core\Framework\MessageQueue\AsyncMessageInterface;

class SyncMessage implements AsyncMessageInterface
{
    /** @param string|null $run with $after: the next page of this run through all products */
    public function __construct(public readonly string $what, public readonly ?string $run = null, public readonly ?string $after = null)
    {
    }
}
