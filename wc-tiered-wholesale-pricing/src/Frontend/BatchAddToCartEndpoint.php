<?php

declare(strict_types=1);

namespace WcTieredWholesalePricing\Frontend;

use WcTieredWholesalePricing\Domain\VariableCalcMode;
use WcTieredWholesalePricing\Support\LocaleHelper;
use WcTieredWholesalePricing\Support\ProductTierProvider;
use WcTieredWholesalePricing\Support\SettingsRepository;

defined('ABSPATH') || exit;

/**
 * Handles AJAX batch add-to-cart requests from the bulk quantity matrix
 * for both Variable products and Simple products (with or without attributes).
 */
final class BatchAddToCartEndpoint
{
    public function __construct(
        private readonly ProductTierProvider $provider,
        private readonly SettingsRepository $settings,
        private readonly CartPricingService $cartService,
    ) {
    }

    public function register(): void
    {
        add_action('wp_ajax_wctwp_batch_add_to_cart', [$this, 'handle']);
        add_action('wp_ajax_nopriv_wctwp_batch_add_to_cart', [$this, 'handle']);
    }

    public function handle(): void
    {
        if (!check_ajax_referer('wctwp_batch_add', 'nonce', false)) {
            wp_send_json_error([
                'message' => __('Security check failed. Please refresh the page.', LocaleHelper::TEXT_DOMAIN),
            ], 403);
        }

        if (!function_exists('WC') || !WC()->cart instanceof \WC_Cart) {
            wp_send_json_error([
                'message' => __('Shopping cart is unavailable.', LocaleHelper::TEXT_DOMAIN),
            ], 500);
        }

        $productId = isset($_POST['product_id']) ? absint(wp_unslash((string) $_POST['product_id'])) : 0;
        $rawItems = isset($_POST['items']) ? wp_unslash((string) $_POST['items']) : '';
        $decoded = json_decode($rawItems, true);

        if ($productId <= 0 || !is_array($decoded)) {
            wp_send_json_error([
                'message' => __('Invalid request payload.', LocaleHelper::TEXT_DOMAIN),
            ], 400);
        }

        $parentProduct = wc_get_product($productId);
        if (!$parentProduct instanceof \WC_Product) {
            wp_send_json_error([
                'message' => __('Product not found.', LocaleHelper::TEXT_DOMAIN),
            ], 404);
        }

        if ($parentProduct instanceof \WC_Product_Variable) {
            $this->handleVariableBatch($parentProduct, $decoded);
            return;
        }

        if ($parentProduct->is_type('simple')) {
            $this->handleSimpleBatch($parentProduct, $decoded);
            return;
        }

        wp_send_json_error([
            'message' => __('Unsupported product type for bulk matrix.', LocaleHelper::TEXT_DOMAIN),
        ], 400);
    }

    /**
     * @param array<int|string, mixed> $decoded
     */
    private function handleVariableBatch(\WC_Product_Variable $parentProduct, array $decoded): void
    {
        $productId = $parentProduct->get_id();
        $items = [];
        $batchTotalQty = 0;

        foreach ($decoded as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $varId = isset($entry['variation_id']) ? absint((string) $entry['variation_id']) : 0;
            $qty = isset($entry['qty']) ? (int) $entry['qty'] : 0;
            if ($varId <= 0 || $qty <= 0) {
                continue;
            }

            $variation = wc_get_product($varId);
            if (!$variation instanceof \WC_Product_Variation || $variation->get_parent_id() !== $productId) {
                continue;
            }

            if (!$variation->is_purchasable() || !$variation->is_in_stock()) {
                wp_send_json_error([
                    'message' => sprintf(
                        __('"%s" is currently out of stock.', LocaleHelper::TEXT_DOMAIN),
                        $variation->get_name(),
                    ),
                ], 400);
            }

            if ($variation->managing_stock() && !$variation->backorders_allowed()) {
                $existingVarQty = $this->getCartVariationQty($productId, $varId);
                $stockQty = (int) ($variation->get_stock_quantity() ?? 0);
                if (($existingVarQty + $qty) > $stockQty) {
                    wp_send_json_error([
                        'message' => sprintf(
                            __('Insufficient stock for "%s".', LocaleHelper::TEXT_DOMAIN),
                            $variation->get_name(),
                        ),
                    ], 400);
                }
            }

            $attrs = [];
            foreach ($variation->get_variation_attributes() as $k => $v) {
                $attrs[(string) $k] = (string) $v;
            }

            $items[] = [
                'variation' => $variation,
                'variation_id' => $varId,
                'qty' => $qty,
                'attributes' => $attrs,
                'cart_item_data' => [],
            ];
            $batchTotalQty += $qty;
        }

        if ($items === [] || $batchTotalQty <= 0) {
            wp_send_json_error([
                'message' => __('Please select at least one variation with quantity > 0.', LocaleHelper::TEXT_DOMAIN),
            ], 400);
        }

        $this->enforceBatchMoq($parentProduct, $items, $batchTotalQty);
        $this->commitBatchToCart($productId, $items, $batchTotalQty);
    }

    /**
     * @param array<int|string, mixed> $decoded
     */
    private function handleSimpleBatch(\WC_Product $product, array $decoded): void
    {
        $productId = $product->get_id();
        if (!$product->is_purchasable() || !$product->is_in_stock()) {
            wp_send_json_error([
                'message' => sprintf(
                    __('"%s" is currently out of stock.', LocaleHelper::TEXT_DOMAIN),
                    $product->get_name(),
                ),
            ], 400);
        }

        $items = [];
        $batchTotalQty = 0;

        foreach ($decoded as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $qty = isset($entry['qty']) ? (int) $entry['qty'] : 0;
            if ($qty <= 0) {
                continue;
            }

            $cartItemData = [];
            if (!empty($entry['display_attributes']) && is_array($entry['display_attributes'])) {
                $cleanOptions = [];
                foreach ($entry['display_attributes'] as $label => $val) {
                    $l = sanitize_text_field((string) $label);
                    $v = sanitize_text_field((string) $val);
                    if ($l !== '' && $v !== '') {
                        $cleanOptions[$l] = $v;
                    }
                }
                if ($cleanOptions !== []) {
                    $cartItemData['wctwp_options'] = $cleanOptions;
                }
            }

            $items[] = [
                'variation' => $product,
                'variation_id' => 0,
                'qty' => $qty,
                'attributes' => [],
                'cart_item_data' => $cartItemData,
            ];
            $batchTotalQty += $qty;
        }

        if ($items === [] || $batchTotalQty <= 0) {
            wp_send_json_error([
                'message' => __('Please select at least one variation with quantity > 0.', LocaleHelper::TEXT_DOMAIN),
            ], 400);
        }

        if ($product->managing_stock() && !$product->backorders_allowed()) {
            $existingQty = $this->getCartParentQty($productId);
            $stockQty = (int) ($product->get_stock_quantity() ?? 0);
            if (($existingQty + $batchTotalQty) > $stockQty) {
                wp_send_json_error([
                    'message' => sprintf(
                        __('Insufficient stock for "%s".', LocaleHelper::TEXT_DOMAIN),
                        $product->get_name(),
                    ),
                ], 400);
            }
        }

        $this->enforceBatchMoq($product, $items, $batchTotalQty);
        $this->commitBatchToCart($productId, $items, $batchTotalQty);
    }

    /**
     * @param list<array{variation: \WC_Product, variation_id: int, qty: int, attributes: array<string, string>, cart_item_data: array<string, mixed>}> $items
     */
    private function enforceBatchMoq(\WC_Product $parentProduct, array $items, int $batchTotalQty): void
    {
        if (!$this->settings->isMoqEnforced()) {
            return;
        }

        $productId = $parentProduct->get_id();
        $calcMode = $this->provider->getVariableCalcMode($parentProduct);
        $parentTiers = $this->provider->getTiersForProduct($parentProduct);
        $parentMoq = $parentTiers->getMinOrderQuantity();
        $unitLabel = $this->provider->getUnitLabel($parentProduct);

        if ($calcMode === VariableCalcMode::COMBINED && $parentMoq > 1) {
            $existingParentQty = $this->getCartParentQty($productId);
            if (($existingParentQty + $batchTotalQty) < $parentMoq) {
                wp_send_json_error([
                    'message' => sprintf(
                        __('Minimum order quantity for "%1$s" is %2$d %3$s.', LocaleHelper::TEXT_DOMAIN),
                        $parentProduct->get_name(),
                        $parentMoq,
                        $unitLabel,
                    ),
                ], 400);
            }
            return;
        }

        if ($calcMode === VariableCalcMode::PER_VARIATION) {
            foreach ($items as $item) {
                $varTiers = $this->provider->getTiersForProduct($item['variation']);
                $varMoq = $varTiers->getMinOrderQuantity();
                if ($varMoq > 1) {
                    $existingVarQty = $item['variation_id'] > 0
                        ? $this->getCartVariationQty($productId, $item['variation_id'])
                        : 0;
                    if (($existingVarQty + $item['qty']) < $varMoq) {
                        wp_send_json_error([
                            'message' => sprintf(
                                __('Minimum order quantity for "%1$s" is %2$d %3$s.', LocaleHelper::TEXT_DOMAIN),
                                $item['variation']->get_name(),
                                $varMoq,
                                $unitLabel,
                            ),
                        ], 400);
                    }
                }
            }
        }
    }

    /**
     * @param list<array{variation: \WC_Product, variation_id: int, qty: int, attributes: array<string, string>, cart_item_data: array<string, mixed>}> $items
     */
    private function commitBatchToCart(int $productId, array $items, int $batchTotalQty): void
    {
        $this->cartService->setPendingBatchTotal($productId, $batchTotalQty);
        $addedCount = 0;

        try {
            foreach ($items as $item) {
                $passedValidation = apply_filters(
                    'woocommerce_add_to_cart_validation',
                    true,
                    $productId,
                    $item['qty'],
                    $item['variation_id'],
                    $item['attributes'],
                );

                if (!$passedValidation) {
                    continue;
                }

                $cartKey = WC()->cart->add_to_cart(
                    $productId,
                    $item['qty'],
                    $item['variation_id'],
                    $item['attributes'],
                    $item['cart_item_data'],
                );

                if ($cartKey !== false && $cartKey !== '') {
                    $addedCount++;
                }
            }
        } finally {
            $this->cartService->clearPendingBatchTotal($productId);
        }

        if ($addedCount === 0) {
            $errorMessages = wc_get_notices('error');
            wc_clear_notices();
            $firstMsg = !empty($errorMessages[0]['notice'])
                ? wp_strip_all_tags((string) $errorMessages[0]['notice'])
                : __('Unable to add selected items to cart.', LocaleHelper::TEXT_DOMAIN);

            wp_send_json_error(['message' => $firstMsg], 400);
        }

        WC()->cart->calculate_totals();

        ob_start();
        woocommerce_mini_cart();
        $miniCart = (string) ob_get_clean();

        $fragments = apply_filters(
            'woocommerce_add_to_cart_fragments',
            [
                'div.widget_shopping_cart_content' => '<div class="widget_shopping_cart_content">' . $miniCart . '</div>',
            ],
        );

        wp_send_json_success([
            'addedLines' => $addedCount,
            'totalQty' => $batchTotalQty,
            'message' => sprintf(
                __('Added %d item(s) to cart.', LocaleHelper::TEXT_DOMAIN),
                $batchTotalQty,
            ),
            'cartUrl' => function_exists('wc_get_cart_url') ? wc_get_cart_url() : '',
            'fragments' => is_array($fragments) ? $fragments : [],
            'cartHash' => WC()->cart->get_cart_hash(),
        ]);
    }

    private function getCartParentQty(int $productId): int
    {
        $total = 0;
        foreach (WC()->cart->get_cart() as $item) {
            if (is_array($item) && (int) ($item['product_id'] ?? 0) === $productId) {
                $total += (int) ($item['quantity'] ?? 0);
            }
        }

        return $total;
    }

    private function getCartVariationQty(int $productId, int $variationId): int
    {
        $total = 0;
        foreach (WC()->cart->get_cart() as $item) {
            if (
                is_array($item)
                && (int) ($item['product_id'] ?? 0) === $productId
                && (int) ($item['variation_id'] ?? 0) === $variationId
            ) {
                $total += (int) ($item['quantity'] ?? 0);
            }
        }

        return $total;
    }
}
