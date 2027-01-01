<?php

namespace WP_SMS\Admin\V8Bridge;

use WP_SMS\Admin\LicenseManagement\LicenseHelper;
use WP_SMS\Admin\LicenseManagement\Plugin\PluginHelper;

if (!defined('ABSPATH')) exit;

/**
 * What the "WSMS 8.0 is ready" bridge needs to know: whether WordPress.org lists an 8.x
 * version, whether this site can run it, whether the automatic update to it is held, and
 * whether the site has a v7 Pro or add-on licence.
 *
 * Everything that decides is a static method that takes its inputs, so it can be tested
 * without WordPress.org or a clock.
 */
class V8Release
{
    /** WSMS 8.0's own requirements (its plugin header). */
    const MIN_PHP = '8.1';
    const MIN_WP = '6.9';

    /** Days the automatic update to 8.x waits after the site first sees it offered. */
    const HOLD_DAYS = 30;

    /** Days a dismissed notice stays away (WordPress.org guideline 11). */
    const DISMISS_DAYS = 30;

    const API_URL = 'https://api.wordpress.org/plugins/info/1.0/wp-sms.json';
    const PACKAGE_HOST = 'downloads.wordpress.org';

    const TRANSIENT_RELEASE = 'wp_sms_v8_release';
    const OPTION_FIRST_SEEN = 'wp_sms_v8_first_offered_at';
    const OPTION_ALLOW_NOW = 'wp_sms_v8_auto_update_allowed';
    const META_DISMISSED = 'wp_sms_v8_notice_dismissed_at';

    /**
     * The newest stable 8.x (or later) release in a WordPress.org `versions` map.
     *
     * @param mixed $versions The `versions` map: version => ZIP URL.
     * @return array|null ['version' => '8.0.1', 'package' => 'https://downloads.wordpress.org/…'] or null.
     */
    public static function pickVersion($versions)
    {
        if (!is_array($versions)) {
            return null;
        }

        $best = null;

        foreach ($versions as $version => $package) {
            $version = (string)$version;

            if (!preg_match('/^\d+(\.\d+)*$/', $version)) {
                continue; // trunk, 8.0-beta1, 8.0.0-rc.2, 8.0-alpha …
            }

            if (self::majorOf($version) < 8 || !is_string($package) || !self::isAllowedPackage($package)) {
                continue;
            }

            if ($best === null || version_compare($version, $best['version'], '>')) {
                $best = ['version' => $version, 'package' => $package];
            }
        }

        return $best;
    }

    /**
     * @param string $version
     * @return int
     */
    public static function majorOf($version)
    {
        return (int)strtok((string)$version, '.');
    }

    /**
     * A plugin ZIP is installed only from WordPress.org (guideline 8), over HTTPS.
     *
     * @param string $url
     * @return bool
     */
    public static function isAllowedPackage($url)
    {
        $parts = wp_parse_url((string)$url);

        return is_array($parts)
            && isset($parts['scheme'], $parts['host'], $parts['path'])
            && strtolower($parts['scheme']) === 'https'
            && strtolower($parts['host']) === self::PACKAGE_HOST
            && strpos($parts['path'], '/plugin/wp-sms.') === 0
            && substr($parts['path'], -4) === '.zip';
    }

    /**
     * The WordPress.org download URL for a version.
     *
     * @param string $version
     * @return string
     */
    public static function packageUrl($version)
    {
        return 'https://' . self::PACKAGE_HOST . '/plugin/wp-sms.' . rawurlencode((string)$version) . '.zip';
    }

    /**
     * Can a site on these versions run 8.0?
     *
     * @param string $php
     * @param string $wp
     * @return array{php: bool, wp: bool}
     */
    public static function checkRequirements($php, $wp)
    {
        return [
            'php' => version_compare(self::shortVersion($php), self::MIN_PHP, '>='),
            'wp'  => version_compare(self::shortVersion($wp), self::MIN_WP, '>='),
        ];
    }

    /**
     * "8.2.27" → "8.2", "6.9-RC1" → "6.9": what a person reads, and what is compared.
     *
     * @param string $version
     * @return string
     */
    public static function shortVersion($version)
    {
        return preg_match('/^(\d+)(?:\.(\d+))?/', (string)$version, $m)
            ? $m[1] . '.' . (isset($m[2]) ? $m[2] : '0')
            : (string)$version;
    }

    /**
     * When the hold that started at $firstSeen ends.
     *
     * @param int $firstSeen Unix time.
     * @return int
     */
    public static function holdEndsAt($firstSeen)
    {
        return (int)$firstSeen + self::HOLD_DAYS * DAY_IN_SECONDS;
    }

    /**
     * Is an automatic update to $offeredVersion held right now? A manual update never asks.
     *
     * @param string   $offeredVersion The version WordPress offers.
     * @param int|null $firstSeen      When this site first saw an 8.x offered.
     * @param int      $now
     * @param bool     $allowedNow     The owner clicked "Allow now".
     * @return bool
     */
    public static function isHeld($offeredVersion, $firstSeen, $now, $allowedNow)
    {
        if ($allowedNow || self::majorOf($offeredVersion) < 8) {
            return false;
        }

        // First seen right now: the hold starts today.
        $firstSeen = $firstSeen ? (int)$firstSeen : (int)$now;

        return (int)$now < self::holdEndsAt($firstSeen);
    }

    /**
     * Is this one of WSMS's own admin screens? Never the WordPress Dashboard or the Plugins list.
     *
     * @param string $screenId
     * @return bool
     */
    public static function isWsmsScreen($screenId)
    {
        $screenId = (string)$screenId;

        if (in_array($screenId, ['dashboard', 'dashboard-network', 'plugins', 'plugins-network', 'update-core', 'update-core-network'], true)) {
            return false;
        }

        if (in_array($screenId, ['edit-wpsms-command', 'edit-sms-campaign'], true)) {
            return true;
        }

        return $screenId === 'toplevel_page_wsms'
            || strpos($screenId, 'wsms_page_') === 0
            || strpos($screenId, 'page_wsms') !== false
            || strpos($screenId, 'page_wp-sms') !== false;
    }

    /**
     * Does this site hold a v7 Pro or add-on licence?
     *
     * @return bool
     */
    public static function hasV7Licence()
    {
        if (self::validLicences()) {
            return true;
        }

        if (self::hasDefinedAddOnConstant()) {
            return true;
        }

        if (!function_exists('is_plugin_active')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        // Any paid add-on that is on: its features stop on 8.0 until Premium is there, whatever its key says.
        $mainSiteActive = self::mainSiteActivePlugins();
        foreach (array_keys(PluginHelper::$plugins) as $slug) {
            $pluginFile = "$slug/$slug.php";
            if (is_plugin_active($pluginFile) || in_array($pluginFile, $mainSiteActive, true)) {
                return true;
            }
        }

        // Keys saved before 6.x moved them to wp_sms_licenses.
        if (self::hasLegacyLicenceKey()) {
            return true;
        }

        return false;
    }

    /**
     * Does the site actually have a saved v7 license key that WSMS 8 Premium can pick up?
     *
     * Distinguishes a customer with a stored key (valid, expired, legacy or constant) from a
     * site running Pro/add-ons with no key entered at all.
     *
     * @return bool
     */
    public static function hasSavedV7Key()
    {
        if (self::storedLicences()) {
            return true;
        }

        if (self::hasDefinedAddOnConstant()) {
            return true;
        }

        return self::hasLegacyLicenceKey();
    }

    /**
     * Has the site an ended key and no valid one? 8.0's Premium needs a renewed one.
     *
     * @return bool
     */
    public static function hasOnlyEndedLicences()
    {
        if (self::validLicences()) {
            return false;
        }

        foreach (self::storedLicences() as $licence) {
            if (is_array($licence) && isset($licence['status']) && $licence['status'] === 'license_expired') {
                return true;
            }
        }

        return false;
    }

    /**
     * Has the site the Pro plugin itself (as opposed to add-ons only)?
     *
     * @return bool
     */
    public static function hasPro()
    {
        if (!function_exists('is_plugin_active')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $mainSiteActive = self::mainSiteActivePlugins();
        if (is_plugin_active('wp-sms-pro/wp-sms-pro.php')
            || in_array('wp-sms-pro/wp-sms-pro.php', $mainSiteActive, true)
            || (defined('WP_SMS_PRO_LICENSE') && constant('WP_SMS_PRO_LICENSE'))) {
            return true;
        }

        foreach (self::validLicences() as $licence) {
            if (!empty($licence['products']) && is_array($licence['products']) && in_array('wp-sms-pro', $licence['products'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The latest end date among the valid licences, as stored (e.g. 2027-03-14), or null
     * when none has one still ahead: a renewal being collected keeps a key working past its date.
     *
     * @return string|null
     */
    public static function licenceValidUntil()
    {
        $latest = null;

        foreach (self::validLicences() as $licence) {
            if (empty($licence['valid_until']) || strtotime($licence['valid_until']) === false) {
                continue;
            }

            if ($latest === null || strtotime($licence['valid_until']) > strtotime($latest)) {
                $latest = $licence['valid_until'];
            }
        }

        return $latest !== null && strtotime($latest) > time() ? $latest : null;
    }

    /**
     * Has the site a lifetime licence? The licence server writes its end date as 2099-01-01.
     *
     * @return bool
     */
    public static function hasLifetimeLicence()
    {
        $until = self::licenceValidUntil();

        return $until !== null && strpos($until, '2099-') === 0;
    }

    /**
     * @return array
     */
    private static function validLicences()
    {
        return array_filter(self::storedLicences(), function ($licence) {
            return is_array($licence) && isset($licence['status']) && $licence['status'] === 'valid';
        });
    }

    /**
     * Stored v7 licences on this site, falling back to the main site on multisite because the
     * main site's key becomes the network key in WSMS 8.
     *
     * @return array
     */
    private static function storedLicences()
    {
        $licences = LicenseHelper::getLicenses('all');

        if (is_array($licences) && !empty($licences)) {
            return $licences;
        }

        if (is_multisite() && !is_main_site() && function_exists('get_main_site_id') && function_exists('get_blog_option')) {
            $main = get_blog_option(get_main_site_id(), 'wp_sms_licenses', []);
            if (is_array($main)) {
                return $main;
            }
        }

        return [];
    }

    /**
     * @return bool
     */
    private static function hasDefinedAddOnConstant()
    {
        foreach (array_keys(PluginHelper::$plugins) as $slug) {
            $constant = strtoupper(str_replace('-', '_', $slug)) . '_LICENSE';
            if (defined($constant) && constant($constant)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return bool
     */
    private static function hasLegacyLicenceKey()
    {
        $sources = [get_option('wpsms_settings')];

        if (is_multisite() && !is_main_site() && function_exists('get_main_site_id') && function_exists('get_blog_option')) {
            $sources[] = get_blog_option(get_main_site_id(), 'wpsms_settings', []);
        }

        foreach ($sources as $settings) {
            if (!is_array($settings)) {
                continue;
            }
            foreach ($settings as $key => $value) {
                if (!empty($value) && preg_match('/^license_.+_key$/', (string)$key)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Active plugins on the main site when viewing a multisite subsite, since updating WSMS
     * replaces the plugin for the entire network.
     *
     * @return array
     */
    private static function mainSiteActivePlugins()
    {
        if (!is_multisite() || is_main_site() || !function_exists('get_main_site_id') || !function_exists('get_blog_option')) {
            return [];
        }

        $active = get_blog_option(get_main_site_id(), 'active_plugins', []);

        return is_array($active) ? $active : [];
    }

    /**
     * Is 8.x still early access: listed on WordPress.org, while the version it gives everybody
     * is 7.x? Read from what available() stored, so the notice changes its words by itself on
     * the day 8.0 becomes everybody's version.
     *
     * @return bool
     */
    public static function isEarlyAccess()
    {
        $release = get_transient(self::TRANSIENT_RELEASE);
        $stable  = is_array($release) && isset($release['stable']) ? $release['stable'] : '';

        return $stable !== '' && self::majorOf($stable) < 8;
    }

    /**
     * The newest 8.x WordPress.org lists, read at most every 12 hours and quietly null when
     * WordPress.org cannot be reached.
     *
     * For testing, `wp_sms_v8_available_version` may return a version string ('8.0.0') or an
     * array with `version` and `package`.
     *
     * @param bool $fresh Ask WordPress.org again instead of using the cached answer.
     * @return array|null ['version' => …, 'package' => …]
     */
    public static function available($fresh = false)
    {
        $release = $fresh ? false : get_transient(self::TRANSIENT_RELEASE);

        if ($release === false) {
            $release  = ['found' => null];
            $response = wp_remote_get(self::API_URL, ['timeout' => 5]);
            $answered = !is_wp_error($response) && (int)wp_remote_retrieve_response_code($response) === 200;

            if ($answered) {
                $body             = json_decode(wp_remote_retrieve_body($response), true);
                $release['found'] = self::pickVersion(is_array($body) && isset($body['versions']) ? $body['versions'] : null);
                $release['stable'] = is_array($body) && isset($body['version']) ? (string)$body['version'] : '';
            }

            // No answer is asked for again in an hour, not twelve, and never replaces the last answer:
            // the notice and its button stay, so the owner can try again.
            if ($answered || get_transient(self::TRANSIENT_RELEASE) === false) {
                set_transient(self::TRANSIENT_RELEASE, $release, $answered ? 12 * HOUR_IN_SECONDS : HOUR_IN_SECONDS);
            }
        }

        $found = apply_filters('wp_sms_v8_available_version', is_array($release) ? $release['found'] : null);

        if (is_string($found) && $found !== '') {
            $found = ['version' => $found, 'package' => self::packageUrl($found)];
        }

        if (!is_array($found) || empty($found['version']) || empty($found['package'])
            || self::majorOf($found['version']) < 8 || !self::isAllowedPackage($found['package'])) {
            return null;
        }

        return ['version' => (string)$found['version'], 'package' => (string)$found['package']];
    }
}
