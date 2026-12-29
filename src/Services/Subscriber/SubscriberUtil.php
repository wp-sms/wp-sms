<?php

namespace WP_SMS\Services\Subscriber;

use WP_SMS\Components\NumberParser;
use WP_SMS\Helper;
use WP_SMS\Newsletter;
use WP_SMS\Option;

if (!defined('ABSPATH')) exit;

/**
 * @todo this old-level class should be refactored, have to keep it for now but let's get rid of it in the future
 */
class SubscriberUtil
{
    /** Wrong codes allowed per client and pending number in 15 minutes. */
    const VERIFY_CLIENT_ATTEMPT_LIMIT = 10;

    /** Wrong codes allowed per pending number in 15 minutes, all clients together. */
    const VERIFY_ROW_ATTEMPT_LIMIT = 30;

    /** Most groups one subscribe or verify request may name. */
    const MAX_GROUPS_PER_REQUEST = 10;

    /** Subscribe requests allowed per client, per number and for the whole site in each window. */
    const SUBSCRIBE_CLIENT_LIMIT = 20;
    const SUBSCRIBE_NUMBER_LIMIT = 3;
    const SUBSCRIBE_SITE_LIMIT   = 300;
    const SUBSCRIBE_CLIENT_WINDOW = 15 * MINUTE_IN_SECONDS;
    const SUBSCRIBE_NUMBER_WINDOW = 15 * MINUTE_IN_SECONDS;
    const SUBSCRIBE_SITE_WINDOW   = HOUR_IN_SECONDS;

    /**
     * Subscribe User
     *
     * @param $name
     * @param $mobile
     * @param bool $group
     * @param array $customFields
     * @return array|string|\WP_Error
     */
    public static function subscribe($name, $mobile, $group = false, $customFields = array())
    {
        if (empty($name) || empty($mobile)) {
            return new \WP_Error('subscribe', esc_html__('Name and Mobile Number are required!', 'wp-sms'));
        }

        // Use NumberParser instance
        $numberParser = new NumberParser($mobile);
        $validNumber = $numberParser->getValidNumber();

        if (is_wp_error($validNumber)) {
            return $validNumber;
        }
        $mobile = $validNumber;

        $groupIds = self::normalizeGroupIds($group);

        if (is_wp_error($groupIds)) {
            return $groupIds;
        }

        // Count this request before anything is stored or sent, so repeated requests
        // cannot turn the form into an SMS sender.
        $limited = self::consumeSubscribeLimits($mobile);

        if (is_wp_error($limited)) {
            return $limited;
        }

        // Delete inactive subscribes with this number
        Newsletter::deleteInactiveSubscribersByMobile($mobile);

        $gateway_name = Option::getOption('gateway_name');

        $addedIds = [];

        if (Option::getOption('newsletter_form_verify') and $gateway_name) {
            // Check gateway setting
            if (!$gateway_name) {
                // Return response
                return new \WP_Error('subscribe', esc_html__('Service provider is not available for send activate key to your mobile. Please contact with site.', 'wp-sms'));
            }

            $key = wp_rand(1000, 9999);

            foreach ($groupIds as $groupId) {
                // Add subscribe to database
                $result = Newsletter::addSubscriber($name, $mobile, $groupId, '0', $key, $customFields);
                if ($result['result'] == 'error') {
                    self::rollbackSubscribers($addedIds);

                    // Return response
                    return isset($result['error']) && is_wp_error($result['error'])
                        ? $result['error']
                        : new \WP_Error('subscribe', $result['message']);
                }

                $addedIds[] = $result['id'];
            }

            // translators: %s: Activation code
            $sendResult = wp_sms_send($mobile, sprintf(esc_html__('Your activation code: %s', 'wp-sms'), $key));

            // The activation code is the only way to complete this subscription, so a number
            // the gateway refused leaves a row nobody can ever activate. Undo it and tell the
            // visitor what actually happened instead of claiming the code is on its way.
            if (is_wp_error($sendResult)) {
                self::rollbackSubscribers($addedIds);

                return new \WP_Error('subscribe', $sendResult->get_error_message());
            }

            // Return response
            return esc_html__('To activate your subscription, the activation has been sent to your number.', 'wp-sms');
        } else {
            SubscriberManager::forgetWelcomeMessageError();

            foreach ($groupIds as $groupId) {
                // Add subscribe to database
                $result = Newsletter::addSubscriber($name, $mobile, $groupId, '1', null, $customFields);
                if ($result['result'] == 'error') {
                    self::rollbackSubscribers($addedIds);

                    // Return response
                    return isset($result['error']) && is_wp_error($result['error'])
                        ? $result['error']
                        : new \WP_Error('subscribe', $result['message']);
                }

                $addedIds[] = $result['id'];
            }

            // addSubscriber fires wp_sms_add_subscriber, which is where the welcome message
            // goes out, so by now we know whether the number can actually receive anything.
            // A number the gateway refuses (an opt-out at the provider, for example) would
            // otherwise sit on the list forever without ever receiving a campaign.
            $welcomeError = SubscriberManager::getWelcomeMessageError();

            if (is_wp_error($welcomeError) && apply_filters('wp_sms_rollback_subscriber_on_failed_welcome', true, $mobile, $welcomeError)) {
                self::rollbackSubscribers($addedIds);

                return new \WP_Error('subscribe', $welcomeError->get_error_message());
            }

            // Return response
            return esc_html__('Your mobile number has been successfully subscribed.', 'wp-sms');
        }
    }

    /**
     * Turn the group input of a request into a short list of real group IDs.
     *
     * Accepts a JSON string, an array or a single value. Unknown groups and requests
     * that name too many groups are refused, so one request cannot create hundreds of rows.
     *
     * @param mixed $group
     *
     * @return int[]|\WP_Error
     */
    public static function normalizeGroupIds($group)
    {
        $groupIds = is_string($group) ? wp_unslash($group) : $group;

        if (is_string($groupIds)) {
            $decoded  = json_decode($groupIds);
            $groupIds = json_last_error() === JSON_ERROR_NONE ? $decoded : $groupIds;
        }

        if (!is_array($groupIds)) {
            $groupIds = array($groupIds);
        }

        $clean = array();

        foreach ($groupIds as $groupId) {
            if (!is_scalar($groupId)) {
                continue;
            }

            $clean[] = absint($groupId);
        }

        $clean = array_values(array_unique($clean));

        $named = array_values(array_filter($clean));

        if (count($named) > self::MAX_GROUPS_PER_REQUEST) {
            return new \WP_Error('subscribe', esc_html__('Too many groups selected.', 'wp-sms'));
        }

        if (!empty($named)) {
            $existing = array_map('intval', wp_list_pluck((array) Newsletter::getGroups($named), 'ID'));

            if (count(array_diff($named, $existing)) > 0) {
                return new \WP_Error('subscribe', esc_html__('The selected group is not available.', 'wp-sms'));
            }

            return $named;
        }

        return array(0);
    }

    /**
     * Count one subscribe request against the client, the number and the whole site.
     *
     * @param string $mobile Normalized number.
     *
     * @return true|\WP_Error
     */
    private static function consumeSubscribeLimits($mobile)
    {
        $clientIp = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';

        $limits = apply_filters('wpsms_subscribe_rate_limits', array(
            'client' => array(self::SUBSCRIBE_CLIENT_LIMIT, self::SUBSCRIBE_CLIENT_WINDOW),
            'number' => array(self::SUBSCRIBE_NUMBER_LIMIT, self::SUBSCRIBE_NUMBER_WINDOW),
            'site'   => array(self::SUBSCRIBE_SITE_LIMIT, self::SUBSCRIBE_SITE_WINDOW),
        ));

        $keys = array(
            'client' => 'wpsms_sub_client_' . hash('sha256', $clientIp),
            'number' => 'wpsms_sub_number_' . hash('sha256', $mobile),
            'site'   => 'wpsms_sub_site',
        );

        foreach ($keys as $scope => $key) {
            if (!isset($limits[$scope]) || (int) $limits[$scope][0] <= 0) {
                continue;
            }

            $count = self::incrementCounter($key, (int) $limits[$scope][0], (int) $limits[$scope][1]);

            if (is_wp_error($count)) {
                return new \WP_Error('subscribe', esc_html__('Too many requests. Please try again later.', 'wp-sms'));
            }
        }

        return true;
    }

    /**
     * Atomically add one to a windowed counter, refusing once the limit is reached.
     *
     * @return int|\WP_Error The new count, or an error when the limit is reached or the lock is unavailable.
     */
    private static function incrementCounter($key, $limit, $window)
    {
        $lock = self::acquireLock('wpsms_verify_lock_' . hash('sha256', $key));

        if ($lock === false) {
            return new \WP_Error('rate_limit', 'locked');
        }

        try {
            $count = (int) get_transient($key);

            if ($count >= $limit) {
                return new \WP_Error('rate_limit', 'limit');
            }

            if (!set_transient($key, $count + 1, $window)) {
                return new \WP_Error('rate_limit', 'store');
            }

            return $count + 1;
        } finally {
            self::releaseLock('wpsms_verify_lock_' . hash('sha256', $key), $lock);
        }
    }

    /**
     * Remove subscribers added earlier in this request
     *
     * Used when a subscription cannot be completed, so a half finished attempt does not
     * leave rows behind. Deletes by ID on purpose, so an existing subscription for the
     * same number is never touched.
     *
     * @param array $subscriberIds
     *
     * @return void
     */
    private static function rollbackSubscribers($subscriberIds)
    {
        global $wpdb;

        $subscriberIds = array_filter(array_map('intval', (array)$subscriberIds));

        if (empty($subscriberIds)) {
            return;
        }

        foreach ($subscriberIds as $subscriberId) {
            $wpdb->delete("{$wpdb->prefix}sms_subscribes", ['ID' => $subscriberId], ['%d']);
        }
    }

    /**
     * Unsubscribe user
     *
     * @param $name
     * @param $mobile
     * @param null $group
     *
     * @return array|string
     */
    public static function unSubscribe($name, $mobile, $group = false)
    {
        if (empty($name) or empty($mobile)) {
            return new \WP_Error('unsubscribe', esc_html__('Name and Mobile Number are required!', 'wp-sms'));
        }

        // Delete subscriber
        $result = Newsletter::deleteSubscriberByNumber($mobile, $group);

        // Check result
        if ($result['result'] == 'error') {
            // Return response
            return new \WP_Error('unsubscribe', $result['message']);
        }

        return $result['message'];
    }

    /**
     * Verify Subscriber
     *
     * @param $name
     * @param $mobile
     * @param $activation
     * @param $groupId
     * @return array|string
     */
    public static function verifySubscriber($name, $mobile, $activation, $groupId = 0)
    {
        global $wpdb;

        if (empty($name) or empty($mobile) or empty($activation)) {
            return new \WP_Error('unsubscribe', esc_html__('The required parameters must be valued!', 'wp-sms'));
        }

        $db_prepare = $wpdb->prepare("SELECT * FROM `{$wpdb->prefix}sms_subscribes` WHERE `mobile` = %s AND `status` = %d", $mobile, 0);

        $groupId = json_decode(stripslashes($groupId), true);

        if (is_array($groupId)) {
            $groupId = $groupId[0];
        }

        $updateCondition = array('mobile' => $mobile);
        if ($groupId and $groupId !== 0) {
            $db_prepare                  .= $wpdb->prepare(" AND group_ID = %d", $groupId);
            $updateCondition['group_ID'] = $groupId;
        }
        $check_mobile = $wpdb->get_row($db_prepare); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        if ($check_mobile) {

            // Throttle guesses so the activation code cannot be enumerated. The
            // counters are keyed on the subscriber row the database matched, not on
            // the text the visitor typed: the database treats different spellings of
            // one number as the same row, so a key built from the raw text would give
            // one number many counters. The per-client counter keeps a third party
            // from locking the genuine subscriber out; the per-row counter caps total
            // guesses against one pending number from all clients together.
            $clientIp   = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
            $rowId      = (int) $check_mobile->ID;
            $attemptKey = 'wpsms_verify_attempts_' . hash('sha256', $clientIp . '|' . $rowId);
            $rowKey     = 'wpsms_verify_row_attempts_' . hash('sha256', (string) $rowId);
            $isValid    = hash_equals((string) $check_mobile->activate_key, (string) $activation);

            $attempt = self::recordVerificationAttempt($attemptKey, $isValid, self::VERIFY_CLIENT_ATTEMPT_LIMIT);

            if (is_wp_error($attempt)) {
                return $attempt;
            }

            $rowAttempt = self::recordVerificationAttempt($rowKey, $isValid, self::VERIFY_ROW_ATTEMPT_LIMIT);

            if (is_wp_error($rowAttempt)) {
                return $rowAttempt;
            }

            if (!$isValid) {

                // Return response
                return new \WP_Error('verify_subscriber', esc_html__('Activation code is wrong!', 'wp-sms'));
            }

            // Check the mobile number is string or integer
            if (strpos($mobile, '+') !== false) {
                $result = $wpdb->update("{$wpdb->prefix}sms_subscribes", array('status' => '1'), $updateCondition, array('%d', '%d'), array('%s'));
            } else {
                $result = $wpdb->update("{$wpdb->prefix}sms_subscribes", array('status' => '1'), $updateCondition, array('%d', '%d'), array('%d'));
            }

            if ($result) {
                do_action('wp_sms_verify_subscriber', $name, $mobile, 1, $check_mobile->ID);

                // Return response
                return esc_html__('Your subscription done successfully!', 'wp-sms');
            }
        }

        return new \WP_Error('verify_subscriber', esc_html__('Not found the number!', 'wp-sms'));
    }

    /**
     * Atomically record a verification attempt or reset a successful one.
     *
     * A short-lived option lock serializes the transient read-modify-write for
     * both database-backed transients and persistent object-cache backends.
     * Lock contention fails closed so parallel requests cannot bypass the cap.
     *
     * @param string $attemptKey Transient key for the client and mobile number.
     * @param bool   $isValid    Whether the submitted activation code is valid.
     * @param int    $limit      Failed attempts allowed in the window.
     *
     * @return int|\WP_Error The new attempt count, or an error when unavailable or limited.
     */
    private static function recordVerificationAttempt($attemptKey, $isValid, $limit = self::VERIFY_CLIENT_ATTEMPT_LIMIT)
    {
        $lockName  = 'wpsms_verify_lock_' . hash('sha256', $attemptKey);
        $lockValue = self::acquireLock($lockName);

        if ($lockValue === false) {
            return new \WP_Error('verify_subscriber', esc_html__('Too many attempts. Please try again later.', 'wp-sms'));
        }

        try {
            $attemptCount = (int) get_transient($attemptKey);

            if ($attemptCount >= $limit) {
                return new \WP_Error('verify_subscriber', esc_html__('Too many attempts. Please try again later.', 'wp-sms'));
            }

            if ($isValid) {
                delete_transient($attemptKey);

                return 0;
            }

            if (!set_transient($attemptKey, $attemptCount + 1, 15 * MINUTE_IN_SECONDS)) {
                return new \WP_Error('verify_subscriber', esc_html__('Too many attempts. Please try again later.', 'wp-sms'));
            }

            return $attemptCount + 1;
        } finally {
            self::releaseLock($lockName, $lockValue);
        }
    }

    /**
     * Take a short-lived option lock.
     *
     * @return string|false The lock value to hand back to releaseLock(), or false when the lock is busy.
     */
    private static function acquireLock($lockName)
    {
        global $wpdb;

        $lockValue = wp_generate_uuid4() . '|' . time();

        for ($retry = 0; $retry < 20; $retry++) {
            if (add_option($lockName, $lockValue, '', 'no')) {
                return $lockValue;
            }

            $existingLock = (string) get_option($lockName, '');
            $lockParts    = explode('|', $existingLock);
            $lockCreated  = isset($lockParts[1]) ? (int) $lockParts[1] : 0;

            // Recover from a request that terminated while holding the lock.
            if ($lockCreated > 0 && $lockCreated < time() - 5) {
                $deleted = $wpdb->delete(
                    $wpdb->options,
                    array('option_name' => $lockName, 'option_value' => $existingLock),
                    array('%s', '%s')
                );

                if ($deleted) {
                    wp_cache_delete($lockName, 'options');
                    continue;
                }
            }

            usleep(50000);
        }

        return false;
    }

    private static function releaseLock($lockName, $lockValue)
    {
        if (get_option($lockName) === $lockValue) {
            delete_option($lockName);
        }
    }
}
