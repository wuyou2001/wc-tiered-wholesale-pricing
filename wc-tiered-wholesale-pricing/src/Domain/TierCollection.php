<?php

declare(strict_types=1);

namespace WcTieredWholesalePricing\Domain;

defined('ABSPATH') || exit;

/**
 * Normalized, sorted, non-overlapping collection of quantity pricing tiers.
 */
final readonly class TierCollection
{
    /** @var list<TierRule> */
    private array $tiers;

    /**
     * @param list<TierRule> $tiers
     */
    private function __construct(array $tiers)
    {
        $this->tiers = $tiers;
    }

    public static function empty(): self
    {
        return new self([]);
    }

    /**
     * Builds a normalized collection from raw user/storage array rows.
     *
     * @param array<int|string, mixed> $rawRows
     */
    public static function fromArray(array $rawRows, PricingMode $defaultMode = PricingMode::FIXED): self
    {
        $cleaned = [];

        foreach ($rawRows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $minRaw = $row['min'] ?? ($row['min_qty'] ?? 0);
            $valRaw = $row['value'] ?? ($row['price'] ?? null);

            if (!is_numeric($minRaw) || !is_numeric($valRaw)) {
                continue;
            }

            $min = (int) $minRaw;
            $value = (float) $valRaw;

            if ($min < 1 || $value < 0.0) {
                continue;
            }

            $maxRaw = $row['max'] ?? ($row['max_qty'] ?? null);
            $max = ($maxRaw !== null && $maxRaw !== '' && is_numeric($maxRaw)) ? (int) $maxRaw : null;
            if ($max !== null && $max <= 0) {
                $max = null;
            }
            if ($max !== null && $max < $min) {
                $max = $min;
            }

            $modeStr = isset($row['mode']) && is_string($row['mode']) ? $row['mode'] : $defaultMode->value;
            $mode = PricingMode::fromString($modeStr);
            if ($mode === PricingMode::PERCENTAGE_OFF) {
                $value = min(100.0, max(0.0, $value));
            }

            $label = isset($row['label']) && is_string($row['label']) ? trim($row['label']) : '';

            // Key by minQty so duplicate minimums overwrite cleanly before sorting.
            $cleaned[$min] = [
                'min' => $min,
                'max' => $max,
                'value' => $value,
                'mode' => $mode,
                'label' => $label,
            ];
        }

        if ($cleaned === []) {
            return self::empty();
        }

        ksort($cleaned, SORT_NUMERIC);
        $ordered = array_values($cleaned);
        $count = count($ordered);
        $rules = [];

        for ($i = 0; $i < $count; $i++) {
            $current = $ordered[$i];
            $max = $current['max'];

            if ($i < $count - 1) {
                $nextMin = $ordered[$i + 1]['min'];
                if ($max === null || $max >= $nextMin) {
                    $max = max($current['min'], $nextMin - 1);
                }
            }

            $rules[] = new TierRule(
                minQty: $current['min'],
                maxQty: $max,
                value: $current['value'],
                mode: $current['mode'],
                customLabel: $current['label'],
            );
        }

        return new self($rules);
    }

    public static function fromJson(string $json, PricingMode $defaultMode = PricingMode::FIXED): self
    {
        if (trim($json) === '') {
            return self::empty();
        }

        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return self::empty();
        }

        return self::fromArray($decoded, $defaultMode);
    }

    public function isEmpty(): bool
    {
        return $this->tiers === [];
    }

    public function count(): int
    {
        return count($this->tiers);
    }

    /**
     * @return list<TierRule>
     */
    public function all(): array
    {
        return $this->tiers;
    }

    /**
     * Matches the tier applicable to the provided quantity, or null if none.
     */
    public function matchForQuantity(int $quantity): ?TierRule
    {
        if ($quantity < 1 || $this->tiers === []) {
            return null;
        }

        foreach ($this->tiers as $tier) {
            if ($tier->matches($quantity)) {
                return $tier;
            }
        }

        return null;
    }

    /**
     * Returns the minimum order quantity defined by the first tier (1 if empty).
     */
    public function getMinOrderQuantity(): int
    {
        if ($this->tiers === []) {
            return 1;
        }

        return $this->tiers[0]->minQty;
    }

    /**
     * Computes [minPrice, maxPrice] across all tiers for a given base price.
     *
     * @return array{min: float, max: float}|null
     */
    public function getPriceBounds(float $basePrice): ?array
    {
        if ($this->tiers === []) {
            return null;
        }

        $prices = [];
        foreach ($this->tiers as $tier) {
            $prices[] = $tier->resolveUnitPrice($basePrice);
        }

        return [
            'min' => min($prices),
            'max' => max($prices),
        ];
    }

    /**
     * Serializes the collection into an array of tier definitions.
     *
     * @return list<array{min: int, max: int|null, value: float, mode: string, label: string}>
     */
    public function toArray(): array
    {
        $out = [];
        foreach ($this->tiers as $tier) {
            $out[] = $tier->toArray();
        }

        return $out;
    }

    public function toJson(): string
    {
        $encoded = json_encode($this->toArray(), JSON_UNESCAPED_UNICODE);

        return is_string($encoded) ? $encoded : '[]';
    }
}
