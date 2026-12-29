<?php

declare(strict_types=1);

namespace WcTieredWholesalePricing\Domain;

defined('ABSPATH') || exit;

/**
 * Controls how product archive/loop price HTML is rendered when tiers exist.
 */
enum ArchiveDisplayMode: string
{
    case RANGE = 'range';
    case MIN_FROM = 'min_from';
    case NONE = 'none';

    public static function fromString(string $value): self
    {
        return self::tryFrom($value) ?? self::RANGE;
    }
}
