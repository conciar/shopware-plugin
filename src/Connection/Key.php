<?php declare(strict_types=1);

namespace Conciar\Shopware\Connection;

use Shopware\Core\Framework\Uuid\Uuid;

/** A random key in the usual notation with dashes, which Conciar expects and Shopware 6.6 can't write. */
class Key
{
    public static function random(): string
    {
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(Uuid::randomHex(), 4));
    }
}
