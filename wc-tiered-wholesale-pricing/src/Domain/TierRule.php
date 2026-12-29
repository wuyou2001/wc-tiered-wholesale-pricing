<?php

declare(strict_types=1);

namespace WcTieredWholesalePricing\Domain;

defined('ABSPATH') || exit;

/**
 * Immutable value object representing a single quantity pricing tier.
 */
final readonly class TierRule
{
    public function __construct(
        public int $minQty,
        public ?int $maxQty,
        public float $value,
        public PricingMode $mode = PricingMode::FIXED,
        public string $customLabel = '',
    ) {
    }

    /**
     * Checks whether the given quantity falls within this tier's bounds.
     */
    public function matches(int $quantity): bool
    {
        if ($quantity < $this->minQty) {
            return false;
        }

        if ($this->maxQty !== null && $quantity > $this->maxQty) {
            return false;
        }

        return true;
    }

    /**
     * Resolves the effective unit price for a given base product price.
     */
    public function resolveUnitPrice(float $basePrice): float
    {
        $resolved = match ($this->mode) {
            PricingMode::FIXED => $this->value,
            PricingMode::PERCENTAGE_OFF => $basePrice * (1.0 - (min(100.0, max(0.0, $this->value)) / 100.0)),
        };

        return max(0.0, round($resolved, 6));
    }

    /**
     * Formats the display label under the tier price according to locale style.
     */
    public function formatRangeLabel(
        string $unitLabel,
        bool $isFirstTier,
        bool $hasNextTier,
        bool $isChineseLocale,
    ): string {
        if ($this->customLabel !== '') {
            return $this->customLabel;
        }

        $unit = trim($unitLabel);

        if ($isFirstTier && ($hasNextTier || $this->maxQty === null)) {
            return $isChineseLocale
                ? sprintf('%d%s起批', $this->minQty, $unit)
                : sprintf('%d+ %s', $this->minQty, $unit);
        }

        if ($this->maxQty === null) {
            return $isChineseLocale
                ? sprintf('≥%d%s', $this->minQty, $unit)
                : sprintf('≥%d %s', $this->minQty, $unit);
        }

        if ($this->minQty === $this->maxQty) {
            return $isChineseLocale
                ? sprintf('%d%s', $this->minQty, $unit)
                : sprintf('%d %s', $this->minQty, $unit);
        }

        return $isChineseLocale
            ? sprintf('%d-%d%s', $this->minQty, $this->maxQty, $unit)
            : sprintf('%d-%d %s', $this->minQty, $this->maxQty, $unit);
    }

    /**
     * Serializes the rule to a plain associative array for JSON storage.
     *
     * @return array{min: int, max: int|null, value: float, mode: string, label: string}
     */
    public function toArray(): array
    {
        return [
            'min' => $this->minQty,
            'max' => $this->maxQty,
            'value' => $this->value,
            'mode' => $this->mode->value,
            'label' => $this->customLabel,
        ];
    }
}
