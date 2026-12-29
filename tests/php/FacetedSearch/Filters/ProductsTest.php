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

namespace PrestaShop\Module\FacetedSearch\Tests\Filters;

use Mockery;
use Mockery\Adapter\Phpunit\MockeryTestCase;
use PrestaShop\Module\FacetedSearch\Adapter\AbstractAdapter;
use PrestaShop\Module\FacetedSearch\Filters\Products;
use PrestaShop\Module\FacetedSearch\Product\Search;
use PrestaShop\PrestaShop\Core\Product\Search\ProductSearchQuery;
use PrestaShop\PrestaShop\Core\Product\Search\SortOrder;
use Validate;

class ProductsTest extends MockeryTestCase
{
    /**
     * @var AbstractAdapter|Mockery\MockInterface
     */
    private $searchAdapter;

    /**
     * @var Products
     */
    private $products;

    protected function setUp()
    {
        $this->searchAdapter = Mockery::mock(AbstractAdapter::class);

        $search = Mockery::mock(Search::class);
        $search->shouldReceive('getSearchAdapter')
            ->once()
            ->andReturn($this->searchAdapter);

        $validateMock = Mockery::mock(Validate::class);
        $validateMock->shouldReceive('isOrderWay')
            ->andReturnUsing(function ($way) {
                return is_string($way) && (bool) preg_match('/^(ASC|DESC)$/i', $way);
            });
        $validateMock->shouldReceive('isOrderBy')
            ->andReturnUsing(function ($order) {
                return is_string($order) && (bool) preg_match('/^[a-zA-Z0-9._-]+$/', $order);
            });
        Validate::setStaticExpectations($validateMock);

        $this->products = new Products($search);
    }

    public function testInvalidOrderByFieldFallsBackToCategoryPosition()
    {
        $query = $this->createQueryMock('sale', 'asc', 12);

        $expectedOrderField = 'ISNULL(MIN(IF(cp.id_category = 12, cp.position, NULL))) ASC, MIN(IF(cp.id_category = 12, cp.position, NULL))';
        $this->searchAdapter->shouldReceive('addSelectField')
            ->once()
            ->with('position');
        $this->searchAdapter->shouldReceive('setOrderField')
            ->once()
            ->with($expectedOrderField);
        $this->searchAdapter->shouldReceive('setOrderDirection')
            ->once()
            ->with('asc');
        $this->searchAdapter->shouldReceive('addGroupBy')
            ->once()
            ->with('id_product');
        $this->searchAdapter->shouldReceive('execute')
            ->once()
            ->andReturn([
                ['id_product' => 1],
                ['id_product' => 2],
            ]);

        $result = $this->products->getProductByFilters($query);

        $this->assertSame(2, $result['count']);
        $this->assertCount(2, $result['products']);
    }

    /**
     * @dataProvider getInvalidOrderByFields
     */
    public function testInvalidOrderByFieldFallsBackToPositionWithoutCategory($invalidOrderBy)
    {
        $query = $this->createQueryMock($invalidOrderBy, 'asc', null);

        $this->searchAdapter->shouldReceive('setOrderField')
            ->once()
            ->with('position');
        $this->searchAdapter->shouldReceive('setOrderDirection')
            ->once()
            ->with('asc');
        $this->searchAdapter->shouldReceive('addGroupBy')
            ->once()
            ->with('id_product');
        $this->searchAdapter->shouldReceive('execute')
            ->once()
            ->andReturn([['id_product' => 10]]);

        $result = $this->products->getProductByFilters($query);

        $this->assertSame(1, $result['count']);
        $this->assertSame([['id_product' => 10]], $result['products']);
    }

    public function getInvalidOrderByFields()
    {
        return [
            'nonexistent product_shop column' => ['sale'],
            'unknown identifier' => ['nonexistent_column'],
            'empty string' => [''],
            'invalid characters' => ['price; DROP TABLE ps_product'],
        ];
    }

    /**
     * @dataProvider getAllowedOrderByFields
     */
    public function testAllowedOrderByFieldsArePreserved($inputOrderBy, $expectedOrderBy, $orderWay)
    {
        $query = $this->createQueryMock($inputOrderBy, $orderWay, null);

        $this->searchAdapter->shouldReceive('setOrderField')
            ->once()
            ->with($expectedOrderBy);
        $this->searchAdapter->shouldReceive('setOrderDirection')
            ->once()
            ->with($orderWay);
        $this->searchAdapter->shouldReceive('addGroupBy')
            ->once()
            ->with('id_product');

        if ($expectedOrderBy === 'price') {
            $this->searchAdapter->shouldReceive('addSelectField')->once()->with('id_product');
            $this->searchAdapter->shouldReceive('addSelectField')->once()->with('price');
            $this->searchAdapter->shouldReceive('addSelectField')->once()->with('price_min');
            $this->searchAdapter->shouldReceive('addSelectField')->once()->with('price_max');
        }

        $this->searchAdapter->shouldReceive('execute')
            ->once()
            ->andReturn([['id_product' => 42]]);

        $result = $this->products->getProductByFilters($query);

        $this->assertSame(1, $result['count']);
        $this->assertSame([['id_product' => 42]], $result['products']);
    }

    public function getAllowedOrderByFields()
    {
        return [
            'position asc' => ['position', 'position', 'asc'],
            'price asc' => ['price', 'price', 'asc'],
            'price uppercase normalized' => ['PRICE', 'price', 'desc'],
            'name asc' => ['name', 'name', 'asc'],
            'reference asc' => ['reference', 'reference', 'asc'],
            'sales desc' => ['sales', 'sales', 'desc'],
            'date_add desc' => ['date_add', 'date_add', 'desc'],
            'date_upd desc' => ['date_upd', 'date_upd', 'desc'],
            'quantity desc' => ['quantity', 'quantity', 'desc'],
            'on_sale desc' => ['on_sale', 'on_sale', 'desc'],
            'manufacturer_name asc' => ['manufacturer_name', 'manufacturer_name', 'asc'],
            'id_product desc' => ['id_product', 'id_product', 'desc'],
            'weight asc' => ['weight', 'weight', 'asc'],
        ];
    }

    public function testInvalidOrderWayFallsBackToAsc()
    {
        $query = $this->createQueryMock('name', 'random', null);

        $this->searchAdapter->shouldReceive('setOrderField')
            ->once()
            ->with('name');
        $this->searchAdapter->shouldReceive('setOrderDirection')
            ->once()
            ->with('ASC');
        $this->searchAdapter->shouldReceive('addGroupBy')
            ->once()
            ->with('id_product');
        $this->searchAdapter->shouldReceive('execute')
            ->once()
            ->andReturn([['id_product' => 7]]);

        $result = $this->products->getProductByFilters($query);

        $this->assertSame(1, $result['count']);
    }

    public function testExecuteReturningFalseReturnsEmptyResultWithoutTypeError()
    {
        $query = $this->createQueryMock('position', 'asc', null);

        $this->searchAdapter->shouldReceive('setOrderField')
            ->once()
            ->with('position');
        $this->searchAdapter->shouldReceive('setOrderDirection')
            ->once()
            ->with('asc');
        $this->searchAdapter->shouldReceive('addGroupBy')
            ->once()
            ->with('id_product');
        $this->searchAdapter->shouldReceive('execute')
            ->once()
            ->andReturn(false);

        $result = $this->products->getProductByFilters($query);

        $this->assertSame(
            [
                'products' => [],
                'count' => 0,
            ],
            $result
        );
    }

    private function createQueryMock($orderBy, $orderWay, $idCategory)
    {
        $sortOrder = Mockery::mock(SortOrder::class);
        $sortOrder->shouldReceive('toLegacyOrderBy')
            ->once()
            ->with(false)
            ->andReturn($orderBy);
        $sortOrder->shouldReceive('toLegacyOrderWay')
            ->once()
            ->andReturn($orderWay);

        $query = Mockery::mock(ProductSearchQuery::class);
        $query->shouldReceive('getSortOrder')
            ->andReturn($sortOrder);
        $query->shouldReceive('getIdCategory')
            ->andReturn($idCategory);
        $query->shouldReceive('getResultsPerPage')
            ->andReturn(12);
        $query->shouldReceive('getPage')
            ->andReturn(1);

        return $query;
    }
}
