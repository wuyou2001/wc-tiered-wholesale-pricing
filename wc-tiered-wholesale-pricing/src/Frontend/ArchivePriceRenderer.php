<?php

declare(strict_types=1);

namespace WcTieredWholesalePricing\Frontend;

use WcTieredWholesalePricing\Domain\ArchiveDisplayMode;
use WcTieredWholesalePricing\Support\LocaleHelper;
use WcTieredWholesalePricing\Support\PriceFormatter;
use WcTieredWholesalePricing\Support\ProductTierProvider;
use WcTieredWholesalePricing\Support\SettingsRepository;

defined('ABSPATH') || exit;

/**
 * Formats shop/archive loop prices (range or lowest "From" price) without
 * altering single product theme UI unless explicitly configured.
 */
final class ArchivePriceRenderer
{
    public function __construct(
        private readonly ProductTierProvider $provider,
        private readonly PriceFormatter $formatter,
        private readonly SettingsRepository $settings,
    ) {
    }

    public function register(): void
    {
        add_filter('woocommerce_get_price_html', [$this, 'filterPriceHtml'], 20, 2);
    }

    public function filterPriceHtml(string $priceHtml, \WC_Product $product): string
    {
        if (is_admin() && !wp_doing_ajax()) {
            return $priceHtml;
        }

        // Single product page: preserve theme UI unless hide_default_price is explicitly enabled.
        if (is_product() && get_queried_object_id() === $product->get_id()) {
            if ($this->settings->shouldHideDefaultPrice() && !$this->provider->getTiersForProduct($product)->isEmpty()) {
                return '';
            }

            return $priceHtml;
        }

        $displayMode = $this->settings->getArchiveDisplayMode();
        if ($displayMode === ArchiveDisplayMode::NONE) {
            return $priceHtml;
        }

        $bounds = $this->resolveProductBounds($product);
        if ($bounds === null) {
            return $priceHtml;
        }

        $minDisplay = $this->formatter->getDisplayPrice($product, $bounds['min']);
        $maxDisplay = $this->formatter->getDisplayPrice($product, $bounds['max']);

        if ($displayMode === ArchiveDisplayMode::MIN_FROM || abs($maxDisplay - $minDisplay) < 0.0001) {
            if (LocaleHelper::isChineseLocale()) {
                return sprintf(
                    '<span class="wctwp-archive-from">%s %s</span>',
                    wc_price($minDisplay),
                    esc_html__('起', LocaleHelper::TEXT_DOMAIN),
                );
            }

            return sprintf(
                '<span class="wctwp-archive-from">%s %s</span>',
                esc_html__('From', LocaleHelper::TEXT_DOMAIN),
                wc_price($minDisplay),
            );
        }

        return wc_format_price_range($minDisplay, $maxDisplay);
    }

    /**
     * @return array{min: float, max: float}|null
     */
    private function resolveProductBounds(\WC_Product $product): ?array
    {
        if ($product->is_type('variable') && $product instanceof \WC_Product_Variable) {
            $parentTiers = $this->provider->getTiersForProduct($product);
            if ($parentTiers->isEmpty()) {
                return null;
            }

            $baseMin = (float) $product->get_variation_price('min', false);
            $baseMax = (float) $product->get_variation_price('max', false);
            $lowBounds = $parentTiers->getPriceBounds($baseMin);
            $highBounds = $parentTiers->getPriceBounds($baseMax);

            if ($lowBounds === null || $highBounds === null) {
                return null;
            }

            return [
                'min' => min($lowBounds['min'], $highBounds['min']),
                'max' => max($lowBounds['max'], $highBounds['max']),
            ];
        }

        $tiers = $this->provider->getTiersForProduct($product);
        if ($tiers->isEmpty()) {
            return null;
        }

        return $tiers->getPriceBounds($this->provider->getBasePrice($product));
    }
}
