<?php

declare(strict_types=1);

namespace WcTieredWholesalePricing\Admin;

use WcTieredWholesalePricing\Domain\ArchiveDisplayMode;
use WcTieredWholesalePricing\Domain\MatrixDisplayMode;
use WcTieredWholesalePricing\Domain\VariableCalcMode;
use WcTieredWholesalePricing\Support\LocaleHelper;
use WcTieredWholesalePricing\Support\SettingsRepository;

defined('ABSPATH') || exit;

/**
 * Registers and renders the WooCommerce -> Tiered Pricing settings page.
 */
final class SettingsPage
{
    public const PAGE_SLUG = 'wc-tiered-wholesale-pricing';

    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly string $pluginUrl,
        private readonly string $version,
    ) {
    }

    public function register(): void
    {
        add_action('admin_menu', [$this, 'addSubmenu'], 60);
        add_action('admin_init', [$this, 'registerSettings']);
        add_action('admin_enqueue_scripts', [$this, 'enqueueAssets']);
    }

    public function addSubmenu(): void
    {
        add_submenu_page(
            'woocommerce',
            __('Tiered Pricing', LocaleHelper::TEXT_DOMAIN),
            __('Tiered Pricing', LocaleHelper::TEXT_DOMAIN),
            'manage_woocommerce',
            self::PAGE_SLUG,
            [$this, 'renderPage'],
        );
    }

    public function registerSettings(): void
    {
        register_setting(
            'wctwp_settings_group',
            SettingsRepository::OPTION_KEY,
            [
                'type' => 'array',
                'sanitize_callback' => [$this, 'sanitizeCallback'],
                'default' => $this->settings->defaults(),
            ],
        );
    }

    /**
     * @param mixed $rawInput
     * @return array<string, mixed>
     */
    public function sanitizeCallback(mixed $rawInput): array
    {
        if (!is_array($rawInput)) {
            return $this->settings->defaults();
        }

        return $this->settings->sanitize($rawInput);
    }

    public function enqueueAssets(string $hookSuffix): void
    {
        if ($hookSuffix !== 'woocommerce_page_' . self::PAGE_SLUG) {
            return;
        }

        wp_enqueue_style(
            'wctwp-admin',
            $this->pluginUrl . 'assets/css/admin.css',
            [],
            $this->version,
        );
    }

    public function renderPage(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }

        $options = $this->settings->all();
        $autoUnit = LocaleHelper::getDefaultUnitLabel();
        ?>
        <div class="wrap wctwp-settings-wrap">
            <h1><?php echo esc_html__('Tiered Wholesale Pricing Settings', LocaleHelper::TEXT_DOMAIN); ?></h1>
            <p class="description">
                <?php echo esc_html__('Configure default tiered calculation rules, display placement, and module styling. All theme layouts remain untouched.', LocaleHelper::TEXT_DOMAIN); ?>
            </p>

            <form method="post" action="options.php" class="wctwp-settings-form">
                <?php settings_fields('wctwp_settings_group'); ?>

                <div class="wctwp-card">
                    <h2><?php echo esc_html__('Calculation & Cart Rules', LocaleHelper::TEXT_DOMAIN); ?></h2>
                    <table class="form-table" role="presentation">
                        <tr>
                            <th scope="row">
                                <label for="wctwp_variable_calc_mode"><?php echo esc_html__('Variable Product Mode', LocaleHelper::TEXT_DOMAIN); ?></label>
                            </th>
                            <td>
                                <select id="wctwp_variable_calc_mode" name="<?php echo esc_attr(SettingsRepository::OPTION_KEY . '[variable_calc_mode]'); ?>">
                                    <option value="<?php echo esc_attr(VariableCalcMode::COMBINED->value); ?>" <?php selected((string) $options['variable_calc_mode'], VariableCalcMode::COMBINED->value); ?>>
                                        <?php echo esc_html__('Mix & Match — Combine quantities across all variations of the same product (Recommended)', LocaleHelper::TEXT_DOMAIN); ?>
                                    </option>
                                    <option value="<?php echo esc_attr(VariableCalcMode::PER_VARIATION->value); ?>" <?php selected((string) $options['variable_calc_mode'], VariableCalcMode::PER_VARIATION->value); ?>>
                                        <?php echo esc_html__('Per Variation — Calculate each SKU quantity independently', LocaleHelper::TEXT_DOMAIN); ?>
                                    </option>
                                </select>
                                <p class="description">
                                    <?php echo esc_html__('Can also be overridden individually on each variable product edit page.', LocaleHelper::TEXT_DOMAIN); ?>
                                </p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><?php echo esc_html__('Enforce MOQ', LocaleHelper::TEXT_DOMAIN); ?></th>
                            <td>
                                <label>
                                    <input type="checkbox" name="<?php echo esc_attr(SettingsRepository::OPTION_KEY . '[enforce_moq]'); ?>" value="1" <?php checked(!empty($options['enforce_moq'])); ?> />
                                    <?php echo esc_html__('Require cart/add-to-cart quantity to meet at least the first tier minimum', LocaleHelper::TEXT_DOMAIN); ?>
                                </label>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">
                                <label for="wctwp_archive_display_mode"><?php echo esc_html__('Shop / Loop Price Format', LocaleHelper::TEXT_DOMAIN); ?></label>
                            </th>
                            <td>
                                <select id="wctwp_archive_display_mode" name="<?php echo esc_attr(SettingsRepository::OPTION_KEY . '[archive_display_mode]'); ?>">
                                    <option value="<?php echo esc_attr(ArchiveDisplayMode::RANGE->value); ?>" <?php selected((string) $options['archive_display_mode'], ArchiveDisplayMode::RANGE->value); ?>>
                                        <?php echo esc_html__('Price Range (e.g. ¥59.9 - ¥64.9)', LocaleHelper::TEXT_DOMAIN); ?>
                                    </option>
                                    <option value="<?php echo esc_attr(ArchiveDisplayMode::MIN_FROM->value); ?>" <?php selected((string) $options['archive_display_mode'], ArchiveDisplayMode::MIN_FROM->value); ?>>
                                        <?php echo esc_html__('Lowest Tier From (e.g. From ¥59.9)', LocaleHelper::TEXT_DOMAIN); ?>
                                    </option>
                                    <option value="<?php echo esc_attr(ArchiveDisplayMode::NONE->value); ?>" <?php selected((string) $options['archive_display_mode'], ArchiveDisplayMode::NONE->value); ?>>
                                        <?php echo esc_html__('Keep WooCommerce Default', LocaleHelper::TEXT_DOMAIN); ?>
                                    </option>
                                </select>
                            </td>
                        </tr>
                    </table>
                </div>

                <div class="wctwp-card">
                    <h2><?php echo esc_html__('Module Display & Typography', LocaleHelper::TEXT_DOMAIN); ?></h2>
                    <table class="form-table" role="presentation">
                        <tr>
                            <th scope="row">
                                <label for="wctwp_display_position"><?php echo esc_html__('Single Product Position', LocaleHelper::TEXT_DOMAIN); ?></label>
                            </th>
                            <td>
                                <select id="wctwp_display_position" name="<?php echo esc_attr(SettingsRepository::OPTION_KEY . '[display_position]'); ?>">
                                    <option value="<?php echo esc_attr(SettingsRepository::POS_AFTER_PRICE); ?>" <?php selected((string) $options['display_position'], SettingsRepository::POS_AFTER_PRICE); ?>>
                                        <?php echo esc_html__('After Product Price (Recommended)', LocaleHelper::TEXT_DOMAIN); ?>
                                    </option>
                                    <option value="<?php echo esc_attr(SettingsRepository::POS_BEFORE_CART_FORM); ?>" <?php selected((string) $options['display_position'], SettingsRepository::POS_BEFORE_CART_FORM); ?>>
                                        <?php echo esc_html__('Before Add-to-Cart Form', LocaleHelper::TEXT_DOMAIN); ?>
                                    </option>
                                    <option value="<?php echo esc_attr(SettingsRepository::POS_BEFORE_ADD_BTN); ?>" <?php selected((string) $options['display_position'], SettingsRepository::POS_BEFORE_ADD_BTN); ?>>
                                        <?php echo esc_html__('Before Add-to-Cart Button', LocaleHelper::TEXT_DOMAIN); ?>
                                    </option>
                                    <option value="<?php echo esc_attr(SettingsRepository::POS_SHORTCODE_ONLY); ?>" <?php selected((string) $options['display_position'], SettingsRepository::POS_SHORTCODE_ONLY); ?>>
                                        <?php echo esc_html__('Shortcode Only ([wc_tiered_pricing])', LocaleHelper::TEXT_DOMAIN); ?>
                                    </option>
                                </select>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">
                                <label for="wctwp_matrix_display_mode"><?php echo esc_html__('Bulk Variation Matrix', LocaleHelper::TEXT_DOMAIN); ?></label>
                            </th>
                            <td>
                                <select id="wctwp_matrix_display_mode" name="<?php echo esc_attr(SettingsRepository::OPTION_KEY . '[matrix_display_mode]'); ?>">
                                    <option value="<?php echo esc_attr(MatrixDisplayMode::MODAL->value); ?>" <?php selected((string) ($options['matrix_display_mode'] ?? MatrixDisplayMode::MODAL->value), MatrixDisplayMode::MODAL->value); ?>>
                                        <?php echo esc_html__('Popup Drawer / Modal Button under Tier Bar (Recommended)', LocaleHelper::TEXT_DOMAIN); ?>
                                    </option>
                                    <option value="<?php echo esc_attr(MatrixDisplayMode::INLINE->value); ?>" <?php selected((string) ($options['matrix_display_mode'] ?? MatrixDisplayMode::MODAL->value), MatrixDisplayMode::INLINE->value); ?>>
                                        <?php echo esc_html__('Inline Matrix directly on product page', LocaleHelper::TEXT_DOMAIN); ?>
                                    </option>
                                    <option value="<?php echo esc_attr(MatrixDisplayMode::OFF->value); ?>" <?php selected((string) ($options['matrix_display_mode'] ?? MatrixDisplayMode::MODAL->value), MatrixDisplayMode::OFF->value); ?>>
                                        <?php echo esc_html__('Off (Tier Bar Only)', LocaleHelper::TEXT_DOMAIN); ?>
                                    </option>
                                </select>
                                <p class="description">
                                    <?php echo esc_html__('Allows buyers to select quantities across multiple colors/sizes in one batch on variable products.', LocaleHelper::TEXT_DOMAIN); ?>
                                </p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">
                                <label for="wctwp_accent_color"><?php echo esc_html__('Highlight Price Color', LocaleHelper::TEXT_DOMAIN); ?></label>
                            </th>
                            <td>
                                <input id="wctwp_accent_color" type="color" name="<?php echo esc_attr(SettingsRepository::OPTION_KEY . '[accent_color]'); ?>" value="<?php echo esc_attr((string) $options['accent_color']); ?>" />
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">
                                <label for="wctwp_default_unit"><?php echo esc_html__('Quantity Unit Label', LocaleHelper::TEXT_DOMAIN); ?></label>
                            </th>
                            <td>
                                <input id="wctwp_default_unit" type="text" class="regular-text" name="<?php echo esc_attr(SettingsRepository::OPTION_KEY . '[default_unit]'); ?>" value="<?php echo esc_attr((string) $options['default_unit']); ?>" placeholder="<?php echo esc_attr($autoUnit); ?>" />
                                <p class="description">
                                    <?php
                                    echo esc_html(
                                        sprintf(
                                            __('Leave blank to auto-detect from site language (currently: %s).', LocaleHelper::TEXT_DOMAIN),
                                            $autoUnit,
                                        ),
                                    );
                                    ?>
                                </p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><?php echo esc_html__('Price Formatting & Hints', LocaleHelper::TEXT_DOMAIN); ?></th>
                            <td>
                                <fieldset class="wctwp-checkbox-stack">
                                    <label>
                                        <input type="checkbox" name="<?php echo esc_attr(SettingsRepository::OPTION_KEY . '[strip_trailing_zeros]'); ?>" value="1" <?php checked(!empty($options['strip_trailing_zeros'])); ?> />
                                        <?php echo esc_html__('Trim trailing decimal zeros in tier bar (e.g. 64.90 → 64.9)', LocaleHelper::TEXT_DOMAIN); ?>
                                    </label>
                                    <label>
                                        <input type="checkbox" name="<?php echo esc_attr(SettingsRepository::OPTION_KEY . '[show_subtotal_hint]'); ?>" value="1" <?php checked(!empty($options['show_subtotal_hint'])); ?> />
                                        <?php echo esc_html__('Show live matched unit price & subtotal hint below the tier bar', LocaleHelper::TEXT_DOMAIN); ?>
                                    </label>
                                    <label>
                                        <input type="checkbox" name="<?php echo esc_attr(SettingsRepository::OPTION_KEY . '[hide_default_price]'); ?>" value="1" <?php checked(!empty($options['hide_default_price'])); ?> />
                                        <?php echo esc_html__('Hide theme default single product price when tiers are active', LocaleHelper::TEXT_DOMAIN); ?>
                                    </label>
                                </fieldset>
                            </td>
                        </tr>
                    </table>
                </div>

                <?php submit_button(); ?>
            </form>
        </div>
        <?php
    }
}
