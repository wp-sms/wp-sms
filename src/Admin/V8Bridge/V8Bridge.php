<?php

namespace WP_SMS\Admin\V8Bridge;

use WP_SMS\Components\View;

if (!defined('ABSPATH')) exit;

/**
 * The 7.3 bridge to WSMS 8.0: a "WSMS v8 is ready" notice on WSMS's own screens, one
 * line under WSMS on the Plugins screen, a "Try WSMS v8" button that installs the newest 8.x from WordPress.org, and a 30-day hold on
 * the automatic update to 8.x. Spec: https://github.com/wp-sms/wp-sms-premium/issues/2315
 */
class V8Bridge
{
    const ACTION_TRY = 'wp_sms_v8_try';
    const ACTION_DISMISS = 'wp_sms_v8_dismiss';
    const ACTION_ALLOW = 'wp_sms_v8_allow_auto_update';

    /** The customer's account, where WSMS Premium is downloaded and a license renewed. */
    const PREMIUM_URL = 'https://my.wsms.io/';

    /** What is new in v8, and how to tell us what is wrong with it. */
    const WHATS_NEW_URL = 'https://wsms.io/beta';

    /** @var string e.g. wp-sms/wp-sms.php */
    private $pluginFile;

    public function __construct($pluginFile = null)
    {
        $this->pluginFile = $pluginFile !== null ? (string)$pluginFile : plugin_basename(WP_SMS_MAIN_FILE);
    }

    public function init()
    {
        // The automatic updater runs from cron, outside the admin, so the hold is always registered.
        add_filter('auto_update_plugin', [$this, 'holdAutoUpdate'], 20, 2);
        add_action('set_site_transient_update_plugins', [$this, 'noteOffer']);

        if (!is_admin()) {
            return;
        }

        add_action('admin_notices', [$this, 'renderNotice']);
        add_action('after_plugin_row_' . $this->pluginFile, [$this, 'renderPluginRow']);
        add_action('admin_post_' . self::ACTION_TRY, [$this, 'handleTry']);
        add_action('admin_post_' . self::ACTION_DISMISS, [$this, 'handleDismiss']);
        add_action('admin_post_' . self::ACTION_ALLOW, [$this, 'handleAllow']);
    }

    /**
     * Decline the automatic update to 8.x for 30 days from the day this site first saw it
     * offered, unless the owner allowed it. 7.x updates and manual updates are never touched.
     *
     * @param bool|null $update Null when WordPress only asks for the Plugins screen.
     * @param object    $item
     * @return bool|null
     */
    public function holdAutoUpdate($update, $item)
    {
        if (!is_object($item) || !isset($item->plugin) || $item->plugin !== $this->pluginFile) {
            return $update;
        }

        $offered = isset($item->new_version) ? (string)$item->new_version : '';

        if (V8Release::majorOf($offered) < 8) {
            return $update;
        }

        $firstSeen = $this->firstSeen(true);

        // Null is the Plugins screen asking whether the toggle is forced: leave it alone.
        if (!$update) {
            return $update;
        }

        return V8Release::isHeld($offered, $firstSeen, time(), $this->isAllowedNow()) ? false : $update;
    }

    /**
     * Record the first time WordPress offers an 8.x update, whether or not auto-updates are on.
     *
     * @param mixed $value The update_plugins transient being saved.
     */
    public function noteOffer($value)
    {
        if (is_object($value) && isset($value->response[$this->pluginFile]->new_version)
            && V8Release::majorOf($value->response[$this->pluginFile]->new_version) >= 8) {
            $this->firstSeen(true);
        }
    }

    /**
     * @param bool $record Store now as the first sighting when there is none.
     * @return int|null
     */
    private function firstSeen($record = false)
    {
        $firstSeen = (int)get_site_option(V8Release::OPTION_FIRST_SEEN, 0);

        if (!$firstSeen && $record) {
            $firstSeen = time();
            update_site_option(V8Release::OPTION_FIRST_SEEN, $firstSeen);
        }

        return $firstSeen ?: null;
    }

    /**
     * @return bool
     */
    private function isAllowedNow()
    {
        return (bool)get_site_option(V8Release::OPTION_ALLOW_NOW, false);
    }

    /**
     * Whether automatic updates are currently turned on for this plugin.
     *
     * @return bool
     */
    private function isAutoUpdateEnabled()
    {
        if (function_exists('wp_is_auto_update_enabled_for_type') && !wp_is_auto_update_enabled_for_type('plugin')) {
            return false;
        }

        return in_array($this->pluginFile, (array)get_site_option('auto_update_plugins', []), true);
    }

    /**
     * Whether the confirm dialog should offer to turn on automatic updates.
     *
     * @return bool
     */
    private function canEnableAutoUpdate()
    {
        if (function_exists('wp_is_auto_update_enabled_for_type') && !wp_is_auto_update_enabled_for_type('plugin')) {
            return false;
        }

        return !$this->isAutoUpdateEnabled();
    }

    /**
     * Whether WordPress already offers an update for this plugin (e.g. a 7.3.x fix).
     *
     * @return bool
     */
    private function hasPendingWpUpdate()
    {
        $updates = get_site_transient('update_plugins');

        return is_object($updates) && isset($updates->response[$this->pluginFile]);
    }

    /**
     * When the automatic update is held, the end of the hold; otherwise null.
     *
     * Shown only once WordPress.org offers 8.x and this site actually has auto-updates turned on,
     * so sites with auto-updates off are not warned about an automatic update that will not happen.
     *
     * @return int|null
     */
    private function heldUntil()
    {
        if (V8Release::isEarlyAccess() || !$this->isAutoUpdateEnabled()) {
            return null;
        }

        $firstSeen = $this->firstSeen();

        if (!$firstSeen || $this->isAllowedNow() || time() >= V8Release::holdEndsAt($firstSeen)) {
            return null;
        }

        return V8Release::holdEndsAt($firstSeen);
    }

    /**
     * May the current user see the notice and use its buttons?
     *
     * `update_plugins` is refused to everyone where file changes are disallowed, and on a
     * network to all but super admins, so the notice shows only where the plugin can be updated.
     *
     * @return bool
     */
    private function canUpdate()
    {
        return current_user_can('update_plugins');
    }

    public function renderNotice()
    {
        if (!$this->canUpdate() || !function_exists('get_current_screen')) {
            return;
        }

        $screen = get_current_screen();
        if (!$screen || !V8Release::isWsmsScreen($screen->id)) {
            return;
        }

        $userId   = get_current_user_id();
        $errorKey = 'wp_sms_v8_error_' . $userId;
        $error    = get_transient($errorKey);

        if ($error) {
            delete_transient($errorKey);
        }

        $release = $this->isDismissed() ? null : V8Release::available();

        if (!$error && !$release) {
            return;
        }

        $php     = V8Release::shortVersion(PHP_VERSION);
        $wp      = V8Release::shortVersion(get_bloginfo('version'));
        $checks  = V8Release::checkRequirements($php, $wp);
        $variant = 'ready';

        if (!$checks['php'] || !$checks['wp']) {
            $variant = 'cant-run';
        } elseif (V8Release::hasV7Licence()) {
            $variant = 'pro';
        }

        $heldUntil  = $this->heldUntil();
        $validUntil = V8Release::licenceValidUntil();
        $back       = $this->currentUrl();

        View::load('components/notices/v8-ready', [
            'v8' => [
                'error'        => is_string($error) ? $error : '',
                'release'      => $release,
                'label'        => $release ? 'v' . V8Release::majorOf($release['version']) : '',
                'variant'      => $variant,
                'early'        => $release && V8Release::isEarlyAccess(),
                'php'          => $php,
                'wp'           => $wp,
                'checks'       => $checks,
                'minPhp'       => V8Release::MIN_PHP,
                'minWp'        => V8Release::MIN_WP,
                'hasPro'               => $variant === 'pro' && V8Release::hasPro(),
                'hasSavedKey'          => $variant === 'pro' && V8Release::hasSavedV7Key(),
                'ended'                => $variant === 'pro' && V8Release::hasOnlyEndedLicences(),
                'lifetime'             => V8Release::hasLifetimeLicence(),
                'validUntil'           => $validUntil ? $this->formatDay($validUntil) : '',
                'heldUntil'            => $heldUntil ? $this->formatDate($heldUntil) : '',
                'isMultisite'          => is_multisite(),
                'showAutoUpdateOption' => $this->canEnableAutoUpdate(),
                'allowUrl'     => wp_nonce_url(add_query_arg(['action' => self::ACTION_ALLOW, 'back' => rawurlencode($back)], admin_url('admin-post.php')), self::ACTION_ALLOW),
                'dismissUrl'   => wp_nonce_url(add_query_arg(['action' => self::ACTION_DISMISS, 'back' => rawurlencode($back)], admin_url('admin-post.php')), self::ACTION_DISMISS),
                'postUrl'      => admin_url('admin-post.php'),
                'action'       => self::ACTION_TRY,
                'premiumUrl'   => self::PREMIUM_URL,
                'whatsNewUrl'  => self::WHATS_NEW_URL,
                'updatePhpUrl' => function_exists('wp_get_update_php_url') ? wp_get_update_php_url() : 'https://wordpress.org/support/update-php/',
                'updateWpUrl'  => is_multisite() ? network_admin_url('update-core.php') : admin_url('update-core.php'),
                'siteUrl'      => home_url('/'),
            ],
        ]);
    }

    /**
     * Closed by this user less than 30 days ago, on either screen.
     *
     * @return bool
     */
    private function isDismissed()
    {
        $dismissedAt = (int)get_user_meta(get_current_user_id(), V8Release::META_DISMISSED, true);

        return $dismissedAt && time() < $dismissedAt + V8Release::DISMISS_DAYS * DAY_IN_SECONDS;
    }

    /**
     * One line under WSMS on the Plugins screen, while 8.0 is early access. From the day it is
     * everybody's version WordPress says there itself that there is an update.
     *
     * Hidden when this site cannot run v8 yet or when WordPress already shows a 7.x update row,
     * so we never show a dead-end prompt or stack two update rows under the plugin.
     */
    public function renderPluginRow()
    {
        if (!$this->canUpdate() || $this->isDismissed() || $this->hasPendingWpUpdate()) {
            return;
        }

        $release = V8Release::available();
        if (!$release || !V8Release::isEarlyAccess()) {
            return;
        }

        $checks = V8Release::checkRequirements(PHP_VERSION, get_bloginfo('version'));
        if (!$checks['php'] || !$checks['wp']) {
            return;
        }

        if (!function_exists('is_plugin_active')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $isRowActive = function_exists('is_network_admin') && is_network_admin()
            ? is_plugin_active_for_network($this->pluginFile)
            : is_plugin_active($this->pluginFile);
        $rowState    = $isRowActive ? 'active' : 'inactive';
        $columns     = function_exists('get_column_headers') && get_current_screen() ? count(get_column_headers(get_current_screen())) : 4;
        $dismissUrl  = wp_nonce_url(
            add_query_arg(['action' => self::ACTION_DISMISS, 'back' => rawurlencode($this->currentUrl())], admin_url('admin-post.php')),
            self::ACTION_DISMISS
        );

        // The markup of WordPress's own update row (wp_plugin_update_row()), so it looks the same.
        printf(
            '<tr class="plugin-update-tr %1$s" id="wp-sms-v8-update"><td colspan="%2$d" class="plugin-update colspanchange"><div class="update-message notice inline notice-warning notice-alt"><p>%3$s <a href="%4$s">%5$s</a> · <a href="%6$s" data-wsms-v8-row-dismiss>%7$s</a></p></div></td></tr>',
            esc_attr($rowState),
            (int)$columns,
            /* translators: %s: version, such as v8 */
            esc_html(sprintf(__('There is an early access version of WSMS available: %s.', 'wp-sms'), 'v' . V8Release::majorOf($release['version']))),
            esc_url(admin_url('admin.php?page=wsms')),
            esc_html__('View details and update', 'wp-sms'),
            esc_url($dismissUrl),
            esc_html__('Dismiss', 'wp-sms')
        );

        // WordPress marks a plugin's row this way when it draws an update under it: no line between the two.
        echo "<script>(function(){var r=document.getElementById('wp-sms-v8-update');if(!r){return;}var p=r.previousElementSibling;if(p){p.classList.add('update');}var d=r.querySelector('[data-wsms-v8-row-dismiss]');if(d){d.addEventListener('click',function(e){if(!window.fetch||e.metaKey||e.ctrlKey||e.shiftKey){return;}e.preventDefault();r.style.opacity='.5';fetch(d.href,{credentials:'same-origin',redirect:'manual'}).then(function(a){if(a.type!=='opaqueredirect'){throw new Error();}if(p){p.classList.remove('update');}r.remove();}).catch(function(){r.style.opacity='';});});}})();</script>";
    }

    /**
     * Install the newest 8.x from WordPress.org over this plugin.
     */
    public function handleTry()
    {
        if (!$this->canUpdate()) {
            wp_die(esc_html__('Sorry, you are not allowed to update plugins on this site.', 'wp-sms'), '', ['response' => 403]);
        }

        check_admin_referer(self::ACTION_TRY);

        $checks = V8Release::checkRequirements(PHP_VERSION, get_bloginfo('version'));
        if (!$checks['php'] || !$checks['wp']) {
            $this->fail(sprintf(
                /* translators: 1: PHP version, 2: WordPress version */
                __('This site cannot run WSMS v8 yet. It needs PHP %1$s or newer and WordPress %2$s or newer.', 'wp-sms'),
                V8Release::MIN_PHP,
                V8Release::MIN_WP
            ));
        }

        $release = V8Release::available(true);
        if (!$release) {
            $this->fail(__('WordPress.org could not be reached, or it does not list WSMS v8 right now. Please try again later.', 'wp-sms'));
        }

        $result = $this->install($release);
        if (is_wp_error($result)) {
            $this->fail($result->get_error_message());
        }

        if (!empty($_POST['auto_update'])) {
            $autoUpdates   = (array)get_site_option('auto_update_plugins', []);
            $autoUpdates[] = $this->pluginFile;
            update_site_option('auto_update_plugins', array_values(array_unique($autoUpdates)));
        }

        wp_safe_redirect(admin_url('admin.php?page=wsms'));
        exit;
    }

    /**
     * Run WordPress's own plugin update with 8.x as the offer, the way the Plugins screen's
     * "Update now" does: the plugin stays active and WordPress keeps a backup it restores if
     * the copy fails.
     *
     * @param array $release ['version' => …, 'package' => …]
     * @return true|\WP_Error
     */
    private function install($release)
    {
        if (!V8Release::isAllowedPackage($release['package'])) {
            return new \WP_Error('wp_sms_v8_package', __('The download is not from WordPress.org.', 'wp-sms'));
        }

        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/misc.php';
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

        $file          = $this->pluginFile;
        $wasActive     = is_plugin_active($file);
        $networkActive = is_multisite() && is_plugin_active_for_network($file);

        $offer = (object)[
            'id'          => 'w.org/plugins/wp-sms',
            'slug'        => 'wp-sms',
            'plugin'      => $file,
            'new_version' => $release['version'],
            'package'     => $release['package'],
            'url'         => 'https://wordpress.org/plugins/wp-sms/',
        ];

        // 8.x is a tag below the Stable tag, so WordPress does not offer it: offer it for this one update.
        $withOffer = function ($value) use ($file, $offer) {
            if (!is_object($value)) {
                $value = new \stdClass();
            }
            if (!isset($value->response) || !is_array($value->response)) {
                $value->response = [];
            }
            $value->response[$file] = $offer;

            return $value;
        };

        /*
         * Not once the files are in place: WordPress checks for updates again then and saves what
         * it reads, which would record our own offer as WordPress's and start the 30-day hold.
         */
        $withdraw = function () use ($withOffer) {
            remove_filter('site_transient_update_plugins', $withOffer, 999);
        };

        // The download's folder is `wp-sms`; the one on this site may not be, and the active plugins are listed by it.
        $keepFolder = function ($source) use ($file) {
            return self::renamedTo($source, dirname($file));
        };

        add_filter('site_transient_update_plugins', $withOffer, 999);
        add_action('upgrader_process_complete', $withdraw, 0);
        add_filter('upgrader_source_selection', $keepFolder, 20);

        $skin     = new \WP_Ajax_Upgrader_Skin();
        $upgrader = new \Plugin_Upgrader($skin);

        ob_start();
        $results = $upgrader->bulk_upgrade([$file]);
        ob_end_clean();

        $withdraw();
        remove_action('upgrader_process_complete', $withdraw, 0);
        remove_filter('upgrader_source_selection', $keepFolder, 20);

        $result = is_array($results) && array_key_exists($file, $results) ? $results[$file] : $results;

        if (is_wp_error($result)) {
            return $result;
        }

        if ($skin->get_errors()->has_errors()) {
            return $skin->get_errors();
        }

        if (!$result) {
            return new \WP_Error('wp_sms_v8_failed', __('WordPress could not write the plugin files. Check that the plugins folder is writable.', 'wp-sms'));
        }

        /*
         * The update keeps the plugin active; this only puts it back if something switched it
         * off. activate_plugin() is not used: in this request WSMS 7 is still loaded, so it
         * would skip 8.0's main file and run 7's activation instead.
         */
        if ($wasActive && !is_plugin_active($file)) {
            if ($networkActive) {
                $network        = (array)get_site_option('active_sitewide_plugins', []);
                $network[$file] = time();
                update_site_option('active_sitewide_plugins', $network);
            } else {
                $active   = (array)get_option('active_plugins', []);
                $active[] = $file;
                update_option('active_plugins', array_values(array_unique($active)));
            }
        }

        return true;
    }

    /**
     * The unpacked download, in a folder of this name.
     *
     * @param string|\WP_Error $source
     * @param string           $folder
     * @return string|\WP_Error
     */
    private static function renamedTo($source, $folder)
    {
        global $wp_filesystem;

        if (!is_string($source) || $folder === '.' || basename($source) === $folder) {
            return $source;
        }

        $renamed = trailingslashit(dirname($source)) . $folder;

        if (!$wp_filesystem->move(untrailingslashit($source), $renamed)) {
            return new \WP_Error('wp_sms_v8_folder', __('WordPress could not write the plugin files. Check that the plugins folder is writable.', 'wp-sms'));
        }

        return trailingslashit($renamed);
    }

    public function handleDismiss()
    {
        if (!$this->canUpdate()) {
            wp_die(esc_html__('Sorry, you are not allowed to update plugins on this site.', 'wp-sms'), '', ['response' => 403]);
        }

        check_admin_referer(self::ACTION_DISMISS);
        update_user_meta(get_current_user_id(), V8Release::META_DISMISSED, time());

        $this->goBack();
    }

    public function handleAllow()
    {
        if (!$this->canUpdate()) {
            wp_die(esc_html__('Sorry, you are not allowed to update plugins on this site.', 'wp-sms'), '', ['response' => 403]);
        }

        check_admin_referer(self::ACTION_ALLOW);
        update_site_option(V8Release::OPTION_ALLOW_NOW, time());

        $this->goBack();
    }

    /**
     * @param string $message
     */
    private function fail($message)
    {
        set_transient('wp_sms_v8_error_' . get_current_user_id(), $message, 10 * MINUTE_IN_SECONDS);
        wp_safe_redirect(admin_url('admin.php?page=wsms'));
        exit;
    }

    private function goBack()
    {
        $back = isset($_GET['back']) ? esc_url_raw(wp_unslash($_GET['back'])) : '';

        wp_safe_redirect(wp_validate_redirect($back, admin_url('admin.php?page=wsms')));
        exit;
    }

    /**
     * @return string
     */
    private function currentUrl()
    {
        $uri = isset($_SERVER['REQUEST_URI']) ? esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])) : '';

        return $uri ?: admin_url('admin.php?page=wsms');
    }

    /**
     * A calendar day, the same one whatever the site's time zone is.
     *
     * @param string $day Such as 2027-03-14.
     * @return string
     */
    private function formatDay($day)
    {
        $format = get_option('date_format', 'F j, Y');
        $day    = strtotime($day . ' UTC') ?: strtotime($day);

        return function_exists('wp_date') ? wp_date($format, $day, new \DateTimeZone('UTC')) : date_i18n($format, $day, true);
    }

    /**
     * @param int $timestamp A moment, shown on the site's clock.
     * @return string
     */
    private function formatDate($timestamp)
    {
        $format = get_option('date_format', 'F j, Y');

        return function_exists('wp_date') ? wp_date($format, $timestamp) : date_i18n($format, $timestamp);
    }
}
