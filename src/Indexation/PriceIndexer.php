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

namespace PrestaShop\Module\FacetedSearch\Indexation;

use Address;
use Configuration;
use Db;
use Product;
use TaxManagerFactory;

class PriceIndexer
{
    /**
     * @var bool|null
     */
    private static $hasPricingHooks;

    /**
     * @var array
     */
    private static $countriesByTaxRate = [];

    /**
     * @var array
     */
    private static $countriesByShop = [];

    /**
     * @var array
     */
    private static $groupsByShop = [];

    /**
     * @var array
     */
    private static $currenciesByShop = [];

    /**
     * Index product prices using the smallest country and group matrix required by each shop and currency.
     *
     * @param int $idProduct
     * @param bool $smart Delete existing rows before reindexing
     */
    public function indexProductPrices($idProduct, $smart = true)
    {
        // Clear all shop rows together so products removed from a shop lose their prices there.
        if ($smart) {
            Db::getInstance()->execute('DELETE FROM `' . _DB_PREFIX_ . 'layered_price_index` WHERE id_product = ' . (int) $idProduct);
        }

        // Index only shops where the product is active and visible in the catalog.
        $shops = Db::getInstance()->executeS(
            'SELECT ps.id_shop, ps.id_tax_rules_group
            FROM `' . _DB_PREFIX_ . 'product_shop` ps
            INNER JOIN `' . _DB_PREFIX_ . 'shop` s ON (s.id_shop = ps.id_shop AND s.deleted = 0)
            WHERE ps.id_product = ' . (int) $idProduct . ' AND ps.active = 1 AND ps.visibility IN (\'both\', \'catalog\')'
        ) ?: [];

        // Load and cache the dimensions available in each shop.
        foreach ($shops as $shop) {
            $idShop = (int) $shop['id_shop'];
            $countries = $this->getCountriesByShop($idShop);
            $groups = $this->getGroupsByShop($idShop);
            $currencies = $this->getCurrenciesByShop($idShop);
            if (empty($countries) || empty($groups) || empty($currencies)) {
                continue;
            }

            // Global and product-specific prices can introduce quantity thresholds and country exceptions.
            $specificPrices = Db::getInstance()->executeS(
                'SELECT DISTINCT from_quantity, id_country
                FROM `' . _DB_PREFIX_ . 'specific_price`
                WHERE id_product IN (0, ' . (int) $idProduct . ') AND id_shop IN (0, ' . $idShop . ')'
            ) ?: [];
            $quantities = array_unique(array_map('intval', array_column($specificPrices, 'from_quantity')));

            // Country-specific prices and custom pricing hooks can distinguish countries with identical taxes.
            if (!$this->hasPricingHooks() && !array_filter(array_column($specificPrices, 'id_country'))) {
                $countries = $this->getCountriesByTaxRate($idShop, (int) $shop['id_tax_rules_group'], $countries);
            }

            // Build and compact a separate country/group matrix for each converted currency.
            $useTax = (bool) Configuration::get('PS_LAYERED_FILTER_PRICE_USETAX', null, null, $idShop);
            $values = [];
            foreach ($currencies as $currency) {
                $prices = $this->getPriceMatrix($idProduct, $idShop, (int) $currency['id_currency'], $countries, $groups, $quantities, $useTax);

                // Convert the matrix into rows using zero for every dimension that does not change the calculated range.
                foreach ($this->compactPriceMatrix($prices) as $indexedPrice) {
                    $values[] = '(' . (int) $idProduct . ', '
                        . (int) $currency['id_currency'] . ', '
                        . (int) $idShop . ', '
                        . (float) $indexedPrice['price_min'] . ', '
                        . (float) $indexedPrice['price_max'] . ', '
                        . (int) $indexedPrice['id_country'] . ', '
                        . (int) $indexedPrice['id_group'] . ')';
                }
            }

            // Insert all compacted prices for the shop in one query.
            if (!empty($values)) {
                Db::getInstance()->execute(
                    'INSERT INTO `' . _DB_PREFIX_ . 'layered_price_index` (id_product, id_currency, id_shop, price_min, price_max, id_country, id_group)
                     VALUES ' . implode(',', $values) . '
                     ON DUPLICATE KEY UPDATE id_product = id_product'
                );
            }
        }
    }

    /**
     * Modules can change prices by country or group independently of the catalog rules.
     *
     * @return bool
     */
    private function hasPricingHooks()
    {
        // Check all shops because a single indexing run can cover several shop contexts.
        if (self::$hasPricingHooks === null) {
            self::$hasPricingHooks = (bool) Db::getInstance()->getValue(
                'SELECT 1 FROM `' . _DB_PREFIX_ . 'hook_module` hm
                INNER JOIN `' . _DB_PREFIX_ . 'hook` h ON h.id_hook = hm.id_hook
                WHERE h.name IN (\'actionProductPriceCalculation\', \'taxManager\')'
            );
        }

        return self::$hasPricingHooks;
    }

    /**
     * Return active countries associated with a shop, keyed by their representative country.
     *
     * @param int $idShop
     *
     * @return array
     */
    private function getCountriesByShop($idShop)
    {
        if (!isset(self::$countriesByShop[$idShop])) {
            // Load only active countries explicitly associated with the indexed shop.
            $countries = Db::getInstance()->executeS(
                'SELECT c.id_country
                FROM `' . _DB_PREFIX_ . 'country` c
                INNER JOIN `' . _DB_PREFIX_ . 'country_shop` cs ON (cs.id_country = c.id_country)
                WHERE c.active = 1 AND cs.id_shop = ' . (int) $idShop
            ) ?: [];

            // Each country represents itself when prices can vary independently of taxes.
            self::$countriesByShop[$idShop] = [];
            foreach ($countries as $country) {
                $idCountry = (int) $country['id_country'];
                self::$countriesByShop[$idShop][$idCountry] = [$idCountry];
            }
        }

        return self::$countriesByShop[$idShop];
    }

    /**
     * Group countries by the product and ecotax rates used by the core price calculator.
     *
     * @param int $idShop
     * @param int $idTaxRulesGroup
     * @param array $countries
     *
     * @return array
     */
    private function getCountriesByTaxRate($idShop, $idTaxRulesGroup, array $countries)
    {
        // Products with the same tax rules share the country mapping across currencies and groups.
        if (isset(self::$countriesByTaxRate[$idShop][$idTaxRulesGroup])) {
            return self::$countriesByTaxRate[$idShop][$idTaxRulesGroup];
        }

        // Use the same state and postcode as priceCalculation, including for tax-inclusive fixed discounts.
        $idEcotaxGroup = (int) Configuration::get('PS_ECOTAX_TAX_RULES_GROUP_ID');
        $representatives = [];
        $groupedCountries = [];
        foreach (array_keys($countries) as $idCountry) {
            $address = new Address();
            $address->id_country = $idCountry;
            $address->id_state = 0;
            $address->postcode = '';
            $productRate = TaxManagerFactory::getManager($address, $idTaxRulesGroup)->getTaxCalculator()->getTotalRate();
            $ecotaxRate = TaxManagerFactory::getManager($address, $idEcotaxGroup)->getTaxCalculator()->getTotalRate();

            // The first country with a given pair of rates supplies the range for all matching countries.
            $key = $productRate . ':' . $ecotaxRate;
            if (!isset($representatives[$key])) {
                $representatives[$key] = $idCountry;
            }
            $groupedCountries[$representatives[$key]][] = $idCountry;
        }

        self::$countriesByTaxRate[$idShop][$idTaxRulesGroup] = $groupedCountries;

        return $groupedCountries;
    }

    /**
     * Return customer groups associated with a shop.
     *
     * @param int $idShop
     *
     * @return array
     */
    private function getGroupsByShop($idShop)
    {
        if (!isset(self::$groupsByShop[$idShop])) {
            // Load every group explicitly associated with the indexed shop because groups have no active flag.
            $groups = Db::getInstance()->executeS(
                'SELECT g.id_group, g.reduction, g.price_display_method
                FROM `' . _DB_PREFIX_ . 'group` g
                INNER JOIN `' . _DB_PREFIX_ . 'group_shop` gs ON (gs.id_group = g.id_group)
                WHERE gs.id_shop = ' . (int) $idShop
            ) ?: [];

            // One representative group is sufficient when every group yields the same range.
            if (count($groups) > 1 && !$this->hasGroupSpecificPricing($idShop, $groups)) {
                $groups = [reset($groups)];
            }

            self::$groupsByShop[$idShop] = $groups;
        }

        return self::$groupsByShop[$idShop];
    }

    /**
     * Check whether customer groups can affect prices in this shop.
     *
     * @param int $idShop
     * @param array $groups
     *
     * @return bool
     */
    private function hasGroupSpecificPricing($idShop, array $groups)
    {
        // Group discounts and mixed tax display methods require separate calculations.
        foreach ($groups as $group) {
            if ((float) $group['reduction'] != 0 || $group['price_display_method'] != $groups[0]['price_display_method']) {
                return true;
            }
        }

        // Category discounts apply to groups across shops.
        if ($this->hasPricingHooks() || Db::getInstance()->getValue('SELECT 1 FROM `' . _DB_PREFIX_ . 'group_reduction`')) {
            return true;
        }

        // Include group prices defined for this shop or for all shops.
        return (bool) Db::getInstance()->getValue(
            'SELECT 1 FROM `' . _DB_PREFIX_ . 'specific_price`
            WHERE id_group != 0 AND id_shop IN (0, ' . (int) $idShop . ')'
        );
    }

    /**
     * Return active, non-deleted currencies associated with a shop.
     *
     * @param int $idShop
     *
     * @return array
     */
    private function getCurrenciesByShop($idShop)
    {
        if (!isset(self::$currenciesByShop[$idShop])) {
            // Load only active, non-deleted currencies explicitly associated with the indexed shop.
            self::$currenciesByShop[$idShop] = Db::getInstance()->executeS(
                'SELECT c.id_currency
                FROM `' . _DB_PREFIX_ . 'currency` c
                INNER JOIN `' . _DB_PREFIX_ . 'currency_shop` cs ON (cs.id_currency = c.id_currency)
                WHERE c.active = 1 AND c.deleted = 0 AND cs.id_shop = ' . (int) $idShop
            ) ?: [];
        }

        return self::$currenciesByShop[$idShop];
    }

    /**
     * Calculate the final price range for every country and group in one shop currency.
     *
     * @param int $idProduct
     * @param int $idShop
     * @param int $idCurrency
     * @param array $countries
     * @param array $groups
     * @param array $specificPriceQuantities
     * @param bool $useTax
     *
     * @return array
     */
    private function getPriceMatrix($idProduct, $idShop, $idCurrency, array $countries, array $groups, array $specificPriceQuantities, $useTax)
    {
        $prices = [];

        // Calculate the range once per representative country using each group's tax display setting.
        foreach ($countries as $idCountry => $countryIds) {
            $ranges = [];
            foreach ($groups as $group) {
                $idGroup = (int) $group['id_group'];
                $includeTax = $useTax && (int) $group['price_display_method'] === PS_TAX_INC;
                $ranges[$idGroup] = $this->calculatePriceRange($idProduct, $idShop, $idCurrency, $idCountry, $idGroup, $specificPriceQuantities, $includeTax);
            }

            // Expand matching countries before detecting which dimensions affect the indexed prices.
            foreach ($countryIds as $countryId) {
                $prices[$countryId] = $ranges;
            }
        }

        return $prices;
    }

    /**
     * Calculate minimum and maximum converted prices for one country and group.
     *
     * @param int $idProduct
     * @param int $idShop
     * @param int $idCurrency
     * @param int $idCountry
     * @param int $idGroup
     * @param array $quantities
     * @param bool $useTax
     *
     * @return array
     */
    private function calculatePriceRange($idProduct, $idShop, $idCurrency, $idCountry, $idGroup, array $quantities, $useTax)
    {
        // Calculate the regular price without a specific-price reduction while retaining configured taxes, group reductions and hooks.
        $specificPriceOutput = null;
        $price = Product::priceCalculation(
            $idShop,
            $idProduct,
            null,
            $idCountry,
            0,
            '',
            $idCurrency,
            $idGroup,
            0,
            $useTax,
            6,
            false,
            false,
            true,
            $specificPriceOutput,
            true
        );
        $minPrice = $price;
        $maxPrice = $price;

        // Calculate every specific-price quantity candidate for the same country and group.
        foreach ($quantities as $quantity) {
            $price = Product::priceCalculation(
                $idShop,
                $idProduct,
                null,
                $idCountry,
                0,
                '',
                $idCurrency,
                $idGroup,
                $quantity,
                $useTax,
                6,
                false,
                true,
                true,
                $specificPriceOutput,
                true
            );

            if ($price > $maxPrice) {
                $maxPrice = $price;
            }

            if ($price == 0) {
                continue;
            }

            if ($price < $minPrice) {
                $minPrice = $price;
            }
        }

        return [
            'price_min' => (float) $minPrice,
            'price_max' => (float) $maxPrice,
        ];
    }

    /**
     * Replace country and group identifiers with zero when their values do not affect the price range.
     *
     * @param array $prices
     *
     * @return array
     */
    private function compactPriceMatrix(array $prices)
    {
        $firstCountryId = key($prices);
        $firstGroupId = key($prices[$firstCountryId]);
        $dependsOnCountry = false;
        $dependsOnGroup = false;

        // Compare each country with the first country while keeping the group fixed.
        foreach ($prices as $idCountry => $groupPrices) {
            foreach ($groupPrices as $idGroup => $price) {
                if ($price['price_min'] != $prices[$firstCountryId][$idGroup]['price_min'] || $price['price_max'] != $prices[$firstCountryId][$idGroup]['price_max']) {
                    $dependsOnCountry = true;
                }

                if ($price['price_min'] != $groupPrices[$firstGroupId]['price_min'] || $price['price_max'] != $groupPrices[$firstGroupId]['price_max']) {
                    $dependsOnGroup = true;
                }
            }
        }

        // Store one representative value for every dimension that does not affect the calculated range.
        $indexedPrices = [];
        foreach ($prices as $idCountry => $groupPrices) {
            foreach ($groupPrices as $idGroup => $price) {
                $indexCountryId = $dependsOnCountry ? $idCountry : 0;
                $indexGroupId = $dependsOnGroup ? $idGroup : 0;
                $indexedPrices[$indexCountryId . '-' . $indexGroupId] = [
                    'id_country' => $indexCountryId,
                    'id_group' => $indexGroupId,
                    'price_min' => $price['price_min'],
                    'price_max' => $price['price_max'],
                ];
            }
        }

        return array_values($indexedPrices);
    }
}
