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

namespace PrestaShop\Module\FacetedSearch\Tests\Indexation;

use Mockery;
use Mockery\Adapter\Phpunit\MockeryTestCase;
use PrestaShop\Module\FacetedSearch\Indexation\PriceIndexer;
use Product;
use ReflectionMethod;

class PriceIndexerTest extends MockeryTestCase
{
    /**
     * @dataProvider priceMatrices
     */
    public function testCompactPriceMatrix(array $prices, array $expected)
    {
        // Compare complete rows so each country and group resolves to exactly one price range.
        $compact = new ReflectionMethod(PriceIndexer::class, 'compactPriceMatrix');
        $compact->setAccessible(true);
        $this->assertSame($expected, $compact->invoke(new PriceIndexer(), $prices));
    }

    /**
     * Cover independent changes in the minimum and maximum of a price range.
     *
     * @return array
     */
    public function priceMatrices()
    {
        // Vary one bound at a time to isolate each dependency.
        $base = ['price_min' => 10.0, 'price_max' => 20.0];
        $discount = ['price_min' => 8.0, 'price_max' => 20.0];
        $tax = ['price_min' => 10.0, 'price_max' => 24.0];

        // Zero identifies a range shared by all countries or all groups.
        return [
            'neither' => [
                [3 => [5 => $base, 6 => $base], 4 => [5 => $base, 6 => $base]],
                [
                    ['id_country' => 0, 'id_group' => 0] + $base,
                ],
            ],
            'country only' => [
                [3 => [5 => $base, 6 => $base], 4 => [5 => $tax, 6 => $tax]],
                [
                    ['id_country' => 3, 'id_group' => 0] + $base,
                    ['id_country' => 4, 'id_group' => 0] + $tax,
                ],
            ],
            'group only' => [
                [3 => [5 => $base, 6 => $discount], 4 => [5 => $base, 6 => $discount]],
                [
                    ['id_country' => 0, 'id_group' => 5] + $base,
                    ['id_country' => 0, 'id_group' => 6] + $discount,
                ],
            ],
            'both dimensions differ only in the last cell' => [
                [3 => [5 => $base, 6 => $base], 4 => [5 => $base, 6 => $discount]],
                [
                    ['id_country' => 3, 'id_group' => 5] + $base,
                    ['id_country' => 3, 'id_group' => 6] + $base,
                    ['id_country' => 4, 'id_group' => 5] + $base,
                    ['id_country' => 4, 'id_group' => 6] + $discount,
                ],
            ],
        ];
    }

    /**
     * Each group uses its own tax basis when countries share a tax rate.
     */
    public function testMixedTaxDisplayMethods()
    {
        // A difference in display methods alone requires separate groups.
        $groups = [
            ['id_group' => 5, 'price_display_method' => '0', 'reduction' => '0.00'],
            ['id_group' => 6, 'price_display_method' => '1', 'reduction' => '0.00'],
        ];
        $indexer = new PriceIndexer();
        $hasGroupPricing = new ReflectionMethod(PriceIndexer::class, 'hasGroupSpecificPricing');
        $hasGroupPricing->setAccessible(true);
        $this->assertTrue($hasGroupPricing->invoke($indexer, 1, $groups));

        // Only the representative country needs a calculation for each group.
        $product = Mockery::namedMock(Product::class);
        $product->shouldReceive('priceCalculation')->twice()->andReturnUsing(function ($shop, $product, $attribute, $country, $state, $postcode, $currency, $group, $quantity, $useTax) {
            $this->assertSame(3, $country);

            return $useTax ? 12.0 : 10.0;
        });

        // Both countries share the ranges, including the tax-exclusive price for group 6.
        $matrix = new ReflectionMethod(PriceIndexer::class, 'getPriceMatrix');
        $matrix->setAccessible(true);
        $ranges = [
            5 => ['price_min' => 12.0, 'price_max' => 12.0],
            6 => ['price_min' => 10.0, 'price_max' => 10.0],
        ];
        $this->assertSame([3 => $ranges, 4 => $ranges], $matrix->invoke($indexer, 1, 1, 1, [3 => [3, 4]], $groups, [], true));
    }
}
