<?php declare(strict_types=1);

namespace Conciar\Shopware\Stock;

use Conciar\Shopware\Connection\Account;
use Conciar\Shopware\Connection\ApiException;
use Psr\Cache\CacheItemPoolInterface;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartBehavior;
use Shopware\Core\Checkout\Cart\CartDataCollectorInterface;
use Shopware\Core\Checkout\Cart\LineItem\CartDataCollection;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * In the cart and at checkout, asks for the stock of these items now: something may have been sold at
 * the till a moment ago. Runs before Shopware reads the products. Without an answer the shop carries on.
 */
#[AutoconfigureTag('shopware.cart.collector', ['priority' => 5100])]
class CartStockCollector implements CartDataCollectorInterface
{
    public const ORDERING = ['frontend.checkout.finish.order', 'store-api.checkout.cart.order'];
    private const LOOKING = ['frontend.checkout.confirm.page', 'frontend.checkout.cart.page', 'store-api.checkout.cart.read'];

    public function __construct(
        private readonly Account $account,
        private readonly Stock $stock,
        private readonly RequestStack $requests,
        #[Autowire(service: 'cache.app')] private readonly CacheItemPoolInterface $cache,
    ) {
    }

    public function collect(CartDataCollection $data, Cart $original, SalesChannelContext $context, CartBehavior $behavior): void
    {
        $request = $this->requests->getMainRequest();
        $route = $request?->attributes->get('_route');
        $ordering = \in_array($route, self::ORDERING, true);
        if (!$request || $request->attributes->has('conciar_stock_read') || (!$ordering && !\in_array($route, self::LOOKING, true))) {
            return;
        }

        $ids = [];
        foreach ($original->getLineItems()->filterFlatByType(LineItem::PRODUCT_LINE_ITEM_TYPE) as $item) {
            if (Uuid::isValid((string) $item->getReferencedId())) {
                $ids[] = $item->getReferencedId();
            }
        }
        sort($ids);
        $ids = array_values(array_unique($ids));
        if ($ids === [] || $this->account->owner() === '') {
            return;
        }
        $request->attributes->set('conciar_stock_read', true); // A cart is worked out several times per request.

        $recent = $this->cache->getItem('conciar-cart-' . md5(implode('', $ids)));
        $down = $this->cache->getItem('conciar-down');
        if ($down->isHit() || ($recent->isHit() && !$ordering)) {
            return;
        }
        try {
            $this->stock->refresh($ids, 3);
            $this->cache->save($recent->set(1)->expiresAfter(20));
        } catch (ApiException) {
            $this->cache->save($down->set(1)->expiresAfter(30)); // Don't let every customer wait for it.
        }
    }
}
