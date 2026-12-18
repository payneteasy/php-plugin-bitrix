<?php

namespace Paynet\Pay;

use Bitrix\Main\ArgumentNullException;
use Exception;

class PaynetHandler
{
    /**
     * Final statuses of a payment attempt that is not paid
     */
    const FINAL_DECLINED = ['declined', 'filtered', 'error'];

    /**
     * Status of a direct sale without an answer from the gateway: it may have been
     * made. Its attempt is kept with the gateway id 0, and no new sale is sent.
     */
    const STATUS_UNKNOWN = 'unknown';

    // Requests that may ask the gateway, per client address and window (seconds)
    const REQUEST_LIMIT = 60;
    const REQUEST_WINDOW = 600;

    /**
     * How long a "result unknown" marker blocks a new payment (minutes)
     */
    const UNKNOWN_MINUTES = 30;

    const UNKNOWN_RESULT_TEXT = 'Результат оплаты пока неизвестен. Не оплачивайте заказ повторно: обратитесь в магазин, он проверит платёж.';

    private static $logger;

    /**
     * Site host from Bitrix settings (site "Server URL", then main module "server_name").
     * Never taken from the request Host header, which the client controls.
     */
    public static function getSiteHost($siteId = null)
    {
        $host = '';
        if ($siteId === null && defined('SITE_ID')) {
            $siteId = SITE_ID;
        }
        if ($siteId) {
            $site = \Bitrix\Main\SiteTable::getList([
                'filter' => ['=LID' => $siteId],
                'select' => ['SERVER_NAME'],
            ])->fetch();
            $host = $site ? (string)$site['SERVER_NAME'] : '';
        }
        if ($host === '') {
            $host = (string)\Bitrix\Main\Config\Option::get('main', 'server_name', '');
        }
        if ($host === '') {
            throw new \Bitrix\Main\SystemException('PaynetEasy: set the site server URL in the Bitrix site settings');
        }
        return preg_replace('~^https?://~i', '', rtrim($host, '/'));
    }

    /**
     * Scheme of the shop URLs. Behind a TLS proxy the web server itself gets
     * plain http, so the proxy headers are checked too (they can only turn
     * the scheme to https).
     */
    public static function getSiteScheme()
    {
        $https = strtolower((string)($_SERVER['HTTPS'] ?? ''));
        if (($https !== '' && $https !== 'off')
            || (string)($_SERVER['SERVER_PORT'] ?? '') === '443'
            || strtolower(trim(explode(',', (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0])) === 'https'
            || strtolower((string)($_SERVER['HTTP_X_FORWARDED_SSL'] ?? '')) === 'on'
            || strtolower((string)($_SERVER['REQUEST_SCHEME'] ?? '')) === 'https') {
            return 'https';
        }

        return 'http';
    }


    public function getPaynetPaymentResponse(
        $order,
        $params,
        $orderId,
        $payment = null
    ) {
        self::$logger = PaynetEasyLogger::getInstance();

        $propertyCollection = $order->getPropertyCollection();
        $orderCreate = $order->getDateInsert()->getTimestamp();
        // Charge this payment of the order (an order may be paid in several payments)
        $amount = number_format((float)($payment ? $payment->getSum() : $order->getPrice()), 2, '.', '');
        $saleCurrency = ($payment && $payment->getField('CURRENCY')) ? $payment->getField('CURRENCY') : $order->getCurrency();

        $email = '';
        if ($propEmail = $propertyCollection->getUserEmail()) {
            $email = $propEmail->getValue();
        } else {
            foreach ($propertyCollection as $orderProperty) {
                if ($orderProperty->getField('CODE') == 'EMAIL') {
                    $email = $orderProperty->getValue();
                    break;
                }
            }
        }
        $phone = '';
        if ($propPhone = $propertyCollection->getPhone()) {
            $phone = $propPhone->getValue();
        } else {
            foreach ($propertyCollection as $orderProperty) {
                if ($orderProperty->getField('CODE') == 'PHONE') {
                    $phone = $orderProperty->getValue();
                    break;
                }
            }
        }

        $address = '';
        if ($propAddress = $propertyCollection->getAddress()) {
            $address = $propAddress->getValue();
        } else {
            foreach ($propertyCollection as $orderProperty) {
                if ($orderProperty->getField('CODE') == 'ADDRESS') {
                    $address = $orderProperty->getValue();
                    break;
                }
            }
        }

        // A payer type may have no zip (or city, country) property at all
        $zip = '';
        if ($propZip = $propertyCollection->getDeliveryLocationZip()) {
            $zip = $propZip->getValue();
        } else {
            foreach ($propertyCollection as $orderProperty) {
                if ($orderProperty->getField('CODE') == 'ZIP') {
                    $zip = $orderProperty->getValue();
                    break;
                }
            }
        }

        $city = '';
        $country = 'US';
        foreach (($order->getPropertyCollection()->getArray()['properties'] ?? []) as $property) {
            $propertyName = $property['NAME'] ?? '';
            $propertyValue = is_array($property['VALUE'] ?? null) ? ($property['VALUE'][0] ?? '') : ($property['VALUE'] ?? '');
            if (!is_scalar($propertyValue) || (string)$propertyValue === '') {
                continue;
            }
            if ($propertyName == 'City' || $propertyName == 'Город') {
                $city = $propertyValue;
            }
            if ($propertyName == 'Country' || $propertyName == 'Страна') {
                $country = $propertyValue;
            }
        }

        global $USER;

        $submittedCard                = self::getSubmittedCard();
        $payneteasy_card_number       = $submittedCard['credit_card_number']??'';
        $payneteasy_card_expiry_month = $submittedCard['expire_month']??'';
        $payneteasy_card_expiry_year  = $submittedCard['expire_year']??'';
        $payneteasy_card_name         = $submittedCard['card_printed_name']??'';
        $payneteasy_card_cvv          = $submittedCard['cvv2']??'';
        unset($submittedCard);

        $card_data = [
            'credit_card_number' => $payneteasy_card_number??'',
            'card_printed_name' => $payneteasy_card_name??'',
            'expire_month' => $payneteasy_card_expiry_month??'',
            'expire_year' => $payneteasy_card_expiry_year??'',
            'cvv2' => $payneteasy_card_cvv??'',
        ];

        // The server callback goes to the result handler. The customer returns through
        // a small script that keeps the session cookie (see payneteasy_return.php);
        // the result handler then checks the payment status and shows the order page.
        // An order may have several payments: the URLs name the one being paid.
        $paymentId = ($payment && (int)$payment->getId() > 0) ? (int)$payment->getId() : 0;
        $paymentQuery = $paymentId > 0 ? '&PAYNET_PAYMENT='.$paymentId : '';
        $callbackUrl = '/bitrix/tools/sale_ps_result.php?ORDER_ID='.(int)$orderId.$paymentQuery;
        $returnUrl = self::ensureReturnScript()
            ? '/bitrix/tools/payneteasy_return.php?ORDER_ID='.(int)$orderId.$paymentQuery
            : $callbackUrl;
        // The gateway signs the customer return like its notification: only this flag tells
        // the notification apart (added after the return address is taken, so the customer
        // return never carries it)
        $callbackUrl .= '&PAYNET_CALLBACK=1';
        $successUrl = $returnUrl;
        $failUrl = $returnUrl;

        $protocol = self::getSiteScheme();
        $host = self::getSiteHost($order->getSiteId());

        $returnUrl = "{$protocol}://{$host}{$returnUrl}";
        $callbackUrl = "{$protocol}://{$host}{$callbackUrl}";
        $successUrl = "{$protocol}://{$host}{$successUrl}";
        $failUrl = "{$protocol}://{$host}{$failUrl}";

        $data = [
            'client_orderid' => (string)$orderId,
            'order_desc' => 'Order # ' . $orderId,
            'amount' => $amount,
            'currency' => $saleCurrency,
            'address1' => is_scalar($address) ? (string)$address : '',
            'city' => (string)$city,
            'zip_code' => is_scalar($zip) ? (string)$zip : '',
            'country' => (string)$country,
            'phone'      => is_scalar($phone) ? (string)$phone : '',
            'email'      => is_scalar($email) ? (string)$email : '',
            'ipaddress' => $_SERVER['REMOTE_ADDR'],
            'cvv2' => $card_data['cvv2'],
            'credit_card_number' => $card_data['credit_card_number'],
            'card_printed_name' => $card_data['card_printed_name'],
            'expire_month' => $card_data['expire_month'],
            'expire_year' => $card_data['expire_year'],
            'first_name' => $USER->GetFirstName(),
            'last_name'  => $USER->GetLastName(),
            'redirect_success_url' => $successUrl,
            'redirect_fail_url' => $failUrl,
            'redirect_url' => $returnUrl,
            'server_callback_url' => $callbackUrl
        ];
        $data['control'] = $this->signPaymentRequest($data, $params['PAYNET_ENDPOINT_ID'], $params['PAYNET_CONTROL_KEY']);
        $sandbox = false;
        if ($params['PAYNET_SANDBOX'] === 'Y')
            $sandbox = true;

        $markerId = 0;
        $saleCalled = false;

        try {
            $paynetRequest = new PaynetApi(
                $params['PAYNET_LOGIN'],
                $params['PAYNET_CONTROL_KEY'],
                $params['PAYNET_ENDPOINT_ID'],
                $params['PAYNET_PAYMENT_METHOD'],
                $sandbox
            );

            self::$logger->debug(
                __FUNCTION__ . ' > getOrderLink - INPUT: ', [
                'arguments' => [
                    'order_id' => $orderId,
                    'amount' => $amount,
                    'return_url' => $returnUrl,
                    'data' => self::maskCardData($data),
                ]
            ]);

            $actionUrl = $params['PAYNET_LIVE_URL'];
            if ($sandbox)
                $actionUrl = $params['PAYNET_SANDBOX_URL'];

            if ($params['PAYNET_PAYMENT_METHOD'] == 'form') {
                $response = $paynetRequest->saleForm(
                    $data,
                    $params['PAYNET_PAYMENT_METHOD'],
                    $sandbox,
                    $actionUrl,
                    $params['PAYNET_ENDPOINT_ID']
                );
            } elseif ($params['PAYNET_PAYMENT_METHOD'] == 'direct') {
                self::$logger->debug(
                    __FUNCTION__ . ' > direct ', [
                    'arguments' => [
                        'params' => array_diff_key($params, ['PAYNET_CONTROL_KEY' => true]),
                        'data' => self::maskCardData($data),
                        'sandbox' => $sandbox,
                        'actionUrl' => $actionUrl,
                    ]
                ]);
                // The attempt is recorded right before the request leaves: a process that dies
                // while waiting for the answer still leaves the "result unknown" marker
                $markerId = self::insertSaleMarker($orderId, $payment);
                $saleCalled = true;
                $response = $paynetRequest->saleDirect(
                    $data,
                    $params['PAYNET_PAYMENT_METHOD'],
                    $sandbox,
                    $actionUrl,
                    $params['PAYNET_ENDPOINT_ID']
                );
                self::$logger->debug(
                    __FUNCTION__ . ' > direct ', [
                    'arguments' => [
                        'response' => $response,
                    ]
                ]);
            }


        } catch (\Throwable $e) {
            // Handle exception and log error
            $context = [
                'file_exception' => $e->getFile(),
                'line_exception' => $e->getLine(),
            ];
            if (method_exists($e, 'getContext')) $context = array_merge($e->getContext(), $context);

            self::$logger->error(sprintf(
                __FUNCTION__ . ' > PaynetEasy exception : %s; Order id: %s;',
                $e->getMessage(),
                $orderId ?: ''
            ), $context);

            // A direct sale that left without an answer: the card may have been charged. The
            // attempt stays without a gateway id, so no new sale is sent for this payment
            // until a signed gateway notification brings the id or the marker expires.
            // A request that did not leave (address, DNS, connection, TLS, gateway refusal)
            // leaves no marker: the customer can pay again.
            if (!empty($markerId)) {
                // Only a transport exception that says the request left keeps the marker
                // (the sale call itself may have returned and a later step failed: then it left)
                $requestSent = $e instanceof PaynetEasyException
                    ? ($e->getContext()['request_sent'] ?? true) !== false
                    : $saleCalled;
                if ($requestSent) {
                    throw new Exception(self::UNKNOWN_RESULT_TEXT);
                }
                self::removeSaleMarker($markerId);
            }

            throw new Exception("Запрос не достиг адресата. Повторите попытку позднее.");
        }

        self::$logger->debug(
            __FUNCTION__ . ' > getOrderLink - OUTPUT: ', [
            'response' => $response
        ]);

        if (isset($response['paynet-order-id']))
        $paynet_order_id = $response['paynet-order-id'];
        if (isset($response['merchant-order-id']))
        $merchant_order_id = $response['merchant-order-id'];

        if (isset($paynet_order_id) && !isset($merchant_order_id) && ctype_digit((string)$paynet_order_id)) {
            // The gateway answered with its id: the order is ours
            $merchant_order_id = (string)(int)$orderId;
        }

        if (!empty($markerId) && !(isset($paynet_order_id, $merchant_order_id)
            && ctype_digit((string)$paynet_order_id) && ctype_digit((string)$merchant_order_id))) {
            if (in_array(trim((string)($response['type'] ?? '')), ['error', 'validation-error'], true)) {
                // The gateway refused the sale: nothing was charged
                self::removeSaleMarker($markerId);
            } else {
                // An answer without a payment id: the sale may have been made
                throw new Exception(self::UNKNOWN_RESULT_TEXT);
            }
        }

        if (isset($paynet_order_id, $merchant_order_id) && ctype_digit((string)$paynet_order_id) && ctype_digit((string)$merchant_order_id)) {
            // Gateway ids may exceed the 32-bit range: keep them as digit strings
            $paynet_order_id = (string)$paynet_order_id;
            $merchant_order_id = (int)$merchant_order_id;
            self::ensurePaymentsTable();
            $connection = \Bitrix\Main\Application::getConnection();
            // One row per payment attempt: the status is taken from the latest one
            $redirect = isset($response['redirect-url']) ? $connection->getSqlHelper()->forSql(substr(trim((string)$response['redirect-url']), 0, 1024)) : '';
            $attemptPaymentId = $paymentId > 0 ? $paymentId : 'NULL';
            $sql = "INSERT INTO `payneteasy_payments` (`paynet_order_id`, `merchant_order_id`, `payment_id`, `redirect_url`) VALUES ($paynet_order_id, $merchant_order_id, $attemptPaymentId, '$redirect')";
            if (!empty($markerId)) {
                // The marker of this sale gets the gateway id
                $connection->query("UPDATE `payneteasy_payments` SET `paynet_order_id`=$paynet_order_id, `redirect_url`='$redirect', `final_status`=NULL WHERE `id`=".(int)$markerId." AND `paynet_order_id`=0");
                if ($connection->getAffectedRowsCount() > 0) {
                    $sql = '';
                }
                // else: a gateway notification gave the marker an id meanwhile, this sale gets its own row
            }
            if ($sql === '') {
                return $response;
            }

//            $sql = "INSERT INTO payneteasy_payments (paynet_order_id, merchant_order_id)
//SELECT * FROM (SELECT $paynet_order_id, $merchant_order_id) AS tmp
//WHERE NOT EXISTS (
//                SELECT merchant_order_id FROM payneteasy_payments WHERE merchant_order_id = $merchant_order_id
//) LIMIT 1";

            $connection->query($sql);
        }

        return $response;
    }


    /**
     * Status of the order's payment at the gateway.
     *
     * @param array $params Payment system settings
     * @param int $orderId Order id
     * @param int|null $paymentId Bitrix payment id: only its attempts are checked
     * @param bool $legacyRows Whether attempts stored without a payment id may be used
     */
    public static function getOrderInfo(
        $params,
        $orderId,
        $paymentId = null,
        $legacyRows = true
    )
    {
        self::$logger = PaynetEasyLogger::getInstance();

        $response = [];
        if (!ctype_digit((string)$orderId) || (int)$orderId <= 0) {
            return $response;
        }
        $orderId = (int)$orderId;

        $sandbox = false;
        if ($params['PAYNET_SANDBOX'] === 'Y')
            $sandbox = true;

        try {
            $paynetRequest = new PaynetApi(
                $params['PAYNET_LOGIN'],
                $params['PAYNET_CONTROL_KEY'],
                $params['PAYNET_ENDPOINT_ID'],
                $params['PAYNET_PAYMENT_METHOD'],
                $sandbox
            );

            // A customer may start several payment attempts (a declined card, another tab):
            // check all of them, an approved attempt wins, then a processing one
            self::ensurePaymentsTable();
            $connection = \Bitrix\Main\Application::getConnection();
            $sql = 'SELECT `id`, `paynet_order_id`, `final_status`, `payment_id`, UNIX_TIMESTAMP(`created_at`) AS `created_ts`, (`created_at` < (NOW() - INTERVAL '.(int)self::UNKNOWN_MINUTES.' MINUTE)) AS `expired` FROM `payneteasy_payments` WHERE '.self::getAttemptsCondition($orderId, $paymentId, $legacyRows).' ORDER BY `id` DESC LIMIT 20';
            $result = $connection->query($sql);

            $actionUrl = $params['PAYNET_LIVE_URL'];
            if ($sandbox)
                $actionUrl = $params['PAYNET_SANDBOX_URL'];

            $PaynetHandler = new PaynetHandler;
            $latest = null;
            $processing = null;
            $unknown = false;

            while ($row = $result->fetch()) {
                // A direct sale without an answer: there is no gateway id to ask about
                if ((string)$row['paynet_order_id'] === '0') {
                    if (trim((string)($row['final_status'] ?? '')) === 'expired') {
                        continue;
                    }
                    // The gateway is asked for the sale by the order number: a sale found there
                    // takes the mark and is checked below like any other attempt
                    $found = self::lookupLostSale($params, $orderId, $row, $paynetRequest, $sandbox, $actionUrl);
                    $justAttached = false;
                    if ($found !== null && $found !== 'none') {
                        $row['paynet_order_id'] = $found;
                        $justAttached = true;
                    } elseif (empty($row['expired'])) {
                        $unknown = true;
                        continue;
                    } else {
                        // No sale in the gateway, or (no usable answer) no gateway notification
                        // brought the id in time: the order can be paid again, the merchant checks
                        // the gateway account for a payment of this attempt
                        $connection->query('UPDATE `payneteasy_payments` SET `final_status`=\'expired\' WHERE `id`='.(int)$row['id'].' AND `paynet_order_id`=0 AND (`final_status` IS NULL OR `final_status`<>\'expired\')');
                        if ($connection->getAffectedRowsCount() < 1) {
                            // Another request expired it first or a notification brought the id
                            continue;
                        }
                        self::$logger->error("Order {$orderId}: the result of a direct sale stayed unknown for ".self::UNKNOWN_MINUTES.' minutes, the order can be paid again');
                        self::notifyMerchant(
                            $orderId,
                            $row['payment_id'] ?? null,
                            $found === 'none'
                                ? 'PaynetEasy: a card payment request of this order got no answer, and the gateway has no payment of it. The order can be paid again.'
                                : 'PaynetEasy: the result of a card payment attempt stayed unknown, the order can be paid again.'
                                    .' Check the PaynetEasy back office for a payment of this order before shipping it.',
                            'PAYNET_RESULT_UNKNOWN'
                        );
                        continue;
                    }
                }

                // An attempt the gateway has already declined does not change any more:
                // its stored status is used, the gateway is not asked again
                $finalStatus = trim((string)($row['final_status'] ?? ''));
                if (in_array($finalStatus, self::FINAL_DECLINED, true)) {
                    if ($latest === null) {
                        $latest = [
                            'type' => 'status-response',
                            'status' => $finalStatus,
                            'paynet-order-id' => (string)$row['paynet_order_id'],
                            'merchant-order-id' => (string)$orderId,
                        ];
                    }
                    continue;
                }

                $data = [
                    'login' => $params['PAYNET_LOGIN'],
                    'client_orderid' => (string)$orderId,
                    'orderid' => $row['paynet_order_id'],
                ];
                $data['control'] = $PaynetHandler->signStatusRequest($data, $params['PAYNET_LOGIN'], $params['PAYNET_CONTROL_KEY']);

                $attempt = $paynetRequest->status(
                    $data,
                    $params['PAYNET_PAYMENT_METHOD'],
                    $sandbox,
                    $actionUrl,
                    $params['PAYNET_ENDPOINT_ID']
                );

                self::$logger->debug(
                    __FUNCTION__ . ' > getOrderInfo - OUTPUT: ', [
                    'order_id' => $orderId,
                    'paynet_order_id' => $row['paynet_order_id'],
                    'response' => $attempt
                ]);

                $attemptStatus = trim((string)($attempt['status'] ?? ''));

                // A sale found by the order number a moment ago stays unknown until its own status
                // is clear: an unclear answer must not allow a second sale
                if (!empty($justAttached) && !in_array($attemptStatus, array_merge(['approved', 'refunded', 'processing'], self::FINAL_DECLINED), true)) {
                    $justAttached = false;
                    $unknown = true;
                    continue;
                }
                $justAttached = false;

                // The gateway status must belong to this order before it is used:
                // the merchant order id returned by the gateway is compared with the Bitrix order id
                $merchantOrderId = null;
                foreach (['merchant-order-id', 'client-orderid'] as $field) {
                    if (isset($attempt[$field]) && trim((string)$attempt[$field]) !== '') {
                        $merchantOrderId = trim((string)$attempt[$field]);
                        break;
                    }
                }
                if ($merchantOrderId !== null && $merchantOrderId !== (string)$orderId) {
                    self::$logger->error(__FUNCTION__ . ' > gateway order does not match the order, attempt ignored', [
                        'order_id' => $orderId,
                        'paynet_order_id' => $row['paynet_order_id'],
                    ]);
                    continue;
                }
                // A paid status without a matching merchant order id is not trusted
                if ($merchantOrderId === null && ($attemptStatus === 'approved' || $attemptStatus === 'refunded')) {
                    self::$logger->error(__FUNCTION__ . ' > paid status without merchant order id, attempt ignored', [
                        'order_id' => $orderId,
                        'paynet_order_id' => $row['paynet_order_id'],
                    ]);
                    continue;
                }

                // Only a declined sale: a declined refund leaves the sale paid
                if (in_array($attemptStatus, self::FINAL_DECLINED, true)
                    && trim((string)($attempt['type'] ?? '')) === 'status-response'
                    && in_array(strtolower(trim((string)($attempt['transaction-type'] ?? ''))), ['', 'sale'], true)
                    && $merchantOrderId !== null) {
                    $connection->query(
                        'UPDATE `payneteasy_payments` SET `final_status`=\''.$connection->getSqlHelper()->forSql($attemptStatus)
                        .'\' WHERE `id`='.(int)$row['id']
                    );
                }

                if ($attemptStatus === 'approved' || $attemptStatus === 'refunded') {
                    $response = $attempt;
                    $latest = null;
                    $processing = null;
                    break;
                }
                if ($attemptStatus === 'processing' && $processing === null) {
                    $processing = $attempt;
                }
                if ($latest === null) {
                    $latest = $attempt;
                }
            }

            if ($processing !== null) {
                $response = $processing;
            } elseif ($unknown && empty($response)) {
                $response = ['status' => self::STATUS_UNKNOWN];
            } elseif ($latest !== null) {
                $response = $latest;
            }

        } catch (\Exception | PaynetEasyException $e) {
            // Handle exception and log error
            $context = [
                'file_exception' => $e->getFile(),
                'line_exception' => $e->getLine(),
            ];
            if (method_exists($e, 'getContext')) $context = array_merge($e->getContext(), $context);

            self::$logger->error(sprintf(
                __FUNCTION__ . ' > PaynetEasy exception : %s; Order id: %s;',
                $e->getMessage(),
                $orderId ?: ''
            ), $context);

            throw new Exception("Запрос не достиг адресата. Повторите попытку позднее.");
        }

        return $response;
    }


    /**
     * Sends a refund of the approved sale and waits briefly for its result.
     *
     * The returned array has 'error-code' when the refund failed, otherwise
     * 'refund-state': 'approved' (the gateway confirmed the reversal) or
     * 'processing' (the request is accepted, the result is not known yet).
     */
    public static function setPaymentRefund($params, $orderId, $amount = null, $currency = null, $paymentId = null)
    {
        self::$logger = PaynetEasyLogger::getInstance();

        if (!ctype_digit((string)$orderId) || (int)$orderId <= 0) {
            return ['error-code' => 1, 'error-message' => 'Invalid order id'];
        }
        $orderId = (int)$orderId;

        $sandbox = false;
        if ($params['PAYNET_SANDBOX'] === 'Y')
            $sandbox = true;

        try {

            self::$logger->debug(
                __FUNCTION__ . ' > setRefunds - INPUT: ', [
                'arguments' => [
                    'order_id' => $orderId
                ]
            ]);

            self::ensurePaymentsTable();
            // Refund the approved attempt (the latest one may be a later unpaid form)
            $approved = self::getOrderInfo($params, $orderId, $paymentId);
            $sql = 'SELECT `paynet_order_id` FROM `payneteasy_payments` WHERE '.self::getAttemptsCondition($orderId, $paymentId)
                .(isset($approved['paynet-order-id']) && ctype_digit(trim((string)$approved['paynet-order-id'])) ? ' AND paynet_order_id='.trim((string)$approved['paynet-order-id']) : '')
                .' ORDER BY `id` DESC LIMIT 1';
            $result = \Bitrix\Main\Application::getConnection()->query($sql);
            $paynet_order_id = $result->fetch();

            if (empty($paynet_order_id['paynet_order_id'])) {
                return ['error-code' => 1, 'error-message' => 'PaynetEasy payment not found'];
            }

            // Refund the given sum, by default the whole approved sale
            if ($amount === null || $currency === null) {
                $amount = $approved['amount'] ?? null;
                $currency = $approved['currency'] ?? null;
            }
            if (!is_numeric($amount) || (float)$amount <= 0 || !preg_match('/^[A-Z]{3}$/', strtoupper(trim((string)$currency)))) {
                return ['error-code' => 1, 'error-message' => 'Refund amount or currency is missing'];
            }

            $data = [
                'login' => $params['PAYNET_LOGIN'],
                'client_orderid' => (string)$orderId,
                'orderid' => (string)$paynet_order_id['paynet_order_id'],
                'amount' => number_format((float)$amount, 2, '.', ''),
                'currency' => strtoupper(trim((string)$currency)),
                'comment' => 'Refund'
            ];

            $PaynetHandler = new PaynetHandler();

            $data['control'] = $PaynetHandler->signReturnRequest($data, $params['PAYNET_LOGIN'], $params['PAYNET_CONTROL_KEY']);

            $actionUrl = $params['PAYNET_LIVE_URL'];
            if ($sandbox)
                $actionUrl = $params['PAYNET_SANDBOX_URL'];

            $paynetRequest = new PaynetApi(
                $params['PAYNET_LOGIN'],
                $params['PAYNET_CONTROL_KEY'],
                $params['PAYNET_ENDPOINT_ID'],
                $params['PAYNET_PAYMENT_METHOD'],
                $sandbox
            );

            // A refund sent earlier is still being processed: another request
            // would be another refund, only its result is asked for.
            $pending = trim((string)($approved['status'] ?? '')) === 'processing'
                && strtolower(trim((string)($approved['transaction-type'] ?? ''))) === 'reversal';

            if ($pending) {
                $refund = ['type' => 'async-response', 'paynet-order-id' => (string)$paynet_order_id['paynet_order_id']];
                self::$logger->error("Order {$orderId}: a refund is already being processed, not sent again");
            } else {
                $refund = $paynetRequest->return(
                    $data,
                    $params['PAYNET_PAYMENT_METHOD'],
                    $sandbox,
                    $actionUrl,
                    $params['PAYNET_ENDPOINT_ID']
                );

                // Logging output
                self::$logger->debug(
                    __FUNCTION__ . ' > setRefunds - OUTPUT: ', [
                    'response' => $refund
                ]);

                if (in_array(trim((string)($refund['type'] ?? '')), ['error', 'validation-error'], true) || trim((string)($refund['status'] ?? '')) === 'error') {
                    return ['error-code' => $refund['error-code'] ?? 1, 'error-message' => trim((string)($refund['error-message'] ?? 'Refund refused'))];
                }
            }

            // The refund is processed asynchronously: wait briefly for the final
            // answer. Only an approved reversal is a completed refund.
            $refund['refund-state'] = 'processing';
            for ($i = 0; $i < 5; $i++) {
                $statusData = [
                    'login' => $params['PAYNET_LOGIN'],
                    'client_orderid' => (string)$orderId,
                    'orderid' => (string)$paynet_order_id['paynet_order_id'],
                ];
                $statusData['control'] = $PaynetHandler->signStatusRequest($statusData, $params['PAYNET_LOGIN'], $params['PAYNET_CONTROL_KEY']);
                try {
                    $state = $paynetRequest->status($statusData, $params['PAYNET_PAYMENT_METHOD'], $sandbox, $actionUrl, $params['PAYNET_ENDPOINT_ID']);
                } catch (\Exception $e) {
                    // The request is already accepted: a failed status query leaves the result unknown
                    self::$logger->error("Order {$orderId}: refund status query failed: " . $e->getMessage());
                    $state = [];
                }
                $final = trim((string)($state['status'] ?? ''));
                if (in_array($final, ['declined', 'error', 'filtered'], true)) {
                    return ['error-code' => $state['error-code'] ?? 1, 'error-message' => trim((string)($state['error-message'] ?? '')) ?: 'Refund declined'];
                }
                if ($final === 'approved' && strtolower(trim((string)($state['transaction-type'] ?? ''))) === 'reversal') {
                    $refund['refund-state'] = 'approved';
                    break;
                }
                sleep(1);
            }

        } catch (\Exception | PaynetEasyException $e) {
            // Handle exception and log error
            $context = [
                'file_exception' => $e->getFile(),
                'line_exception' => $e->getLine(),
            ];
            if (method_exists($e, 'getContext')) $context = array_merge($e->getContext(), $context);

            self::$logger->error(sprintf(
                __FUNCTION__ . ' > PaynetEasy exception : %s; Order id: %s;',
                $e->getMessage(),
                $orderId ?: ''
            ), $context);

            throw $e;
        }

        return $refund;
    }


    private static function maskCardData(array $data): array
    {
        if (!empty($data['credit_card_number'])) {
            $data['credit_card_number'] = '****' . substr((string)$data['credit_card_number'], -4);
        }
        foreach (['cvv2', 'expire_month', 'expire_year', 'card_printed_name'] as $key) {
            if (isset($data[$key])) {
                $data[$key] = '***';
            }
        }

        return $data;
    }


    private function signStatusRequest($requestFields, $login, $merchantControl)
    {
        $base = '';
        $base .= $login;
        $base .= $requestFields['client_orderid'];
        $base .= $requestFields['orderid'];

        return $this->signString($base, $merchantControl);
    }


    private function signReturnRequest($data, $login, $merchantControl)
    {
        return $this->signString(
            $login . $data['client_orderid'] . $data['orderid'] . (int)round($data['amount'] * 100) . $data['currency'],
            $merchantControl
        );
    }


    private function signPaymentRequest($data, $endpointId, $merchantControl)
    {
        $base = '';
        $base .= $endpointId;
        $base .= $data['client_orderid'];
        $base .= (int)round($data['amount'] * 100);
        $base .= $data['email'];

        return $this->signString($base, $merchantControl);
    }


    private function signString($s, $merchantControl)
    {
        return sha1($s . $merchantControl);
    }

    /**
     * Records a direct sale attempt before the request leaves: a row without a gateway id.
     *
     * @return int Row id; an exception when the attempt cannot be recorded
     */
    private static function insertSaleMarker($orderId, $payment)
    {
        if (!ctype_digit((string)$orderId)) {
            throw new PaynetEasyException('Invalid order id', ['request_sent' => false]);
        }
        self::ensurePaymentsTable();
        $connection = \Bitrix\Main\Application::getConnection();
        $attemptPaymentId = $payment && (int)$payment->getId() > 0 ? (int)$payment->getId() : 'NULL';
        $connection->query(
            'INSERT INTO `payneteasy_payments` (`paynet_order_id`, `merchant_order_id`, `payment_id`) VALUES (0, '.(int)$orderId.', '.$attemptPaymentId.')'
        );

        $id = (int)$connection->getInsertedId();
        if ($id <= 0) {
            $row = $connection->query('SELECT LAST_INSERT_ID() AS `id`')->fetch();
            $id = $row ? (int)$row['id'] : 0;
        }
        if ($id <= 0) {
            // The row just written must not stay as a marker of a sale that is not sent
            $connection->query('DELETE FROM `payneteasy_payments` WHERE `merchant_order_id`='.(int)$orderId.' AND `paynet_order_id`=0 AND `created_at` >= (NOW() - INTERVAL 1 MINUTE) ORDER BY `id` DESC LIMIT 1');
            // Without the marker a lost answer could not be told from a failure: no sale is sent
            throw new PaynetEasyException('The payment attempt could not be recorded', ['request_sent' => false]);
        }

        return $id;
    }

    /**
     * A direct sale of the order without an answer (a marker without a gateway id): the gateway
     * is asked for the sale by the order number (a status request without the gateway id).
     * Returns the gateway id of a sale of this order that the order does not know yet, of the
     * amount and currency of the payment, a sale operation created around the time of the
     * marker: the marker takes it. Returns 'none' when the gateway has no other sale of the
     * order (ORDER_NOT_FOUND, or the only sale is an attempt the order knows: several sales are
     * answered without an id), null for any other answer.
     */
    private static function lookupLostSale($params, $orderId, array $row, $paynetRequest, $sandbox, $actionUrl)
    {
        try {
            $connection = \Bitrix\Main\Application::getConnection();
            $login = (string)$params['PAYNET_LOGIN'];
            $data = ['login' => $login, 'client_orderid' => (string)(int)$orderId];
            $data['control'] = sha1($login . (int)$orderId . $params['PAYNET_CONTROL_KEY']);
            $answer = (array)$paynetRequest->status($data, $params['PAYNET_PAYMENT_METHOD'], $sandbox, $actionUrl, $params['PAYNET_ENDPOINT_ID']);
        } catch (\Throwable $e) {
            self::$logger->error("Order {$orderId}: the sale was not looked up by the order number (" . get_class($e) . ')');
            return null;
        }

        $field = function ($name) use ($answer) {
            return isset($answer[$name]) && is_scalar($answer[$name]) ? trim((string)$answer[$name]) : '';
        };
        if ($field('merchant-order-id') !== (string)(int)$orderId) {
            return null;
        }

        $paynetOrderId = $field('paynet-order-id');
        $valid = (bool)preg_match('/^[1-9][0-9]{0,18}$/', $paynetOrderId);
        $known = $valid && $connection->query('SELECT `id` FROM `payneteasy_payments` WHERE `merchant_order_id`='.(int)$orderId.' AND `paynet_order_id`='.$paynetOrderId.' LIMIT 1')->fetch();

        // Several payments of the order with a sale without an answer: the order number does not
        // tell which of them the found sale belongs to
        $marks = $valid ? $connection->query('SELECT COUNT(*) AS `c` FROM `payneteasy_payments` WHERE `merchant_order_id`='.(int)$orderId
            .' AND `paynet_order_id`=0 AND (`final_status` IS NULL OR `final_status`<>\'expired\')')->fetch() : null;
        if ($valid && !$known && (int)($marks['c'] ?? 0) > 1) {
            self::$logger->error("Order {$orderId}: the payment {$paynetOrderId} found by the order number may belong to several payments of the order, not attached");
            return null;
        }

        if ($valid && !$known) {
            // The same order number may belong to another shop on the endpoint or to an old
            // database: only the sale of the amount and currency of this payment, created around
            // the time of the marker, is taken (the gateway gives the time with its zone)
            $created = strtotime($field('transaction-date'));
            $since = (int)($row['created_ts'] ?? 0);
            $amount = null;
            $currency = '';
            try {
                $order = \Bitrix\Sale\Order::load((int)$orderId);
                $payment = ($order && (int)($row['payment_id'] ?? 0) > 0) ? $order->getPaymentCollection()->getItemById((int)$row['payment_id']) : null;
                if ($order) {
                    $amount = (float)($payment ? $payment->getSum() : $order->getPrice());
                    $currency = (string)(($payment && $payment->getField('CURRENCY')) ? $payment->getField('CURRENCY') : $order->getCurrency());
                }
            } catch (\Throwable $e) {
                $amount = null;
            }
            if ($amount === null || $since <= 0 || strtolower($field('transaction-type')) !== 'sale'
                || !is_numeric($field('amount')) || (int)round((float)$field('amount') * 100) !== (int)round($amount * 100)
                || $currency === '' || strtoupper($field('currency')) !== strtoupper($currency)
                || !$created || $created < $since - 600 || $created > $since + 3600) {
                self::$logger->error("Order {$orderId}: the payment {$paynetOrderId} found by the order number is not the sale of this order (operation, amount, currency or time), not attached");
                return null;
            }

            $connection->query('UPDATE `payneteasy_payments` SET `paynet_order_id`='.$paynetOrderId.', `final_status`=NULL WHERE `id`='.(int)$row['id'].' AND `paynet_order_id`=0');
            if ($connection->getAffectedRowsCount() < 1) {
                return null;
            }
            self::notifyMerchant($orderId, $row['payment_id'] ?? null, 'PaynetEasy: the card payment '.$paynetOrderId.' of this order, whose request got no answer, was found in the gateway and attached to the order.', 'PAYNET_LOST_SALE_FOUND');

            return $paynetOrderId;
        }

        if ($known || ($field('status') === 'error' && $field('error-message') === 'ORDER_NOT_FOUND')) {
            return 'none';
        }
        self::$logger->error("Order {$orderId}: the sale was not found by the order number: " . preg_replace('/[^A-Za-z0-9_ .:-]/', '', substr($field('status') . ' ' . $field('error-message'), 0, 120)));

        return null;
    }

    /**
     * Removes the marker of a sale that did not leave or was refused by the gateway.
     */
    private static function removeSaleMarker($markerId)
    {
        \Bitrix\Main\Application::getConnection()->query(
            'DELETE FROM `payneteasy_payments` WHERE `id`='.(int)$markerId.' AND `paynet_order_id`=0'
        );
    }

    /**
     * TRUE while a direct sale without an answer blocks a new payment of this payment.
     */
    public static function hasUnknownAttempt($orderId, $paymentId = null, $legacyRows = true)
    {
        if (!ctype_digit((string)$orderId) || (int)$orderId <= 0) {
            return false;
        }
        try {
            self::ensurePaymentsTable();

            return (bool)\Bitrix\Main\Application::getConnection()->query(
                'SELECT `id` FROM `payneteasy_payments` WHERE '.self::getAttemptsCondition($orderId, $paymentId, $legacyRows)
                .' AND `paynet_order_id`=0 AND (`final_status` IS NULL OR `final_status`<>\'expired\')'
                .' AND `created_at` >= (NOW() - INTERVAL '.(int)self::UNKNOWN_MINUTES.' MINUTE) LIMIT 1'
            )->fetch();
        } catch (\Throwable $e) {
            // A page view must not fail on this check; the sale itself is guarded by the marker
            return false;
        }
    }

    /**
     * Tells the merchant (a marker on the order) to check the gateway account.
     */
    private static function notifyMerchant($orderId, $paymentId, $text, $code)
    {
        try {
            $order = \Bitrix\Sale\Order::load((int)$orderId);
            if (!$order) {
                return;
            }
            $payment = (int)$paymentId > 0 ? $order->getPaymentCollection()->getItemById((int)$paymentId) : null;
            $warning = new \Bitrix\Sale\Result();
            $warning->addWarning(new \Bitrix\Sale\ResultWarning($text, $code));
            \Bitrix\Sale\EntityMarker::addMarker($order, $payment ?: $order, $warning);
            // The flag that shows the order in the admin list as having a problem
            \Bitrix\Sale\Internals\OrderTable::update((int)$orderId, ['MARKED' => 'Y']);
        } catch (\Throwable $e) {
            self::$logger->error("Order {$orderId}: the merchant notice was not added: " . $e->getMessage());
        }
    }

    /**
     * Brings the payments table of earlier versions up to date:
     * a key for the attempt order and 64-bit gateway ids.
     */
    public static function ensurePaymentsTable()
    {
        static $checked = false;
        if ($checked) {
            return;
        }

        $connection = \Bitrix\Main\Application::getConnection();
        $columns = [];
        $result = $connection->query('SHOW COLUMNS FROM `payneteasy_payments`');
        while ($row = $result->fetch()) {
            $columns[$row['Field']] = strtolower((string)$row['Type']);
        }

        if (!isset($columns['id'])) {
            $connection->query('ALTER TABLE `payneteasy_payments` ADD `id` int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY FIRST');
        }
        if (isset($columns['paynet_order_id']) && strpos($columns['paynet_order_id'], 'bigint') !== 0) {
            $connection->query('ALTER TABLE `payneteasy_payments` MODIFY `paynet_order_id` bigint unsigned NOT NULL');
        }
        if (!isset($columns['id'])) {
            $connection->query('ALTER TABLE `payneteasy_payments` ADD INDEX `merchant_order_id` (`merchant_order_id`)');
        }
        if (!isset($columns['redirect_url'])) {
            $connection->query('ALTER TABLE `payneteasy_payments` ADD `redirect_url` varchar(1024) DEFAULT NULL');
        }
        if (!isset($columns['final_status'])) {
            // Declined attempts keep their status: the gateway is not asked about them again
            $connection->query('ALTER TABLE `payneteasy_payments` ADD `final_status` varchar(16) DEFAULT NULL');
        }
        if (!isset($columns['created_at'])) {
            // The marker of a sale without an answer expires: its age is needed
            $connection->query('ALTER TABLE `payneteasy_payments` ADD `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP');
        }
        if (!isset($columns['payment_id'])) {
            // The Bitrix payment of the attempt: an order may have several payments
            $connection->query('ALTER TABLE `payneteasy_payments` ADD `payment_id` int DEFAULT NULL');
            try {
                // Existing attempts of an order with a single PaynetEasy payment belong to that payment
                $connection->query(
                    'UPDATE `payneteasy_payments` pp INNER JOIN ('
                    .'SELECT p.ORDER_ID, MIN(p.ID) AS PAYMENT_ID FROM b_sale_order_payment p'
                    .' INNER JOIN b_sale_pay_system_action a ON a.ID = p.PAY_SYSTEM_ID'
                    ." WHERE a.ACTION_FILE = 'payneteasypayments' GROUP BY p.ORDER_ID HAVING COUNT(*) = 1"
                    .') x ON x.ORDER_ID = pp.merchant_order_id SET pp.payment_id = x.PAYMENT_ID WHERE pp.payment_id IS NULL'
                );
            } catch (\Exception $e) {
                // Not required: attempts without a payment id are still found by the order
            }
        }

        $checked = true;
    }

    /**
     * SQL condition for the stored attempts of one payment of an order.
     *
     * Attempts stored by earlier versions may have no payment id: they are
     * used while the payment has no attempts of its own.
     */
    private static function getAttemptsCondition($orderId, $paymentId = null, $legacyRows = true)
    {
        $condition = 'merchant_order_id='.(int)$orderId;
        if ((int)$paymentId <= 0) {
            return $condition;
        }

        self::ensurePaymentsTable();
        $own = $condition.' AND payment_id='.(int)$paymentId;
        $row = \Bitrix\Main\Application::getConnection()->query('SELECT `id` FROM `payneteasy_payments` WHERE '.$own.' LIMIT 1')->fetch();
        if ($row || !$legacyRows) {
            return $own;
        }

        return $condition.' AND payment_id IS NULL';
    }

    /**
     * Takes the gateway id from a signed gateway notification for a direct sale of
     * the payment whose answer was lost (attempt with the gateway id 0), after a
     * status request confirms that the id belongs to this order.
     */
    public static function adoptCallbackAttempt($params, $orderId, $paymentId, $request)
    {
        $field = function ($name) use ($request) {
            $value = $request->get($name);
            return is_scalar($value) ? trim((string)$value) : '';
        };
        $paynetOrderId = $field('orderid');
        $key = (string)($params['PAYNET_CONTROL_KEY'] ?? '');
        if (!preg_match('/^[1-9][0-9]{0,18}$/', $paynetOrderId) || !self::isSignedCallback($params, $orderId, $request)) {
            return;
        }

        self::ensurePaymentsTable();
        $connection = \Bitrix\Main\Application::getConnection();
        $condition = self::getAttemptsCondition((int)$orderId, $paymentId);
        // Also an expired marker: a late approval of that attempt must not stay unseen
        $marker = $connection->query('SELECT `id`, `final_status` FROM `payneteasy_payments` WHERE '.$condition.' AND `paynet_order_id`=0 ORDER BY `id` DESC LIMIT 1')->fetch();
        $known = $connection->query('SELECT `id` FROM `payneteasy_payments` WHERE merchant_order_id='.(int)$orderId.' AND `paynet_order_id`='.$paynetOrderId.' LIMIT 1')->fetch();
        if (!$marker || $known) {
            return;
        }

        $sandbox = ($params['PAYNET_SANDBOX'] ?? '') === 'Y';
        $data = [
            'login' => $params['PAYNET_LOGIN'],
            'client_orderid' => (string)(int)$orderId,
            'orderid' => $paynetOrderId,
        ];
        $data['control'] = (new self)->signStatusRequest($data, $params['PAYNET_LOGIN'], $key);
        $status = (new PaynetApi($params['PAYNET_LOGIN'], $key, $params['PAYNET_ENDPOINT_ID'], $params['PAYNET_PAYMENT_METHOD'], $sandbox))->status(
            $data,
            $params['PAYNET_PAYMENT_METHOD'],
            $sandbox,
            $sandbox ? $params['PAYNET_SANDBOX_URL'] : $params['PAYNET_LIVE_URL'],
            $params['PAYNET_ENDPOINT_ID']
        );
        if (trim((string)($status['merchant-order-id'] ?? '')) === (string)(int)$orderId
            && trim((string)($status['paynet-order-id'] ?? '')) === $paynetOrderId) {
            $connection->query('UPDATE `payneteasy_payments` SET `paynet_order_id`='.$paynetOrderId.', `final_status`=NULL WHERE `id`='.(int)$marker['id'].' AND `paynet_order_id`=0');
            if (trim((string)($marker['final_status'] ?? '')) === 'expired') {
                self::$logger = PaynetEasyLogger::getInstance();
                self::$logger->error("Order {$orderId}: the gateway brought the id {$paynetOrderId} of an attempt that had expired: check the order for a double payment");
                self::notifyMerchant($orderId, $paymentId, 'PaynetEasy: a card payment attempt that had expired was confirmed later (gateway id '.$paynetOrderId.'). Check the order for a double payment.', 'PAYNET_LATE_PAYMENT');
            }
        }
    }

    /**
     * TRUE for a gateway notification of the order signed with the merchant key:
     * sha1(status + orderid + client_orderid + key).
     */
    public static function isSignedCallback($params, $orderId, $request)
    {
        $field = function ($name) use ($request) {
            $value = $request->get($name);
            return is_scalar($value) ? trim((string)$value) : '';
        };
        $key = (string)($params['PAYNET_CONTROL_KEY'] ?? '');

        return $key !== '' && $field('status') !== '' && $field('orderid') !== ''
            && $field('client_orderid') === (string)(int)$orderId
            && hash_equals(sha1($field('status').$field('orderid').$field('client_orderid').$key), strtolower($field('control')));
    }

    /**
     * Counts a request that may ask the gateway, per client address: FALSE when
     * the address has made REQUEST_LIMIT such requests in REQUEST_WINDOW seconds.
     * There is no limit per order: an outsider must not block the order's customer.
     */
    public static function mayAskGateway()
    {
        $connection = \Bitrix\Main\Application::getConnection();
        $connection->query('CREATE TABLE IF NOT EXISTS `payneteasy_request_limit` ('
            .'`address` char(64) NOT NULL PRIMARY KEY, `window_start` int unsigned NOT NULL, `hits` int unsigned NOT NULL)');

        $address = hash('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? ''));
        $now = time();
        // A new window starts when the previous one is over; otherwise the request is counted
        $connection->query('INSERT INTO `payneteasy_request_limit` (`address`, `window_start`, `hits`) VALUES (\''.$address.'\', '.$now.', 1)'
            .' ON DUPLICATE KEY UPDATE `hits` = IF(`window_start` < '.($now - self::REQUEST_WINDOW).', 1, `hits` + 1),'
            .' `window_start` = IF(`window_start` < '.($now - self::REQUEST_WINDOW).', '.$now.', `window_start`)');
        // Old windows of other addresses are removed now and then
        if (mt_rand(1, 100) === 1) {
            $connection->query('DELETE FROM `payneteasy_request_limit` WHERE `window_start` < '.($now - self::REQUEST_WINDOW));
        }
        $row = $connection->query('SELECT `hits` FROM `payneteasy_request_limit` WHERE `address`=\''.$address.'\'')->fetch();

        return $row && (int)$row['hits'] <= self::REQUEST_LIMIT;
    }

    /**
     * Lock of one order: the return of the customer and the gateway callback
     * check and change the same order at the same time.
     *
     * @return bool FALSE if another request still holds the lock after the timeout.
     */
    public static function lockOrder($orderId, $timeout = 30)
    {
        $connection = \Bitrix\Main\Application::getConnection();
        $name = 'payneteasy_order_'.(int)$orderId;

        if (method_exists($connection, 'lock')) {
            return (bool)$connection->lock($name, (int)$timeout);
        }

        // Older Bitrix versions: the same MySQL lock, named for this database
        $name = md5($connection->getDatabase()).'_'.$name;
        $row = $connection->query("SELECT GET_LOCK('".$connection->getSqlHelper()->forSql($name)."', ".(int)$timeout.") AS L")->fetch();

        return $row && (string)$row['L'] === '1';
    }

    public static function unlockOrder($orderId)
    {
        $connection = \Bitrix\Main\Application::getConnection();
        $name = 'payneteasy_order_'.(int)$orderId;

        if (method_exists($connection, 'unlock')) {
            return (bool)$connection->unlock($name);
        }

        $name = md5($connection->getDatabase()).'_'.$name;
        $row = $connection->query("SELECT RELEASE_LOCK('".$connection->getSqlHelper()->forSql($name)."') AS L")->fetch();

        return $row && (string)$row['L'] === '1';
    }

    /**
     * Copies the customer return script to /bitrix/tools/ for modules installed
     * by earlier versions.
     *
     * @return bool TRUE if the script is in place.
     */
    public static function ensureReturnScript()
    {
        return self::ensureToolsScript('payneteasy_return.php');
    }

    /**
     * Copies the card form target used with 3-D Secure to /bitrix/tools/
     * (the module directory itself is closed for web requests).
     *
     * @return bool TRUE if the script is in place.
     */
    /**
     * Fields of the card form
     */
    const CARD_FIELDS = ['credit_card_number', 'card_printed_name', 'expire_month', 'expire_year', 'cvv2'];

    /**
     * The card sent by the customer. The module's card script (payneteasy_3ds.php)
     * takes the card out of the request before the Bitrix payment handler logs it
     * and keeps it here; a form sent to the result handler directly is read from POST.
     *
     * @return array Only the card fields that were sent
     */
    public static function getSubmittedCard()
    {
        $source = (isset($GLOBALS['PAYNETEASY_CARD']) && is_array($GLOBALS['PAYNETEASY_CARD'])) ? $GLOBALS['PAYNETEASY_CARD'] : $_POST;

        $card = [];
        foreach (self::CARD_FIELDS as $field) {
            if (isset($source[$field]) && is_scalar($source[$field])) {
                $card[$field] = (string)$source[$field];
            }
        }

        return $card;
    }

    /**
     * The module's script that takes the card form: the card does not reach
     * the request log of the Bitrix payment handler.
     */
    public static function ensureCardScript()
    {
        return self::ensureThreeDSecureScript();
    }

    public static function ensureThreeDSecureScript()
    {
        return self::ensureToolsScript('payneteasy_3ds.php');
    }

    private static function ensureToolsScript($name)
    {
        $source = dirname(__DIR__, 2) . '/install/bitrix/tools/' . $name;
        $target = \Bitrix\Main\Application::getDocumentRoot() . '/bitrix/tools/' . $name;

        if (!is_file($source)) {
            return is_file($target);
        }
        if (!is_file($target) || md5_file($source) !== md5_file($target)) {
            @copy($source, $target);
        }

        if (!is_file($target)) {
            return false;
        }
        if (md5_file($source) === md5_file($target)) {
            return true;
        }
        // A copy that cannot be replaced (read-only directory) is used only if it is a
        // card script that keeps the card out of the request log (a very old one would not)
        return $name !== 'payneteasy_3ds.php' || strpos((string)file_get_contents($target), 'PAYNETEASY_CARD') !== false;
    }

    /**
     * The payment form of the latest attempt, if the gateway still waits for the card.
     * A new sale is not started while that form can be paid.
     *
     * @return string|null
     */
    public static function getOpenPaymentForm($params, $orderId, $paymentId = null, $legacyRows = true)
    {
        if (!ctype_digit((string)$orderId) || (int)$orderId <= 0) {
            return null;
        }
        self::ensurePaymentsTable();

        $row = \Bitrix\Main\Application::getConnection()->query(
            'SELECT `paynet_order_id`, `redirect_url`, `final_status` FROM `payneteasy_payments` WHERE '.self::getAttemptsCondition($orderId, $paymentId, $legacyRows).' ORDER BY `id` DESC LIMIT 1'
        )->fetch();

        if (empty($row['redirect_url']) || strpos($row['redirect_url'], 'https://') !== 0
            || in_array(trim((string)($row['final_status'] ?? '')), self::FINAL_DECLINED, true)) {
            return null;
        }

        $sandbox = $params['PAYNET_SANDBOX'] === 'Y';
        $data = [
            'login' => $params['PAYNET_LOGIN'],
            'client_orderid' => (string)(int)$orderId,
            'orderid' => $row['paynet_order_id'],
        ];
        $PaynetHandler = new PaynetHandler;
        $data['control'] = $PaynetHandler->signStatusRequest($data, $params['PAYNET_LOGIN'], $params['PAYNET_CONTROL_KEY']);

        try {
            $paynetRequest = new PaynetApi($params['PAYNET_LOGIN'], $params['PAYNET_CONTROL_KEY'], $params['PAYNET_ENDPOINT_ID'], $params['PAYNET_PAYMENT_METHOD'], $sandbox);
            $status = $paynetRequest->status($data, $params['PAYNET_PAYMENT_METHOD'], $sandbox, $sandbox ? $params['PAYNET_SANDBOX_URL'] : $params['PAYNET_LIVE_URL'], $params['PAYNET_ENDPOINT_ID']);
        } catch (\Exception $e) {
            return null;
        }

        return trim((string)($status['status'] ?? '')) === 'processing' ? $row['redirect_url'] : null;
    }

    /**
     * TRUE if the current request comes from the customer of the order
     * (the signed-in owner, with the Bitrix session token).
     */
    public static function isOrderOwnerRequest($order)
    {
        global $USER;

        return is_object($USER) && $USER->IsAuthorized()
            && (int)$order->getUserId() > 0
            && (int)$order->getUserId() === (int)$USER->GetID()
            && function_exists('check_bitrix_sessid') && check_bitrix_sessid();
    }
}