<?php

declare(strict_types=1);

namespace WcTieredWholesalePricing;

use WcTieredWholesalePricing\Admin\ProductMetaBox;
use WcTieredWholesalePricing\Admin\SettingsPage;
use WcTieredWholesalePricing\Domain\CartQuantityResolver;
use WcTieredWholesalePricing\Frontend\ArchivePriceRenderer;
use WcTieredWholesalePricing\Frontend\BatchAddToCartEndpoint;
use WcTieredWholesalePricing\Frontend\BulkMatrixDataBuilder;
use WcTieredWholesalePricing\Frontend\CartPricingService;
use WcTieredWholesalePricing\Frontend\TierBarRenderer;
use WcTieredWholesalePricing\Support\LocaleHelper;
use WcTieredWholesalePricing\Support\PriceFormatter;
use WcTieredWholesalePricing\Support\ProductTierProvider;
use WcTieredWholesalePricing\Support\SettingsRepository;

defined('ABSPATH') || exit;

/**
 * Main plugin composition root wiring domain, admin, and frontend services.
 */
final class Plugin
{
    public function __construct(
        private readonly string $pluginFile,
        private readonly string $pluginUrl,
        private readonly string $version,
    ) {
    }

    public function boot(): void
    {
        add_action('init', [$this, 'loadTextDomain']);

        $settings = new SettingsRepository();
        $provider = new ProductTierProvider($settings);
        $formatter = new PriceFormatter($settings);
        $quantityResolver = new CartQuantityResolver();
        $matrixBuilder = new BulkMatrixDataBuilder($provider, $formatter, $settings);
        $cartService = new CartPricingService($provider, $quantityResolver, $settings);

        if (is_admin()) {
            (new SettingsPage($settings, $this->pluginUrl, $this->version))->register();
            (new ProductMetaBox($provider, $settings, $this->pluginUrl, $this->version))->register();
            add_filter('plugin_action_links_' . plugin_basename($this->pluginFile), [$this, 'addPluginActionLinks']);
        }

        (new TierBarRenderer($provider, $formatter, $settings, $matrixBuilder, $this->pluginUrl, $this->version))->register();
        (new ArchivePriceRenderer($provider, $formatter, $settings))->register();
        $cartService->register();
        (new BatchAddToCartEndpoint($provider, $settings, $cartService))->register();
    }

    public function loadTextDomain(): void
    {
        load_plugin_textdomain(
            LocaleHelper::TEXT_DOMAIN,
            false,
            dirname(plugin_basename($this->pluginFile)) . '/languages',
        );
    }

    /**
     * @param list<string> $links
     * @return list<string>
     */
    public function addPluginActionLinks(array $links): array
    {
        $url = admin_url('admin.php?page=' . SettingsPage::PAGE_SLUG);
        $settingsLink = '<a href="' . esc_url($url) . '">' . esc_html__('Settings', LocaleHelper::TEXT_DOMAIN) . '</a>';
        array_unshift($links, $settingsLink);

        return $links;
    }
}
