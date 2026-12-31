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

namespace PrestaShop\Module\FacetedSearch\Tests\Adapter;

use Configuration;
use Context;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryTestCase;
use PrestaShop\Module\FacetedSearch\Adapter\MySQL;
use stdClass;
use StockAvailable;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class PostgreSqlQueryTest extends MockeryTestCase
{
    private $adapter;

    protected function setUp()
    {
        define('_DB_TYPE_', 'pgsql');
        $this->adapter = new MySQL();

        $stockAvailableMock = Mockery::mock(StockAvailable::class);
        $stockAvailableMock->shouldReceive('addSqlShopRestriction')
            ->with(null, null, 'sa')
            ->andReturn('');
        StockAvailable::setStaticExpectations($stockAvailableMock);

        $context = new stdClass();
        $context->shop = new stdClass();
        $context->shop->id = 1;
        $contextMock = Mockery::mock(Context::class);
        $contextMock->shouldReceive('getContext')
            ->andReturn($context);
        Context::setStaticExpectations($contextMock);

        $configurationMock = Mockery::mock(Configuration::class);
        $configurationMock->shouldReceive('get')
            ->with('PS_LAYERED_FILTER_SHOW_OUT_OF_STOCK_LAST')
            ->andReturn(0);
        Configuration::setStaticExpectations($configurationMock);
    }

    public function testGroupedQueryAggregatesTheUngroupedColumns()
    {
        $this->adapter->addSelectField('id_product');
        $this->adapter->addSelectField('weight');
        $this->adapter->addSelectField('out_of_stock');
        $this->adapter->addGroupBy('id_product');
        $this->adapter->setOrderField('weight');

        $this->assertEquals(
            'SELECT p.id_product, MIN(p.weight) AS weight, MIN(sa.out_of_stock) AS out_of_stock FROM ps_product p LEFT JOIN ps_product_attribute pa ON (p.id_product = pa.id_product) LEFT JOIN ps_stock_available sa ON (p.id_product = sa.id_product AND COALESCE(pa.id_product_attribute, 0) = sa.id_product_attribute) GROUP BY p.id_product ORDER BY MIN(p.weight) DESC, p.id_product DESC',
            $this->adapter->getQuery()
        );
    }

    public function testGroupedQueryKeepsAggregatesAndExpressionsOfGroupedColumns()
    {
        $this->adapter->addSelectField('id_product');
        $this->adapter->addSelectField('quantity');
        $this->adapter->addGroupBy('id_product');
        $this->adapter->setOrderField('(MIN(CASE WHEN cp.id_category = 3 THEN cp.position END) IS NULL) ASC, MIN(CASE WHEN cp.id_category = 3 THEN cp.position END)');

        $this->assertEquals(
            'SELECT p.id_product, SUM(sa.quantity) as quantity FROM ps_product p LEFT JOIN ps_product_attribute pa ON (p.id_product = pa.id_product) LEFT JOIN ps_stock_available sa ON (p.id_product = sa.id_product AND COALESCE(pa.id_product_attribute, 0) = sa.id_product_attribute) GROUP BY p.id_product ORDER BY (MIN(CASE WHEN cp.id_category = 3 THEN cp.position END) IS NULL) ASC, MIN(CASE WHEN cp.id_category = 3 THEN cp.position END) DESC, p.id_product DESC',
            $this->adapter->getQuery()
        );
    }

    public function testQueryWithoutGroupIsUnchanged()
    {
        $this->adapter->addSelectField('id_product');
        $this->adapter->addSelectField('weight');

        $this->assertEquals(
            'SELECT p.id_product, p.weight FROM ps_product p ORDER BY p.id_product DESC',
            $this->adapter->getQuery()
        );
    }
}
