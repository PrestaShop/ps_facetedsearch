<?php
/**
 * Copyright since 2007 PrestaShop SA and Contributors
 * PrestaShop is an International Registered Trademark & Property of PrestaShop SA
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Academic Free License 3.0 (AFL-3.0)
 * that is bundled with this package in the file LICENSE.md.
 * It is also available through the world-wide-web at this URL:
 * https://opensource.org/licenses/AFL-3.0
 * If you did not receive a copy of the license and are unable to
 * obtain it through the world-wide-web, please send an email
 * to license@prestashop.com so we can send you a copy immediately.
 *
 * @author    PrestaShop SA <contact@prestashop.com>
 * @copyright Since 2007 PrestaShop SA and Contributors
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_5_2_0(Ps_Facetedsearch $module)
{
    // Remove the unused product attribute index.
    Db::getInstance()->execute('DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'layered_product_attribute`');

    // Purge prices for deleted products before rebuilding the primary key.
    Db::getInstance()->execute(
        'DELETE lpi FROM `' . _DB_PREFIX_ . 'layered_price_index` lpi
        LEFT JOIN `' . _DB_PREFIX_ . 'product` p ON p.id_product = lpi.id_product
        WHERE p.id_product IS NULL'
    );

    // Earlier upgrade steps can create the price index with the current table definition.
    $indexes = Db::getInstance()->executeS('SHOW INDEX FROM `' . _DB_PREFIX_ . 'layered_price_index`');
    if ($indexes === false) {
        return false;
    }

    // Extend the price index key while preserving existing rows as group-neutral prices.
    $changes = [];
    if (!in_array('id_group', array_column($indexes, 'Column_name'), true)) {
        $changes[] = 'ADD `id_group` INT NOT NULL DEFAULT 0 AFTER `id_country`';
        $changes[] = 'DROP PRIMARY KEY';
        $changes[] = 'ADD PRIMARY KEY (`id_product`, `id_currency`, `id_shop`, `id_country`, `id_group`)';
    }

    // Drop redundant secondary indexes in the same table rebuild.
    $indexNames = array_column($indexes, 'Key_name');
    foreach (['id_currency', 'price_min', 'price_max'] as $name) {
        if (in_array($name, $indexNames, true)) {
            $changes[] = 'DROP INDEX `' . $name . '`';
        }
    }

    // Apply all schema changes in one operation.
    if ($changes && !Db::getInstance()->execute('ALTER TABLE `' . _DB_PREFIX_ . 'layered_price_index` ' . implode(', ', $changes))) {
        return false;
    }

    // Remove indexed prices when a product is deleted.
    return $module->registerHook('actionProductDelete');
}
