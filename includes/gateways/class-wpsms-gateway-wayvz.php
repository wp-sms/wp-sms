<?php

namespace WP_SMS\Gateway;

use WP_Error;

if (!defined('ABSPATH')) exit; // Exit if accessed directly

/**
 * WAYVZ SMS gateway (https://api.wayvzgroup.com).
 *
 * Sends through the WAYVZ SMS REST API. Keys that start with sk_test_ are a
 * sandbox: messages are simulated and never charged.
 *
 * @see https://api.wayvzgroup.com/docs
 */
class wayvz extends \WP_SMS\Gateway
{
    /**
     * API base URL.
     *
     * @var string
     */
    private $apiBase = "https://api.wayvzgroup.com/v1";

    /**
     * Pricing page.
     *
     * @var string
     */
    public $tariff = "https://api.wayvzgroup.com/pricing";

    /**
     * @var bool
     */
    public $unitrial = false;

    /**
     * @var string
     */
    public $unit;

    /**
     * @var string
     */
    public $flash = "disabled";

    /**
     * @var bool
     */
    public $isflash = false;

    /**
     * The API accepts up to 1,000 numbers per request.
     *
     * @var int
     */
    private $batchSize = 1000;

    /**
     * Constructor.
     */
    public function __construct()
    {
        parent::__construct();

        $this->bulk_send      = true;
        $this->has_key        = true;
        $this->validateNumber = 'International format with the country code, with or without +, e.g. 971501234567.';
        $this->help           = __('Create an account at api.wayvzgroup.com, then copy an API key from the dashboard. A key that starts with sk_test_ is a sandbox: nothing is sent and nothing is charged.', 'wp-sms');

        $this->gatewayFields = [
            'has_key' => [
                'id'   => 'gateway_key',
                'name' => __('API Key', 'wp-sms'),
                'desc' => __('Your WAYVZ API key (sk_live_... or sk_test_...).', 'wp-sms'),
            ],
            'from'    => [
                'id'   => 'gateway_sender_id',
                'name' => __('Sender ID', 'wp-sms'),
                'desc' => __('Up to 11 letters or digits, or a number of up to 15 digits. Use a sender ID registered on your WAYVZ account.', 'wp-sms'),
            ],
        ];
    }

    /**
     * Send SMS message.
     *
     * @return object|WP_Error
     */
    public function SendSMS()
    {
        /**
         * Modify sender number
         *
         * @param string $this ->from sender number.
         * @since 3.4
         */
        $this->from = apply_filters('wp_sms_from', $this->from);

        /**
         * Modify Receiver number
         *
         * @param array $this ->to receiver number
         * @since 3.4
         */
        $this->to = apply_filters('wp_sms_to', $this->to);

        /**
         * Modify text message
         *
         * @param string $this ->msg text message.
         * @since 3.4
         */
        $this->msg = apply_filters('wp_sms_msg', $this->msg);

        if (empty($this->has_key) || $this->has_key === true) {
            $error = new WP_Error('send-sms', esc_html__('The WAYVZ API key is not entered.', 'wp-sms'));
            $this->log($this->from, $this->msg, $this->to, $error->get_error_message(), 'error');

            return $error;
        }

        if (empty($this->from)) {
            $error = new WP_Error('send-sms', esc_html__('The WAYVZ sender ID is not entered.', 'wp-sms'));
            $this->log($this->from, $this->msg, $this->to, $error->get_error_message(), 'error');

            return $error;
        }

        $recipients = array_values(array_filter(array_map(function ($number) {
            return ltrim(trim((string) $number), '+');
        }, (array) $this->to)));

        $results = [];
        foreach (array_chunk($recipients, $this->batchSize) as $batch) {
            $destinations = [];
            foreach ($batch as $number) {
                $destinations[] = ['to' => $number];
            }

            $response = wp_remote_post($this->apiBase . '/messages', [
                'timeout' => 30,
                'headers' => $this->headers(),
                'body'    => wp_json_encode([
                    'messages' => [
                        [
                            'sender'       => $this->from,
                            'destinations' => $destinations,
                            'content'      => ['text' => $this->msg],
                        ],
                    ],
                    'options'  => ['type' => 'transactional'],
                ]),
            ]);

            if (is_wp_error($response)) {
                $this->log($this->from, $this->msg, $batch, $response->get_error_message(), 'error');

                return new WP_Error('send-sms', $response->get_error_message());
            }

            $code = (int) wp_remote_retrieve_response_code($response);
            $body = json_decode(wp_remote_retrieve_body($response));

            if ($code < 200 || $code > 299) {
                // The API explains the problem: {"error": {"code", "message", "requestId"}}
                $message = isset($body->error->message) ? $body->error->message : sprintf('HTTP %d', $code);
                $this->log($this->from, $this->msg, $batch, $message, 'error');

                return new WP_Error('send-sms', $message);
            }

            $results[] = $body;
        }

        $result = count($results) === 1 ? $results[0] : $results;

        // Log the result
        $this->log($this->from, $this->msg, $this->to, $result);

        /**
         * Run hook after send sms.
         *
         * @param string $result result output.
         * @since 2.4
         */
        do_action('wp_sms_send', $result);

        return $result;
    }

    /**
     * Check the API key. WAYVZ has no balance endpoint in its public API, so
     * this confirms the key is accepted (the call sends nothing).
     *
     * @return bool|WP_Error
     */
    public function GetCredit()
    {
        if (empty($this->has_key) || $this->has_key === true) {
            return new WP_Error('account-credit', esc_html__('The WAYVZ API key is not entered.', 'wp-sms'));
        }

        $response = wp_remote_get($this->apiBase . '/messages?limit=1', [
            'timeout' => 15,
            'headers' => $this->headers(),
        ]);

        if (is_wp_error($response)) {
            return new WP_Error('account-credit', $response->get_error_message());
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code < 200 || $code > 299) {
            $body    = json_decode(wp_remote_retrieve_body($response));
            $message = isset($body->error->message) ? $body->error->message : sprintf('HTTP %d', $code);

            return new WP_Error('account-credit', $message);
        }

        return true;
    }

    /**
     * Request headers.
     *
     * @return array
     */
    private function headers()
    {
        return [
            'Authorization' => 'Bearer ' . $this->has_key,
            'Content-Type'  => 'application/json',
            'Accept'        => 'application/json',
        ];
    }
}
