<?php declare(strict_types=1);

namespace Conciar\Shopware\Voucher;

use Conciar\Shopware\Connection\ApiException;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartException;
use Shopware\Core\Checkout\Cart\Error\Error;
use Shopware\Core\Checkout\Cart\Error\GenericCartError;
use Shopware\Core\Checkout\Cart\Order\OrderPersister;
use Shopware\Core\Checkout\Cart\Order\OrderPersisterInterface;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;

/**
 * Takes the coupons and the gift card money right before the order is stored, and gives them back when
 * it isn't. So a card can't pay for two orders placed at once, here or at the till.
 */
#[AsDecorator(OrderPersister::class)]
class ReservingOrderPersister implements OrderPersisterInterface
{
    public function __construct(
        #[AutowireDecorated] private readonly OrderPersisterInterface $inner,
        private readonly Vouchers $vouchers,
    ) {
    }

    public function persist(Cart $cart, SalesChannelContext $context): string
    {
        $codes = $cart->getExtensionOfType(CartCodes::KEY, CartCodes::class)?->all() ?? [];
        $ours = $cart->getLineItems()->filter(static fn ($item) => Vouchers::ours($item));
        if ($ours->count() === 0 || $cart->getErrors()->blockOrder() || !$context->getCustomer()) {
            return $this->inner->persist($cart, $context);
        }

        $codes = array_filter($codes, static fn (string $id) => $ours->has($id), \ARRAY_FILTER_USE_KEY);
        $expected = array_map(static fn (string $id) => (float) $ours->get($id)?->getPayloadValue(VoucherProcessor::AMOUNT), array_keys($codes));
        try {
            $key = $this->vouchers->reserve($this->vouchers->request($cart, $context, $codes), $expected);
        } catch (ApiException) {
            // Spent somewhere else in the meantime, or Conciar is unreachable. The customer sees the new total first.
            $cart->addErrors(new GenericCartError('conciar-changed', 'conciar-changed', [], Error::LEVEL_ERROR, true, false, true));
            throw CartException::invalidCart($cart->getErrors());
        }

        foreach ($ours as $item) {
            $item->setPayloadValue('conciarReservation', $key);
        }
        if ($cart->getPrice()->getTotalPrice() <= 0) {
            foreach ($cart->getTransactions() as $transaction) {
                $transaction->setPaymentMethodId(VoucherPayment::METHOD_ID);
            }
        }

        try {
            $orderId = $this->inner->persist($cart, $context);
        } catch (\Throwable $e) {
            $this->vouchers->release($key);
            throw $e;
        }
        $this->vouchers->placed($key);

        return $orderId;
    }
}
