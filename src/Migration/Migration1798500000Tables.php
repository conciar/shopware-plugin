<?php declare(strict_types=1);

namespace Conciar\Shopware\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

class Migration1798500000Tables extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1798500000;
    }

    public function update(Connection $connection): void
    {
        $tables = [
            // Connection, settings, cursors and locks.
            'conciar_state' => '`name` VARCHAR(64) NOT NULL PRIMARY KEY, `value` LONGTEXT NOT NULL',

            // Which product here is which one in Conciar; conciar_variant_id is 0 for the product itself.
            'conciar_link' => '`product_id` BINARY(16) NOT NULL PRIMARY KEY,
                `conciar_id` BIGINT UNSIGNED NOT NULL,
                `conciar_variant_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
                `name` VARCHAR(255) NULL,
                `hash` CHAR(32) NULL,
                `run` CHAR(32) NULL,
                `switched_off` TINYINT(1) NOT NULL DEFAULT 0,
                `sold_out` TINYINT(1) NOT NULL DEFAULT 0,
                `data` JSON NULL,
                UNIQUE KEY `conciar` (`conciar_id`, `conciar_variant_id`)',

            // Orders placed since the shop was connected. `revision` goes up with every change, `sent_revision` follows.
            'conciar_order' => '`order_id` BINARY(16) NOT NULL PRIMARY KEY,
                `revision` INT UNSIGNED NOT NULL DEFAULT 1,
                `sent_revision` INT UNSIGNED NOT NULL DEFAULT 0,
                `hash` CHAR(32) NULL,
                `reference` VARCHAR(64) NULL,
                `error` VARCHAR(500) NULL,
                `shipments` JSON NULL,
                KEY `reference` (`reference`)',

            // Stock someone changed by hand and Conciar has not heard of.
            'conciar_correction' => '`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                `uuid` CHAR(36) NOT NULL,
                `product_id` BINARY(16) NOT NULL,
                `delta` INT NOT NULL,
                `quantity` INT NOT NULL,
                KEY `product` (`product_id`)',

            // Products to send to Conciar again.
            'conciar_change' => '`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, `product_id` BINARY(16) NOT NULL, KEY `product` (`product_id`)',

            // Coupons and gift card money taken for an order that is being placed.
            'conciar_reservation' => '`id` CHAR(36) NOT NULL PRIMARY KEY, `created_at` DATETIME NOT NULL',
        ];

        foreach ($tables as $name => $columns) {
            $connection->executeStatement("CREATE TABLE IF NOT EXISTS `$name` ($columns) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        }
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
