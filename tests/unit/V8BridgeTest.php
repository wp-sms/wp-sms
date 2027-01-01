<?php

namespace unit;

use WP_SMS\Admin\V8Bridge\V8Bridge;
use WP_SMS\Admin\V8Bridge\V8Release;
use WP_UnitTestCase;

/**
 * The 7.3 bridge to WSMS 8.0: https://github.com/wp-sms/wp-sms-premium/issues/2315
 */
class V8BridgeTest extends WP_UnitTestCase
{
    public function setUp(): void
    {
        parent::setUp();

        // No test reaches WordPress.org: a request nobody answered fails.
        add_filter('pre_http_request', function ($pre) {
            return $pre === false ? new \WP_Error('http_request_failed', 'Offline in tests.') : $pre;
        }, 99);
    }

    public function tearDown(): void
    {
        delete_site_option(V8Release::OPTION_FIRST_SEEN);
        delete_site_option(V8Release::OPTION_ALLOW_NOW);
        delete_site_option('auto_update_plugins');
        delete_site_transient('update_plugins');
        delete_transient(V8Release::TRANSIENT_RELEASE);
        delete_option('wp_sms_licenses');
        delete_option('wpsms_settings');
        delete_option('active_plugins');
        remove_all_filters('wp_sms_v8_available_version');
        remove_all_filters('pre_http_request');
        remove_all_filters('plugins_auto_update_enabled');
        set_current_screen('front');

        parent::tearDown();
    }

    private function zip($version)
    {
        return 'https://downloads.wordpress.org/plugin/wp-sms.' . $version . '.zip';
    }

    public function testPicksTheNewestStable8xVersion()
    {
        $versions = [
            '7.2.17'      => $this->zip('7.2.17'),
            '8.0'         => $this->zip('8.0'),
            '8.0.1'       => $this->zip('8.0.1'),
            '8.10.0'      => $this->zip('8.10.0'),
            '8.9.3'       => $this->zip('8.9.3'),
            '8.11.0-beta' => $this->zip('8.11.0-beta'),
            '8.12-rc1'    => $this->zip('8.12-rc1'),
            '9.0-alpha'   => $this->zip('9.0-alpha'),
            'trunk'       => 'https://downloads.wordpress.org/plugin/wp-sms.zip',
        ];

        $this->assertSame(['version' => '8.10.0', 'package' => $this->zip('8.10.0')], V8Release::pickVersion($versions));
    }

    public function testPicksNothingWhenOnly7xOrPreReleasesAreListed()
    {
        $this->assertNull(V8Release::pickVersion([
            '7.2.16'    => $this->zip('7.2.16'),
            '7.3.0'     => $this->zip('7.3.0'),
            '8.0-beta1' => $this->zip('8.0-beta1'),
            '8.0.0-RC2' => $this->zip('8.0.0-RC2'),
            'trunk'     => 'https://downloads.wordpress.org/plugin/wp-sms.zip',
        ]));
        $this->assertNull(V8Release::pickVersion(null));
        $this->assertNull(V8Release::pickVersion([]));
    }

    public function testRefusesAVersionWhoseZipIsNotOnWordPressOrg()
    {
        $this->assertNull(V8Release::pickVersion(['8.0.0' => 'https://example.com/plugin/wp-sms.8.0.0.zip']));
        $this->assertFalse(V8Release::isAllowedPackage('http://downloads.wordpress.org/plugin/wp-sms.8.0.0.zip'));
        $this->assertFalse(V8Release::isAllowedPackage('https://downloads.wordpress.org.evil.test/plugin/wp-sms.8.0.0.zip'));
        $this->assertFalse(V8Release::isAllowedPackage('https://downloads.wordpress.org/plugin/akismet.5.0.zip'));
        $this->assertTrue(V8Release::isAllowedPackage($this->zip('8.0.0')));
    }

    public function testChecksPhpAndWordPressAgainst8sRequirements()
    {
        $this->assertSame(['php' => true, 'wp' => true], V8Release::checkRequirements('8.1.0', '6.9'));
        $this->assertSame(['php' => true, 'wp' => true], V8Release::checkRequirements('8.3.14', '7.0.1'));
        $this->assertSame(['php' => false, 'wp' => true], V8Release::checkRequirements('7.4.33', '6.9.1'));
        $this->assertSame(['php' => true, 'wp' => false], V8Release::checkRequirements('8.2.0', '6.8.3'));
        $this->assertSame(['php' => true, 'wp' => true], V8Release::checkRequirements('8.1.0', '6.9-RC1'));
    }

    public function testHoldsAnAutomaticUpdateTo8xFor30DaysFromTheFirstOffer()
    {
        $firstSeen = 1767225600; // 2026-01-01 00:00 UTC
        $day       = DAY_IN_SECONDS;

        $this->assertTrue(V8Release::isHeld('8.0.0', $firstSeen, $firstSeen, false));
        $this->assertTrue(V8Release::isHeld('8.0.0', $firstSeen, $firstSeen + 29 * $day, false));
        $this->assertFalse(V8Release::isHeld('8.0.0', $firstSeen, $firstSeen + 30 * $day, false));
        $this->assertFalse(V8Release::isHeld('8.0.0', $firstSeen, $firstSeen + 45 * $day, false));
        $this->assertSame($firstSeen + 30 * $day, V8Release::holdEndsAt($firstSeen));
    }

    public function testNeverHoldsA7xUpdateOrOneTheOwnerAllowed()
    {
        $now = 1767225600;

        $this->assertFalse(V8Release::isHeld('7.3.1', $now, $now, false));
        $this->assertFalse(V8Release::isHeld('8.0.0', $now, $now, true));
        $this->assertTrue(V8Release::isHeld('8.0.0', null, $now, false), 'First seen now: the hold starts today.');
    }

    public function testTheAutoUpdateFilterHoldsOnly8xAndRecordsTheFirstOffer()
    {
        $plugin = plugin_basename(WP_SMS_MAIN_FILE);

        $this->assertTrue(apply_filters('auto_update_plugin', true, (object)['plugin' => $plugin, 'new_version' => '7.3.1']));
        $this->assertFalse((bool)get_site_option(V8Release::OPTION_FIRST_SEEN));

        $this->assertFalse(apply_filters('auto_update_plugin', true, (object)['plugin' => $plugin, 'new_version' => '8.0.0']));
        $this->assertGreaterThan(0, (int)get_site_option(V8Release::OPTION_FIRST_SEEN));

        // The Plugins screen asks with null: its toggle is not forced.
        $this->assertNull(apply_filters('auto_update_plugin', null, (object)['plugin' => $plugin, 'new_version' => '8.0.0']));

        // Another plugin is never touched.
        $this->assertTrue(apply_filters('auto_update_plugin', true, (object)['plugin' => 'akismet/akismet.php', 'new_version' => '8.0.0']));

        update_site_option(V8Release::OPTION_FIRST_SEEN, time() - 31 * DAY_IN_SECONDS);
        $this->assertTrue(apply_filters('auto_update_plugin', true, (object)['plugin' => $plugin, 'new_version' => '8.0.0']));

        update_site_option(V8Release::OPTION_FIRST_SEEN, time());
        update_site_option(V8Release::OPTION_ALLOW_NOW, time());
        $this->assertTrue(apply_filters('auto_update_plugin', true, (object)['plugin' => $plugin, 'new_version' => '8.0.0']));
    }

    public function testAnUpdateCheckOffering8xStartsTheHold()
    {
        $plugin = plugin_basename(WP_SMS_MAIN_FILE);

        set_site_transient('update_plugins', (object)['response' => [$plugin => (object)['new_version' => '7.3.1']]]);
        $this->assertFalse((bool)get_site_option(V8Release::OPTION_FIRST_SEEN));

        set_site_transient('update_plugins', (object)['response' => [$plugin => (object)['new_version' => '8.0.0']]]);
        $this->assertGreaterThan(0, (int)get_site_option(V8Release::OPTION_FIRST_SEEN));

        delete_site_transient('update_plugins');
    }

    public function testOnlyWsmsScreensShowTheNotice()
    {
        $this->assertTrue(V8Release::isWsmsScreen('toplevel_page_wsms'));
        $this->assertTrue(V8Release::isWsmsScreen('wsms_page_wsms-outbox'));
        $this->assertTrue(V8Release::isWsmsScreen('edit-sms-campaign'));

        $this->assertFalse(V8Release::isWsmsScreen('dashboard'));
        $this->assertFalse(V8Release::isWsmsScreen('plugins'));
        $this->assertFalse(V8Release::isWsmsScreen('plugins-network'));
        $this->assertFalse(V8Release::isWsmsScreen('update-core'));
        $this->assertFalse(V8Release::isWsmsScreen('edit-post'));
        $this->assertFalse(V8Release::isWsmsScreen(''));
    }

    public function testDetectsAV7Licence()
    {
        $this->assertFalse(V8Release::hasV7Licence());

        update_option('wp_sms_licenses', ['EXPIRED' => ['status' => 'license_expired', 'products' => ['wp-sms-pro']]]);
        $this->assertFalse(V8Release::hasV7Licence(), 'An expired licence is not a licence.');

        update_option('wp_sms_licenses', ['KEY' => ['status' => 'valid', 'products' => ['wp-sms-pro'], 'valid_until' => gmdate('Y-m-d', time() + YEAR_IN_SECONDS)]]);
        $this->assertTrue(V8Release::hasV7Licence());
        $this->assertTrue(V8Release::hasPro());
        $this->assertSame(gmdate('Y-m-d', time() + YEAR_IN_SECONDS), V8Release::licenceValidUntil());

        update_option('wp_sms_licenses', ['KEY' => ['status' => 'valid', 'products' => ['wp-sms-two-way']]]);
        $this->assertTrue(V8Release::hasV7Licence());
        $this->assertFalse(V8Release::hasPro(), 'Add-ons only.');

        delete_option('wp_sms_licenses');
        update_option('wpsms_settings', ['license_wp-sms-pro_key' => 'OLDKEY']);
        $this->assertTrue(V8Release::hasV7Licence(), 'A key saved before 6.x.');

        update_option('wpsms_settings', ['license_wp-sms-pro_key' => '']);
        $this->assertFalse(V8Release::hasV7Licence());

        update_option('active_plugins', ['wp-sms-booking-integrations/wp-sms-booking-integrations.php']);
        $this->assertTrue(V8Release::hasV7Licence(), 'An add-on that is on stops working on 8.0, whatever its key says.');
        update_option('active_plugins', []);
    }

    public function testTheDateBesideALicence()
    {
        update_option('wp_sms_licenses', ['KEY' => ['status' => 'valid', 'products' => ['wp-sms-pro'], 'valid_until' => '2099-01-01']]);
        $this->assertTrue(V8Release::hasLifetimeLicence());

        update_option('wp_sms_licenses', ['KEY' => ['status' => 'valid', 'products' => ['wp-sms-pro'], 'valid_until' => gmdate('Y-m-d', time() - 2 * DAY_IN_SECONDS)]]);
        $this->assertNull(V8Release::licenceValidUntil(), 'A renewal being collected keeps the key working past its date.');
        $this->assertFalse(V8Release::hasLifetimeLicence());
    }

    public function testReadsTheVersionsMapFromWordPressOrgAndCachesIt()
    {
        $calls = 0;
        add_filter('pre_http_request', function ($pre, $args, $url) use (&$calls) {
            if (strpos($url, 'api.wordpress.org/plugins/info/1.0/wp-sms.json') === false) {
                return $pre;
            }
            $calls++;

            return [
                'headers'  => [],
                'body'     => wp_json_encode(['version' => '7.3.0', 'versions' => [
                    '7.3.0' => $this->zip('7.3.0'),
                    '8.0.0' => $this->zip('8.0.0'),
                    'trunk' => 'https://downloads.wordpress.org/plugin/wp-sms.zip',
                ]]),
                'response' => ['code' => 200, 'message' => 'OK'],
                'cookies'  => [],
                'filename' => null,
            ];
        }, 10, 3);

        $this->assertSame(['version' => '8.0.0', 'package' => $this->zip('8.0.0')], V8Release::available());
        V8Release::available();
        $this->assertSame(1, $calls, 'Cached for 12 hours.');
    }

    public function testTheNoticeSaysEarlyAccessUntilWordPressOrgGivesEverybody80()
    {
        $admin = self::factory()->user->create(['role' => 'administrator']);
        if (is_multisite()) {
            grant_super_admin($admin);
        }
        wp_set_current_user($admin);
        set_current_screen('toplevel_page_wsms');
        update_option('wp_sms_licenses', ['KEY' => ['status' => 'valid', 'products' => ['wp-sms-pro'], 'valid_until' => gmdate('Y-m-d', time() + YEAR_IN_SECONDS)]]);

        $stable = '7.3.0';
        add_filter('pre_http_request', function () use (&$stable) {
            return [
                'headers'  => [],
                'body'     => wp_json_encode(['version' => $stable, 'versions' => ['7.3.0' => $this->zip('7.3.0'), '8.0.0' => $this->zip('8.0.0')]]),
                'response' => ['code' => 200, 'message' => 'OK'],
                'cookies'  => [],
                'filename' => null,
            ];
        });

        $html = $this->render();
        $this->assertTrue(V8Release::isEarlyAccess());
        $canRun = strpos($html, 'needs a small change first') === false;
        if ($canRun) {
            $this->assertStringContainsString('Early access', $html);
            $this->assertStringContainsString('still an early version.', $html);
        }

        $row = $this->render('renderPluginRow');
        if ($canRun) {
            $this->assertStringContainsString('early access version of WSMS available: v8.', $row);
            $this->assertStringContainsString('data-wsms-v8-row-dismiss', $row);
        } else {
            $this->assertSame('', $row, 'No Plugins page prompt on a site that cannot run v8.');
        }

        if ($canRun) {
            $this->assertStringNotContainsString('Renew your license', $html);
            $this->assertStringContainsString('It finds your license key by itself.', $html);
            $this->assertStringContainsString('What&#039;s new in v8', $html);
            $this->assertLessThan(strpos($html, 'Get WSMS Premium'), strpos($html, 'Update to v8'), 'Step 1 button comes first.');
            update_option('wp_sms_licenses', ['KEY' => ['status' => 'license_expired', 'products' => ['wp-sms-pro']]]);
            update_option('wpsms_settings', ['license_wp-sms-pro_key' => 'KEY']);
            $this->assertStringContainsString('Renew your license', $this->render(), 'An ended key opens no Premium.');

            // Active Pro with no saved license key should not promise auto-discovery.
            delete_option('wp_sms_licenses');
            delete_option('wpsms_settings');
            update_option('active_plugins', ['wp-sms-pro/wp-sms-pro.php']);
            $noKeyHtml = $this->render();
            $this->assertStringContainsString('Sign in to your account or enter your license key', $noKeyHtml);
            $this->assertStringNotContainsString('It finds your license key by itself.', $noKeyHtml);
            update_option('active_plugins', []);
        }

        // Pending 7.x update suppresses the early access Plugins row so two rows never stack.
        set_site_transient('update_plugins', (object)['response' => [plugin_basename(WP_SMS_MAIN_FILE) => (object)['new_version' => '7.3.1']]]);
        $this->assertSame('', $this->render('renderPluginRow'));
        delete_site_transient('update_plugins');

        update_user_meta($admin, V8Release::META_DISMISSED, time());
        $this->assertSame('', $this->render('renderPluginRow'), 'Closed on one screen, closed on both.');
        delete_user_meta($admin, V8Release::META_DISMISSED);

        // The day 8.0 is everybody's version, with nothing changed here.
        $stable = '8.0.0';
        delete_transient(V8Release::TRANSIENT_RELEASE);
        $html = $this->render();
        $this->assertFalse(V8Release::isEarlyAccess());
        $this->assertStringContainsString('WSMS v8', $html);
        $this->assertStringNotContainsString('Early access', $html);
        $this->assertStringNotContainsString('still an early version.', $html);
        $this->assertSame('', $this->render('renderPluginRow'), 'WordPress offers the update there itself.');
        wp_set_current_user(0);
        $stable = '7.3.0';
        delete_transient(V8Release::TRANSIENT_RELEASE);
        $this->assertSame('', $this->render('renderPluginRow'), 'Only for who may update plugins.');
    }

    public function testShowsNothingWhenWordPressOrgCannotBeReached()
    {
        add_filter('pre_http_request', function () {
            return new \WP_Error('http_request_failed', 'down');
        });

        $this->assertNull(V8Release::available());
    }

    public function testTheTestingFilterOffersAVersion()
    {
        add_filter('pre_http_request', function () {
            return new \WP_Error('http_request_failed', 'down');
        });
        add_filter('wp_sms_v8_available_version', function () {
            return '8.0.0';
        });

        $this->assertSame(['version' => '8.0.0', 'package' => $this->zip('8.0.0')], V8Release::available());
    }

    public function testTheNoticeShowsOnlyOnWsmsScreensToThoseWhoCanUpdatePlugins()
    {
        add_filter('wp_sms_v8_available_version', function () {
            return '8.0.0';
        });

        $admin = self::factory()->user->create(['role' => 'administrator']);
        if (is_multisite()) {
            grant_super_admin($admin);
        }
        wp_set_current_user($admin);

        set_current_screen('dashboard');
        $this->assertSame('', $this->render());

        set_current_screen('plugins');
        $this->assertSame('', $this->render());

        set_current_screen('toplevel_page_wsms');
        $html = $this->render();
        $this->assertStringContainsString('WSMS v8', $html);

        $canRun = version_compare(PHP_VERSION, V8Release::MIN_PHP, '>=') && version_compare(V8Release::shortVersion(get_bloginfo('version')), V8Release::MIN_WP, '>=');
        if ($canRun) {
            $this->assertStringContainsString('Try WSMS v8', $html);
            $this->assertStringContainsString('id="wsms-v8-confirm"', $html);
        } else {
            $this->assertStringContainsString('needs a small change first', $html);
            $this->assertStringNotContainsString('id="wsms-v8-confirm"', $html, 'No Try button on a site that cannot run 8.0.');
        }

        // Dismissed: away for 30 days, back after.
        update_user_meta($admin, V8Release::META_DISMISSED, time() - DAY_IN_SECONDS);
        $this->assertSame('', $this->render());
        update_user_meta($admin, V8Release::META_DISMISSED, time() - 31 * DAY_IN_SECONDS);
        $this->assertStringContainsString('WSMS v8', $this->render());

        wp_set_current_user(self::factory()->user->create(['role' => 'editor']));
        $this->assertSame('', $this->render());
    }

    public function testTheNoticeStaysAwayUntilWordPressOrgLists8x()
    {
        add_filter('wp_sms_v8_available_version', '__return_null');
        $admin = self::factory()->user->create(['role' => 'administrator']);
        if (is_multisite()) {
            grant_super_admin($admin);
        }
        wp_set_current_user($admin);
        set_current_screen('toplevel_page_wsms');

        $this->assertSame('', $this->render());
    }

    /** Bug: a failed try lost the last good answer, and the card with its button went with it. */
    public function testWordPressOrgNotAnsweringATryKeepsTheLastAnswer()
    {
        $answers = [200, 503, 'down'];
        add_filter('pre_http_request', function () use (&$answers) {
            $answer = array_shift($answers);

            return $answer === 'down' ? new \WP_Error('http_request_failed', 'down') : [
                'headers'  => [],
                'body'     => $answer === 200 ? wp_json_encode(['version' => '7.3.0', 'versions' => ['8.0.0' => $this->zip('8.0.0')]]) : 'Busy',
                'response' => ['code' => $answer, 'message' => ''],
                'cookies'  => [],
                'filename' => null,
            ];
        });

        V8Release::available();
        $this->assertNull(V8Release::available(true));
        $this->assertNull(V8Release::available(true));
        $this->assertSame('8.0.0', V8Release::available()['version']);
    }

    /** Bug: the day a license ends was one day early on a site west of UTC. */
    public function testTheDayALicenseEndsIsTheSameInEveryTimeZone()
    {
        $day = new \ReflectionMethod(V8Bridge::class, 'formatDay');
        if (PHP_VERSION_ID < 80100) {
            $day->setAccessible(true);
        }
        update_option('date_format', 'Y-m-d');

        foreach (['America/New_York', 'UTC', 'Pacific/Auckland'] as $zone) {
            update_option('timezone_string', $zone);
            $this->assertSame('2027-03-14', $day->invoke(new V8Bridge(), '2027-03-14'), $zone);
            $this->assertSame('2027-03-14', $day->invoke(new V8Bridge(), '2027-03-14 23:59:59'), $zone);
        }
    }

    /** Auto-update hold text and checkbox respect the site's actual auto-update setting. */
    public function testAutoUpdateHoldTextAndOptionReflectSiteAutoUpdateState()
    {
        $admin = self::factory()->user->create(['role' => 'administrator']);
        if (is_multisite()) {
            grant_super_admin($admin);
        }
        wp_set_current_user($admin);
        set_current_screen('toplevel_page_wsms');

        add_filter('pre_http_request', function () {
            return [
                'headers'  => [],
                'body'     => wp_json_encode(['version' => '8.0.0', 'versions' => ['7.3.0' => $this->zip('7.3.0'), '8.0.0' => $this->zip('8.0.0')]]),
                'response' => ['code' => 200, 'message' => 'OK'],
                'cookies'  => [],
                'filename' => null,
            ];
        });
        update_site_option(V8Release::OPTION_FIRST_SEEN, time());

        $canRun = version_compare(PHP_VERSION, V8Release::MIN_PHP, '>=')
            && version_compare(V8Release::shortVersion(get_bloginfo('version')), V8Release::MIN_WP, '>=');

        // Deterministic in test runners whose ABSPATH lives under VCS.
        add_filter('plugins_auto_update_enabled', '__return_true');

        // Auto-updates OFF: no scary "held until" message; checkbox offered if site can run v8.
        delete_site_option('auto_update_plugins');
        $offHtml = $this->render();
        $this->assertStringNotContainsString('Automatic update held until', $offHtml);
        if ($canRun) {
            $this->assertStringContainsString('name="auto_update"', $offHtml);
            $this->assertStringContainsString('SMS sending and sign-in codes pause', $offHtml);
        }

        // Auto-updates ON: hold message shown; checkbox hidden since already enabled.
        update_site_option('auto_update_plugins', [plugin_basename(WP_SMS_MAIN_FILE)]);
        $onHtml = $this->render();
        if ($canRun) {
            $this->assertStringContainsString('Automatic update held until', $onHtml);
            $this->assertStringNotContainsString('name="auto_update"', $onHtml);
        }

        // Globally disabled auto-updates: neither hold message nor checkbox is shown.
        remove_all_filters('plugins_auto_update_enabled');
        add_filter('plugins_auto_update_enabled', '__return_false');
        $disabledHtml = $this->render();
        $this->assertStringNotContainsString('Automatic update held until', $disabledHtml);
        $this->assertStringNotContainsString('name="auto_update"', $disabledHtml);
    }

    /** Bug: the offer WSMS makes for one update was saved as WordPress's own, and started the 30-day hold. */
    public function testATryThatFailsStartsNoHoldAndLeavesNoOfferBehind()
    {
        // The upgrader reads the plugin under WP_PLUGIN_DIR, where a test machine may not keep WSMS.
        $folder = WP_PLUGIN_DIR . '/wsms-bridge-test';
        wp_mkdir_p($folder);
        file_put_contents($folder . '/wp-sms.php', "<?php\n/* Plugin Name: WSMS */\n");

        $bridge = new V8Bridge('wsms-bridge-test/wp-sms.php');
        $bridge->init();
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        // What WordPress does when an update is over: it reads the offers, and saves them.
        $save = function () {
            set_site_transient('update_plugins', get_site_transient('update_plugins') ?: new \stdClass());
        };
        add_action('upgrader_process_complete', $save);
        $noDownload = function () {
            return new \WP_Error('no_download', 'The download failed.');
        };
        add_filter('upgrader_pre_download', $noDownload);
        // WordPress asks WordPress.org about updates again here; the test needs no network.
        add_filter('pre_http_request', function () {
            return ['headers' => [], 'body' => '', 'response' => ['code' => 503, 'message' => ''], 'cookies' => [], 'filename' => null];
        });

        $install = new \ReflectionMethod($bridge, 'install');
        if (PHP_VERSION_ID < 80100) {
            $install->setAccessible(true);
        }
        $buffers = ob_get_level();
        try {
            $result = $install->invoke($bridge, ['version' => '8.0.0', 'package' => $this->zip('8.0.0')]);
        } finally {
            while (ob_get_level() > $buffers) {
                ob_end_clean();
            }
            remove_action('upgrader_process_complete', $save);
            remove_filter('upgrader_pre_download', $noDownload);
            @unlink($folder . '/wp-sms.php');
            @rmdir($folder);
        }

        $this->assertWPError($result);
        $this->assertFalse(get_site_option(V8Release::OPTION_FIRST_SEEN));
        $this->assertTrue(empty(get_site_transient('update_plugins')->response));
    }

    private function render($method = 'renderNotice')
    {
        ob_start();
        (new V8Bridge())->$method();

        return trim(ob_get_clean());
    }
}
