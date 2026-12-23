<?php

namespace Paynet\Pay;

class PaynetApi
{
    protected $url = 'paynet/api/v2/';
    protected $live_url = '';
    protected $sandbox_url = '';
    protected $login = '';
    protected $password = '';
    protected $endpoint = '';
    protected $integration_method = ''; // direct & form
    protected $type = ''; // live & sandbox
    protected int $timeout = 60; // seconds for the whole request

    public function __construct($login, $password, $endpoint, $integration_method, $type) {
        $this->login = $login;
        $this->password = $password;
        $this->endpoint = $endpoint;
        $this->integration_method = $integration_method;
        $this->type = $type;
    }

    /**
     * Limits the time of the following requests (seconds, at least 1, at most 60).
     */
    public function setTimeout($seconds)
    {
        $this->timeout = max(1, min(60, (int)$seconds));

        return $this;
    }

    public function saleDirect($data, $integration_method, $type, $action_url, $endpoint)
    {
        return $this->execute('sale/' . $endpoint, $data, 'POST', $integration_method, $type, $action_url);
    }

    public function return($data, $integration_method, $type, $action_url, $endpoint)
    {
        return $this->execute('return/' . $endpoint, $data, 'POST', $integration_method, $type, $action_url);
    }

    public function status($data, $integration_method, $type, $action_url, $endpoint)
    {
        return $this->execute('status/' . $endpoint, $data, 'POST', $integration_method, $type, $action_url);
    }

    public function saleForm($data, $integration_method, $type, $action_url, $endpoint)
    {
        return $this->execute('sale-form/' . $endpoint, $data, 'POST', $integration_method, $type, $action_url);
    }

    protected function execute($action, $data, $method, $integration_method, $type, $action_url) {
        return $this->curlRequestHandler($action, $data, $method, $integration_method, $type, $action_url);
    }

    protected function curlRequestHandler($action, $data, $method, $integration_method, $type, $action_url)
    {
        // Card data and signatures go only to an https gateway address
        if (strtolower((string)parse_url((string)$action_url, PHP_URL_SCHEME)) !== 'https') {
            throw new PaynetEasyException('The gateway URL must be an https address', ['request_sent' => false]);
        }
        $action_url = rtrim((string)$action_url, '/').'/';

        $curl = curl_init($action_url.$this->url.$action);

        curl_setopt_array($curl, array
        (
            CURLOPT_HEADER         => false,
            CURLOPT_USERAGENT      => 'Payneteasy-Client/1.0',
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            // A request without an answer must not hang until the PHP time limit
            CURLOPT_CONNECTTIMEOUT => min(10, $this->timeout),
            CURLOPT_TIMEOUT        => $this->timeout,
        ));

        // Only https, also after a redirect
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            curl_setopt($curl, CURLOPT_PROTOCOLS_STR, 'https');
            curl_setopt($curl, CURLOPT_REDIR_PROTOCOLS_STR, 'https');
        } else {
            curl_setopt($curl, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);
            curl_setopt($curl, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTPS);
        }

        curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($data));

        $response = curl_exec($curl);

        // Did the request leave? Then the gateway may have processed it even without an answer.
        // Over https the request goes out only after the TLS handshake: bytes of a proxy CONNECT
        // or of a failed handshake are counted in the request size but carry no request.
        $isHttps = strtolower((string)parse_url((string)$action_url, PHP_URL_SCHEME)) === 'https';
        $sent = $isHttps
            ? curl_getinfo($curl, CURLINFO_APPCONNECT_TIME) > 0
            : curl_getinfo($curl, CURLINFO_REQUEST_SIZE) > 0;

        if(curl_errno($curl))
        {
            $error_message  = 'Error occurred: ' . curl_error($curl);
            $error_code     = curl_errno($curl);
        }
        elseif(curl_getinfo($curl, CURLINFO_HTTP_CODE) != 200)
        {
            $error_code     = curl_getinfo($curl, CURLINFO_HTTP_CODE);
            $error_message  = "Error occurred. HTTP code: '{$error_code}'";
            // A 4xx answer is a refusal of the gateway; other codes leave the result open
            $sent = !($error_code >= 400 && $error_code < 500);
        }

        // curl_close() does nothing since PHP 8.0 and is deprecated in PHP 8.5
        if (PHP_VERSION_ID < 80000) {
            curl_close($curl);
        }

        if (!empty($error_message))
        {
            throw new PaynetEasyException($error_message, ['request_sent' => $sent], (int)$error_code);
        }

        if(empty($response))
        {
            throw new PaynetEasyException('Host response is empty', ['request_sent' => true]);
        }

        $responseFields = array();

        parse_str($response, $responseFields);

        // The gateway separates fields with "\n&", so every value ends with a line break
        return array_map(function ($value) {
            return is_string($value) ? trim($value) : $value;
        }, $responseFields);

    }

    protected function parseHeadersToArray($rawHeaders)
    {
        $lines = explode("\r\n", $rawHeaders);
        $headers = [];
        foreach($lines as $line) {
            if (strpos($line, ':') === false ){
                continue;
            }
            list($key, $value) = explode(': ', $line);
            $headers[$key] = $value;
        }
        return $headers;
    }

    protected function encode($data)
    {
        if (is_string($data)) {
            return $data;
        }
        $result = json_encode($data);
        $error = json_last_error();
        if ($error != JSON_ERROR_NONE) {
            throw new \Exception('JSON Error: ' . json_last_error_msg());
        }
        return $result;
    }

    public static function prepareOrderId($orderId, $forUrl = false)
    {
        $orderId = str_replace(['/','#','?','|',' '], ['-'], $orderId);
        if ($forUrl) {
            $orderId = urlencode($orderId);
        }
        return $orderId;
    }
}