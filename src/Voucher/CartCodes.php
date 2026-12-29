<?php declare(strict_types=1);

namespace Conciar\Shopware\Voucher;

use Shopware\Core\Framework\Struct\Struct;

/** The Conciar coupon and gift card codes a customer entered, kept with the cart. */
class CartCodes extends Struct
{
    public const KEY = 'conciar_codes';
    public const MAX = 10;

    /** @var array<string, string> line item id => code */
    protected array $codes = [];

    /** @return array<string, string> */
    public function all(): array
    {
        return $this->codes;
    }

    public function add(string $code): void
    {
        if (\count($this->codes) < self::MAX) {
            $this->codes[self::id($code)] = $code;
        }
    }

    public function remove(string $id): void
    {
        unset($this->codes[$id]);
    }

    public static function id(string $code): string
    {
        return md5('conciar-code-' . mb_strtoupper(trim($code)));
    }

    /** Store API answers show a cart's extensions; the codes are not for there. */
    public function jsonSerialize(): array
    {
        return ['count' => \count($this->codes)];
    }

    public function getApiAlias(): string
    {
        return self::KEY;
    }
}
