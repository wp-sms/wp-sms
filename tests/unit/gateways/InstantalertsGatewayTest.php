<?php

namespace unit;

use WP_SMS\Gateway\instantalerts;
use WP_SMS\Services\Gateway\GatewayRegistry;
use WP_UnitTestCase;

require_once dirname(__DIR__, 3) . '/includes/gateways/class-wpsms-gateway-instantalerts.php';

class InstantalertsGatewayTest extends WP_UnitTestCase
{
    /** @var mixed */
    private $originalGateway;

    /** @var array Requests that reached the HTTP layer */
    private $requests = [];

    /** @var array Outbox log calls: [to, response, status] */
    private $logs = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalGateway = $GLOBALS['sms'] ?? null;
        $this->requests        = [];
        $this->logs            = [];

        remove_all_filters('wp_sms_to');
        remove_all_filters('wp_sms_from');
        remove_all_filters('wp_sms_msg');
    }

    protected function tearDown(): void
    {
        if ($this->originalGateway === null) {
            unset($GLOBALS['sms']);
        } else {
            $GLOBALS['sms'] = $this->originalGateway;
        }

        remove_all_filters('pre_http_request');
        delete_transient(GatewayRegistry::CACHE_KEY_GATEWAYS);

        parent::tearDown();
    }

    /**
     * A gateway whose HTTP calls are answered by $replies: a body, a [status, body] pair or a WP_Error per request.
     */
    private function gateway(array $replies = [], array $to = ['+919812345678'], $msg = 'Test Message')
    {
        add_filter('pre_http_request', function ($pre, $args, $url) use (&$replies) {
            $this->requests[] = ['url' => $url, 'method' => $args['method'], 'body' => $args['body']];
            $reply            = array_shift($replies);

            if (is_wp_error($reply)) {
                return $reply;
            }

            list($code, $body) = is_array($reply) ? $reply : [200, $reply];

            return ['headers' => [], 'body' => $body, 'response' => ['code' => $code, 'message' => ''], 'cookies' => [], 'filename' => null];
        }, 10, 3);

        $gateway = $this->getMockBuilder(instantalerts::class)->onlyMethods(['log'])->getMock();
        $gateway->method('log')->willReturnCallback(function ($sender, $message, $to, $response, $status = 'success') {
            $this->logs[] = [$to, $response, $status];
        });

        $GLOBALS['sms']   = $gateway;
        $gateway->options = [];
        $gateway->has_key = 'DUMMY_KEY';
        $gateway->from    = 'SENDER';
        $gateway->to      = $to;
        $gateway->msg     = $msg;

        return $gateway;
    }

    private function accepted($id = 61)
    {
        return wp_json_encode(['groupID' => $id, 'MessageIDs' => $id . '-1', 'status' => 'AWAITED-DLR']);
    }

    public function test_keeps_the_saved_setting_ids()
    {
        $fields = (new instantalerts())->gatewayFields;

        $this->assertSame('gateway_key', $fields['has_key']['id']);
        $this->assertSame('gateway_sender_id', $fields['from']['id']);
    }

    public function test_accepted_message_is_logged_as_success()
    {
        $hook = 0;
        add_action('wp_sms_send', function () use (&$hook) {
            $hook++;
        });

        $response = $this->gateway([$this->accepted()])->SendSMS();

        $this->assertSame('61-1', $response->MessageIDs);
        $this->assertCount(1, $this->logs);
        $this->assertSame('success', $this->logs[0][2]);
        $this->assertSame(1, $hook);

        $this->assertCount(1, $this->requests);
        $this->assertSame('https://web.springedge.com/api/web/send', $this->requests[0]['url']);
        $this->assertSame('POST', $this->requests[0]['method']);
        $this->assertSame([
            'apikey'  => 'DUMMY_KEY',
            'sender'  => 'SENDER',
            'message' => 'Test Message',
            'format'  => 'json',
            'to'      => '919812345678',
        ], $this->requests[0]['body']);
    }

    public function test_api_error_with_http_200_is_logged_as_error()
    {
        $response = $this->gateway(['{"error":"Invalid Template Match"}'])->SendSMS();

        $this->assertWPError($response);
        $this->assertSame('Invalid Template Match', $response->get_error_message());
        $this->assertSame('error', $this->logs[0][2]);
    }

    /**
     * @dataProvider brokenReplies
     */
    public function test_reply_without_a_message_id_is_an_error($reply)
    {
        $this->assertWPError($this->gateway([$reply])->SendSMS());
        $this->assertSame('error', $this->logs[0][2]);
    }

    public function brokenReplies()
    {
        return [
            'empty'        => [''],
            'html'         => [[502, '<html><body>Bad Gateway</body></html>']],
            'empty object' => ['{}'],
            'promo time'   => [[403, '{"error":"Promo Time Exceeded."}']],
            'network'      => [new \WP_Error('http_request_failed', 'cURL error 28: Operation timed out')],
        ];
    }

    public function test_missing_api_key_sends_nothing()
    {
        $gateway          = $this->gateway();
        $gateway->has_key = '';

        $this->assertWPError($gateway->SendSMS());
        $this->assertWPError($gateway->GetCredit());
        $this->assertSame([], $this->requests);
    }

    public function test_no_recipient_sends_nothing()
    {
        $this->assertWPError($this->gateway([], [])->SendSMS());
        $this->assertSame([], $this->requests);
    }

    /**
     * @dataProvider numbers
     */
    public function test_number_format($number, $expected)
    {
        $this->gateway([$this->accepted()], [$number])->SendSMS();

        $this->assertSame($expected, $this->requests[0]['body']['to']);
    }

    public function numbers()
    {
        return [
            'E.164'                             => ['+919812345678', '919812345678'],
            '00 prefix'                         => ['00919812345678', '919812345678'],
            'country code'                      => ['919812345678', '919812345678'],
            'local'                             => ['9812345678', '919812345678'],
            'local with 0'                      => ['09812345678', '919812345678'],
            'spaces and dashes'                 => ['+91 98123-45678', '919812345678'],
            'foreign number with only 10 digits' => ['+6581234567', '6581234567'],
        ];
    }

    public function test_one_rejected_number_does_not_stop_the_others()
    {
        $response = $this->gateway(
            [$this->accepted(61), '{"error":"Invalid Mobile Numbers"}', $this->accepted(62)],
            ['+919812345678', '+911', '+919812345679']
        )->SendSMS();

        $this->assertCount(3, $this->requests);
        $this->assertCount(2, $response->sent);
        $this->assertSame(['911: Invalid Mobile Numbers'], $response->errors);
        $this->assertSame('success', $this->logs[0][2]);
    }

    public function test_all_numbers_rejected_is_an_error()
    {
        $error    = '{"error":"Invalid Sender ID"}';
        $response = $this->gateway([$error, $error], ['+919812345678', '+919812345679'])->SendSMS();

        $this->assertWPError($response);
        $this->assertSame('919812345678: Invalid Sender ID | 919812345679: Invalid Sender ID', $response->get_error_message());
        $this->assertSame('error', $this->logs[0][2]);
    }

    /**
     * @dataProvider messages
     */
    public function test_unicode_flag($message, $unicode)
    {
        $this->gateway([$this->accepted()], ['+919812345678'], $message)->SendSMS();

        $this->assertSame($unicode, isset($this->requests[0]['body']['unicode']));
        $this->assertSame($message, $this->requests[0]['body']['message']);
    }

    public function messages()
    {
        return [
            'plain text'        => ["Hello, code 1234.\nThanks & bye + 100% [ok] \\ {x} ~ ^ |", false],
            'GSM accents, euro' => ['é à ü ñ £ €', false],
            'Hindi'             => ['नमस्ते', true],
            'rupee sign'        => ['₹100', true],
            'backtick'          => ['`', true],
            'emoji'             => ['Hi 🙂', true],
        ];
    }

    public function test_unicode_option_forces_unicode()
    {
        $gateway          = $this->gateway([$this->accepted()]);
        $gateway->options = ['send_unicode' => '1'];
        $gateway->SendSMS();

        $this->assertSame('1', $this->requests[0]['body']['unicode']);
    }

    public function test_credit_shows_the_balance()
    {
        $this->assertSame(101, $this->gateway(['{"credits":101}'])->GetCredit());
        $this->assertSame('https://web.springedge.com/api/status/credit', $this->requests[0]['url']);
        $this->assertSame('POST', $this->requests[0]['method']);
        $this->assertSame(['apikey' => 'DUMMY_KEY', 'format' => 'json'], $this->requests[0]['body']);
    }

    public function test_credit_shows_the_api_error()
    {
        $response = $this->gateway(['{"error":"Invalid API Key"}'])->GetCredit();

        $this->assertWPError($response);
        $this->assertSame('Invalid API Key', $response->get_error_message());
    }

    public function test_uses_spring_edge_website()
    {
        $gateway = new instantalerts();

        $this->assertSame('https://www.springedge.com/', $gateway->tariff);
    }

    public function test_registry_displays_spring_edge_without_changing_slug()
    {
        set_transient(GatewayRegistry::CACHE_KEY_GATEWAYS, [
            'source'   => 'api',
            'gateways' => [[
                'slug'        => 'instantalerts',
                'name'        => 'Instantalerts',
                'description' => 'Instantalerts gateway',
                'website'     => 'http://springedge.com/',
            ]],
            'regions'  => [],
        ], 60);

        $registry = GatewayRegistry::getGateways();
        $gateway  = $registry['gateways'][0];

        $this->assertSame('instantalerts', $gateway['slug']);
        $this->assertSame('Spring Edge', $gateway['name']);
        $this->assertSame(
            'Spring Edge is an SMS gateway providing SMS messaging services via API integration for businesses worldwide.',
            $gateway['description']
        );
        $this->assertSame('https://www.springedge.com/', $gateway['website']);
    }

    public function test_registry_displays_spring_edge_for_premium_gateway()
    {
        set_transient(GatewayRegistry::CACHE_KEY_GATEWAYS, [
            'source'           => 'api',
            'gateways'         => [],
            'premium_gateways' => [[
                'slug'        => 'instantalerts',
                'name'        => 'Instantalerts',
                'description' => 'Instantalerts gateway',
                'website'     => 'http://springedge.com/',
                'premium'     => true,
            ]],
            'regions'          => [],
        ], 60);

        $registry = GatewayRegistry::getGateways();
        $gateway  = $registry['premium_gateways'][0];

        $this->assertSame('instantalerts', $gateway['slug']);
        $this->assertSame('Spring Edge', $gateway['name']);
        $this->assertSame(
            'Spring Edge is an SMS gateway providing SMS messaging services via API integration for businesses worldwide.',
            $gateway['description']
        );
        $this->assertSame('https://www.springedge.com/', $gateway['website']);
        $this->assertTrue($gateway['premium']);
    }
}
