<?php

declare(strict_types=1);

namespace WcTieredWholesalePricing\Support;

defined('ABSPATH') || exit;

/**
 * Site-language helpers for automatic locale adaptation.
 */
final class LocaleHelper
{
    public const TEXT_DOMAIN = 'wc-tiered-wholesale-pricing';

    public static function getCurrentLocale(): string
    {
        if (function_exists('determine_locale')) {
            return (string) determine_locale();
        }

        if (function_exists('get_locale')) {
            return (string) get_locale();
        }

        return 'en_US';
    }

    public static function isChineseLocale(?string $locale = null): bool
    {
        $resolved = $locale ?? self::getCurrentLocale();

        return str_starts_with(strtolower($resolved), 'zh');
    }

    public static function getDefaultUnitLabel(?string $locale = null): string
    {
        return self::isChineseLocale($locale)
            ? '件'
            : __('pcs', self::TEXT_DOMAIN);
    }
}
