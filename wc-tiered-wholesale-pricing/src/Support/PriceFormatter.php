<?php

declare(strict_types=1);

namespace WcTieredWholesalePricing\Support;

defined('ABSPATH') || exit;

/**
 * Splits WooCommerce currency-formatted prices into structured typography parts
 * (currency symbol, integer part, fractional part, position) for the tier bar.
 */
final class PriceFormatter
{
    public function __construct(
        private readonly SettingsRepository $settings,
    ) {
    }

    /**
     * Converts a raw tier price to store display price (respecting WC tax settings)
     * and returns formatted display components.
     *
     * @return array{
     *   numeric: float,
     *   symbol: string,
     *   integer: string,
     *   decimal: string,
     *   decimal_sep: string,
     *   position: string,
     *   plain: string
     * }
     */
    public function formatTierPrice(\WC_Product $product, float $unitPrice): array
    {
        $displayPrice = $this->getDisplayPrice($product, $unitPrice);

        return $this->formatNumeric($displayPrice);
    }

    public function getDisplayPrice(\WC_Product $product, float $unitPrice): float
    {
        if (function_exists('wc_get_price_to_display')) {
            $displayed = wc_get_price_to_display($product, ['price' => $unitPrice]);

            return max(0.0, (float) $displayed);
        }

        return max(0.0, $unitPrice);
    }

    /**
     * Formats an already tax-adjusted numeric price into split visual parts.
     *
     * @return array{
     *   numeric: float,
     *   symbol: string,
     *   integer: string,
     *   decimal: string,
     *   decimal_sep: string,
     *   position: string,
     *   plain: string
     * }
     */
    public function formatNumeric(float $amount): array
    {
        $decimals = function_exists('wc_get_price_decimals') ? wc_get_price_decimals() : 2;
        $decSep = function_exists('wc_get_price_decimal_separator') ? wc_get_price_decimal_separator() : '.';
        $thousandSep = function_exists('wc_get_price_thousand_separator') ? wc_get_price_thousand_separator() : ',';
        $symbol = function_exists('get_woocommerce_currency_symbol')
            ? html_entity_decode(get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8')
            : '$';
        $position = (string) get_option('woocommerce_currency_pos', 'left');

        $rounded = round($amount, $decimals);
        $formatted = number_format($rounded, $decimals, '.', '');
        [$intRaw, $decRaw] = array_pad(explode('.', $formatted, 2), 2, '');

        $intPart = number_format((float) $intRaw, 0, '.', $thousandSep);

        if ($decRaw !== '' && $this->settings->shouldStripTrailingZeros()) {
            $decRaw = rtrim($decRaw, '0');
        }

        $numberWithDec = $decRaw !== '' ? ($intPart . $decSep . $decRaw) : $intPart;
        $plain = match ($position) {
            'right' => $numberWithDec . $symbol,
            'left_space' => $symbol . ' ' . $numberWithDec,
            'right_space' => $numberWithDec . ' ' . $symbol,
            default => $symbol . $numberWithDec,
        };

        return [
            'numeric' => $rounded,
            'symbol' => $symbol,
            'integer' => $intPart,
            'decimal' => $decRaw,
            'decimal_sep' => $decSep,
            'position' => $position,
            'plain' => $plain,
        ];
    }
}
