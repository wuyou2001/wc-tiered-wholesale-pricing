<?php

declare(strict_types=1);

namespace WcTieredWholesalePricing\Frontend;

use WcTieredWholesalePricing\Domain\TierCollection;
use WcTieredWholesalePricing\Support\LocaleHelper;
use WcTieredWholesalePricing\Support\PriceFormatter;
use WcTieredWholesalePricing\Support\ProductTierProvider;
use WcTieredWholesalePricing\Support\SettingsRepository;

defined('ABSPATH') || exit;

/**
 * Builds structured attribute groups, swatch thumbnails, stock limits,
 * and per-variation tier data for the multi-variation bulk quantity matrix.
 */
final class BulkMatrixDataBuilder
{
    public function __construct(
        private readonly ProductTierProvider $provider,
        private readonly PriceFormatter $formatter,
        private readonly SettingsRepository $settings,
    ) {
    }

    /**
     * Builds matrix configuration payload for a variable product, or null if unsuitable.
     *
     * @return array<string, mixed>|null
     */
    public function buildForVariableProduct(\WC_Product_Variable $product, TierCollection $parentTiers): ?array
    {
        $variationAttributes = $product->get_variation_attributes();
        if ($variationAttributes === []) {
            return null;
        }

        $variationObjects = $product->get_available_variations('objects');
        if (!is_array($variationObjects) || $variationObjects === []) {
            return null;
        }

        $attrMeta = $this->buildAttributeMeta($product, $variationAttributes);
        $variations = [];
        $parentImageId = (int) $product->get_image_id();
        $isChinese = LocaleHelper::isChineseLocale();
        $unitLabel = $this->provider->getUnitLabel($product);

        foreach ($variationObjects as $variation) {
            if (!$variation instanceof \WC_Product_Variation || !$variation->is_purchasable()) {
                continue;
            }

            $varAttrs = $variation->get_variation_attributes();
            $normalizedAttrs = [];
            foreach ($attrMeta as $meta) {
                $key = $meta['key'];
                $normalizedAttrs[$key] = isset($varAttrs[$key]) ? (string) $varAttrs[$key] : '';
            }

            $varImageId = (int) $variation->get_image_id();
            $thumbUrl = '';
            if ($varImageId > 0 && $varImageId !== $parentImageId) {
                $img = wp_get_attachment_image_url($varImageId, 'thumbnail');
                if (is_string($img)) {
                    $thumbUrl = $img;
                }
            }

            $varTiers = $this->provider->getTiersForProduct($variation);
            if ($varTiers->isEmpty()) {
                $varTiers = $parentTiers;
            }

            $baseRaw = $this->provider->getBasePrice($variation);
            $baseDisplay = $this->formatter->getDisplayPrice($variation, $baseRaw);
            $tierRows = [];
            foreach ($varTiers->all() as $idx => $tier) {
                $rawUnit = $tier->resolveUnitPrice($baseRaw);
                $filtered = (float) apply_filters('wc_tiered_wholesale_pricing_tier_price', $rawUnit, $variation, $tier);
                $formatted = $this->formatter->formatTierPrice($variation, $filtered);
                $tierRows[] = [
                    'min' => $tier->minQty,
                    'max' => $tier->maxQty,
                    'unitPrice' => $formatted['numeric'],
                    'plainPrice' => $formatted['plain'],
                    'label' => $tier->formatRangeLabel($unitLabel, $idx === 0, $idx < $varTiers->count() - 1, $isChinese),
                ];
            }

            $maxQty = null;
            if ($variation->managing_stock() && !$variation->backorders_allowed()) {
                $stock = $variation->get_stock_quantity();
                $maxQty = $stock !== null ? max(0, (int) $stock) : 0;
            }

            $variations[] = [
                'id' => $variation->get_id(),
                'attributes' => $normalizedAttrs,
                'thumb' => $thumbUrl,
                'basePrice' => $baseDisplay,
                'inStock' => $variation->is_in_stock(),
                'maxQty' => $maxQty,
                'tiers' => $tierRows,
            ];
        }

        if ($variations === []) {
            return null;
        }

        return $this->finalizePayload(
            $product,
            'variable',
            $attrMeta,
            $variations,
            false,
        );
    }

    /**
     * Builds matrix configuration payload for a simple product, using its WC product attributes
     * when present or enabling frontend DOM option discovery for custom theme selectors.
     *
     * @return array<string, mixed>|null
     */
    public function buildForSimpleProduct(\WC_Product $product, TierCollection $tiers): ?array
    {
        if (!$product->is_purchasable()) {
            return null;
        }

        $attrMeta = $this->buildSimpleAttributeMeta($product);
        $baseRaw = $this->provider->getBasePrice($product);
        $baseDisplay = $this->formatter->getDisplayPrice($product, $baseRaw);
        $isChinese = LocaleHelper::isChineseLocale();
        $unitLabel = $this->provider->getUnitLabel($product);

        $tierRows = [];
        foreach ($tiers->all() as $idx => $tier) {
            $rawUnit = $tier->resolveUnitPrice($baseRaw);
            $filtered = (float) apply_filters('wc_tiered_wholesale_pricing_tier_price', $rawUnit, $product, $tier);
            $formatted = $this->formatter->formatTierPrice($product, $filtered);
            $tierRows[] = [
                'min' => $tier->minQty,
                'max' => $tier->maxQty,
                'unitPrice' => $formatted['numeric'],
                'plainPrice' => $formatted['plain'],
                'label' => $tier->formatRangeLabel($unitLabel, $idx === 0, $idx < $tiers->count() - 1, $isChinese),
            ];
        }

        $maxQty = null;
        if ($product->managing_stock() && !$product->backorders_allowed()) {
            $stock = $product->get_stock_quantity();
            $maxQty = $stock !== null ? max(0, (int) $stock) : 0;
        }

        $variations = [];
        $simpleDomScan = false;

        if ($attrMeta !== []) {
            $combinations = $this->buildAttributeCombinations($attrMeta, 120);
            foreach ($combinations as $idx => $combo) {
                $variations[] = [
                    'id' => 'simple_' . $idx,
                    'variationId' => 0,
                    'attributes' => $combo['attributes'],
                    'displayAttributes' => $combo['displayAttributes'],
                    'thumb' => '',
                    'basePrice' => $baseDisplay,
                    'inStock' => $product->is_in_stock(),
                    'maxQty' => $maxQty,
                    'tiers' => $tierRows,
                ];
            }
        } else {
            // Allow frontend JS to discover theme-rendered options (or fall back to single-SKU row).
            $simpleDomScan = true;
            $variations[] = [
                'id' => 'simple_0',
                'variationId' => 0,
                'attributes' => [],
                'displayAttributes' => [],
                'thumb' => '',
                'basePrice' => $baseDisplay,
                'inStock' => $product->is_in_stock(),
                'maxQty' => $maxQty,
                'tiers' => $tierRows,
            ];
        }

        return $this->finalizePayload(
            $product,
            'simple',
            $attrMeta,
            $variations,
            $simpleDomScan,
        );
    }

    /**
     * @param list<array{key: string, name: string, label: string, options: list<array{slug: string, label: string, thumb: string}>}> $attrMeta
     * @param list<array<string, mixed>> $variations
     * @return array<string, mixed>
     */
    private function finalizePayload(
        \WC_Product $product,
        string $productType,
        array $attrMeta,
        array $variations,
        bool $simpleDomScan,
    ): array {
        $primaryIndex = $this->pickPrimaryAttributeIndex($attrMeta, $variations);
        $primaryAttr = count($attrMeta) >= 2 ? $attrMeta[$primaryIndex] : null;
        $secondaryAttrs = [];
        foreach ($attrMeta as $idx => $meta) {
            if ($primaryAttr === null || $idx !== $primaryIndex) {
                $secondaryAttrs[] = $meta;
            }
        }

        if ($primaryAttr !== null) {
            $primaryKey = $primaryAttr['key'];
            foreach ($primaryAttr['options'] as &$opt) {
                $optSlug = $opt['slug'];
                $opt['thumb'] = '';
                foreach ($variations as $v) {
                    if (($v['attributes'][$primaryKey] ?? '') === $optSlug && $v['thumb'] !== '') {
                        $opt['thumb'] = $v['thumb'];
                        break;
                    }
                }
            }
            unset($opt);
        }

        $decimals = function_exists('wc_get_price_decimals') ? wc_get_price_decimals() : 2;
        $decSep = function_exists('wc_get_price_decimal_separator') ? wc_get_price_decimal_separator() : '.';
        $thousandSep = function_exists('wc_get_price_thousand_separator') ? wc_get_price_thousand_separator() : ',';
        $symbol = function_exists('get_woocommerce_currency_symbol')
            ? html_entity_decode(get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8')
            : '$';
        $currencyPos = (string) get_option('woocommerce_currency_pos', 'left');

        return [
            'productId' => $product->get_id(),
            'productType' => $productType,
            'simpleDomScan' => $simpleDomScan,
            'productTitle' => $product->get_name(),
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('wctwp_batch_add'),
            'cartUrl' => function_exists('wc_get_cart_url') ? wc_get_cart_url() : '',
            'primaryAttr' => $primaryAttr,
            'secondaryAttrs' => $secondaryAttrs,
            'variations' => $variations,
            'currency' => [
                'symbol' => $symbol,
                'decimals' => $decimals,
                'decimalSep' => $decSep,
                'thousandSep' => $thousandSep,
                'position' => $currencyPos,
                'stripZeros' => $this->settings->shouldStripTrailingZeros(),
            ],
            'i18n' => [
                'modalTitle' => __('Select Options & Quantities', LocaleHelper::TEXT_DOMAIN),
                'triggerBtn' => __('Select Variations & Bulk Add', LocaleHelper::TEXT_DOMAIN),
                'selectedTotal' => __('Selected:', LocaleHelper::TEXT_DOMAIN),
                'totalLabel' => __('Total:', LocaleHelper::TEXT_DOMAIN),
                'addToCart' => __('Add Selected to Cart', LocaleHelper::TEXT_DOMAIN),
                'adding' => __('Adding...', LocaleHelper::TEXT_DOMAIN),
                'addedSuccess' => __('Added %d item(s) to cart.', LocaleHelper::TEXT_DOMAIN),
                'viewCart' => __('View Cart', LocaleHelper::TEXT_DOMAIN),
                'selectAtLeastOne' => __('Please enter a quantity for at least one option.', LocaleHelper::TEXT_DOMAIN),
                'moqRemaining' => __('Add %d more to meet MOQ', LocaleHelper::TEXT_DOMAIN),
                'outOfStock' => __('Out of stock', LocaleHelper::TEXT_DOMAIN),
                'optionsHeader' => __('Options', LocaleHelper::TEXT_DOMAIN),
                'networkError' => __('Request failed. Please try again.', LocaleHelper::TEXT_DOMAIN),
            ],
        ];
    }

    /**
     * Extracts visible attributes configured on a simple product.
     *
     * @return list<array{key: string, name: string, label: string, options: list<array{slug: string, label: string, thumb: string}>}>
     */
    private function buildSimpleAttributeMeta(\WC_Product $product): array
    {
        $attributes = $product->get_attributes();
        if (!is_array($attributes) || $attributes === []) {
            return [];
        }

        $result = [];
        foreach ($attributes as $attr) {
            if (!$attr instanceof \WC_Product_Attribute || !$attr->get_visible()) {
                continue;
            }

            $attrName = $attr->get_name();
            $key = 'attribute_' . sanitize_title($attrName);
            $label = function_exists('wc_attribute_label')
                ? (string) wc_attribute_label($attrName, $product)
                : $attrName;

            $optionList = [];
            if ($attr->is_taxonomy()) {
                $terms = wc_get_product_terms($product->get_id(), $attrName, ['fields' => 'all']);
                if (is_array($terms)) {
                    foreach ($terms as $term) {
                        if ($term instanceof \WP_Term) {
                            $optionList[] = [
                                'slug' => $term->slug,
                                'label' => $term->name,
                                'thumb' => '',
                            ];
                        }
                    }
                }
            } else {
                foreach ($attr->get_options() as $optVal) {
                    $valStr = trim((string) $optVal);
                    if ($valStr !== '') {
                        $optionList[] = [
                            'slug' => sanitize_title($valStr),
                            'label' => $valStr,
                            'thumb' => '',
                        ];
                    }
                }
            }

            if ($optionList !== []) {
                $result[] = [
                    'key' => $key,
                    'name' => $attrName,
                    'label' => $label,
                    'options' => $optionList,
                ];
            }
        }

        return $result;
    }

    /**
     * Generates Cartesian combinations for simple product attributes, capped to prevent bloat.
     *
     * @param list<array{key: string, name: string, label: string, options: list<array{slug: string, label: string, thumb: string}>}> $attrMeta
     * @return list<array{attributes: array<string, string>, displayAttributes: array<string, string>}>
     */
    private function buildAttributeCombinations(array $attrMeta, int $limit): array
    {
        $combos = [['attributes' => [], 'displayAttributes' => []]];

        foreach ($attrMeta as $meta) {
            $next = [];
            foreach ($combos as $existing) {
                foreach ($meta['options'] as $opt) {
                    $attrs = $existing['attributes'];
                    $attrs[$meta['key']] = $opt['slug'];
                    $display = $existing['displayAttributes'];
                    $display[$meta['label']] = $opt['label'];
                    $next[] = [
                        'attributes' => $attrs,
                        'displayAttributes' => $display,
                    ];
                    if (count($next) >= $limit) {
                        break 2;
                    }
                }
            }
            $combos = $next;
        }

        return $combos;
    }

    /**
     * @param array<string, array<int, string>> $variationAttributes
     * @return list<array{key: string, name: string, label: string, options: list<array{slug: string, label: string, thumb: string}>}>
     */
    private function buildAttributeMeta(\WC_Product_Variable $product, array $variationAttributes): array
    {
        $result = [];

        foreach ($variationAttributes as $attrName => $options) {
            $attrNameStr = (string) $attrName;
            $key = 'attribute_' . sanitize_title($attrNameStr);
            $label = function_exists('wc_attribute_label')
                ? (string) wc_attribute_label($attrNameStr, $product)
                : $attrNameStr;

            $optionList = [];
            $isTaxonomy = taxonomy_exists($attrNameStr);

            if ($isTaxonomy) {
                $terms = wc_get_product_terms($product->get_id(), $attrNameStr, ['fields' => 'all']);
                if (is_array($terms)) {
                    foreach ($terms as $term) {
                        if ($term instanceof \WP_Term && in_array($term->slug, $options, true)) {
                            $optionList[] = [
                                'slug' => $term->slug,
                                'label' => $term->name,
                                'thumb' => '',
                            ];
                        }
                    }
                }
            }

            if ($optionList === [] && is_array($options)) {
                foreach ($options as $optVal) {
                    $valStr = (string) $optVal;
                    $optLabel = $valStr;
                    if ($isTaxonomy) {
                        $term = get_term_by('slug', $valStr, $attrNameStr);
                        if ($term instanceof \WP_Term) {
                            $optLabel = $term->name;
                        }
                    }
                    $optionList[] = [
                        'slug' => $valStr,
                        'label' => $optLabel,
                        'thumb' => '',
                    ];
                }
            }

            if ($optionList !== []) {
                $result[] = [
                    'key' => $key,
                    'name' => $attrNameStr,
                    'label' => $label,
                    'options' => $optionList,
                ];
            }
        }

        return $result;
    }

    /**
     * Prefers the attribute whose options have distinct variation thumbnails (e.g. Color).
     *
     * @param list<array{key: string, name: string, label: string, options: list<array{slug: string, label: string, thumb: string}>}> $attrMeta
     * @param list<array{attributes: array<string, string>, thumb: string}> $variations
     */
    private function pickPrimaryAttributeIndex(array $attrMeta, array $variations): int
    {
        if (count($attrMeta) <= 1) {
            return 0;
        }

        foreach ($attrMeta as $idx => $meta) {
            $key = $meta['key'];
            $thumbsByOption = [];
            foreach ($variations as $v) {
                $opt = $v['attributes'][$key] ?? '';
                if ($opt !== '' && $v['thumb'] !== '') {
                    $thumbsByOption[$opt] = $v['thumb'];
                }
            }
            if (count(array_unique(array_values($thumbsByOption))) >= 2) {
                return $idx;
            }
        }

        return 0;
    }
}
