<?php declare(strict_types=1);

namespace Conciar\Shopware\Voucher;

use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\AbstractPaymentHandler;
use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\PaymentHandlerType;
use Shopware\Core\Checkout\Payment\Cart\PaymentTransactionStruct;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Struct\Struct;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

/** Payment of an order with nothing left to pay. See ReservingOrderPersister. */
class VoucherPayment extends AbstractPaymentHandler
{
    public const METHOD_ID = 'c0c1a4c0c1a44e0c8a5f3d2b1a0f9e8d';

    public function __construct(private readonly OrderTransactionStateHandler $transactions)
    {
    }

    public function supports(PaymentHandlerType $type, string $paymentMethodId, Context $context): bool
    {
        return false; // Neither refunds nor recurring payments: Conciar gives the money back to the card.
    }

    public function pay(Request $request, PaymentTransactionStruct $transaction, Context $context, ?Struct $validateStruct): ?RedirectResponse
    {
        $this->transactions->paid($transaction->getOrderTransactionId(), $context);

        return null;
    }
}
