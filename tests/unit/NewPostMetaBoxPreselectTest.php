<?php

namespace unit;

use WP_SMS\Helper;
use WP_UnitTestCase;

class NewPostMetaBoxPreselectTest extends WP_UnitTestCase
{
    private function render($post, $force)
    {
        update_option('wpsms_settings', ['notif_publish_new_post_receiver' => 'subscriber']);

        return Helper::loadTemplate('meta-box.php', [
            'post'               => $post,
            'get_group_result'   => [],
            'selected_roles'     => [],
            'username_active'    => 0,
            'forceToSend'        => $force,
            'defaultGroup'       => '',
            'wpsms_list_of_role' => [],
            'get_users_mobile'   => [],
        ]);
    }

    private function selectedValue($html)
    {
        preg_match('/<option value="([^"]*)"[^>]*selected/', $html, $m);

        return $m[1] ?? null;
    }

    public function testForceSendKeepsReceiverOnDraftRenderedWithPostInUrl()
    {
        // The editor re-renders the box on post.php?post=ID after it saves a draft.
        $post         = static::factory()->post->create_and_get(['post_status' => 'draft']);
        $_GET['post'] = $post->ID;

        $this->assertSame('subscriber', $this->selectedValue($this->render($post, true)));

        unset($_GET['post']);
    }

    public function testPublishedPostIsNotPreselectedEvenWithForceSend()
    {
        $post = static::factory()->post->create_and_get(['post_status' => 'publish']);

        $this->assertSame('0', $this->selectedValue($this->render($post, true)));
    }

    public function testNothingPreselectedWithoutForceSend()
    {
        $post = static::factory()->post->create_and_get(['post_status' => 'draft']);

        $this->assertSame('0', $this->selectedValue($this->render($post, false)));
    }
}
