<?php

namespace unit;

use WP_SMS\Newsletter;
use WP_SMS\Services\Subscriber\SubscriberUtil;
use WP_UnitTestCase;

class SubscribeLimitsTest extends WP_UnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $_SERVER['REMOTE_ADDR'] = '192.0.2.50';
        $this->clearCounters();
    }

    protected function tearDown(): void
    {
        $this->clearCounters();
        unset($_SERVER['REMOTE_ADDR']);

        parent::tearDown();
    }

    protected function clearCounters()
    {
        global $wpdb;

        $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_wpsms\_sub\_%' OR option_name LIKE '\_transient\_timeout\_wpsms\_sub\_%' OR option_name LIKE 'wpsms\_verify\_lock\_%'");
        wp_cache_flush();
    }

    public function test_too_many_groups_are_refused()
    {
        $ids = range(1001, 1030);

        $result = SubscriberUtil::normalizeGroupIds(wp_json_encode(array_map('strval', $ids)));

        $this->assertWPError($result);
        $this->assertSame('Too many groups selected.', $result->get_error_message());
    }

    public function test_unknown_groups_are_refused()
    {
        $result = SubscriberUtil::normalizeGroupIds('["999991"]');

        $this->assertWPError($result);
        $this->assertSame('The selected group is not available.', $result->get_error_message());
    }

    public function test_existing_groups_are_kept_once_each()
    {
        Newsletter::addGroup('Limit test A');
        Newsletter::addGroup('Limit test B');
        $ids    = array_map('intval', wp_list_pluck((array) Newsletter::getGroups(), 'ID'));

        $this->assertNotEmpty($ids);

        $result = SubscriberUtil::normalizeGroupIds(wp_json_encode(array((string) $ids[0], (string) $ids[0])));

        $this->assertSame(array($ids[0]), $result);
    }

    public function test_array_input_does_not_crash()
    {
        $this->assertSame(array(0), SubscriberUtil::normalizeGroupIds(array()));
        $this->assertSame(array(0), SubscriberUtil::normalizeGroupIds(false));
        $this->assertSame(array(0), SubscriberUtil::normalizeGroupIds(null));
    }

    public function test_repeated_subscribe_for_one_number_is_limited()
    {
        $last = null;

        for ($i = 0; $i < 5; $i++) {
            $last = SubscriberUtil::subscribe('Test', '+15555550100', '0');
        }

        $this->assertWPError($last);
        $this->assertSame('Too many requests. Please try again later.', $last->get_error_message());
    }

    public function test_one_client_is_limited_across_numbers()
    {
        $last = null;

        for ($i = 0; $i < 25; $i++) {
            $last = SubscriberUtil::subscribe('Test', sprintf('+1555555%04d', $i), '0');
        }

        $this->assertWPError($last);
        $this->assertSame('Too many requests. Please try again later.', $last->get_error_message());
    }
}
