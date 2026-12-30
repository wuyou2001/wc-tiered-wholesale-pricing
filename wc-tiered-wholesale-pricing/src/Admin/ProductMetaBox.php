<?php

declare(strict_types=1);

namespace WcTieredWholesalePricing\Admin;

use WcTieredWholesalePricing\Domain\MatrixDisplayMode;
use WcTieredWholesalePricing\Domain\PricingMode;
use WcTieredWholesalePricing\Domain\TierCollection;
use WcTieredWholesalePricing\Domain\VariableCalcMode;
use WcTieredWholesalePricing\Support\LocaleHelper;
use WcTieredWholesalePricing\Support\ProductTierProvider;
use WcTieredWholesalePricing\Support\SettingsRepository;

defined('ABSPATH') || exit;

/**
 * Adds the Tiered Pricing editor tab to WooCommerce Simple & Variable products
 * and variation override controls.
 */
final class ProductMetaBox
{
    private const NONCE_ACTION = 'wctwp_save_product_tiers';
    private const NONCE_NAME = 'wctwp_product_nonce';

    public function __construct(
        private readonly ProductTierProvider $provider,
        private readonly SettingsRepository $settings,
        private readonly string $pluginUrl,
        private readonly string $version,
    ) {
    }

    public function register(): void
    {
        add_filter('woocommerce_product_data_tabs', [$this, 'addProductDataTab']);
        add_action('woocommerce_product_data_panels', [$this, 'renderProductDataPanel']);
        add_action('woocommerce_process_product_meta', [$this, 'saveProductMeta']);

        add_action('woocommerce_product_after_variable_attributes', [$this, 'renderVariationFields'], 25, 3);
        add_action('woocommerce_save_product_variation', [$this, 'saveVariationMeta'], 10, 2);

        add_action('admin_enqueue_scripts', [$this, 'enqueueAssets']);
    }

    public function enqueueAssets(): void
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if ($screen === null || $screen->id !== 'product') {
            return;
        }

        wp_enqueue_style(
            'wctwp-admin',
            $this->pluginUrl . 'assets/css/admin.css',
            [],
            $this->version,
        );

        wp_enqueue_script(
            'wctwp-admin',
            $this->pluginUrl . 'assets/js/admin.js',
            ['jquery'],
            $this->version,
            true,
        );

        wp_localize_script('wctwp-admin', 'wctwpAdminConfig', [
            'currencySymbol' => function_exists('get_woocommerce_currency_symbol')
                ? html_entity_decode(get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8')
                : '$',
            'defaultUnit' => $this->settings->getDefaultUnitLabel(),
            'isChinese' => LocaleHelper::isChineseLocale(),
            'accentColor' => $this->settings->getAccentColor(),
            'i18n' => [
                'remove' => __('Remove', LocaleHelper::TEXT_DOMAIN),
                'auto' => __('Auto', LocaleHelper::TEXT_DOMAIN),
                'emptyPreview' => __('Add tiers below to preview the 1688-style pricing bar.', LocaleHelper::TEXT_DOMAIN),
                'percentSuffix' => __('% OFF', LocaleHelper::TEXT_DOMAIN),
            ],
        ]);
    }

    /**
     * @param array<string, array<string, mixed>> $tabs
     * @return array<string, array<string, mixed>>
     */
    public function addProductDataTab(array $tabs): array
    {
        $tabs['wctwp_tiered_pricing'] = [
            'label' => __('Tiered Pricing', LocaleHelper::TEXT_DOMAIN),
            'target' => 'wctwp_tiered_pricing_panel',
            'class' => ['show_if_simple', 'show_if_variable'],
            'priority' => 25,
        ];

        return $tabs;
    }

    public function renderProductDataPanel(): void
    {
        global $post;
        if (!$post instanceof \WP_Post) {
            return;
        }

        $product = wc_get_product($post->ID);
        if (!$product instanceof \WC_Product) {
            return;
        }

        $enabled = (string) $product->get_meta(ProductTierProvider::META_ENABLED, true) === 'yes';
        $pricingMode = PricingMode::fromString((string) $product->get_meta(ProductTierProvider::META_PRICING_MODE, true));
        $calcMode = VariableCalcMode::fromProductString((string) $product->get_meta(ProductTierProvider::META_CALC_MODE, true));
        $matrixMode = MatrixDisplayMode::fromProductString((string) $product->get_meta(ProductTierProvider::META_MATRIX_MODE, true));
        $unitLabel = (string) $product->get_meta(ProductTierProvider::META_UNIT_LABEL, true);
        $tiers = TierCollection::fromJson((string) $product->get_meta(ProductTierProvider::META_TIERS_JSON, true), $pricingMode);
        $globalCalcLabel = $this->settings->getVariableCalcMode() === VariableCalcMode::COMBINED
            ? __('Mix & Match (Combine Variations)', LocaleHelper::TEXT_DOMAIN)
            : __('Per Variation (Independent SKU)', LocaleHelper::TEXT_DOMAIN);
        $globalMatrixLabel = match ($this->settings->getMatrixDisplayMode()) {
            MatrixDisplayMode::INLINE => __('Inline Matrix', LocaleHelper::TEXT_DOMAIN),
            MatrixDisplayMode::OFF => __('Off', LocaleHelper::TEXT_DOMAIN),
            default => __('Popup Modal Button', LocaleHelper::TEXT_DOMAIN),
        };
        ?>
        <div id="wctwp_tiered_pricing_panel" class="panel woocommerce_options_panel wctwp-panel">
            <?php wp_nonce_field(self::NONCE_ACTION, self::NONCE_NAME); ?>

            <div class="options_group">
                <p class="form-field">
                    <label for="wctwp_enabled"><?php echo esc_html__('Enable Tiered Pricing', LocaleHelper::TEXT_DOMAIN); ?></label>
                    <input type="checkbox" id="wctwp_enabled" name="_wctwp_enabled" value="yes" <?php checked($enabled); ?> />
                    <span class="description"><?php echo esc_html__('Display horizontal wholesale price tiers and calculate cart prices by quantity.', LocaleHelper::TEXT_DOMAIN); ?></span>
                </p>

                <p class="form-field">
                    <label for="wctwp_pricing_mode"><?php echo esc_html__('Tier Value Type', LocaleHelper::TEXT_DOMAIN); ?></label>
                    <select id="wctwp_pricing_mode" name="_wctwp_pricing_mode" class="select short">
                        <option value="<?php echo esc_attr(PricingMode::FIXED->value); ?>" <?php selected($pricingMode->value, PricingMode::FIXED->value); ?>>
                            <?php echo esc_html__('Fixed Unit Price', LocaleHelper::TEXT_DOMAIN); ?>
                        </option>
                        <option value="<?php echo esc_attr(PricingMode::PERCENTAGE_OFF->value); ?>" <?php selected($pricingMode->value, PricingMode::PERCENTAGE_OFF->value); ?>>
                            <?php echo esc_html__('Percentage Discount (%)', LocaleHelper::TEXT_DOMAIN); ?>
                        </option>
                    </select>
                </p>

                <p class="form-field show_if_simple show_if_variable">
                    <label for="wctwp_calc_mode"><?php echo esc_html__('Variable Quantity Mode', LocaleHelper::TEXT_DOMAIN); ?></label>
                    <select id="wctwp_calc_mode" name="_wctwp_calc_mode" class="select short">
                        <option value="<?php echo esc_attr(VariableCalcMode::INHERIT->value); ?>" <?php selected($calcMode->value, VariableCalcMode::INHERIT->value); ?>>
                            <?php
                            echo esc_html(
                                sprintf(
                                    __('Follow Global (%s)', LocaleHelper::TEXT_DOMAIN),
                                    $globalCalcLabel,
                                ),
                            );
                            ?>
                        </option>
                        <option value="<?php echo esc_attr(VariableCalcMode::COMBINED->value); ?>" <?php selected($calcMode->value, VariableCalcMode::COMBINED->value); ?>>
                            <?php echo esc_html__('Mix & Match (Combine quantities across variations)', LocaleHelper::TEXT_DOMAIN); ?>
                        </option>
                        <option value="<?php echo esc_attr(VariableCalcMode::PER_VARIATION->value); ?>" <?php selected($calcMode->value, VariableCalcMode::PER_VARIATION->value); ?>>
                            <?php echo esc_html__('Per Variation (Independent SKU quantity)', LocaleHelper::TEXT_DOMAIN); ?>
                        </option>
                    </select>
                </p>

                <p class="form-field show_if_simple show_if_variable">
                    <label for="wctwp_matrix_mode"><?php echo esc_html__('Bulk Variation Matrix', LocaleHelper::TEXT_DOMAIN); ?></label>
                    <select id="wctwp_matrix_mode" name="_wctwp_matrix_mode" class="select short">
                        <option value="<?php echo esc_attr(MatrixDisplayMode::INHERIT->value); ?>" <?php selected($matrixMode->value, MatrixDisplayMode::INHERIT->value); ?>>
                            <?php
                            echo esc_html(
                                sprintf(
                                    __('Follow Global (%s)', LocaleHelper::TEXT_DOMAIN),
                                    $globalMatrixLabel,
                                ),
                            );
                            ?>
                        </option>
                        <option value="<?php echo esc_attr(MatrixDisplayMode::MODAL->value); ?>" <?php selected($matrixMode->value, MatrixDisplayMode::MODAL->value); ?>>
                            <?php echo esc_html__('Popup Modal Button under Tier Bar', LocaleHelper::TEXT_DOMAIN); ?>
                        </option>
                        <option value="<?php echo esc_attr(MatrixDisplayMode::INLINE->value); ?>" <?php selected($matrixMode->value, MatrixDisplayMode::INLINE->value); ?>>
                            <?php echo esc_html__('Inline Matrix directly on page', LocaleHelper::TEXT_DOMAIN); ?>
                        </option>
                        <option value="<?php echo esc_attr(MatrixDisplayMode::OFF->value); ?>" <?php selected($matrixMode->value, MatrixDisplayMode::OFF->value); ?>>
                            <?php echo esc_html__('Off (Tier Bar Only)', LocaleHelper::TEXT_DOMAIN); ?>
                        </option>
                    </select>
                </p>

                <p class="form-field">
                    <label for="wctwp_unit_label"><?php echo esc_html__('Unit Label (Optional)', LocaleHelper::TEXT_DOMAIN); ?></label>
                    <input type="text" id="wctwp_unit_label" name="_wctwp_unit_label" value="<?php echo esc_attr($unitLabel); ?>" class="short" placeholder="<?php echo esc_attr($this->settings->getDefaultUnitLabel()); ?>" />
                    <span class="description"><?php echo esc_html__('Leave empty to use global/locale default.', LocaleHelper::TEXT_DOMAIN); ?></span>
                </p>
            </div>

            <div class="wctwp-editor-section">
                <div class="wctwp-editor-toolbar">
                    <strong><?php echo esc_html__('Pricing Tiers', LocaleHelper::TEXT_DOMAIN); ?></strong>
                    <div class="wctwp-toolbar-actions">
                        <button type="button" class="button wctwp-apply-preset" data-target="product">
                            <?php echo esc_html__('Apply 3-Tier Preset', LocaleHelper::TEXT_DOMAIN); ?>
                        </button>
                        <button type="button" class="button button-primary wctwp-add-tier" data-target="product">
                            <?php echo esc_html__('+ Add Tier', LocaleHelper::TEXT_DOMAIN); ?>
                        </button>
                    </div>
                </div>

                <table class="widefat striped wctwp-tiers-table" id="wctwp_product_tiers_table">
                    <thead>
                        <tr>
                            <th><?php echo esc_html__('Min Qty', LocaleHelper::TEXT_DOMAIN); ?></th>
                            <th><?php echo esc_html__('Max Qty (Blank = ∞)', LocaleHelper::TEXT_DOMAIN); ?></th>
                            <th class="wctwp-value-col-header"><?php echo esc_html__('Unit Price / Discount %', LocaleHelper::TEXT_DOMAIN); ?></th>
                            <th><?php echo esc_html__('Custom Range Label (Optional)', LocaleHelper::TEXT_DOMAIN); ?></th>
                            <th style="width: 80px;"><?php echo esc_html__('Action', LocaleHelper::TEXT_DOMAIN); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php
                        $rows = $tiers->all();
                        if ($rows === []) {
                            $this->renderTierRow('_wctwp_tiers[0]', 1, null, '', '');
                        } else {
                            foreach ($rows as $index => $tier) {
                                $this->renderTierRow(
                                    '_wctwp_tiers[' . $index . ']',
                                    $tier->minQty,
                                    $tier->maxQty,
                                    (string) $tier->value,
                                    $tier->customLabel,
                                );
                            }
                        }
                        ?>
                    </tbody>
                </table>

                <div class="wctwp-admin-preview-box">
                    <span class="wctwp-preview-caption"><?php echo esc_html__('Live Bar Preview:', LocaleHelper::TEXT_DOMAIN); ?></span>
                    <div id="wctwp_admin_live_preview" class="wctwp-admin-live-preview"></div>
                </div>
            </div>
        </div>
        <?php
    }

    /**
     * Renders compact per-variation tier override controls inside each variation accordion.
     *
     * @param array<string, mixed> $variationData
     */
    public function renderVariationFields(int $loop, array $variationData, \WP_Post $variation): void
    {
        $varProduct = wc_get_product($variation->ID);
        if (!$varProduct instanceof \WC_Product) {
            return;
        }

        $override = (string) $varProduct->get_meta(ProductTierProvider::META_VAR_OVERRIDE, true) === 'yes';
        $mode = PricingMode::fromString((string) $varProduct->get_meta(ProductTierProvider::META_PRICING_MODE, true));
        $tiers = TierCollection::fromJson((string) $varProduct->get_meta(ProductTierProvider::META_TIERS_JSON, true), $mode);
        ?>
        <div class="wctwp-variation-box form-row form-row-full">
            <p class="form-field">
                <label>
                    <input type="checkbox" class="checkbox wctwp-var-override-toggle" name="_wctwp_var_override[<?php echo esc_attr((string) $loop); ?>]" value="yes" <?php checked($override); ?> />
                    <strong><?php echo esc_html__('Override parent tiered pricing for this variation', LocaleHelper::TEXT_DOMAIN); ?></strong>
                </label>
            </p>

            <div class="wctwp-var-override-panel" style="<?php echo $override ? '' : 'display:none;'; ?>">
                <p class="form-field form-row form-row-first">
                    <label><?php echo esc_html__('Tier Value Type', LocaleHelper::TEXT_DOMAIN); ?></label>
                    <select name="_wctwp_var_pricing_mode[<?php echo esc_attr((string) $loop); ?>]">
                        <option value="<?php echo esc_attr(PricingMode::FIXED->value); ?>" <?php selected($mode->value, PricingMode::FIXED->value); ?>>
                            <?php echo esc_html__('Fixed Unit Price', LocaleHelper::TEXT_DOMAIN); ?>
                        </option>
                        <option value="<?php echo esc_attr(PricingMode::PERCENTAGE_OFF->value); ?>" <?php selected($mode->value, PricingMode::PERCENTAGE_OFF->value); ?>>
                            <?php echo esc_html__('Percentage Discount (%)', LocaleHelper::TEXT_DOMAIN); ?>
                        </option>
                    </select>
                </p>

                <div class="wctwp-var-table-wrap">
                    <table class="widefat striped wctwp-tiers-table wctwp-var-tiers-table" data-loop="<?php echo esc_attr((string) $loop); ?>">
                        <thead>
                            <tr>
                                <th><?php echo esc_html__('Min Qty', LocaleHelper::TEXT_DOMAIN); ?></th>
                                <th><?php echo esc_html__('Max Qty', LocaleHelper::TEXT_DOMAIN); ?></th>
                                <th><?php echo esc_html__('Value', LocaleHelper::TEXT_DOMAIN); ?></th>
                                <th><?php echo esc_html__('Custom Label', LocaleHelper::TEXT_DOMAIN); ?></th>
                                <th><?php echo esc_html__('Action', LocaleHelper::TEXT_DOMAIN); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php
                            $rows = $tiers->all();
                            if ($rows === []) {
                                $this->renderTierRow('_wctwp_var_tiers[' . $loop . '][0]', 1, null, '', '');
                            } else {
                                foreach ($rows as $index => $tier) {
                                    $this->renderTierRow(
                                        '_wctwp_var_tiers[' . $loop . '][' . $index . ']',
                                        $tier->minQty,
                                        $tier->maxQty,
                                        (string) $tier->value,
                                        $tier->customLabel,
                                    );
                                }
                            }
                            ?>
                        </tbody>
                    </table>
                    <button type="button" class="button wctwp-add-var-tier" data-loop="<?php echo esc_attr((string) $loop); ?>">
                        <?php echo esc_html__('+ Add Variation Tier', LocaleHelper::TEXT_DOMAIN); ?>
                    </button>
                </div>
            </div>
        </div>
        <?php
    }

    public function saveProductMeta(int $postId): void
    {
        if (
            !isset($_POST[self::NONCE_NAME])
            || !wp_verify_nonce(sanitize_text_field(wp_unslash((string) $_POST[self::NONCE_NAME])), self::NONCE_ACTION)
        ) {
            return;
        }

        if (!current_user_can('edit_post', $postId)) {
            return;
        }

        $product = wc_get_product($postId);
        if (!$product instanceof \WC_Product) {
            return;
        }

        $enabled = !empty($_POST['_wctwp_enabled']) ? 'yes' : 'no';
        $pricingMode = isset($_POST['_wctwp_pricing_mode'])
            ? PricingMode::fromString(sanitize_key(wp_unslash((string) $_POST['_wctwp_pricing_mode'])))
            : PricingMode::FIXED;
        $calcMode = isset($_POST['_wctwp_calc_mode'])
            ? VariableCalcMode::fromProductString(sanitize_key(wp_unslash((string) $_POST['_wctwp_calc_mode'])))
            : VariableCalcMode::INHERIT;
        $matrixMode = isset($_POST['_wctwp_matrix_mode'])
            ? MatrixDisplayMode::fromProductString(sanitize_key(wp_unslash((string) $_POST['_wctwp_matrix_mode'])))
            : MatrixDisplayMode::INHERIT;
        $unitLabel = isset($_POST['_wctwp_unit_label'])
            ? sanitize_text_field(wp_unslash((string) $_POST['_wctwp_unit_label']))
            : '';

        $rawRows = isset($_POST['_wctwp_tiers']) && is_array($_POST['_wctwp_tiers'])
            ? $this->sanitizeSubmittedRows(wp_unslash($_POST['_wctwp_tiers']))
            : [];

        $collection = TierCollection::fromArray($rawRows, $pricingMode);

        $product->update_meta_data(ProductTierProvider::META_ENABLED, $enabled);
        $product->update_meta_data(ProductTierProvider::META_PRICING_MODE, $pricingMode->value);
        $product->update_meta_data(ProductTierProvider::META_CALC_MODE, $calcMode->value);
        $product->update_meta_data(ProductTierProvider::META_MATRIX_MODE, $matrixMode->value);
        $product->update_meta_data(ProductTierProvider::META_UNIT_LABEL, $unitLabel);
        $product->update_meta_data(ProductTierProvider::META_TIERS_JSON, $collection->toJson());
        $product->save_meta_data();
    }

    public function saveVariationMeta(int $variationId, int $loop): void
    {
        if (!current_user_can('edit_post', $variationId)) {
            return;
        }

        $variation = wc_get_product($variationId);
        if (!$variation instanceof \WC_Product) {
            return;
        }

        $override = isset($_POST['_wctwp_var_override'][$loop]) && $_POST['_wctwp_var_override'][$loop] === 'yes' ? 'yes' : 'no';
        $modeRaw = isset($_POST['_wctwp_var_pricing_mode'][$loop])
            ? sanitize_key(wp_unslash((string) $_POST['_wctwp_var_pricing_mode'][$loop]))
            : PricingMode::FIXED->value;
        $mode = PricingMode::fromString($modeRaw);

        $rawRows = [];
        if (isset($_POST['_wctwp_var_tiers'][$loop]) && is_array($_POST['_wctwp_var_tiers'][$loop])) {
            $rawRows = $this->sanitizeSubmittedRows(wp_unslash($_POST['_wctwp_var_tiers'][$loop]));
        }

        $collection = TierCollection::fromArray($rawRows, $mode);

        $variation->update_meta_data(ProductTierProvider::META_VAR_OVERRIDE, $override);
        $variation->update_meta_data(ProductTierProvider::META_PRICING_MODE, $mode->value);
        $variation->update_meta_data(ProductTierProvider::META_TIERS_JSON, $collection->toJson());
        $variation->save_meta_data();
    }

    private function renderTierRow(string $namePrefix, int $min, ?int $max, string $value, string $label): void
    {
        ?>
        <tr class="wctwp-tier-row">
            <td>
                <input type="number" min="1" step="1" name="<?php echo esc_attr($namePrefix . '[min]'); ?>" value="<?php echo esc_attr((string) $min); ?>" class="wctwp-input-min" required />
            </td>
            <td>
                <input type="number" min="1" step="1" name="<?php echo esc_attr($namePrefix . '[max]'); ?>" value="<?php echo esc_attr($max !== null ? (string) $max : ''); ?>" class="wctwp-input-max" placeholder="∞" />
            </td>
            <td>
                <input type="number" min="0" step="any" name="<?php echo esc_attr($namePrefix . '[value]'); ?>" value="<?php echo esc_attr($value); ?>" class="wctwp-input-value" placeholder="0.00" />
            </td>
            <td>
                <input type="text" name="<?php echo esc_attr($namePrefix . '[label]'); ?>" value="<?php echo esc_attr($label); ?>" class="wctwp-input-label" placeholder="<?php echo esc_attr__('Auto', LocaleHelper::TEXT_DOMAIN); ?>" />
            </td>
            <td>
                <button type="button" class="button wctwp-remove-tier"><?php echo esc_html__('Remove', LocaleHelper::TEXT_DOMAIN); ?></button>
            </td>
        </tr>
        <?php
    }

    /**
     * @param array<int|string, mixed> $rows
     * @return list<array{min: int, max: int|null, value: float, label: string}>
     */
    private function sanitizeSubmittedRows(array $rows): array
    {
        $sanitized = [];

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $minRaw = $row['min'] ?? '';
            $valRaw = $row['value'] ?? '';
            if (!is_numeric($minRaw) || !is_numeric($valRaw)) {
                continue;
            }

            $maxRaw = $row['max'] ?? '';
            $max = ($maxRaw !== '' && is_numeric($maxRaw)) ? (int) $maxRaw : null;

            $sanitized[] = [
                'min' => (int) $minRaw,
                'max' => $max,
                'value' => (float) $valRaw,
                'label' => isset($row['label']) ? sanitize_text_field((string) $row['label']) : '',
            ];
        }

        return $sanitized;
    }
}
