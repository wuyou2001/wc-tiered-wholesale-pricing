<?php

declare(strict_types=1);

namespace WcTieredWholesalePricing\Support;

use WcTieredWholesalePricing\Domain\MatrixDisplayMode;
use WcTieredWholesalePricing\Domain\PricingMode;
use WcTieredWholesalePricing\Domain\TierCollection;
use WcTieredWholesalePricing\Domain\VariableCalcMode;

defined('ABSPATH') || exit;

/**
 * Reads and persists per-product and per-variation tiered pricing metadata.
 */
final class ProductTierProvider
{
    public const META_ENABLED = '_wctwp_enabled';
    public const META_PRICING_MODE = '_wctwp_pricing_mode';
    public const META_CALC_MODE = '_wctwp_calc_mode';
    public const META_MATRIX_MODE = '_wctwp_matrix_mode';
    public const META_UNIT_LABEL = '_wctwp_unit_label';
    public const META_TIERS_JSON = '_wctwp_tiers';
    public const META_VAR_OVERRIDE = '_wctwp_var_override';

    public function __construct(
        private readonly SettingsRepository $settings,
    ) {
    }

    /**
     * Checks whether tiered pricing is enabled on the given product or its parent.
     */
    public function isEnabledForProduct(\WC_Product $product): bool
    {
        if ($product->is_type('variation')) {
            $override = (string) $product->get_meta(self::META_VAR_OVERRIDE, true);
            if ($override === 'yes') {
                return true;
            }

            $parent = wc_get_product($product->get_parent_id());
            return $parent instanceof \WC_Product && $this->isEnabledForProduct($parent);
        }

        return (string) $product->get_meta(self::META_ENABLED, true) === 'yes';
    }

    /**
     * Resolves the effective TierCollection for a product or variation.
     */
    public function getTiersForProduct(\WC_Product $product): TierCollection
    {
        if ($product->is_type('variation')) {
            $override = (string) $product->get_meta(self::META_VAR_OVERRIDE, true);
            if ($override === 'yes') {
                $varMode = PricingMode::fromString((string) $product->get_meta(self::META_PRICING_MODE, true));
                $varTiers = TierCollection::fromJson((string) $product->get_meta(self::META_TIERS_JSON, true), $varMode);
                if (!$varTiers->isEmpty()) {
                    return $varTiers;
                }
            }

            $parent = wc_get_product($product->get_parent_id());
            if ($parent instanceof \WC_Product) {
                return $this->getTiersForProduct($parent);
            }

            return TierCollection::empty();
        }

        if (!$this->isEnabledForProduct($product)) {
            return TierCollection::empty();
        }

        $mode = PricingMode::fromString((string) $product->get_meta(self::META_PRICING_MODE, true));
        $json = (string) $product->get_meta(self::META_TIERS_JSON, true);

        return TierCollection::fromJson($json, $mode);
    }

    /**
     * Resolves the active calculation mode (Combined vs Per-SKU) for a product.
     */
    public function getVariableCalcMode(\WC_Product $product): VariableCalcMode
    {
        $target = $product;
        if ($product->is_type('variation')) {
            $parent = wc_get_product($product->get_parent_id());
            if ($parent instanceof \WC_Product) {
                $target = $parent;
            }
        }

        $raw = (string) $target->get_meta(self::META_CALC_MODE, true);
        $productMode = VariableCalcMode::fromProductString($raw);

        if ($productMode === VariableCalcMode::INHERIT) {
            return $this->settings->getVariableCalcMode();
        }

        return $productMode;
    }

    /**
     * Resolves the effective multi-variation matrix display mode for a variable product.
     */
    public function getMatrixDisplayMode(\WC_Product $product): MatrixDisplayMode
    {
        $target = $product;
        if ($product->is_type('variation')) {
            $parent = wc_get_product($product->get_parent_id());
            if ($parent instanceof \WC_Product) {
                $target = $parent;
            }
        }

        $raw = (string) $target->get_meta(self::META_MATRIX_MODE, true);
        $productMode = MatrixDisplayMode::fromProductString($raw);

        if ($productMode === MatrixDisplayMode::INHERIT) {
            return $this->settings->getMatrixDisplayMode();
        }

        return $productMode;
    }

    /**
     * Resolves the pricing mode configured on the product (or parent).
     */
    public function getPricingMode(\WC_Product $product): PricingMode
    {
        if ($product->is_type('variation')) {
            $override = (string) $product->get_meta(self::META_VAR_OVERRIDE, true);
            if ($override === 'yes') {
                return PricingMode::fromString((string) $product->get_meta(self::META_PRICING_MODE, true));
            }
            $parent = wc_get_product($product->get_parent_id());
            if ($parent instanceof \WC_Product) {
                return $this->getPricingMode($parent);
            }
        }

        return PricingMode::fromString((string) $product->get_meta(self::META_PRICING_MODE, true));
    }

    /**
     * Resolves the unit label for a product, falling back to global/locale default.
     */
    public function getUnitLabel(\WC_Product $product): string
    {
        $target = $product;
        if ($product->is_type('variation')) {
            $parent = wc_get_product($product->get_parent_id());
            if ($parent instanceof \WC_Product) {
                $target = $parent;
            }
        }

        $unit = trim((string) $target->get_meta(self::META_UNIT_LABEL, true));

        return $unit !== '' ? $unit : $this->settings->getDefaultUnitLabel();
    }

    /**
     * Resolves a product's un-overridden numeric base price for percentage tiers.
     */
    public function getBasePrice(\WC_Product $product): float
    {
        $raw = $product->get_price('edit');
        if (!is_numeric($raw) || (float) $raw <= 0.0) {
            $raw = $product->get_regular_price('edit');
        }

        return is_numeric($raw) ? max(0.0, (float) $raw) : 0.0;
    }
}
