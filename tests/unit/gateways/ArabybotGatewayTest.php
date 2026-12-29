<?php

namespace unit\Gateway;

use WP_SMS\Gateway\arabybot;
use WP_UnitTestCase;

/**
 * Tests for the ArabyBot WhatsApp gateway.
 *
 * Request and response fixtures follow the provider's public API description:
 * https://arabybot.com/openapi-send.json
 */
class ArabybotGatewayTest extends WP_UnitTestCase
{
    const TEMPLATE_URL = 'https://app.arabybot.com/api/v1/messages/template';
    const ACCOUNT_URL  = 'https://app.arabybot.com/api/v1/me';

    /** @var array<int, array{url: string, args: array}> */
    private $requests = [];

    /** @var array<int, array{message: mixed, to: mixed, response: mixed, status: mixed}> */
    private $logs = [];

    /** @var array<int, array<string, mixed>> */
    private $responses = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        require_once dirname(__DIR__, 3) . '/includes/gateways/class-wpsms-gateway-arabybot.php';
    }

    public function setUp(): void
    {
        parent::setUp();

        $this->requests  = [];
        $this->logs      = [];
        $this->responses = [
            $this->response([
                'success'    => true,
                'id'         => 512,
                'message_id' => 'wamid.HBgM...',
                'status'     => 'accepted',
                'to'         => '966501234567',
            ]),
        ];

        add_filter('pre_http_request', [$this, 'interceptRequest'], 10, 3);
        add_action('wp_sms_log_after_save', [$this, 'captureLog'], 10, 7);
    }

    public function tearDown(): void
    {
        remove_filter('pre_http_request', [$this, 'interceptRequest'], 10);
        remove_action('wp_sms_log_after_save', [$this, 'captureLog'], 10);
        parent::tearDown();
    }

    public function interceptRequest($preempt, $args, $url)
    {
        $this->requests[] = ['url' => $url, 'args' => $args];

        return count($this->responses) > 1 ? array_shift($this->responses) : $this->responses[0];
    }

    public function captureLog($result, $sender, $message, $to, $response, $status)
    {
        $this->logs[] = compact('message', 'to', 'response', 'status');
    }

    public function testApiKeySettingIsMasked()
    {
        $gateway = new arabybot();

        $this->assertSame('gateway_key', $gateway->gatewayFields['has_key']['id']);
        $this->assertSame('password', $gateway->gatewayFields['has_key']['type']);
    }

    public function testLoginCodeGoesAloneInTheAuthenticationTemplate()
    {
        $gateway                   = $this->makeGateway();
        $gateway->msg              = 'Your login code is 482913';
        $gateway->messageVariables = ['code' => 482913, 'site_name' => 'My Store'];

        $this->assertCount(1, $gateway->SendSMS());
        $this->assertSame(self::TEMPLATE_URL, $this->requests[0]['url']);
        $this->assertSame('POST', $this->requests[0]['args']['method']);
        $this->assertSame('Bearer abk_test', $this->requests[0]['args']['headers']['Authorization']);
        $this->assertSame([
            'to'        => '966501234567',
            'template'  => 'login_code',
            'variables' => ['482913'],
            'buttons'   => ['482913'],
            'language'  => 'en',
        ], $this->body(0));
    }

    public function testOtherMessagesFillTheMessageTemplate()
    {
        $gateway                   = $this->makeGateway();
        $gateway->msg              = "Order 10452 is ready.\r\n\r\nPick it up   today.";
        $gateway->messageVariables = ['order_id' => '10452'];

        $gateway->SendSMS();

        $this->assertSame([
            'to'        => '966501234567',
            'template'  => 'store_notice',
            'variables' => ['Order 10452 is ready. - Pick it up today.'],
            'language'  => 'en',
        ], $this->body(0));
    }

    public function testArabicTextKeepsItsLettersAndStaysWithinTheLimit()
    {
        $gateway      = $this->makeGateway();
        $gateway->msg = str_repeat('طلبك جاهز ', 200);

        $gateway->SendSMS();

        $value = $this->body(0)['variables'][0];
        $this->assertSame(1024, mb_strlen($value));
        $this->assertStringStartsWith('طلبك جاهز طلبك', $value);
    }

    public function testLanguageIsLeftOutWhenTheSettingIsEmpty()
    {
        $gateway                    = $this->makeGateway();
        $gateway->template_language = '';

        $gateway->SendSMS();

        $this->assertArrayNotHasKey('language', $this->body(0));
    }

    public function testMissingTemplateNamesAreReportedWithoutCallingTheApi()
    {
        $gateway                   = $this->makeGateway();
        $gateway->code_template    = '';
        $gateway->msg              = 'Code 482913';
        $gateway->messageVariables = ['code' => '482913'];
        $this->assertWPError($gateway->SendSMS());

        $gateway                   = $this->makeGateway();
        $gateway->message_template = '';
        $this->assertWPError($gateway->SendSMS());

        $this->assertSame([], $this->requests);
    }

    public function testProviderErrorsAreShownInEnglishAndLogged()
    {
        $this->responses = [$this->response($this->error('TEMPLATE_NOT_FOUND', 'No template with this name.'), 404)];

        $result = $this->makeGateway()->SendSMS();

        $this->assertWPError($result);
        $this->assertSame('No template with this name.', $result->get_error_message());
        $this->assertCount(1, $this->logs);
        $this->assertSame('error', $this->logs[0]['status']);
    }

    public function testProviderErrorsAreShownInArabicOnAnArabicSite()
    {
        $this->responses = [$this->response($this->error('TEMPLATE_NOT_FOUND', 'No template with this name.'), 404)];

        add_filter('locale', [$this, 'arabicLocale']);
        $result = $this->makeGateway()->SendSMS();
        remove_filter('locale', [$this, 'arabicLocale']);

        $this->assertSame('رسالة الخطأ', $result->get_error_message());
    }

    public function arabicLocale()
    {
        return 'ar';
    }

    public function testOneWrongNumberDoesNotStopTheOthers()
    {
        global $sms;
        $active = $sms;

        $gateway         = $this->makeGateway();
        $gateway->to     = ['+20 100 000 0000', '12', '966501234567'];
        // The plugin keeps only the first number unless the active gateway sends in bulk.
        $sms             = $gateway;
        $accepted        = $this->responses[0];
        $this->responses = [$accepted, $this->response($this->error('BAD_PHONE', 'The number is not valid.'), 422), $accepted];

        $result = $gateway->SendSMS();
        $sms    = $active;

        $this->assertCount(2, $result);
        $this->assertCount(3, $this->requests);
        $this->assertSame('201000000000', $this->body(0)['to']);
        $this->assertCount(2, $this->logs);
        $this->assertSame(['error', 'success'], array_column($this->logs, 'status'));
    }

    public function testUnexpectedAnswersAreErrors()
    {
        $this->responses = [[
            'headers'  => [],
            'body'     => '<html>Bad gateway</html>',
            'response' => ['code' => 502, 'message' => ''],
            'cookies'  => [],
            'filename' => null,
        ]];

        $this->assertWPError($this->makeGateway()->SendSMS());
    }

    public function testCreditChecksTheKeyAndTheConnectedNumber()
    {
        $this->responses = [$this->response([
            'success' => true,
            'key'     => 'Orders',
            'numbers' => [['number' => '966501234567', 'name' => 'My Store', 'default' => true]],
        ])];

        $this->assertSame(1, $this->makeGateway()->GetCredit());
        $this->assertSame(self::ACCOUNT_URL, $this->requests[0]['url']);
        $this->assertSame('GET', $this->requests[0]['args']['method']);

        $this->responses = [$this->response(['success' => true, 'key' => 'Orders', 'numbers' => []])];
        $this->assertWPError($this->makeGateway()->GetCredit());

        $this->responses = [$this->response($this->error('INVALID_KEY', 'The key is wrong or was revoked.'), 401)];
        $this->assertSame('The key is wrong or was revoked.', $this->makeGateway()->GetCredit()->get_error_message());
    }

    public function testCreditNeedsAnApiKey()
    {
        $gateway          = $this->makeGateway();
        $gateway->has_key = '';

        $this->assertWPError($gateway->GetCredit());
        $this->assertSame([], $this->requests);
    }

    private function makeGateway()
    {
        $gateway                    = new arabybot();
        $gateway->has_key           = 'abk_test';
        $gateway->code_template     = 'login_code';
        $gateway->message_template  = 'store_notice';
        $gateway->template_language = 'en';
        $gateway->to                = ['+966501234567'];
        $gateway->msg               = 'Order shipped';

        $gateway->options['notify_errors_to_admin_email'] = false;

        return $gateway;
    }

    private function body($index)
    {
        return json_decode($this->requests[$index]['args']['body'], true);
    }

    private function error($code, $english)
    {
        return ['success' => false, 'error_code' => $code, 'message' => 'رسالة الخطأ', 'message_en' => $english];
    }

    private function response(array $body, $statusCode = 200)
    {
        return [
            'headers'  => [],
            'body'     => wp_json_encode($body),
            'response' => ['code' => $statusCode, 'message' => ''],
            'cookies'  => [],
            'filename' => null,
        ];
    }
}
