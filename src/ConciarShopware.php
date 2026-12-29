<?php declare(strict_types=1);

namespace Conciar\Shopware;

use Conciar\Shopware\Voucher\VoucherPayment;
use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Plugin;
use Shopware\Core\Framework\Plugin\Context\ActivateContext;
use Shopware\Core\Framework\Plugin\Context\InstallContext;
use Shopware\Core\Framework\Plugin\Context\UninstallContext;
use Shopware\Core\Framework\Plugin\Context\UpdateContext;

class ConciarShopware extends Plugin
{
    public const TABLES = ['conciar_state', 'conciar_link', 'conciar_order', 'conciar_correction', 'conciar_change', 'conciar_reservation'];

    public function install(InstallContext $installContext): void
    {
        $this->paymentMethod($installContext);
    }

    public function update(UpdateContext $updateContext): void
    {
        $this->paymentMethod($updateContext);
    }

    public function activate(ActivateContext $activateContext): void
    {
        $this->paymentMethod($activateContext);
    }

    /** Products made from Conciar and past orders stay; so does the payment method, which orders point at. */
    public function uninstall(UninstallContext $uninstallContext): void
    {
        if ($uninstallContext->keepUserData()) {
            return;
        }
        $connection = $this->container->get(Connection::class);
        foreach (self::TABLES as $table) {
            $connection->executeStatement("DROP TABLE IF EXISTS `$table`");
        }
    }

    /**
     * For an order a gift card or coupon pays completely: no payment provider takes € 0. It is never
     * active, so customers can't choose it; see ReservingOrderPersister.
     */
    private function paymentMethod(InstallContext $install): void
    {
        $install->getContext()->scope(Context::SYSTEM_SCOPE, function (Context $context) use ($install): void {
            $this->container->get('payment_method.repository')->upsert([[
                'id' => VoucherPayment::METHOD_ID,
                'handlerIdentifier' => VoucherPayment::class,
                'technicalName' => 'payment_conciar_voucher',
                'pluginId' => $this->container->get(Plugin\Util\PluginIdProvider::class)->getPluginIdByBaseClass(static::class, $install->getContext()),
                'active' => false,
                'afterOrderEnabled' => false,
                'name' => 'Gift card or coupon',
            ]], $context);
        });
    }
}
