<?php

namespace unit;

use WP_SMS\Notifications;
use WP_UnitTestCase;

class NewPostSmsPublisherRoleTest extends WP_UnitTestCase
{
    private function publishAs($role, array $settings, array $request = [])
    {
        update_option('wpsms_settings', $settings);
        $_REQUEST = $request;

        wp_set_current_user(static::factory()->user->create(['role' => $role]));

        $postId = static::factory()->post->create(['post_status' => 'draft']);
        $post   = get_post($postId);
        wp_update_post(['ID' => $postId, 'post_status' => 'publish']);

        (new Notifications())->notify_subscribers_for_published_post($postId, get_post($postId), true);

        return $postId;
    }

    private function settings(array $extra = [])
    {
        return array_merge([
            'notif_publish_new_post_type'     => ['post|post'],
            'notif_publish_new_post_force'    => '1',
            'notif_publish_new_post_receiver' => 'numbers',
            'notif_publish_new_post_numbers'  => '+15550100',
            'notif_publish_new_post_template' => 'New post: %post_title%',
        ], $extra);
    }

    public function testAuthorPublishUsesSavedSettingsWhenForceSendIsOn()
    {
        $postId = $this->publishAs('author', $this->settings());

        $this->assertNotEmpty(get_post_meta($postId, '_wpsms_notification_sent', true));
    }

    public function testAuthorPublishSendsNothingWhenForceSendIsOff()
    {
        $postId = $this->publishAs('author', $this->settings(['notif_publish_new_post_force' => '']));

        $this->assertEmpty(get_post_meta($postId, '_wpsms_notification_sent', true));
    }

    public function testAuthorCannotChooseReceiverOrTextThroughTheRequest()
    {
        $request = ['wps_send_to' => 'numbers', 'wps_mobile_numbers' => '+15550199', 'wpsms_text_template' => 'spam'];
        $postId  = $this->publishAs('author', $this->settings(['notif_publish_new_post_force' => '']), $request);

        $this->assertEmpty(get_post_meta($postId, '_wpsms_notification_sent', true));
    }
}
