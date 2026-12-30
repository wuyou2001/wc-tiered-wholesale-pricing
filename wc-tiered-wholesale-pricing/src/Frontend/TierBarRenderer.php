<?php

declare(strict_types=1);

namespace WcTieredWholesalePricing\Frontend;

use WcTieredWholesalePricing\Domain\MatrixDisplayMode;
use WcTieredWholesalePricing\Domain\TierCollection;
use WcTieredWholesalePricing\Domain\VariableCalcMode;
use WcTieredWholesalePricing\Support\LocaleHelper;
use WcTieredWholesalePricing\Support\PriceFormatter;
use WcTieredWholesalePricing\Support\ProductTierProvider;
use WcTieredWholesalePricing\Support\SettingsRepository;

defined('ABSPATH') || exit;

/**
 * Renders the self-contained 1688-style horizontal tiered pricing bar on single product pages
 * and via [wc_tiered_pricing] shortcode without altering surrounding theme UI.
 */
final class TierBarRenderer
{
    private bool $assetsEnqueued = false;

    /** @var array<int, bool> */
    private array $renderedProductIds = [];

    public function __construct(
        private readonly ProductTierProvider $provider,
        private readonly PriceFormatter $formatter,
        private readonly SettingsRepository $settings,
        private readonly BulkMatrixDataBuilder $matrixBuilder,
        private readonly string $pluginUrl,
        private readonly string $version,
    ) {
    }

    public function register(): void
    {
        add_action('wp_enqueue_scripts', [$this, 'registerAssets']);
        add_shortcode('wc_tiered_pricing', [$this, 'renderShortcode']);
        add_shortcode('wc_tiered_bulk_matrix', [$this, 'renderMatrixShortcode']);

        $position = $this->settings->getDisplayPosition();
        match ($position) {
            SettingsRepository::POS_AFTER_PRICE => add_action('woocommerce_single_product_summary', [$this, 'renderCurrentProductBar'], 11),
            SettingsRepository::POS_BEFORE_CART_FORM => add_action('woocommerce_before_add_to_cart_form', [$this, 'renderCurrentProductBar'], 10),
            SettingsRepository::POS_BEFORE_ADD_BTN => add_action('woocommerce_before_add_to_cart_button', [$this, 'renderCurrentProductBar'], 10),
            default => null,
        };

        // Fallback hooks for custom themes (e.g. bespoke single-product templates) that omit standard summary hooks.
        if ($position !== SettingsRepository::POS_SHORTCODE_ONLY) {
            add_action('woocommerce_before_add_to_cart_form', [$this, 'renderFallbackBar'], 15);
            add_action('woocommerce_before_add_to_cart_button', [$this, 'renderFallbackBar'], 15);
            add_action('wp_footer', [$this, 'renderFooterFallbackTemplate'], 5);
        }

        add_filter('woocommerce_available_variation', [$this, 'attachVariationTiers'], 20, 3);
        add_filter('woocommerce_quantity_input_args', [$this, 'adjustQuantityInputArgs'], 20, 2);
    }

    public function registerAssets(): void
    {
        wp_register_style(
            'wctwp-frontend',
            $this->pluginUrl . 'assets/css/frontend.css',
            [],
            $this->version,
        );

        wp_register_script(
            'wctwp-frontend',
            $this->pluginUrl . 'assets/js/frontend.js',
            [],
            $this->version,
            true,
        );

        if (is_product()) {
            $this->enqueueAssets();
        }
    }

    public function renderCurrentProductBar(): void
    {
        global $product;
        if (!$product instanceof \WC_Product) {
            return;
        }

        if (!empty($this->renderedProductIds[$product->get_id()])) {
            return;
        }

        $html = $this->renderForProduct($product);
        if ($html !== '') {
            $this->renderedProductIds[$product->get_id()] = true;
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            echo $html;
        }
    }

    public function renderFallbackBar(): void
    {
        if (!is_product()) {
            return;
        }

        global $product;
        if (!$product instanceof \WC_Product) {
            return;
        }

        if (!empty($this->renderedProductIds[$product->get_id()])) {
            return;
        }

        $html = $this->renderForProduct($product);
        if ($html !== '') {
            $this->renderedProductIds[$product->get_id()] = true;
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            echo $html;
        }
    }

    public function renderFooterFallbackTemplate(): void
    {
        if (!is_product()) {
            return;
        }

        $queriedId = (int) get_queried_object_id();
        if ($queriedId <= 0 || !empty($this->renderedProductIds[$queriedId])) {
            return;
        }

        $product = wc_get_product($queriedId);
        if (!$product instanceof \WC_Product) {
            return;
        }

        $html = $this->renderForProduct($product);
        if ($html === '') {
            return;
        }

        $this->renderedProductIds[$queriedId] = true;
        echo '<template id="wctwp-auto-mount-template">' . $html . '</template>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    }

    /**
     * @param array<string, mixed> $atts
     */
    public function renderShortcode(array $atts = []): string
    {
        $parsed = shortcode_atts(['id' => 0], $atts, 'wc_tiered_pricing');
        $productId = (int) $parsed['id'];

        $product = $productId > 0 ? wc_get_product($productId) : ($GLOBALS['product'] ?? null);
        if (!$product instanceof \WC_Product) {
            return '';
        }

        $html = $this->renderForProduct($product);
        if ($html !== '') {
            $this->renderedProductIds[$product->get_id()] = true;
        }

        return $html;
    }

    /**
     * Standalone shortcode [wc_tiered_bulk_matrix] to embed the multi-variation matrix anywhere.
     *
     * @param array<string, mixed> $atts
     */
    public function renderMatrixShortcode(array $atts = []): string
    {
        $parsed = shortcode_atts(['id' => 0], $atts, 'wc_tiered_bulk_matrix');
        $productId = (int) $parsed['id'];

        $product = $productId > 0 ? wc_get_product($productId) : ($GLOBALS['product'] ?? null);
        if (!$product instanceof \WC_Product) {
            return '';
        }

        $tiers = $this->provider->getTiersForProduct($product);
        if ($tiers->isEmpty()) {
            return '';
        }

        $matrixPayload = $product instanceof \WC_Product_Variable
            ? $this->matrixBuilder->buildForVariableProduct($product, $tiers)
            : ($product->is_type('simple') ? $this->matrixBuilder->buildForSimpleProduct($product, $tiers) : null);
        if ($matrixPayload === null) {
            return '';
        }

        $this->enqueueAssets();

        $payload = $this->buildPayload($product, $tiers, $product->get_id());
        $configJson = wp_json_encode($payload, JSON_UNESCAPED_UNICODE) ?: '{}';
        $matrixJson = wp_json_encode($matrixPayload, JSON_UNESCAPED_UNICODE) ?: '{}';
        $accentColor = $this->settings->getAccentColor();

        ob_start();
        ?>
        <div class="wctwp-tier-bar wctwp-tier-bar--matrix-only"
             style="--wctwp-accent: <?php echo esc_attr($accentColor); ?>;"
             data-wctwp-config="<?php echo esc_attr($configJson); ?>"
             data-wctwp-matrix="<?php echo esc_attr($matrixJson); ?>"
             data-wctwp-matrix-mode="inline">
            <div class="wctwp-matrix-inline-mount"></div>
        </div>
        <?php
        $html = ob_get_clean();

        return is_string($html) ? $html : '';
    }

    /**
     * Attaches variation-specific tier payload for dynamic switching on variation selection.
     *
     * @param array<string, mixed> $variationData
     * @return array<string, mixed>
     */
    public function attachVariationTiers(
        array $variationData,
        \WC_Product_Variable $parent,
        \WC_Product_Variation $variation,
    ): array {
        $tiers = $this->provider->getTiersForProduct($variation);
        if ($tiers->isEmpty()) {
            return $variationData;
        }

        $variationData['wctwp_tiers'] = $this->buildPayload($variation, $tiers, $parent->get_id());

        return $variationData;
    }

    /**
     * Sets MOQ min/default value on single product quantity input when enforced.
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function adjustQuantityInputArgs(array $args, \WC_Product $product): array
    {
        if (!$this->settings->isMoqEnforced()) {
            return $args;
        }

        $tiers = $this->provider->getTiersForProduct($product);
        if ($tiers->isEmpty()) {
            return $args;
        }

        $moq = $tiers->getMinOrderQuantity();
        if ($moq <= 1) {
            return $args;
        }

        $calcMode = $this->provider->getVariableCalcMode($product);
        // In Combined mode on Cart page, individual variation lines may be smaller than MOQ.
        if (is_cart() && $calcMode === VariableCalcMode::COMBINED && $product->is_type('variation')) {
            return $args;
        }

        $args['min_value'] = max((int) ($args['min_value'] ?? 1), $moq);
        if (!is_cart() && (int) ($args['input_value'] ?? 1) < $moq) {
            $args['input_value'] = $moq;
        }

        return $args;
    }

    public function renderForProduct(\WC_Product $product): string
    {
        $tiers = $this->provider->getTiersForProduct($product);
        if ($tiers->isEmpty()) {
            return '';
        }

        $this->enqueueAssets();

        $parentId = $product->is_type('variation') ? $product->get_parent_id() : $product->get_id();
        $payload = $this->buildPayload($product, $tiers, $parentId);
        $accentColor = $this->settings->getAccentColor();
        $tiersList = $payload['tiers'];
        $activeIndex = $this->findInitialActiveIndex($tiersList, max(1, $payload['moq']));

        $configJson = wp_json_encode($payload, JSON_UNESCAPED_UNICODE);
        if (!is_string($configJson)) {
            $configJson = '{}';
        }

        $matrixMode = $this->provider->getMatrixDisplayMode($product);
        $matrixPayload = null;
        if ($matrixMode !== MatrixDisplayMode::OFF) {
            if ($product instanceof \WC_Product_Variable) {
                $matrixPayload = $this->matrixBuilder->buildForVariableProduct($product, $tiers);
            } elseif ($product->is_type('simple')) {
                $matrixPayload = $this->matrixBuilder->buildForSimpleProduct($product, $tiers);
            }
        }
        $matrixJson = $matrixPayload !== null ? (wp_json_encode($matrixPayload, JSON_UNESCAPED_UNICODE) ?: '') : '';

        ob_start();
        ?>
        <div class="wctwp-tier-bar"
             style="--wctwp-accent: <?php echo esc_attr($accentColor); ?>;"
             data-wctwp-config="<?php echo esc_attr($configJson); ?>"
             <?php if ($matrixJson !== '') : ?>
             data-wctwp-matrix="<?php echo esc_attr($matrixJson); ?>"
             data-wctwp-matrix-mode="<?php echo esc_attr($matrixMode->value); ?>"
             <?php endif; ?>>
            <div class="wctwp-tiers-grid" role="list">
                <?php foreach ($tiersList as $idx => $tier) : ?>
                    <?php $isActive = $idx === $activeIndex; ?>
                    <button type="button"
                            class="wctwp-tier-item<?php echo $isActive ? ' is-active' : ''; ?>"
                            role="listitem"
                            data-tier-index="<?php echo esc_attr((string) $idx); ?>"
                            data-tier-min="<?php echo esc_attr((string) $tier['min']); ?>">
                        <div class="wctwp-tier-price">
                            <?php echo $this->renderFormattedPriceHtml($tier); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                        </div>
                        <div class="wctwp-tier-range"><?php echo esc_html($tier['label']); ?></div>
                    </button>
                <?php endforeach; ?>
            </div>
            <?php if ($payload['showSubtotalHint']) : ?>
                <div class="wctwp-live-hint" aria-live="polite"></div>
            <?php endif; ?>
            <?php if ($matrixPayload !== null && $matrixMode === MatrixDisplayMode::MODAL) : ?>
                <div class="wctwp-matrix-actions">
                    <button type="button" class="wctwp-matrix-trigger-btn">
                        <span class="wctwp-matrix-trigger-icon" aria-hidden="true">⊞</span>
                        <span><?php echo esc_html($matrixPayload['i18n']['triggerBtn']); ?></span>
                    </button>
                </div>
            <?php elseif ($matrixPayload !== null && $matrixMode === MatrixDisplayMode::INLINE) : ?>
                <div class="wctwp-matrix-inline-mount"></div>
            <?php endif; ?>
        </div>
        <?php

        $html = ob_get_clean();

        return is_string($html) ? $html : '';
    }

    /**
     * @return array{
     *   productId: int,
     *   calcMode: string,
     *   cartParentQty: int,
     *   cartVariationQtys: array<int, int>,
     *   moq: int,
     *   enforceMoq: bool,
     *   unitLabel: string,
     *   showSubtotalHint: bool,
     *   isChinese: bool,
     *   i18n: array<string, string>,
     *   tiers: list<array{
     *     min: int,
     *     max: int|null,
     *     unitPrice: float,
     *     symbol: string,
     *     integer: string,
     *     decimal: string,
     *     decimalSep: string,
     *     position: string,
     *     plainPrice: string,
     *     label: string
     *   }>
     * }
     */
    private function buildPayload(\WC_Product $product, TierCollection $tiers, int $parentId): array
    {
        $basePrice = $this->provider->getBasePrice($product);
        $unitLabel = $this->provider->getUnitLabel($product);
        $isChinese = LocaleHelper::isChineseLocale();
        $calcMode = $this->provider->getVariableCalcMode($product);

        $cartParentQty = 0;
        $cartVariationQtys = [];
        if (function_exists('WC') && WC()->cart instanceof \WC_Cart) {
            foreach (WC()->cart->get_cart() as $item) {
                if (!is_array($item)) {
                    continue;
                }
                if ((int) ($item['product_id'] ?? 0) === $parentId) {
                    $qty = (int) ($item['quantity'] ?? 0);
                    $varId = (int) ($item['variation_id'] ?? 0);
                    $cartParentQty += $qty;
                    $cartVariationQtys[$varId] = ($cartVariationQtys[$varId] ?? 0) + $qty;
                }
            }
        }

        $allTiers = $tiers->all();
        $totalCount = count($allTiers);
        $renderedTiers = [];

        foreach ($allTiers as $idx => $tier) {
            $rawUnitPrice = $tier->resolveUnitPrice($basePrice);
            $filteredUnitPrice = (float) apply_filters(
                'wc_tiered_wholesale_pricing_tier_price',
                $rawUnitPrice,
                $product,
                $tier,
            );

            $formatted = $this->formatter->formatTierPrice($product, $filteredUnitPrice);
            $renderedTiers[] = [
                'min' => $tier->minQty,
                'max' => $tier->maxQty,
                'unitPrice' => $formatted['numeric'],
                'symbol' => $formatted['symbol'],
                'integer' => $formatted['integer'],
                'decimal' => $formatted['decimal'],
                'decimalSep' => $formatted['decimal_sep'],
                'position' => $formatted['position'],
                'plainPrice' => $formatted['plain'],
                'label' => $tier->formatRangeLabel(
                    $unitLabel,
                    $idx === 0,
                    $idx < $totalCount - 1,
                    $isChinese,
                ),
            ];
        }

        return [
            'productId' => $parentId,
            'calcMode' => $calcMode->value,
            'cartParentQty' => $cartParentQty,
            'cartVariationQtys' => $cartVariationQtys,
            'moq' => $tiers->getMinOrderQuantity(),
            'enforceMoq' => $this->settings->isMoqEnforced(),
            'unitLabel' => $unitLabel,
            'showSubtotalHint' => $this->settings->shouldShowSubtotalHint(),
            'isChinese' => $isChinese,
            'i18n' => [
                'unitPrice' => __('Unit price', LocaleHelper::TEXT_DOMAIN),
                'subtotal' => __('Est. subtotal', LocaleHelper::TEXT_DOMAIN),
                'inCart' => __('incl. %d in cart', LocaleHelper::TEXT_DOMAIN),
                'mixedTag' => __('Mix & Match', LocaleHelper::TEXT_DOMAIN),
            ],
            'tiers' => $renderedTiers,
        ];
    }

    /**
     * @param array{
     *   symbol: string,
     *   integer: string,
     *   decimal: string,
     *   decimalSep: string,
     *   position: string
     * } $tier
     */
    private function renderFormattedPriceHtml(array $tier): string
    {
        $symHtml = '<span class="wctwp-price-sym">' . esc_html($tier['symbol']) . '</span>';
        $intHtml = '<span class="wctwp-price-int">' . esc_html($tier['integer']) . '</span>';
        $decHtml = $tier['decimal'] !== ''
            ? '<span class="wctwp-price-dec">' . esc_html($tier['decimalSep'] . $tier['decimal']) . '</span>'
            : '';

        return match ($tier['position']) {
            'right' => $intHtml . $decHtml . $symHtml,
            'left_space' => $symHtml . '<span class="wctwp-price-space">&nbsp;</span>' . $intHtml . $decHtml,
            'right_space' => $intHtml . $decHtml . '<span class="wctwp-price-space">&nbsp;</span>' . $symHtml,
            default => $symHtml . $intHtml . $decHtml,
        };
    }

    /**
     * @param list<array{min: int, max: int|null}> $tiers
     */
    private function findInitialActiveIndex(array $tiers, int $qty): int
    {
        foreach ($tiers as $idx => $tier) {
            if ($qty >= $tier['min'] && ($tier['max'] === null || $qty <= $tier['max'])) {
                return $idx;
            }
        }

        return 0;
    }

    private function enqueueAssets(): void
    {
        if ($this->assetsEnqueued) {
            return;
        }

        wp_enqueue_style('wctwp-frontend');
        wp_enqueue_script('wctwp-frontend');
        $this->assetsEnqueued = true;
    }
}
