<?php

namespace WP_SMS\Gateway;

if (!defined('ABSPATH')) exit; // Exit if accessed directly

use Exception;
use WP_Error;
use WP_SMS\Gateway;

/**
 * Spring Edge. "instantalerts" is its old name: the slug is kept so existing sites keep working.
 */
class instantalerts extends Gateway
{
    private $wsdl_link = "https://web.springedge.com/api";
    public $tariff = "https://www.springedge.com/";
    public $unitrial = false;
    public $unit;
    public $flash = false;
    public $isflash = false;

    public function __construct()
    {
        parent::__construct();
        $this->bulk_send      = true;
        $this->has_key        = true;
        $this->validateNumber = esc_html__('91XXXXXXXXXX (Indian mobile numbers with country code 91).', 'wp-sms');
        $this->help           = esc_html__('Enter your Spring Edge API key and your approved sender ID. In India, the message text must match a DLT-approved template linked to your Spring Edge account. Other text is rejected with "Invalid Template Match".', 'wp-sms');
        $this->gatewayFields  = [
            'has_key' => [
                'id'   => 'gateway_key',
                'name' => esc_html__('API Key', 'wp-sms'),
                'desc' => esc_html__('Enter your Spring Edge API key.', 'wp-sms'),
            ],
            'from'    => [
                'id'   => 'gateway_sender_id',
                'name' => esc_html__('Approved Sender ID', 'wp-sms'),
                'desc' => esc_html__('Enter your approved sender ID (DLT header).', 'wp-sms'),
            ],
        ];
    }

    public function SendSMS()
    {
        /**
         * Modify sender number
         *
         * @param string $this ->from sender number.
         * @since 3.4
         *
         */
        $this->from = apply_filters('wp_sms_from', $this->from);

        /**
         * Modify Receiver number
         *
         * @param array $this ->to receiver number
         * @since 3.4
         *
         */
        $this->to = apply_filters('wp_sms_to', $this->to);

        /**
         * Modify text message
         *
         * @param string $this ->msg text message.
         * @since 3.4
         *
         */
        $this->msg = apply_filters('wp_sms_msg', $this->msg);

        try {
            if (!$this->has_key) {
                throw new Exception(esc_html__('The API Key for this gateway is not set.', 'wp-sms'));
            }

            $numbers = array_values(array_unique(array_filter(array_map([$this, 'formatNumber'], (array)$this->to))));

            if (empty($numbers)) {
                throw new Exception(esc_html__('There is no valid mobile number to send to.', 'wp-sms'));
            }

            $params = [
                'apikey'  => $this->has_key,
                'sender'  => $this->from,
                'message' => $this->msg,
                'format'  => 'json',
            ];

            if (!empty($this->options['send_unicode']) || $this->needsUnicode($this->msg)) {
                $params['unicode'] = '1';
            }

            $results = [];
            $errors  = [];

            // One request per number, so a rejected number does not stop the others.
            foreach ($numbers as $number) {
                try {
                    $results[] = $this->callApi('web/send', array_merge($params, ['to' => $number]), ['MessageIDs', 'groupID']);
                } catch (Exception $e) {
                    $errors[] = count($numbers) > 1 ? $number . ': ' . $e->getMessage() : $e->getMessage();
                }
            }

            if (empty($results)) {
                throw new Exception(implode(' | ', $errors));
            }

            $response = count($numbers) === 1 ? $results[0] : $results;

            // Some numbers were accepted and some rejected: keep the reasons in the log.
            if (!empty($errors)) {
                $response = (object)['sent' => $results, 'errors' => $errors];
            }

            // Log the result
            $this->log($this->from, $this->msg, $this->to, $response);

            /**
             * Run hook after send sms.
             *
             * @param string $response result output.
             * @since 2.4
             *
             */
            do_action('wp_sms_send', $response);

            return $response;

        } catch (Exception $e) {
            $this->log($this->from, $this->msg, $this->to, $e->getMessage(), 'error');

            return new WP_Error('send-sms', $e->getMessage());
        }
    }

    public function GetCredit()
    {
        try {
            if (!$this->has_key) {
                throw new Exception(esc_html__('The API Key for this gateway is not set.', 'wp-sms'));
            }

            $response = $this->callApi('status/credit', ['apikey' => $this->has_key, 'format' => 'json'], ['credits']);

            return $response->credits;

        } catch (Exception $e) {
            return new WP_Error('account-credit', $e->getMessage());
        }
    }

    /**
     * Call the Spring Edge API.
     *
     * Errors usually come with HTTP 200, e.g. {"error":"Invalid Template Match"}, so the body decides.
     *
     * @param string $path
     * @param array $body
     * @param array $expected A valid reply has at least one of these fields.
     *
     * @return object
     * @throws Exception
     */
    private function callApi($path, $body, $expected)
    {
        $response = $this->request('POST', "{$this->wsdl_link}/{$path}", [], ['body' => $body], false);

        if (is_object($response)) {
            if (!empty($response->error)) {
                throw new Exception(is_string($response->error) ? $response->error : wp_json_encode($response->error));
            }

            foreach ($expected as $field) {
                if (isset($response->{$field})) {
                    return $response;
                }
            }
        }

        throw new Exception(esc_html__('Unexpected response from Spring Edge.', 'wp-sms'));
    }

    /**
     * Spring Edge expects the country code without "+" or "00". Only a local Indian mobile number
     * (10 digits from 6 to 9, with or without a leading 0) gets 91.
     *
     * @param string $number
     *
     * @return string
     */
    private function formatNumber($number)
    {
        $number          = trim((string)$number);
        $isInternational = preg_match('/^(\+|00)/', $number);
        $digits          = preg_replace('/\D/', '', $number);

        if ($isInternational) {
            return ltrim($digits, '0');
        }

        return preg_match('/^0?([6-9]\d{9})$/', $digits, $match) ? '91' . $match[1] : $digits;
    }

    /**
     * Whether the text has characters outside the GSM 03.38 alphabet.
     *
     * @param string $message
     *
     * @return bool
     */
    private function needsUnicode($message)
    {
        return (bool)preg_match('/[^@£$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !"#¤%&\'()*+,\-.\/0-9:;<=>?¡A-ZÄÖÑÜ§¿a-zäöñüà^{}\\\\\[~\]|€\f]/u', (string)$message);
    }
}
