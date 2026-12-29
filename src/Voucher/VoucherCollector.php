<?php declare(strict_types=1);

namespace Conciar\Shopware\Voucher;

use Doctrine\DBAL\Connection;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartBehavior;
use Shopware\Core\Checkout\Cart\CartDataCollectorInterface;
use Shopware\Core\Checkout\Cart\Event\BeforeLineItemRemovedEvent;
use Shopware\Core\Checkout\Cart\LineItem\CartDataCollection;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Order\OrderConverter;
use Shopware\Core\Checkout\Promotion\Cart\Extension\CartExtension;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Customers enter a Conciar code in the same field as Shopware's own promotion codes. This runs right
 * before Shopware looks for the promotion and takes the codes it doesn't have itself.
 */
#[AutoconfigureTag('shopware.cart.collector', ['priority' => 4950])]
class VoucherCollector implements CartDataCollectorInterface, EventSubscriberInterface
{
    public function __construct(private readonly Vouchers $vouchers, private readonly Connection $db)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [BeforeLineItemRemovedEvent::class => 'removed'];
    }

    public function collect(CartDataCollection $data, Cart $original, SalesChannelContext $context, CartBehavior $behavior): void
    {
        if ($original->hasExtension(OrderConverter::ORIGINAL_ID)) {
            return; // An existing order, edited in the administration.
        }
        $entered = [];
        foreach ($original->getLineItems()->filterType(LineItem::PROMOTION_LINE_ITEM_TYPE) as $item) {
            // Shopware's placeholder for a code it still has to look up; a found promotion has a discountId.
            if ($item->getReferencedId() && !$item->hasPayloadValue('discountId')) {
                $entered[$item->getId()] = trim($item->getReferencedId());
            }
        }
        if ($entered === [] || !$this->vouchers->enabled()) {
            return;
        }

        $codes = $original->getExtensionOfType(CartCodes::KEY, CartCodes::class) ?? new CartCodes();
        $promotions = $original->getExtensionOfType(CartExtension::KEY, CartExtension::class);
        foreach ($entered as $id => $code) {
            if ($code === '' || mb_strlen($code) > 64 || $this->isPromotion($code)) {
                continue;
            }
            $codes->add($code);
            $original->getLineItems()->remove($id);
            $promotions?->removeCode($code);
        }
        $original->addExtension(CartCodes::KEY, $codes);
    }

    public function removed(BeforeLineItemRemovedEvent $event): void
    {
        if (Vouchers::ours($event->getLineItem())) {
            $event->getCart()->getExtensionOfType(CartCodes::KEY, CartCodes::class)?->remove($event->getLineItem()->getId());
        }
    }

    private function isPromotion(string $code): bool
    {
        return (bool) $this->db->fetchOne(
            'SELECT 1 FROM promotion WHERE code = :code UNION SELECT 1 FROM promotion_individual_code WHERE code = :code LIMIT 1',
            ['code' => $code],
        );
    }
}
