<?php if (!defined('ABSPATH')) exit; // Exit if accessed directly ?>
<?php wp_nonce_field('wpsms_post_notification', 'wpsms_post_notification_nonce'); ?>
<?php
// Force Send pre-selects the receiver for a post that has not been published yet.
// Judge it by the post status, not by the URL: once the editor saves a draft, the
// meta box is rendered again on post.php?post=ID and the pre-selection used to be lost.
$wpsmsPreselect = !empty($forceToSend) && (empty($post) || in_array($post->post_status, ['auto-draft', 'draft', 'pending', 'future'], true));
?>
<table class="form-table send-sms-post">

    <!-- Send Message and Receiver Row -->
    <tr valign="top">
        <!-- Send Message To -->
        <td colspan="2">
            <label for="wpsms-send-to"><?php esc_html_e('To', 'wp-sms'); ?></label>
            <select name="wps_send_to" id="wpsms-send-to">
                <option value="0" <?php if (!$wpsmsPreselect) : echo 'selected';
                endif; ?>><?php esc_html_e('Please select', 'wp-sms'); ?></option>
                <option value="subscriber" <?php if ($wpsmsPreselect) {
                    selected(wp_sms_get_option('notif_publish_new_post_receiver') == 'subscriber');
                } ?>><?php esc_html_e('Subscribers', 'wp-sms'); ?></option>
                <option value="numbers" <?php if ($wpsmsPreselect) {
                    selected(wp_sms_get_option('notif_publish_new_post_receiver') == 'numbers');
                } ?>><?php esc_html_e('Number(s)', 'wp-sms'); ?></option>
                <option value="users" <?php if ($wpsmsPreselect) {
                    selected(wp_sms_get_option('notif_publish_new_post_receiver') == 'users');
                } ?>><?php esc_html_e('WordPress Users', 'wp-sms'); ?></option>
            </select>
        </td>

        <!-- Select Subscriber Group -->
        <td colspan="2" id="wpsms-select-subscriber-group" class="js-wpsms-show_if_wpsms-send-to_equal_subscriber">
            <label for="wpsms-subscribe-group"><?php esc_html_e('Subscribe group', 'wp-sms'); ?></label>
            <select name="wps_subscribe_group" id="wpsms-subscribe-group">
                <option value="all">
                    <?php 
                        // translators: %s: Number of active subscribers
                        echo sprintf(esc_html__('All (%s subscribers active)', 'wp-sms'), esc_html($username_active)); 
                    ?>
                </option>
                <?php foreach ($get_group_result as $items) : ?>
                    <option value="<?php echo esc_attr($items->ID); ?>" <?php selected($defaultGroup, $items->ID); ?>><?php echo esc_attr($items->name); ?></option>
                <?php endforeach; ?>
            </select>
        </td>

        <!-- Enter receiver number -->
        <td colspan="2" id="wpsms-select-numbers" class="js-wpsms-show_if_wpsms-send-to_equal_numbers">
            <label for="wpsms-mobile-numbers"><?php esc_html_e('Number(s)', 'wp-sms'); ?></label>
            <input placeholder="<?php esc_html_e('Separate numbers with commas', 'wp-sms'); ?>" type="text" dir="auto" name="wps_mobile_numbers" id="wpsms-mobile-numbers" class="regular-text" value="<?php echo esc_attr(wp_sms_get_option('notif_publish_new_post_numbers')) ?>"/>

        </td>


        <!-- Select specific role -->
        <td colspan="2" id="wpsms-select-users" class="js-wpsms-show_if_wpsms-send-to_equal_users">
            <label for="wpsms_roles"><?php esc_html_e('Specific roles', 'wp-sms'); ?></label>
            <div class="wpsms-value wpsms-users wpsms-users-roles">
                <select id="wpsms_roles" name="wpsms_roles[]" multiple="multiple" class="js-wpsms-select2" data-placeholder="<?php esc_html_e('Please select the Role', 'wp-sms'); ?>">
                    <?php
                    foreach ($wpsms_list_of_role as $key_item => $val_item) :
                        ?>
                        <!--echo Roles-->
                        <option value="<?php echo esc_attr($key_item); ?>" <?php
                        if ($val_item['count'] < 1) {
                            echo " disabled";
                        } else {
                            if (!empty($selected_roles) and in_array(strtolower($val_item['name']), $selected_roles)) {
                                echo 'selected';
                            }
                        }
                        ?>>
                            <?php echo esc_html($val_item['name']); ?>
                            (<?php
                            echo wp_kses_post(sprintf(
                                /* translators: %s: number of users, wrapped in bold tags */
                                __('%s users have a mobile number.', 'wp-sms'),
                                '<b>' . esc_html($val_item['count']) . '</b>'
                            ));
                            ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
        </td>

    </tr>

    <!-- Message Body and Short Codes Row -->
    <tr>
        <!--Message Body-->
        <td colspan="4">
            <label for="wpsms-text-template"><?php esc_html_e('Message body', 'wp-sms'); ?></label>
            <textarea cols="60" rows="5" dir="auto" id="wpsms-text-template" name="wpsms_text_template"><?php echo esc_textarea(wp_sms_get_option('notif_publish_new_post_template')); ?></textarea>
        </td>
        <td colspan="1" class="short-codes" id="wpsms-short-codes">
            <div class="sms-shortcode-label"><?php esc_html_e('Short codes', 'wp-sms'); ?></div>
            <p class="description data">
                <?php
                echo \WP_SMS\Notification\NotificationFactory::getPost()->printVariables(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
            </p>
        </td>
    </tr>

</table>