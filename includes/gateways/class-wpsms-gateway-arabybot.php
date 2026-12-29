<?php

namespace WP_SMS\Gateway;

use Exception;
use WP_Error;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * ArabyBot WhatsApp Gateway.
 *
 * Messages leave from the site owner's own WhatsApp number, as templates approved by Meta.
 *
 * @see https://arabybot.com/guides/whatsapp-send-api-reference?lang=en
 */
class arabybot extends \WP_SMS\Gateway
{
    /** @var string */
    private $endpoint = 'https://app.arabybot.com/api/v1/';

    public $tariff          = 'https://arabybot.com';
    public $unitrial        = false;
    public $unit;
    public $flash           = 'disable';
    public $isflash         = false;
    public $supportMedia    = false;
    public $supportIncoming = false;

    /** @var string Name of the authentication template that carries login codes. */
    public $code_template = '';

    /** @var string Name of the template that carries every other message. */
    public $message_template = '';

    /** @var string Language code of both templates. */
    public $template_language = '';

    public function __construct()
    {
        parent::__construct();

        $this->has_key        = true;
        $this->bulk_send      = true;
        $this->documentUrl    = 'https://arabybot.com/guides/whatsapp-send-api-reference?lang=en';
        $this->validateNumber = __('Use the country code, for example 966500000000 or 201000000000.', 'wp-sms');
        $this->help           = __('WhatsApp only delivers templates approved by Meta outside an open conversation, so create two templates in your ArabyBot dashboard: an authentication template for login codes, and a utility template with one variable for the other messages.', 'wp-sms');
        $this->gatewayFields  = [
            'has_key'           => [
                'id'   => 'gateway_key',
                'name' => __('API Key', 'wp-sms'),
                'type' => 'password',
                'desc' => __('Enter the send key from Developer tools in your ArabyBot dashboard. It starts with abk_.', 'wp-sms'),
            ],
            'code_template'     => [
                'id'   => 'gateway_arabybot_code_template',
                'name' => __('Login code template', 'wp-sms'),
                'desc' => __('Enter the name of your approved authentication template with the copy code button.', 'wp-sms'),
            ],
            'message_template'  => [
                'id'   => 'gateway_arabybot_message_template',
                'name' => __('Message template', 'wp-sms'),
                'desc' => __('Enter the name of your approved template with one variable. The whole message goes into that variable.', 'wp-sms'),
            ],
            'template_language' => [
                'id'   => 'gateway_arabybot_language',
                'name' => __('Template language', 'wp-sms'),
                'desc' => __('Enter the language code of both templates, for example ar or en. Leave it empty if each template has one language.', 'wp-sms'),
            ],
        ];
    }

    /**
     * Send the message as a WhatsApp template.
     *
     * @return array|WP_Error
     */
    public function SendSMS()
    {
        $this->from = apply_filters('wp_sms_from', $this->from);
        $this->to   = apply_filters('wp_sms_to', $this->to);
        $this->msg  = apply_filters('wp_sms_msg', $this->msg);

        try {
            if (empty($this->has_key)) {
                throw new Exception(__('ArabyBot API Key is required.', 'wp-sms'));
            }

            $recipients = array_values(array_filter(array_map(function ($recipient) {
                return preg_replace('/\D+/', '', (string) $recipient);
            }, (array) $this->to)));

            if (empty($recipients)) {
                throw new Exception(__('No valid recipient numbers were provided.', 'wp-sms'));
            }

            $template  = $this->buildTemplate();
            $responses = [];
            $failures  = [];

            foreach ($recipients as $recipient) {
                try {
                    $responses[] = $this->call('POST', 'messages/template', array_merge(['to' => $recipient], $template));
                } catch (Exception $e) {
                    $failures[$recipient] = $e->getMessage();
                }
            }

            // One wrong number must not hide the messages that did leave, nor stop the ones after it.
            if (!empty($failures)) {
                $this->log($this->from, $this->msg, array_map('strval', array_keys($failures)), implode(' | ', array_unique($failures)), 'error');
            }

            if (empty($responses)) {
                return new WP_Error('send-sms', implode(' | ', array_unique($failures)));
            }

            $sent = array_values(array_filter($recipients, function ($recipient) use ($failures) {
                return !isset($failures[$recipient]);
            }));

            $this->log($this->from, $this->msg, $sent, $responses);

            /**
             * Fires after WhatsApp messages are sent.
             *
             * @param array $responses ArabyBot API responses.
             */
            do_action('wp_sms_send', $responses);

            return $responses;
        } catch (Exception $e) {
            $this->log($this->from, $this->msg, $this->to, $e->getMessage(), 'error');

            return new WP_Error('send-sms', $e->getMessage());
        }
    }

    /**
     * ArabyBot bills monthly plans, so there is no balance to show: check the key and the connected number.
     *
     * @return int|WP_Error
     */
    public function GetCredit()
    {
        try {
            if (empty($this->has_key)) {
                throw new Exception(__('ArabyBot API Key is required.', 'wp-sms'));
            }

            $account = $this->call('GET', 'me');

            if (empty($account->numbers)) {
                throw new Exception(__('No WhatsApp number is connected to this ArabyBot account.', 'wp-sms'));
            }

            return 1;
        } catch (Exception $e) {
            return new WP_Error('account-credit', $e->getMessage());
        }
    }

    /**
     * Pick the template and its values: a login code goes alone, as Meta requires, anything else goes as one variable.
     *
     * @return array
     * @throws Exception
     */
    private function buildTemplate()
    {
        $code = $this->getLoginCode();

        if ($code !== '') {
            if (empty($this->code_template)) {
                throw new Exception(__('Enter the name of your login code template in the gateway settings.', 'wp-sms'));
            }

            $template = [
                'template'  => $this->code_template,
                'variables' => [$code],
                'buttons'   => [$code],
            ];
        } else {
            if (empty($this->message_template)) {
                throw new Exception(__('Enter the name of your message template in the gateway settings.', 'wp-sms'));
            }

            $template = [
                'template'  => $this->message_template,
                'variables' => [$this->toSingleLine($this->msg)],
            ];
        }

        if (!empty($this->template_language)) {
            $template['language'] = $this->template_language;
        }

        return $template;
    }

    /**
     * The code of a login or verification message, or an empty string for any other message.
     *
     * @return string
     */
    private function getLoginCode()
    {
        foreach (['code', 'otp'] as $key) {
            if (is_array($this->messageVariables) && !empty($this->messageVariables[$key]) && is_scalar($this->messageVariables[$key])) {
                $code = (string) $this->messageVariables[$key];

                // The code must really be in the text: the site owner may have written a message without it.
                if (strpos($this->msg, $code) !== false) {
                    return $code;
                }
            }
        }

        return '';
    }

    /**
     * WhatsApp refuses line breaks and long runs of spaces inside a template variable.
     *
     * @param string $message
     *
     * @return string
     */
    private function toSingleLine($message)
    {
        $lines = preg_split('/\s*[\r\n]+\s*/u', trim(wp_strip_all_tags((string) $message)));
        $line  = preg_replace('/\s{2,}/u', ' ', implode(' - ', array_filter((array) $lines, 'strlen')));

        return mb_substr($line, 0, 1024);
    }

    /**
     * Call the ArabyBot API.
     *
     * @param string $method
     * @param string $path
     * @param array|null $body
     *
     * @return object
     * @throws Exception
     */
    private function call($method, $path, $body = null)
    {
        $params = [
            'headers' => [
                'Authorization' => 'Bearer ' . $this->has_key,
                'Content-Type'  => 'application/json',
            ],
            'timeout' => 20,
        ];

        if ($body !== null) {
            $params['body'] = wp_json_encode($body);
        }

        $response = $this->request($method, $this->endpoint . $path, [], $params, false);

        if (!is_object($response) || empty($response->success)) {
            throw new Exception($this->getErrorMessage($response));
        }

        return $response;
    }

    /**
     * The API answers in Arabic and in English: show the one that matches the site.
     *
     * @param mixed $response
     *
     * @return string
     */
    private function getErrorMessage($response)
    {
        $fields = strpos(get_locale(), 'ar') === 0 ? ['message', 'message_en'] : ['message_en', 'message'];

        foreach ($fields as $field) {
            if (is_object($response) && !empty($response->{$field}) && is_string($response->{$field})) {
                return $response->{$field};
            }
        }

        return __('ArabyBot returned an unexpected response.', 'wp-sms');
    }
}
