<?php

declare(strict_types=1);

/**
 * Plugin Name: WooCommerce Tiered Wholesale Pricing
 * Plugin URI: https://github.com/wuyou2001/wc-tiered-wholesale-pricing
 * Description: 1688-style tiered wholesale pricing bar for WooCommerce with mix-and-match or per-SKU quantity calculation, MOQ enforcement, and automatic site language adaptation.
 * Version: 1.1.0
 * Author: Wwnine
 * Author URI: https://github.com/wuyou2001
 * Text Domain: wc-tiered-wholesale-pricing
 * Domain Path: /languages
 * Requires at least: 6.0
 * Requires PHP: 8.1
 * WC requires at least: 7.0
 * WC tested up to: 9.6
 */

defined('ABSPATH') || exit;

// Single source of truth: read Version dynamically from plugin header.
$wctwpMeta = get_file_data(__FILE__, ['Version' => 'Version']);
$wctwpVersion = !empty($wctwpMeta['Version']) ? trim((string) $wctwpMeta['Version']) : '1.0.0';

// Declare WooCommerce HPOS & Cart/Checkout Blocks compatibility.
add_action('before_woocommerce_init', static function (): void {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__, true);
    }
});

// Silent GitHub auto-updater (background only, no settings card).
if (is_admin()) {
    require_once __DIR__ . '/includes/class-github-updater.php';
    new \WP_GitHub_Plugin_Updater(__FILE__, '', 'wuyou2001/' . basename(__DIR__));
}

// Lightweight PSR-4 autoloader for WcTieredWholesalePricing\* -> src/*.
spl_autoload_register(static function (string $class): void {
    $prefix = 'WcTieredWholesalePricing\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $file = __DIR__ . '/src/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

add_action('plugins_loaded', static function () use ($wctwpVersion): void {
    if (!class_exists('WooCommerce')) {
        if (is_admin()) {
            add_action('admin_notices', static function (): void {
                echo '<div class="notice notice-warning is-dismissible"><p>'
                    . esc_html__('WooCommerce Tiered Wholesale Pricing requires WooCommerce to be installed and active.', 'wc-tiered-wholesale-pricing')
                    . '</p></div>';
            });
        }
        return;
    }

    (new \WcTieredWholesalePricing\Plugin(__FILE__, plugin_dir_url(__FILE__), $wctwpVersion))->boot();
});
