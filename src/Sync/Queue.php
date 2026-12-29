<?php declare(strict_types=1);

namespace Conciar\Shopware\Sync;

use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Contracts\Service\ResetInterface;

/** Puts work on Shopware's message queue. If a message gets lost, the scheduled task does it minutes later. */
class Queue implements ResetInterface
{
    public const CHANGES = 'changes';
    public const PRODUCTS = 'products';

    /** @var array<string, true> */
    private array $asked = [];

    public function __construct(private readonly MessageBusInterface $bus)
    {
    }

    /** A moment later, and once per request: Shopware often writes an order several times in one. */
    public function soon(string $what): void
    {
        if (!isset($this->asked[$what])) {
            $this->asked[$what] = true;
            $this->bus->dispatch(new SyncMessage($what), [new DelayStamp(3000)]);
        }
    }

    public function now(SyncMessage $message): void
    {
        $this->bus->dispatch($message);
    }

    public function reset(): void
    {
        $this->asked = [];
    }
}
