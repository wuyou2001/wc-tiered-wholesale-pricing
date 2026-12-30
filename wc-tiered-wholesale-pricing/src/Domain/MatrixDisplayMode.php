<?php

declare(strict_types=1);

namespace WcTieredWholesalePricing\Domain;

defined('ABSPATH') || exit;

/**
 * Controls how the multi-variation bulk quantity matrix is presented on variable products.
 */
enum MatrixDisplayMode: string
{
    case INHERIT = 'inherit';
    case MODAL = 'modal';
    case INLINE = 'inline';
    case OFF = 'off';

    public static function fromGlobalString(string $value): self
    {
        return match ($value) {
            self::INLINE->value => self::INLINE,
            self::OFF->value => self::OFF,
            default => self::MODAL,
        };
    }

    public static function fromProductString(string $value): self
    {
        return self::tryFrom($value) ?? self::INHERIT;
    }
}
