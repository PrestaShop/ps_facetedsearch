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

namespace PrestaShop\Module\FacetedSearch\Database;

/**
 * SQL that differs between the database engines supported by the core.
 */
class Platform
{
    /**
     * @return bool
     */
    public static function isPostgreSql()
    {
        // _DB_TYPE_ is not defined by the cores without PostgreSQL support
        return defined('_DB_TYPE_') && constant('_DB_TYPE_') === 'pgsql';
    }

    /**
     * Comma separated list of the distinct values of an expression, in a GROUP BY query.
     *
     * @param string $expression
     *
     * @return string
     */
    public static function groupConcatDistinct($expression)
    {
        if (self::isPostgreSql()) {
            return 'STRING_AGG(DISTINCT CAST(' . $expression . ' AS TEXT), \',\')';
        }

        return 'GROUP_CONCAT(DISTINCT ' . $expression . ')';
    }

    /**
     * Clause ending an INSERT so that rows already existing are kept untouched.
     *
     * @param string $mysqlNoOpUpdate assignment leaving the existing row unchanged on MySQL
     *
     * @return string
     */
    public static function ignoreDuplicateKeys($mysqlNoOpUpdate)
    {
        if (self::isPostgreSql()) {
            return ' ON CONFLICT DO NOTHING';
        }

        return ' ON DUPLICATE KEY UPDATE ' . $mysqlNoOpUpdate;
    }
}
