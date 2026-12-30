<?php

declare(strict_types=1);

namespace WcTieredWholesalePricing\Frontend;

use WcTieredWholesalePricing\Domain\CartQuantityResolver;
use WcTieredWholesalePricing\Domain\TierRule;
use WcTieredWholesalePricing\Support\LocaleHelper;
use WcTieredWholesalePricing\Support\ProductTierProvider;

defined('ABSPATH') || exit;

/**
 * Applies tiered wholesale pricing in WooCommerce Cart / Mini-Cart / Checkout
 * and enforces minimum order quantities (MOQ) with Mix & Match or Per-SKU modes.
 */
final class CartPricingService
{
    /** @var array<string, float> */
    private array $basePriceCache = [];

    /** @var array<string, array{tier: TierRule, basePrice: float, unitPrice: float, unitLabel: string}> */
    private array $appliedMeta = [];

    /** @var array<int, int> */
    private array $pendingBatchTotals = [];

    public function __construct(
        private readonly ProductTierProvider $provider,
        private readonly CartQuantityResolver $quantityResolver,
        private readonly \WcTieredWholesalePricing\Support\SettingsRepository $settings,
    ) {
    }

    public function setPendingBatchTotal(int $productId, int $totalBatchQty): void
    {
        if ($totalBatchQty > 0) {
            $this->pendingBatchTotals[$productId] = $totalBatchQty;
        }
    }

    public function clearPendingBatchTotal(int $productId): void
    {
        unset($this->pendingBatchTotals[$productId]);
    }

    public function register(): void
    {
        add_action('woocommerce_before_calculate_totals', [$this, 'applyCartTierPrices'], 20, 1);
        add_filter('woocommerce_cart_item_price', [$this, 'filterCartItemPrice'], 20, 3);
        add_filter('woocommerce_add_to_cart_validation', [$this, 'validateAddToCartMoq'], 20, 5);
        add_filter('woocommerce_update_cart_validation', [$this, 'validateUpdateCartMoq'], 20, 4);
        add_filter('woocommerce_get_item_data', [$this, 'displaySimpleOptionsInCart'], 20, 2);
        add_action('woocommerce_checkout_create_order_line_item', [$this, 'saveSimpleOptionsToOrder'], 20, 4);
    }

    public function applyCartTierPrices(\WC_Cart $cart): void
    {
        if (is_admin() && !wp_doing_ajax()) {
            return;
        }

        $items = $cart->get_cart();
        if ($items === []) {
            $this->appliedMeta = [];
            return;
        }

        // First pass: accumulate combined quantities per parent product ID.
        $parentTotals = [];
        foreach ($items as $cartItem) {
            if (!is_array($cartItem)) {
                continue;
            }
            $productId = (int) ($cartItem['product_id'] ?? 0);
            $qty = (int) ($cartItem['quantity'] ?? 0);
            if ($productId > 0 && $qty > 0) {
                $parentTotals[$productId] = ($parentTotals[$productId] ?? 0) + $qty;
            }
        }

        $this->appliedMeta = [];

        // Second pass: resolve tier price for each cart line item deterministically.
        foreach ($items as $cartKey => $cartItem) {
            if (!is_array($cartItem) || !isset($cartItem['data']) || !$cartItem['data'] instanceof \WC_Product) {
                continue;
            }

            $product = $cartItem['data'];
            $productId = (int) ($cartItem['product_id'] ?? $product->get_id());
            $qty = (int) ($cartItem['quantity'] ?? 0);

            if ($qty < 1) {
                continue;
            }

            $tiers = $this->provider->getTiersForProduct($product);
            if ($tiers->isEmpty()) {
                continue;
            }

            if (!isset($this->basePriceCache[$cartKey])) {
                $this->basePriceCache[$cartKey] = $this->provider->getBasePrice($product);
            }
            $basePrice = $this->basePriceCache[$cartKey];

            $calcMode = $this->provider->getVariableCalcMode($product);
            $effectiveQty = $this->quantityResolver->resolveEffectiveQuantity(
                $calcMode,
                $productId,
                $qty,
                $parentTotals,
            );

            $matchedTier = $tiers->matchForQuantity($effectiveQty);
            if ($matchedTier === null) {
                continue;
            }

            $unitPrice = $matchedTier->resolveUnitPrice($basePrice);
            $product->set_price((string) $unitPrice);

            $this->appliedMeta[$cartKey] = [
                'tier' => $matchedTier,
                'basePrice' => $basePrice,
                'unitPrice' => $unitPrice,
                'unitLabel' => $this->provider->getUnitLabel($product),
            ];
        }
    }

    /**
     * Shows original strikethrough price when discounted and a compact tier note in cart.
     *
     * @param array<string, mixed> $cartItem
     */
    public function filterCartItemPrice(string $priceHtml, array $cartItem, string $cartItemKey): string
    {
        if (!isset($this->appliedMeta[$cartItemKey])) {
            return $priceHtml;
        }

        $meta = $this->appliedMeta[$cartItemKey];
        $product = $cartItem['data'] ?? null;
        if (!$product instanceof \WC_Product) {
            return $priceHtml;
        }

        $baseDisplay = wc_get_price_to_display($product, ['price' => $meta['basePrice']]);
        $unitDisplay = wc_get_price_to_display($product, ['price' => $meta['unitPrice']]);

        if ($baseDisplay > $unitDisplay + 0.0001) {
            return '<del aria-hidden="true">' . wc_price($baseDisplay) . '</del> <ins>' . wc_price($unitDisplay) . '</ins>';
        }

        return $priceHtml;
    }

    public function validateAddToCartMoq(
        bool $passed,
        int $productId,
        int $quantity,
        int $variationId = 0,
        array $variations = [],
    ): bool {
        if (!$passed || !$this->settings->isMoqEnforced()) {
            return $passed;
        }

        $targetId = $variationId > 0 ? $variationId : $productId;
        $product = wc_get_product($targetId);
        if (!$product instanceof \WC_Product) {
            return $passed;
        }

        $tiers = $this->provider->getTiersForProduct($product);
        if ($tiers->isEmpty()) {
            return $passed;
        }

        $moq = $tiers->getMinOrderQuantity();
        if ($moq <= 1) {
            return $passed;
        }

        $calcMode = $this->provider->getVariableCalcMode($product);
        $existingQty = $this->getExistingCartQuantity($productId, $variationId, $calcMode);
        $postBatchTotal = 0;
        if (
            isset($_POST['_wctwp_batch_nonce'], $_POST['_wctwp_batch_total'])
            && wp_verify_nonce(sanitize_text_field(wp_unslash((string) $_POST['_wctwp_batch_nonce'])), 'wctwp_batch_add')
        ) {
            $postBatchTotal = absint(wp_unslash((string) $_POST['_wctwp_batch_total']));
        }
        $effectiveAddQty = $calcMode === \WcTieredWholesalePricing\Domain\VariableCalcMode::COMBINED
            ? max($quantity, $this->pendingBatchTotals[$productId] ?? 0, $postBatchTotal)
            : $quantity;

        if (($existingQty + $effectiveAddQty) < $moq) {
            $unitLabel = $this->provider->getUnitLabel($product);
            wc_add_notice(
                sprintf(
                    __('Minimum order quantity for "%1$s" is %2$d %3$s.', LocaleHelper::TEXT_DOMAIN),
                    $product->get_name(),
                    $moq,
                    $unitLabel,
                ),
                'error',
            );
            return false;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $values
     */
    public function validateUpdateCartMoq(
        bool $passed,
        string $cartItemKey,
        array $values,
        int $quantity,
    ): bool {
        if (!$passed || $quantity <= 0 || !$this->settings->isMoqEnforced()) {
            return $passed;
        }

        $product = $values['data'] ?? null;
        if (!$product instanceof \WC_Product) {
            return $passed;
        }

        $tiers = $this->provider->getTiersForProduct($product);
        if ($tiers->isEmpty()) {
            return $passed;
        }

        $moq = $tiers->getMinOrderQuantity();
        if ($moq <= 1) {
            return $passed;
        }

        $productId = (int) ($values['product_id'] ?? $product->get_id());
        $calcMode = $this->provider->getVariableCalcMode($product);

        $otherQty = 0;
        if ($calcMode === \WcTieredWholesalePricing\Domain\VariableCalcMode::COMBINED && WC()->cart instanceof \WC_Cart) {
            foreach (WC()->cart->get_cart() as $key => $item) {
                if ($key === $cartItemKey || !is_array($item)) {
                    continue;
                }
                if ((int) ($item['product_id'] ?? 0) === $productId) {
                    $otherQty += (int) ($item['quantity'] ?? 0);
                }
            }
        }

        if (($otherQty + $quantity) < $moq) {
            $unitLabel = $this->provider->getUnitLabel($product);
            wc_add_notice(
                sprintf(
                    __('Minimum order quantity for "%1$s" is %2$d %3$s.', LocaleHelper::TEXT_DOMAIN),
                    $product->get_name(),
                    $moq,
                    $unitLabel,
                ),
                'error',
            );
            return false;
        }

        return true;
    }

    private function getExistingCartQuantity(
        int $productId,
        int $variationId,
        \WcTieredWholesalePricing\Domain\VariableCalcMode $calcMode,
    ): int {
        if (!WC()->cart instanceof \WC_Cart) {
            return 0;
        }

        $total = 0;
        foreach (WC()->cart->get_cart() as $item) {
            if (!is_array($item)) {
                continue;
            }

            $itemProductId = (int) ($item['product_id'] ?? 0);
            $itemVariationId = (int) ($item['variation_id'] ?? 0);
            $itemQty = (int) ($item['quantity'] ?? 0);

            if ($calcMode === \WcTieredWholesalePricing\Domain\VariableCalcMode::COMBINED) {
                if ($itemProductId === $productId) {
                    $total += $itemQty;
                }
            } elseif ($itemProductId === $productId && $itemVariationId === $variationId) {
                $total += $itemQty;
            }
        }

        return $total;
    }

    /**
     * Displays selected simple-product option attributes in Cart / Mini-Cart / Checkout.
     *
     * @param list<array{key: string, value: string}> $itemData
     * @param array<string, mixed> $cartItem
     * @return list<array{key: string, value: string}>
     */
    public function displaySimpleOptionsInCart(array $itemData, array $cartItem): array
    {
        if (empty($cartItem['wctwp_options']) || !is_array($cartItem['wctwp_options'])) {
            return $itemData;
        }

        foreach ($cartItem['wctwp_options'] as $label => $value) {
            $cleanLabel = sanitize_text_field((string) $label);
            $cleanValue = sanitize_text_field((string) $value);
            if ($cleanLabel !== '' && $cleanValue !== '') {
                $itemData[] = [
                    'key' => $cleanLabel,
                    'value' => $cleanValue,
                ];
            }
        }

        return $itemData;
    }

    /**
     * Persists selected simple-product option attributes onto WooCommerce order line items.
     *
     * @param array<string, mixed> $values
     */
    public function saveSimpleOptionsToOrder(
        \WC_Order_Item_Product $item,
        string $cartItemKey,
        array $values,
        \WC_Order $order,
    ): void {
        if (empty($values['wctwp_options']) || !is_array($values['wctwp_options'])) {
            return;
        }

        foreach ($values['wctwp_options'] as $label => $value) {
            $cleanLabel = sanitize_text_field((string) $label);
            $cleanValue = sanitize_text_field((string) $value);
            if ($cleanLabel !== '' && $cleanValue !== '') {
                $item->add_meta_data($cleanLabel, $cleanValue, true);
            }
        }
    }
}
