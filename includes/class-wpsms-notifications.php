<?php

namespace WP_SMS;

use WP_Post;
use WP_SMS\Notification\NotificationFactory;

if (!defined('ABSPATH')) {
    exit;
} // Exit if accessed directly

class Notifications
{
    public $sms;
    public $date;

    /**
     * WordPress Database
     *
     * @var $wpdb
     */
    protected $db;

    /**
     * WordPress Table prefix
     *
     * @var string
     */
    protected $tb_prefix;

    // wp_insert_post runs after the status transition, including for cron and edits.
    private $skipAutomaticSend = [];

    /**
     * WP_SMS_Notifications constructor.
     */
    public function __construct()
    {
        global $wpdb;

        $this->date      = WP_SMS_CURRENT_DATE;
        $this->db        = $wpdb;
        $this->tb_prefix = $wpdb->prefix;

        $this->addUserRegisterHook();
        $this->addNewCommentHook();
        $this->addUserLoginHook();
        $this->addPublishNewPostHooks();
        $this->addAuthorNotificationHook();
        $this->addCoreUpdateHook();
    }

    /**
     * Add hook for handling core update notifications.
     */
    private function addCoreUpdateHook()
    {
        if (Option::getOption('notif_publish_new_wpversion')) {
            add_action('init', [$this, 'handleCoreUpdateNotifications']);
        }
    }

    /**
     * Handle core update notifications.
     */
    public function handleCoreUpdateNotifications()
    {
        global $wp_version;

        $update = get_site_transient('update_core');
        $update = is_object($update) && isset($update->updates) ? $update->updates : [];

        if (isset($update[1]) && $update[1]->current > $wp_version) {
            if (!get_option('wp_last_send_notification')) {
                $receiver     = [Option::getOption('admin_mobile_number')];
                $message_body = sprintf(
                    /* translators: %s: WordPress version number */
                    esc_html__('WordPress %s is available! Please update now', 'wp-sms'),
                    $update[1]->current
                );

                $notification = NotificationFactory::getCustom();
                $notification->send($message_body, $receiver);

                update_option('wp_last_send_notification', true);
            }
        } else {
            update_option('wp_last_send_notification', false);
        }
    }

    /**
     * Add hook for user registration notifications.
     */
    private function addUserRegisterHook()
    {
        if (Option::getOption('notif_register_new_user')) {
            add_action('user_register', [$this, 'new_user'], 10, 1);
        }
    }

    /**
     * Add hook for new comment notifications.
     */
    private function addNewCommentHook()
    {
        if (Option::getOption('notif_new_comment')) {
            add_action('wp_insert_comment', [$this, 'new_comment'], 99, 2);
        }
    }

    /**
     * Add hook for user login notifications.
     */
    private function addUserLoginHook()
    {
        if (Option::getOption('notif_user_login')) {
            add_action('wp_login', [$this, 'login_user'], 99, 2);
        }
    }

    /**
     * Add hooks for publishing new posts.
     */
    private function addPublishNewPostHooks()
    {
        if (Option::getOption('notif_publish_new_post')) {
            add_action('add_meta_boxes', [$this, 'notification_meta_box']);
            add_action('wp_insert_post', [$this, 'notify_subscribers_for_published_post'], 10, 3);
            add_action('future_to_publish', [$this, 'handle_scheduled_post_published'], 10, 1);
            add_action('transition_post_status', function ($new, $old, $post) {
                if ($new === 'publish' && in_array($old, ['future', 'publish'], true)) {
                    $this->skipAutomaticSend[$post->ID] = true;
                } else {
                    unset($this->skipAutomaticSend[$post->ID]);
                }
                if ($old === 'future' && !in_array($new, ['future', 'publish'], true)) {
                    $this->clearScheduledNotification($post->ID);
                }
                if ($new === 'draft') {
                    delete_post_meta($post->ID, '_wpsms_notification_sent');
                }
            }, 10, 3);
        }
    }

    /**
     * Add hook for notifying post authors on publication.
     */
    private function addAuthorNotificationHook()
    {
        if (Option::getOption('notif_publish_new_post_author')) {
            add_action('transition_post_status', [$this, 'notify_author_for_published_post'], 10, 3);
        }
    }

    /**
     * Handle new user registration notifications.
     *
     * @param int $user_id User ID.
     */
    public function new_user($user_id)
    {
        $adminMobileNumber = Option::getOption('admin_mobile_number');

        // Notify admin about new user registration
        if ($adminMobileNumber) {
            $message  = Option::getOption('notif_register_new_user_admin_template');
            $receiver = apply_filters('wp_sms_admin_notify_registration', [$adminMobileNumber]);

            $notification = NotificationFactory::getUser($user_id);
            $notification->send($message, $receiver);
        }

        // Notify the user about registration
        $userMobileNumber = Helper::getUserMobileNumberByUserId($user_id);
        $receiver         = [];

        if ($userMobileNumber) {
            $receiver = [$userMobileNumber];
        } elseif (isset($_REQUEST['mobile'])) {
            $userMobileNumberFromRequest = sanitize_text_field($_REQUEST['mobile']);
            $receiver                    = [$userMobileNumberFromRequest];
        } elseif (isset($_REQUEST['phone_number'])) {
            // used for sending SMS to user after registration on LOGIN page.
            $userMobileNumberFromRequest = sanitize_text_field($_REQUEST['phone_number']);
            $receiver                    = [$userMobileNumberFromRequest];
        }

        if ($receiver) {
            $message      = Option::getOption('notif_register_new_user_template');
            $notification = NotificationFactory::getUser($user_id);
            $notification->send($message, $receiver);
        }
    }

    /**
     * Handle new comment notifications.
     *
     * @param int $comment_id Comment ID.
     * @param object $comment_object Comment object.
     */
    public function new_comment($comment_id, $comment_object)
    {
        // Skip notifications for specific comment types
        if (in_array($comment_object->comment_type, ['order_note', 'edd_payment_note'])) {
            return;
        }

        $message  = Option::getOption('notif_new_comment_template');
        $receiver = [Option::getOption('admin_mobile_number')];

        $notification = NotificationFactory::getComment($comment_id);
        $notification->send($message, $receiver);
    }

    /**
     * Handle user login notifications.
     *
     * @param string $username_login The username used to log in.
     * @param \WP_User $username The WP_User object.
     */
    public function login_user($username_login, $username)
    {
        $adminMobileNumber = Option::getOption('admin_mobile_number');

        if ($adminMobileNumber) {
            $allowedRoles = Option::getOption('notif_user_login_roles') ?: [];

            // Check if user role matches allowed roles
            if ($allowedRoles && !in_array($username->roles[0], $allowedRoles, true)) {
                return;
            }

            $message  = Option::getOption('notif_user_login_template');
            $receiver = [$adminMobileNumber];

            $notification = NotificationFactory::getUser($username->ID);
            $notification->send($message, $receiver);
        }
    }

    /**
     * Add subscribe meta box to the post
     */
    public function notification_meta_box()
    {
        // Sending SMS is limited to users with the plugin's send capability.
        if (!current_user_can('wpsms_sendsms')) {
            return;
        }

        foreach ($this->extractPostTypeFromOption('notif_publish_new_post_type') as $postType) {
            add_meta_box('subscribe-meta-box', esc_html__('SMS Notification', 'wp-sms'), [$this, 'notification_meta_box_handler'], $postType, 'normal', 'high');
        }
    }

    /**
     * New post manual send SMS
     *
     * @param WP_Post $post
     */
    public function notification_meta_box_handler($post)
    {
        $get_group_result = $this->db->get_results("SELECT * FROM {$this->db->prefix}sms_subscribes_group");
        $username_active  = $this->db->query("SELECT * FROM {$this->db->prefix}sms_subscribes WHERE status = '1'");
        $forceToSend      = Option::getOption('notif_publish_new_post_force');
        $defaultGroup     = Option::getOption('notif_publish_new_post_default_group');
        $selected_roles   = Option::getOption('notif_publish_new_post_users');

        $args = [
            'post'               => $post,
            'get_group_result'   => $get_group_result,
            'selected_roles'     => $selected_roles,
            'username_active'    => $username_active,
            'forceToSend'        => $forceToSend,
            'defaultGroup'       => $defaultGroup,
            'wpsms_list_of_role' => Helper::getListOfRoles(),
            'get_users_mobile'   => Helper::getUsersMobileNumbers(),
        ];

        echo Helper::loadTemplate('meta-box.php', $args); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    }

    /**
     * Send SMS notification to subscribers when a new post is published or scheduled.
     */
    public function notify_subscribers_for_published_post($postID, $post, $update)
    {
        $skipAutomaticSend = isset($this->skipAutomaticSend[$postID]);
        unset($this->skipAutomaticSend[$postID]);

        // Only proceed for 'publish' or 'future' status
        if (!in_array($post->post_status, ['publish', 'future'])) {
            return;
        }

        // Check if post type is allowed
        $specified_post_types = $this->extractPostTypeFromOption('notif_publish_new_post_type');
        if (!in_array($post->post_type, $specified_post_types)) {
            return;
        }

        if (!$this->postMatchesSelectedTaxonomyTerms($postID)) {
            return;
        }

        // Users with the send capability choose the receiver and text in the post editor box.
        // Everyone else (for example an Author) cannot choose: when Force Send is on, the
        // admin's saved settings are used and nothing is read from the request.
        $useSavedSettings = !current_user_can('wpsms_sendsms');

        if ($useSavedSettings) {
            if ($skipAutomaticSend || !Option::getOption('notif_publish_new_post_force')) {
                return;
            }

            $recipients = (string) Option::getOption('notif_publish_new_post_receiver');
            $message    = (string) Option::getOption('notif_publish_new_post_template');

            if (!$recipients || $recipients === '0') {
                return;
            }
        } else {
            // Validate required request params
            if (!isset($_REQUEST['wpsms_text_template']) || !isset($_REQUEST['wps_send_to'])) {
                return;
            }

            $nonce = isset($_REQUEST['wpsms_post_notification_nonce']) ? sanitize_text_field(wp_unslash($_REQUEST['wpsms_post_notification_nonce'])) : '';
            if (!wp_verify_nonce($nonce, 'wpsms_post_notification')) {
                return;
            }

            if ($_REQUEST['wps_send_to'] == '0') {
                if ($post->post_status === 'future') {
                    $this->clearScheduledNotification($postID);
                }
                return;
            }

            $recipients = sanitize_text_field($_REQUEST['wps_send_to']);
            $message    = sanitize_text_field($_REQUEST['wpsms_text_template']);
        }

        // If post is scheduled (future), handle differently
        if ($post->post_status === 'future') {
            $this->handleFuturePost($postID, $recipients, $message, $useSavedSettings);
            return;
        }

        if (get_post_meta($postID, '_wpsms_notification_sent', true)) {
            return;
        }


        // Only send if publish date is now or future
        $post_time    = strtotime($post->post_date);
        $current_time = current_time('timestamp');
        if ($post_time > $current_time) {
            return;
        }

        $receiver = $this->getReceivers($recipients, $useSavedSettings);

        if (!empty($receiver) && $message) {
            $notification = NotificationFactory::getPost($postID);
            $notification->send($message, $receiver);

            // Mark as sent
            update_post_meta($postID, '_wpsms_notification_sent', true);
        }
    }

    private function handleFuturePost($postID, $recipients, $message, $useSavedSettings = false)
    {
        update_post_meta($postID, 'wpsms_scheduled_send_to', $recipients);
        update_post_meta($postID, 'wpsms_scheduled_message_template', $message);

        $receiver = $this->getReceivers($recipients, $useSavedSettings);
        update_post_meta($postID, 'wpsms_scheduled_receivers', $receiver);
    }

    private function getReceivers($recipients, $useSavedSettings = false)
    {
        $receiver = [];

        switch ($recipients) {
            case 'subscriber':
                $group    = $useSavedSettings ? ((string) Option::getOption('notif_publish_new_post_default_group') ?: 'all') : (isset($_REQUEST['wps_subscribe_group']) ? sanitize_text_field($_REQUEST['wps_subscribe_group']) : 'all');
                $receiver = $group === 'all' ? Newsletter::getSubscribers(null, true) : Newsletter::getSubscribers([$group], true);
                break;
            case 'numbers':
                $raw_numbers = $useSavedSettings ? (string) Option::getOption('notif_publish_new_post_numbers') : (isset($_REQUEST['wps_mobile_numbers']) ? sanitize_text_field($_REQUEST['wps_mobile_numbers']) : '');
                $receiver    = explode(',', $raw_numbers);
                break;
            case 'users':
                $receiver = Helper::getUsersMobileNumbers(Option::getOption('notif_publish_new_post_users'));
                break;
        }

        return $receiver;
    }

    public function handle_scheduled_post_published($post)
    {
        // Retrieve the metadata stored for the scheduled post
        $recipients = get_post_meta($post->ID, 'wpsms_scheduled_send_to', true);
        $message    = get_post_meta($post->ID, 'wpsms_scheduled_message_template', true);
        $receiver   = get_post_meta($post->ID, 'wpsms_scheduled_receivers', true);

        if ($recipients && $message && $receiver && !get_post_meta($post->ID, '_wpsms_notification_sent', true)) {
            $notification = NotificationFactory::getPost($post->ID);
            $notification->send($message, $receiver);
            update_post_meta($post->ID, '_wpsms_notification_sent', true);
        }

        $this->clearScheduledNotification($post->ID);
    }

    private function clearScheduledNotification($postID)
    {
        delete_post_meta($postID, 'wpsms_scheduled_send_to');
        delete_post_meta($postID, 'wpsms_scheduled_message_template');
        delete_post_meta($postID, 'wpsms_scheduled_receivers');
    }

    /**
     * Notify authors of published posts.
     */
    public function notify_author_for_published_post($new_status, $old_status, $post)
    {
        if ($new_status === 'publish' && $old_status !== 'publish') {
            $post_types_option = $this->extractPostTypeFromOption('notif_publish_new_post_author_post_type');

            if (in_array($post->post_type, $post_types_option)) {
                $this->new_post_published($post->ID, $post);
            }
        }
    }

    /**
     * Notify authors of newly published posts.
     */
    public function new_post_published($ID, $post)
    {
        $message  = Option::getOption('notif_publish_new_post_author_template');
        $receiver = [get_user_meta($post->post_author, 'mobile', true)];

        $notification = NotificationFactory::getPost($ID);
        $notification->send($message, $receiver);
    }

    /**
     * Extract post types from an option.
     *
     * @param string $optionName
     * @return array
     */
    private function extractPostTypeFromOption($optionName)
    {
        $specified_post_types = Option::getOption($optionName) ?: [];

        // An empty selection means "All post types", as the settings page shows
        if (empty($specified_post_types)) {
            return array_values(array_diff(get_post_types(['public' => true]), ['attachment']));
        }

        foreach ($specified_post_types as $key => $post_type) {
            $value                      = explode('|', $post_type)[1];
            $specified_post_types[$key] = $value;
        }

        return $specified_post_types;
    }

    private function postMatchesSelectedTaxonomyTerms($postID)
    {
        $selectedTermIds = Option::getOption('notif_publish_new_taxonomy_and_term');

        if (empty($selectedTermIds) || !is_array($selectedTermIds)) {
            return true;
        }

        $taxonomies = get_post_taxonomies($postID);
        foreach ($taxonomies as $taxonomy) {
            $terms = get_the_terms($postID, $taxonomy);
            if (!empty($terms) && !is_wp_error($terms)) {
                foreach ($terms as $term) {
                    if (in_array($term->term_id, $selectedTermIds)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

}

new Notifications();
