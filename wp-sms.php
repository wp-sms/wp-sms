<?php
/**
 * Plugin Name: WSMS (formerly WP SMS)
 * Plugin URI: https://wsms.io/
 * Description: SMS & MMS Notifications, 2FA, OTP, and Integrations with E-Commerce and Form Builders
 * Version: 7.2.17
 * Author: VeronaLabs
 * Author URI: https://veronalabs.com/
 * Text Domain: wp-sms
 * Domain Path: /languages
 * GitHub Plugin URI: https://github.com/veronalabs/wp-sms
 * License: GPL-2.0+
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Requires at least: 4.1
 * Requires PHP: 7.4
 */

if (!defined('ABSPATH')) {
    exit;
} // Exit if accessed directly

/**
 * Yield to WSMS Premium (v8+) if it is active alongside v7.
 *
 * WSMS Premium includes all free features and declares the same WP_SMS_*
 * constants and compatibility shims. Stepping aside here prevents constant
 * collisions if a customer installs Premium before updating v7, and silently
 * deactivates this plugin even when it lives in a non-standard folder.
 */
if (defined('WP_PLUGIN_DIR') && file_exists(WP_PLUGIN_DIR . '/wp-sms-premium/wp-sms-premium.php')) {
    $wp_sms_premium_file           = 'wp-sms-premium/wp-sms-premium.php';
    $wp_sms_premium_site_active    = in_array($wp_sms_premium_file, (array) get_option('active_plugins', []), true);
    $wp_sms_premium_network_active = is_multisite() && array_key_exists($wp_sms_premium_file, (array) get_site_option('active_sitewide_plugins', []));

    if ($wp_sms_premium_site_active || $wp_sms_premium_network_active) {
        add_action('admin_init', function () use ($wp_sms_premium_network_active) {
            if (!function_exists('deactivate_plugins')) {
                require_once ABSPATH . 'wp-admin/includes/plugin.php';
            }

            $pluginFile  = plugin_basename(__FILE__);
            $networkWide = is_multisite() && is_plugin_active_for_network($pluginFile);

            // If free WSMS is network-active while Premium is only site-local, stay dormant on
            // this site without deactivating free WSMS for the rest of the network.
            if ($networkWide && !$wp_sms_premium_network_active) {
                return;
            }

            deactivate_plugins($pluginFile, true, $networkWide);
        });

        unset($wp_sms_premium_file, $wp_sms_premium_site_active, $wp_sms_premium_network_active);
        return;
    }

    unset($wp_sms_premium_file, $wp_sms_premium_site_active, $wp_sms_premium_network_active);
}

/**
 * Load Autoloader (handles both WP_SMS\ classes and prefixed dependencies)
 *
 * A partial or interrupted update can leave the plugin directory without the
 * generated autoloader. Returning silently makes the plugin look active while
 * loading nothing, which then surfaces as an unrelated fatal error in add-ons
 * that expect our classes. Tell the administrator what actually happened.
 */
if (file_exists(__DIR__ . '/packages/autoload.php')) {
    require_once __DIR__ . '/packages/autoload.php';
} else {
    add_action('admin_notices', function () {
        if (!current_user_can('activate_plugins')) {
            return;
        }

        printf(
            '<div class="notice notice-error"><p>%s</p></div>',
            esc_html__('WSMS could not start because some of its files are missing. This usually means an update did not finish. Reinstalling the plugin restores the missing files; your settings and data are not affected.', 'wp-sms')
        );
    });

    return;
}

/**
 * Load Plugin Defines
 */
include_once __DIR__ . '/includes/defines.php';

// Set the plugin version
define('WP_SMS_VERSION', '7.2.17');

/**
 * Load plugin Special Functions
 */
require_once WP_SMS_DIR . 'includes/functions.php';

/**
 * Load plugin option
 */
require_once WP_SMS_DIR . 'includes/class-wpsms-option.php';

/**
 * Initial gateway
 */
require_once WP_SMS_DIR . 'includes/class-wpsms-gateway.php';

/**
 * Load Plugin
 */
require WP_SMS_DIR . 'includes/class-wpsms.php';

/**
 * @return WP_SMS
 */
if (!function_exists('WPSms')) {
    function WPSms()
    {
        return WP_SMS::get_instance();
    }
}

WPSms();