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

namespace PrestaShop\Module\FacetedSearch\Tests\Database;

use PHPUnit\Framework\TestCase;
use PrestaShop\Module\FacetedSearch\Database\Platform;

class PlatformTest extends TestCase
{
    public function testMySqlIsTheDefault()
    {
        $this->assertFalse(Platform::isPostgreSql());
        $this->assertSame('GROUP_CONCAT(DISTINCT p.id_product)', Platform::groupConcatDistinct('p.id_product'));
        $this->assertSame(' ON DUPLICATE KEY UPDATE id_product = id_product', Platform::ignoreDuplicateKeys('id_product = id_product'));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testPostgreSql()
    {
        define('_DB_TYPE_', 'pgsql');

        $this->assertTrue(Platform::isPostgreSql());
        $this->assertSame('STRING_AGG(DISTINCT CAST(p.id_product AS TEXT), \',\')', Platform::groupConcatDistinct('p.id_product'));
        $this->assertSame(' ON CONFLICT DO NOTHING', Platform::ignoreDuplicateKeys('id_product = id_product'));
    }
}
