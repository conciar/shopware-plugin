<?php declare(strict_types=1);

namespace Conciar\Shopware\Connection;

/** A call to Conciar that failed. `status` is 0 when Conciar was not reached. */
class ApiException extends \RuntimeException
{
    public function __construct(string $message, public readonly int $status, public readonly string $reason = '', public readonly array $body = [])
    {
        parent::__construct($message);
    }

    /** Whether sending the same thing again can't help. */
    public function refused(): bool
    {
        return \in_array($this->status, [400, 404, 413, 422], true);
    }
}
