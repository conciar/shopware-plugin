<?php declare(strict_types=1);

namespace Conciar\Shopware\Voucher;

use Conciar\Shopware\Connection\ApiException;
use Conciar\Shopware\Stock\CartStockCollector;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartBehavior;
use Shopware\Core\Checkout\Cart\CartProcessorInterface;
use Shopware\Core\Checkout\Cart\Error\Error;
use Shopware\Core\Checkout\Cart\Error\GenericCartError;
use Shopware\Core\Checkout\Cart\LineItem\CartDataCollection;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Order\OrderConverter;
use Shopware\Core\Checkout\Cart\Price\AbsolutePriceCalculator;
use Shopware\Core\Checkout\Cart\Price\QuantityPriceCalculator;
use Shopware\Core\Checkout\Cart\Price\Struct\AbsolutePriceDefinition;
use Shopware\Core\Checkout\Cart\Price\Struct\PriceCollection;
use Shopware\Core\Checkout\Cart\Price\Struct\QuantityPriceDefinition;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRule;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Puts the coupons and gift cards in the cart. Runs last, after shipping costs and Shopware's own
 * promotions, because a gift card pays for what is left.
 */
#[AutoconfigureTag('shopware.cart.processor', ['priority' => -5200])]
class VoucherProcessor implements CartProcessorInterface
{
    /** In a line's payload: what Conciar said the code is worth. */
    public const AMOUNT = 'conciarAmount';

    private const CHANGED = 'conciar_changed';

    public function __construct(
        private readonly Vouchers $vouchers,
        private readonly AbsolutePriceCalculator $shares,
        private readonly QuantityPriceCalculator $prices,
        private readonly RequestStack $requests,
    ) {
    }

    public function process(CartDataCollection $data, Cart $original, Cart $toCalculate, SalesChannelContext $context, CartBehavior $behavior): void
    {
        if ($original->hasExtension(OrderConverter::ORIGINAL_ID)) {
            // An order edited in the administration: what was paid with a card or taken off stays as it was.
            foreach ($original->getLineItems() as $item) {
                if (Vouchers::ours($item)) {
                    $toCalculate->add($item);
                }
            }

            return;
        }

        $request = $this->requests->getMainRequest();
        if ($request?->attributes->has(self::CHANGED)) {
            $toCalculate->addErrors(self::error('conciar-changed', [], true));
        }
        $codes = $original->getExtensionOfType(CartCodes::KEY, CartCodes::class);
        if (!$codes?->all() || $toCalculate->getLineItems()->count() === 0 || !$this->vouchers->enabled()) {
            return;
        }

        try {
            $rows = $this->vouchers->check($this->vouchers->request($toCalculate, $context, $codes->all()));
        } catch (ApiException) {
            // The codes stay. Ordering now would mean paying the full price, so that waits.
            $toCalculate->addErrors(self::error('conciar-unreachable', [], true));

            return;
        }

        $amounts = [];
        foreach (array_keys($codes->all()) as $i => $id) {
            $row = $rows[$i];
            $amounts[$id] = $row['valid'] ? $row['amount'] : 0;
            if (!$row['valid']) {
                $codes->remove($id);
                // Persistent, or it would be gone in the next round of this same calculation.
                $toCalculate->addErrors(self::error('conciar-' . ($row['kind'] ?? 'unknown'), ['code' => htmlspecialchars($row['label'] ?? $row['code'])], false, $id));
            } elseif ($row['amount'] > 0) {
                $toCalculate->add($this->line($id, $row, $toCalculate, $context));
            }
        }

        // A code that expired or a card that was spent since the customer last saw the total: show it first.
        if (!\in_array($request?->attributes->get('_route'), CartStockCollector::ORDERING, true)) {
            $this->vouchers->shown($toCalculate->getToken(), $amounts);
        } elseif (!$request->attributes->has(self::CHANGED) && $this->vouchers->differs($toCalculate->getToken(), $amounts)) {
            $request->attributes->set(self::CHANGED, true); // For the next rounds of this calculation too.
            $toCalculate->addErrors(self::error('conciar-changed', [], true));
        }
    }

    private function line(string $id, array $row, Cart $cart, SalesChannelContext $context): LineItem
    {
        $isCoupon = $row['kind'] === 'coupon';
        $line = (new LineItem($id, $isCoupon ? Vouchers::COUPON : Vouchers::GIFT_CARD, $id, 1))
            ->setLabel($row['label'])
            ->setGood(false)
            ->setStackable(false)
            ->setRemovable(true)
            // The code of a gift card is as good as money, so only its last digits are in the label.
            ->setPayload([self::AMOUNT => $row['amount']] + ($isCoupon ? ['conciarCode' => $row['label']] : []));

        if ($row['tax'] === 'none') {
            $definition = new QuantityPriceDefinition(-$row['amount'], new TaxRuleCollection([new TaxRule(0)]), 1);

            return $line->setPriceDefinition($definition)->setPrice($this->prices->calculate($definition, $context));
        }

        // The VAT in it is that of what it takes money off.
        $prices = new PriceCollection();
        if (!$row['shipping']) {
            foreach ($cart->getLineItems() as $item) {
                if ($item->getPrice() && $item->isGood() && ($row['lines'] === null || \in_array($item->getId(), $row['lines'], true))) {
                    $prices->add($item->getPrice());
                }
            }
        }
        if ($row['shipping'] || !$isCoupon) {
            foreach ($cart->getDeliveries()->getShippingCosts() as $price) {
                if ($price->getTotalPrice() > 0) {
                    $prices->add($price);
                }
            }
        }

        $amount = $row['amount'];
        if (Vouchers::net($cart)) {
            $net = $prices->getTotalPriceAmount();
            $gross = $net + $prices->getCalculatedTaxes()->getAmount();
            $amount = $gross > 0 ? round($amount * $net / $gross, 2) : $amount;
        }

        return $line
            ->setPriceDefinition(new AbsolutePriceDefinition(-$amount))
            ->setPrice($this->shares->calculate(-$amount, $prices, $context));
    }

    private static function error(string $key, array $parameters, bool $blocks, string $id = ''): GenericCartError
    {
        return new GenericCartError($key . $id, $key, $parameters, $blocks ? Error::LEVEL_ERROR : Error::LEVEL_WARNING, $blocks, !$blocks, $blocks);
    }
}
