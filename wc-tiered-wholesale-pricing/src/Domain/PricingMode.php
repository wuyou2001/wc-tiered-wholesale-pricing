<?php

declare(strict_types=1);

namespace WcTieredWholesalePricing\Domain;

defined('ABSPATH') || exit;

/**
 * Defines how each tier price value is interpreted.
 */
enum PricingMode: string
{
    case FIXED = 'fixed';
    case PERCENTAGE_OFF = 'percentage_off';

    public static function fromString(string $value): self
    {
        return self::tryFrom($value) ?? self::FIXED;
    }
}
