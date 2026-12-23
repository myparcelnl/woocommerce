<?php

/** @noinspection AutoloadingIssuesInspection */

/*
 * Plugin Name: MyParcelNL
 * Plugin URI: https://github.com/myparcelnl/woocommerce
 * Description: Export your WooCommerce orders to MyParcel and print labels directly from the WooCommerce admin
 * Author: MyParcel
 * Author URI: https://www.myparcel.nl
 * Version: 6.14.1
 * License: MIT
 * License URI: https://opensource.org/license/mit
 * Requires at least: 6.8
 * Requires PHP: 8.3
 * Requires Plugins: woocommerce
 * WC tested up to: 10.3
 */

declare(strict_types=1);

use Automattic\WooCommerce\Blocks\Integrations\IntegrationRegistry;
use Automattic\WooCommerce\Utilities\FeaturesUtil;
use MyParcelNL\Pdk\Base\Pdk as PdkInstance;
use MyParcelNL\Pdk\Base\PdkBootstrapper;
use MyParcelNL\Pdk\Facade\Installer;
use MyParcelNL\Pdk\Facade\Logger;
use MyParcelNL\Pdk\Facade\Pdk;
use MyParcelNL\WooCommerce\Facade\WooCommerce;
use MyParcelNL\WooCommerce\Integration\WcBlocksLoader;
use MyParcelNL\WooCommerce\Service\WordPressHookService;

use function MyParcelNL\WooCommerce\bootPdk;

require plugin_dir_path(__FILE__) . 'vendor/autoload.php';
// Composer's file-hash deduplication can cause another plugin that shares php-di to claim
// the hash first, preventing our copy of functions.php from loading. Require it explicitly.
require_once plugin_dir_path(__FILE__) . 'vendor/php-di/php-di/src/functions.php';
// Same problem with symfony/deprecation-contracts. ActiveCampaign for WooCommerce claims the
// hash but only declares AcVendor\trigger_deprecation, so the global function stays undefined
// and every Guzzle deprecation becomes a fatal error.
require_once plugin_dir_path(__FILE__) . 'vendor/symfony/deprecation-contracts/function.php';

final class MyParcelNLWooCommerce
{
    /**
     * @throws \Throwable
     */
    public function __construct()
    {
        $this->boot();

        add_action('before_woocommerce_init', [$this, 'declareWooCommerceCompatibility']);

        register_activation_hook(__FILE__, [$this, 'install']);
        add_action('init', [$this, 'initialize'], 9999);
        /**
         * Since wordpress 3.1 register_activation_hook is not called when a plugin is updated.
         * WooCommerce registers its post types and taxonomies on 'init' priority 5 and its order
         * statuses on priority 9, and migrations query orders and products, so the upgrade runs
         * after both. It stays before our own 'init' hooks on 9999.
         */
        add_action('init', [$this, 'upgrade'], 9998);

        if (!$this->getApiKey()) {
            return;
        }

        add_action('woocommerce_init', [$this, 'onWoocommerceInit'], 9999);
        add_action('woocommerce_blocks_checkout_block_registration', [$this, 'registerCheckoutBlocks']);
    }

    /**
     * Perform required tasks that initialize the plugin.
     *
     * @throws \Throwable
     */
    public function initialize(): void
    {
        /** @var WordPressHookService $hookService */
        $hookService = Pdk::get(WordPressHookService::class);
        $hookService->apply($this->getApiKey());
    }

    /**
     * Run code when WooCommerce is initialized.
     *
     * @throws \Throwable
     */
    public function onWoocommerceInit(): void
    {
        /** @var WordPressHookService $hookService */
        $hookService = Pdk::get(WordPressHookService::class);
        $hookService->onInit();
    }

    /**
     * @return void
     * @throws \Exception
     */
    public function install(): void
    {
        // Prerequisites check also runs in boot() but here we want to stop on error rather than just show a notice.
        $errors = $this->checkPrerequisites();

        if (! empty($errors)) {
            wp_die(implode('<br>', $errors), '', ['back_link' => true]);
        }

        $this->runInstaller();
    }

    /**
     * Run upgrade migrations
     *
     * @return void
     * @throws Exception
     */
    public function upgrade(): void
    {
        // 'init' fires whether or not WooCommerce is there, unlike the 'woocommerce_init' this used to run on.
        if (! WooCommerce::isActive()) {
            return;
        }

        // The install function will check whether we are installing a new plugin or upgrading an existing one and run the appropiate migrations.
        $this->runInstaller();
    }

    /**
     * Runs on every request, so an exception here takes down the whole site. A failed migration
     * stays unapplied and runs again on the next request.
     */
    private function runInstaller(): void
    {
        try {
            Installer::install();
        } catch (Throwable $exception) {
            Logger::error('Plugin install or upgrade failed; it retries on the next request.', [
                'exception' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * @param  \Automattic\WooCommerce\Blocks\Integrations\IntegrationRegistry $integrationRegistry
     *
     * @return void
     * @throws \Throwable
     */
    public function registerCheckoutBlocks(IntegrationRegistry $integrationRegistry): void
    {
        $this->initialize();

        /** @var \MyParcelNL\WooCommerce\Integration\WcBlocksLoader $loader */
        $loader = Pdk::get(WcBlocksLoader::class);
        $loader->setRegistry($integrationRegistry);
        $loader->registerBlocks(Pdk::get('wooCommerceBlocksCheckout'));
    }

    /**
     * @return void
     */
    public function declareWooCommerceCompatibility(): void
    {
        if (class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil')) {
            FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__);
            FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__);
        }
    }

    /**
     * @return void
     * @throws \Exception
     */
    private function boot(): void
    {
        $version = $this->getVersion();

        bootPdk(
            $version,
            plugin_dir_path(__FILE__),
            plugin_dir_url(__FILE__),
            constant('WP_DEBUG')
                ? PdkInstance::MODE_DEVELOPMENT
                : PdkInstance::MODE_PRODUCTION
        );

        if (! defined('MYPARCEL_WC_VERSION')) {
            define('MYPARCEL_WC_VERSION', $version);

            $errors = $this->checkPrerequisites();

            if (! empty($errors)) {
                add_action('admin_init', static function () use ($errors) {
                    add_action('admin_notices', static function () use ($errors) {
                        echo sprintf('<div class="error"><p>%s</p></div>', implode('<br>', $errors));
                    });

                    deactivate_plugins(plugin_basename(__FILE__));
                });
            }
        }
    }

    /**
     * Check if the minimum requirements are met.
     *
     * @return array
     */
    private function checkPrerequisites(): array
    {
        $errors = [];

        if (! Pdk::get('isPhpVersionSupported')) {
            $errors[] = Pdk::get('errorMessagePhpVersion');
        }

        if (! WooCommerce::isActive() || ! Pdk::get('isWooCommerceVersionSupported')) {
            $errors[] = Pdk::get('errorMessageWooCommerceVersion');
        }

        return $errors;
    }

    private function getApiKey(): ?string
    {
        $optionKey = sprintf('_%s_account', PdkBootstrapper::PLUGIN_NAMESPACE);

        return ((array) get_option($optionKey, []))['apiKey'] ?? null;
    }

    /**
     * @return string
     */
    private function getVersion(): string
    {
        $composerJson = json_decode(file_get_contents(__DIR__ . '/composer.json'), false);

        return $composerJson->version;
    }
}

new MyParcelNLWooCommerce();
