<?php

declare(strict_types=1);

namespace WcTieredWholesalePricing\Domain;

defined('ABSPATH') || exit;

/**
 * Controls how variable product quantities are aggregated for tier matching.
 */
enum VariableCalcMode: string
{
    case INHERIT = 'inherit';
    case COMBINED = 'combined';
    case PER_VARIATION = 'per_variation';

    public static function fromGlobalString(string $value): self
    {
        return match ($value) {
            self::PER_VARIATION->value => self::PER_VARIATION,
            default => self::COMBINED,
        };
    }

    public static function fromProductString(string $value): self
    {
        return self::tryFrom($value) ?? self::INHERIT;
    }
}
