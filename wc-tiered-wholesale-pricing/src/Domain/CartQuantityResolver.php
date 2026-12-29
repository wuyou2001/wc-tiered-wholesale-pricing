<?php

declare(strict_types=1);

namespace WcTieredWholesalePricing\Domain;

defined('ABSPATH') || exit;

/**
 * Pure domain resolver for effective cart quantities under Combined vs Per-SKU rules.
 */
final class CartQuantityResolver
{
    /**
     * Resolves the quantity used to match a tier for a cart line item.
     *
     * @param array<int, int> $parentTotals Map of parent product ID => combined cart quantity.
     */
    public function resolveEffectiveQuantity(
        VariableCalcMode $mode,
        int $productId,
        int $itemQuantity,
        array $parentTotals,
    ): int {
        if ($itemQuantity < 1) {
            return 0;
        }

        return match ($mode) {
            VariableCalcMode::COMBINED => max($itemQuantity, $parentTotals[$productId] ?? $itemQuantity),
            VariableCalcMode::PER_VARIATION, VariableCalcMode::INHERIT => $itemQuantity,
        };
    }
}
