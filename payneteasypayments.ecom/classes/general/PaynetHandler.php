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

    /**
     * Window of one key (an order for customer requests, a signed notification), milliseconds:
     * the gateway is asked about an order for its customer at most once in it, and the same
     * notification is processed at most once in it
     */
    const STATUS_WINDOW_MS = 3000;

    /**
     * How long a "result unknown" marker blocks a new payment (minutes)
     */
    const UNKNOWN_MINUTES = 30;

    /**
     * State of a "result unknown" marker whose sale, found by the order number, does not
     * match the payment: the marker stays until the merchant resolves it, it does not expire
     */
    const MARK_HELD = 'held';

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
        // The return address carries the return mark itself: a customer return is told from a
        // notification also when the return script is missing or outdated. The return token of
        // the order tells its customer on the result pages (see isReturnTokenValid).
        $returnUrl = (self::ensureReturnScript()
            ? '/bitrix/tools/payneteasy_return.php?ORDER_ID='.(int)$orderId.$paymentQuery
            : $callbackUrl).'&PAYNET_RETURN=1&rt='.self::returnToken($orderId, (string)($params['PAYNET_CONTROL_KEY'] ?? ''));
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
                $markerId = self::insertSaleMarker($orderId, $payment, $amount, $saleCurrency);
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
            // The amount and currency of the attempt: an open form is reused only for the same ones
            $attemptAmount = self::sqlAmount($amount);
            $attemptCurrency = self::sqlCurrency($saleCurrency);
            $sql = "INSERT INTO `payneteasy_payments` (`paynet_order_id`, `merchant_order_id`, `payment_id`, `redirect_url`, `amount`, `currency`) VALUES ($paynet_order_id, $merchant_order_id, $attemptPaymentId, '$redirect', $attemptAmount, $attemptCurrency)";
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

            // Notices of the order that could not be saved before are tried again
            self::retryPendingNotes($orderId);

            // A customer may start several payment attempts (a declined card, another tab):
            // check all of them, an approved attempt wins, then a processing one
            self::ensurePaymentsTable();
            $connection = \Bitrix\Main\Application::getConnection();
            $sql = 'SELECT `id`, `paynet_order_id`, `final_status`, `payment_id`, `amount`, `currency`, UNIX_TIMESTAMP(`created_at`) AS `created_ts`, (`created_at` < (NOW() - INTERVAL '.(int)self::UNKNOWN_MINUTES.' MINUTE)) AS `expired` FROM `payneteasy_payments` WHERE '.self::getAttemptsCondition($orderId, $paymentId, $legacyRows).' ORDER BY `id` DESC LIMIT 20';
            $result = $connection->query($sql);

            $actionUrl = $params['PAYNET_LIVE_URL'];
            if ($sandbox)
                $actionUrl = $params['PAYNET_SANDBOX_URL'];

            $PaynetHandler = new PaynetHandler;
            $latest = null;
            $processing = null;
            $unknown = false;
            // The verified status of each attempt (gateway id => status): a notification
            // is answered by the status of the attempt it is about
            $own = [];
            // Attempts of the whole order: with several of them only the clear cases are automatic
            // (an expired marker is not counted; a marker without a state is)
            $count = $connection->query('SELECT COUNT(*) AS `c` FROM `payneteasy_payments` WHERE `merchant_order_id`='.$orderId
                .' AND (`paynet_order_id`<>0 OR `final_status` IS NULL OR `final_status`<>\'expired\')')->fetch();
            // The stored amount and currency of each attempt (gateway id => [amount, currency])
            $amounts = [];

            // Attempts of this payment that are considered (an expired marker is not): with none
            // the payment has no attempt; with some, an empty status means "not known"
            $considered = 0;

            while ($row = $result->fetch()) {
                // A direct sale without an answer: there is no gateway id to ask about
                if ((string)$row['paynet_order_id'] === '0') {
                    $markState = trim((string)($row['final_status'] ?? ''));
                    if ($markState === 'expired') {
                        continue;
                    }
                    $considered++;
                    // A held marker (a sale of the order number that does not match the payment) is
                    // not looked up again: only a signed gateway notification or the merchant resolves it
                    if ($markState === self::MARK_HELD) {
                        $unknown = true;
                        continue;
                    }
                    // The gateway is asked for the sale by the order number: a sale found there
                    // takes the mark and is checked below like any other attempt
                    $found = self::lookupLostSale($params, $orderId, $row, $paynetRequest, $sandbox, $actionUrl);
                    $justAttached = false;
                    if ($found !== null && $found !== 'none' && $found !== self::MARK_HELD) {
                        $row['paynet_order_id'] = $found;
                        $justAttached = true;
                    } elseif ($found === self::MARK_HELD || empty($row['expired'])) {
                        // A marker held just now does not expire either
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

                if ((string)($row['paynet_order_id'] ?? '') !== '0' && empty($justAttached)) {
                    $considered++;
                }
                $amounts[(string)$row['paynet_order_id']] = [$row['amount'] ?? null, $row['currency'] ?? null];

                // An attempt the gateway has already declined does not change any more:
                // its stored status is used, the gateway is not asked again
                $finalStatus = trim((string)($row['final_status'] ?? ''));
                if (in_array($finalStatus, self::FINAL_DECLINED, true)) {
                    $own[(string)$row['paynet_order_id']] = $finalStatus;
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

                // A failed status request leaves this attempt not checked ("not known"); the other
                // attempts are still checked
                try {
                    $attempt = $paynetRequest->status(
                        $data,
                        $params['PAYNET_PAYMENT_METHOD'],
                        $sandbox,
                        $actionUrl,
                        $params['PAYNET_ENDPOINT_ID']
                    );
                } catch (\Throwable $e) {
                    self::$logger->error(__FUNCTION__ . ' > the status of the attempt was not read: ' . $e->getMessage(), [
                        'order_id' => $orderId,
                        'paynet_order_id' => $row['paynet_order_id'],
                    ]);
                    $justAttached = false;
                    $unknown = true;
                    continue;
                }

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
                // An answer that can not be tied to this attempt does not tell its status: the
                // attempt may be paid, so it is "result unknown" (no new sale), not a decline
                if ($merchantOrderId !== null && $merchantOrderId !== (string)$orderId) {
                    self::$logger->error(__FUNCTION__ . ' > gateway order does not match the order, attempt not verified', [
                        'order_id' => $orderId,
                        'paynet_order_id' => $row['paynet_order_id'],
                    ]);
                    $unknown = true;
                    continue;
                }
                // A paid status without a matching merchant order id is not trusted
                if ($merchantOrderId === null && ($attemptStatus === 'approved' || $attemptStatus === 'refunded')) {
                    self::$logger->error(__FUNCTION__ . ' > paid status without merchant order id, attempt not verified', [
                        'order_id' => $orderId,
                        'paynet_order_id' => $row['paynet_order_id'],
                    ]);
                    $unknown = true;
                    continue;
                }
                // The answer must be about this attempt: a status of another payment of the
                // order must not confirm or decline this one
                $answerId = isset($attempt['paynet-order-id']) && is_scalar($attempt['paynet-order-id']) ? trim((string)$attempt['paynet-order-id']) : '';
                if ($answerId !== (string)$row['paynet_order_id']) {
                    self::$logger->error(__FUNCTION__ . ' > the status answer is not about the attempt, attempt not verified', [
                        'order_id' => $orderId,
                        'paynet_order_id' => $row['paynet_order_id'],
                    ]);
                    $unknown = true;
                    continue;
                }
                // The answer is about this attempt but has no status: unreadable, not "no attempt"
                if ($attemptStatus === '') {
                    self::$logger->error(__FUNCTION__ . ' > the status answer has no status, attempt not verified', [
                        'order_id' => $orderId,
                        'paynet_order_id' => $row['paynet_order_id'],
                    ]);
                    $unknown = true;
                    continue;
                }
                $own[(string)$row['paynet_order_id']] = $attemptStatus;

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
            // Module data, not gateway fields
            $response['module-attempt-statuses'] = $own;
            $response['module-attempt-count'] = (int)($count['c'] ?? 0);
            $response['module-attempts-considered'] = $considered;
            if ($considered > 0 && trim((string)($response['status'] ?? '')) === '') {
                // Attempts exist but none gave a status: not known
                $response['status'] = self::STATUS_UNKNOWN;
            }
            // The amount and currency the chosen attempt was sent with (NULL for attempts of
            // versions before 1.1.19)
            $chosen = isset($response['paynet-order-id']) && is_scalar($response['paynet-order-id']) ? trim((string)$response['paynet-order-id']) : '';
            $response['module-sale-amount'] = $amounts[$chosen][0] ?? null;
            $response['module-sale-currency'] = $amounts[$chosen][1] ?? null;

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
     *
     * No refund is sent until the attempt to refund and its refund state are verified.
     *
     * @param float|string|null $paidAmount   The paid amount of the payment
     * @param string|null       $paidCurrency The currency of the payment
     */
    public static function setPaymentRefund($params, $orderId, $amount = null, $currency = null, $paymentId = null, $paidAmount = null, $paidCurrency = null)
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
            // Refund the approved attempt (the latest one may be a later unpaid form). The status
            // answer must name a verified attempt of this payment: a refund is never sent to the
            // latest stored attempt by default, nor while the status of an attempt is not known.
            $approved = self::getOrderInfo($params, $orderId, $paymentId);
            $approvedStatus = trim((string)($approved['status'] ?? ''));
            $approvedType = strtolower(trim((string)($approved['transaction-type'] ?? '')));
            $approvedId = isset($approved['paynet-order-id']) && is_scalar($approved['paynet-order-id']) ? trim((string)$approved['paynet-order-id']) : '';
            $verified = $approvedId !== '' && preg_match('/^[1-9][0-9]{0,18}$/', $approvedId)
                && ($approved['module-attempt-statuses'][$approvedId] ?? null) === $approvedStatus;
            if (!$verified || $approvedStatus === self::STATUS_UNKNOWN) {
                self::$logger->error("Order {$orderId}: the payment to refund or its state is not verified, no refund sent");
                return ['error-code' => 1, 'error-message' => 'PaynetEasy: the payment state is not known. Check the payment in the PaynetEasy back office before a refund.'];
            }
            $paynet_order_id = \Bitrix\Main\Application::getConnection()->query(
                'SELECT `paynet_order_id`, `refund_pending` FROM `payneteasy_payments` WHERE '.self::getAttemptsCondition($orderId, $paymentId)
                .' AND `paynet_order_id`='.$approvedId.' LIMIT 1'
            )->fetch();

            if (empty($paynet_order_id['paynet_order_id'])) {
                return ['error-code' => 1, 'error-message' => 'PaynetEasy payment not found'];
            }

            // A refund sent earlier is still being processed: another request
            // would be another refund, only its result is asked for.
            $pending = $approvedStatus === 'processing' && $approvedType === 'reversal';

            // A refund sent earlier whose result was not known: no other refund is sent until the
            // gateway shows a final result of a refund (then it is reconciled below)
            if (!empty($paynet_order_id['refund_pending'])) {
                if ($approvedType === 'reversal' && in_array($approvedStatus, array_merge(['approved'], self::FINAL_DECLINED), true)) {
                    self::setRefundPending($paynet_order_id['paynet_order_id'], false);
                } elseif (!$pending) {
                    self::$logger->error("Order {$orderId}: an earlier refund has no known result, no refund sent");
                    return ['error-code' => 1, 'error-message' => 'PaynetEasy: an earlier refund of this payment has no known result yet.'
                        .' Do not send it again: check the refund in the PaynetEasy back office.'];
                }
            }

            if ($approvedStatus === 'approved' && $approvedType === 'reversal') {
                // A refund was made before (perhaps one whose result was not known). The refunded
                // total is compared with the amount and currency of the sale (see getSaleAmount),
                // which must be those of the payment: when it covers them the refund is done,
                // another request would be another refund. When no sale amount is known, or it
                // differs from the payment, the state of the refunds is not verified: nothing is sent.
                $refundedTotal = self::cents($approved['total-reversal-amount'] ?? '');
                $sale = self::getSaleAmount($approved);
                $saleCents = $sale !== null ? $sale['cents'] : null;
                $paidCents = self::cents(is_numeric($paidAmount) ? number_format((float)$paidAmount, 2, '.', '') : '');
                $paidCurrency = strtoupper(trim((string)$paidCurrency));
                if ($refundedTotal === null || $sale === null
                    || ($paidCents !== null && $paidCents !== $sale['cents'])
                    || ($paidCurrency !== '' && $paidCurrency !== $sale['currency'])) {
                    self::$logger->error("Order {$orderId}: the refunded total of the payment can not be checked, no refund sent");
                    return ['error-code' => 1, 'error-message' => 'PaynetEasy: the payment was refunded before and its refunded total can not be checked. Check the payment in the PaynetEasy back office.'];
                }
                // The reversal is taken for this payment only when the order has a single attempt:
                // with several of them the attempt that paid this payment is not certain
                if ((int)($approved['module-attempt-count'] ?? 0) !== 1) {
                    self::$logger->error("Order {$orderId}: a refund exists, but the order has several payment attempts, no refund sent");
                    self::notifyMerchantOnce($orderId, $paymentId, 'refund-check|'.$approvedId.'|reversal|approved',
                        'PaynetEasy: a refund was requested, but the payment '.$approvedId.' already has an approved refund and the order has several payment attempts.'
                        .' No refund was sent: check the payments in the PaynetEasy back office.',
                        'PAYNET_REFUND_NOT_RECONCILED');
                    return ['error-code' => 1, 'error-message' => 'PaynetEasy: the order has several payment attempts and a refund exists already. Check the payments in the PaynetEasy back office.'];
                }
                if ($refundedTotal >= $saleCents) {
                    self::$logger->error("Order {$orderId}: the payment is already refunded in full by the gateway, no refund sent again");
                    return [
                        'type' => 'status-response',
                        'paynet-order-id' => (string)$paynet_order_id['paynet_order_id'],
                        'refund-state' => 'approved',
                    ];
                }
                // A partial refund before: the rest may be refunded
            } elseif (!$pending && !($approvedStatus === 'approved' && in_array($approvedType, ['', 'sale'], true))
                && !($approvedType === 'reversal' && in_array($approvedStatus, self::FINAL_DECLINED, true))) {
                // (a declined refund leaves the sale paid: it may be refunded)
                // Only an approved sale is refunded
                self::$logger->error("Order {$orderId}: the payment is {$approvedStatus} ({$approvedType}), no refund sent");
                return ['error-code' => 1, 'error-message' => 'PaynetEasy: the payment is not in a state that can be refunded. Check the payment in the PaynetEasy back office.'];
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

            if ($pending) {
                $refund = ['type' => 'async-response', 'paynet-order-id' => (string)$paynet_order_id['paynet_order_id']];
                self::$logger->error("Order {$orderId}: a refund is already being processed, not sent again");
            } else {
                // Marked before the request leaves: a process that dies waiting for the answer
                // still blocks a second refund
                self::setRefundPending($paynet_order_id['paynet_order_id'], true);
                try {
                    $refund = $paynetRequest->return(
                        $data,
                        $params['PAYNET_PAYMENT_METHOD'],
                        $sandbox,
                        $actionUrl,
                        $params['PAYNET_ENDPOINT_ID']
                    );
                } catch (PaynetEasyException $e) {
                    if (($e->getContext()['request_sent'] ?? true) === false) {
                        // The request did not leave: nothing to wait for
                        self::setRefundPending($paynet_order_id['paynet_order_id'], false);
                        throw $e;
                    }
                    // The request left and its answer was lost: the refund may be made
                    self::$logger->error("Order {$orderId}: the refund request got no answer, its result is unknown: " . $e->getMessage());
                    return ['refund-state' => 'unknown', 'paynet-order-id' => (string)$paynet_order_id['paynet_order_id']];
                }

                // Logging output
                self::$logger->debug(
                    __FUNCTION__ . ' > setRefunds - OUTPUT: ', [
                    'response' => $refund
                ]);

                if (in_array(trim((string)($refund['type'] ?? '')), ['error', 'validation-error'], true) || trim((string)($refund['status'] ?? '')) === 'error') {
                    // The gateway refused it: no refund is made
                    self::setRefundPending($paynet_order_id['paynet_order_id'], false);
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
                // An answer that is not about this payment leaves the result unknown
                if (trim((string)($state['paynet-order-id'] ?? '')) !== (string)$paynet_order_id['paynet_order_id']
                    || self::answerOrderId((array)$state) !== (string)$orderId) {
                    $state = [];
                }
                $final = trim((string)($state['status'] ?? ''));
                $finalType = strtolower(trim((string)($state['transaction-type'] ?? '')));
                if (in_array($final, ['declined', 'error', 'filtered'], true) && $finalType === 'reversal') {
                    self::setRefundPending($paynet_order_id['paynet_order_id'], false);
                    return ['error-code' => $state['error-code'] ?? 1, 'error-message' => trim((string)($state['error-message'] ?? '')) ?: 'Refund declined'];
                }
                if ($final === 'approved' && $finalType === 'reversal') {
                    self::setRefundPending($paynet_order_id['paynet_order_id'], false);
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
    private static function insertSaleMarker($orderId, $payment, $amount = null, $currency = null)
    {
        if (!ctype_digit((string)$orderId)) {
            throw new PaynetEasyException('Invalid order id', ['request_sent' => false]);
        }
        self::ensurePaymentsTable();
        $connection = \Bitrix\Main\Application::getConnection();
        $attemptPaymentId = $payment && (int)$payment->getId() > 0 ? (int)$payment->getId() : 'NULL';
        $connection->query(
            'INSERT INTO `payneteasy_payments` (`paynet_order_id`, `merchant_order_id`, `payment_id`, `amount`, `currency`) VALUES (0, '
            .(int)$orderId.', '.$attemptPaymentId.', '.self::sqlAmount($amount).', '.self::sqlCurrency($currency).')'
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
     * SQL value of an attempt amount: a decimal number or NULL.
     */
    private static function sqlAmount($amount)
    {
        return is_numeric($amount) && (float)$amount > 0 ? number_format((float)$amount, 2, '.', '') : 'NULL';
    }

    /**
     * SQL value of an attempt currency: a three-letter code or NULL.
     */
    private static function sqlCurrency($currency)
    {
        $currency = strtoupper(trim((string)$currency));

        return preg_match('/^[A-Z]{3}$/', $currency) ? "'".$currency."'" : 'NULL';
    }

    /**
     * Amount in cents, or NULL when the value is not a plain decimal number.
     */
    private static function cents($value)
    {
        $value = trim((string)$value);

        return preg_match('/^[0-9]+(\.[0-9]+)?$/', $value) ? (int)round((float)$value * 100) : null;
    }

    /**
     * The order number a gateway answer names: merchant-order-id, otherwise client-orderid
     * (as in getOrderInfo); NULL when it names none.
     */
    public static function answerOrderId(array $answer)
    {
        foreach (['merchant-order-id', 'client-orderid'] as $field) {
            if (isset($answer[$field]) && is_scalar($answer[$field]) && trim((string)$answer[$field]) !== '') {
                return trim((string)$answer[$field]);
            }
        }

        return null;
    }

    /**
     * The amount and currency of the sale a status answer is about:
     * - the amount and currency stored with the attempt (from 1.1.19);
     * - otherwise the gateway's initial-amount (the amount of the initiating transaction)
     *   with the currency of the answer;
     * - otherwise, for an answer about the sale itself, its amount and currency.
     * A stored value that the answer contradicts (another currency) is not used.
     *
     * @return array{cents: int, currency: string}|null NULL when no amount is known
     */
    public static function getSaleAmount(array $status)
    {
        $field = function ($name) use ($status) {
            return isset($status[$name]) && is_scalar($status[$name]) ? trim((string)$status[$name]) : '';
        };
        $answerCurrency = strtoupper($field('currency'));
        $answerCurrency = preg_match('/^[A-Z]{3}$/', $answerCurrency) ? $answerCurrency : '';

        $storedCents = self::cents($field('module-sale-amount'));
        $storedCurrency = strtoupper($field('module-sale-currency'));
        $initial = self::cents($field('initial-amount'));
        if ($storedCents !== null && $storedCents > 0 && preg_match('/^[A-Z]{3}$/', $storedCurrency)) {
            // The stored sale and the gateway's initial amount must agree where both are known
            if (($answerCurrency !== '' && $answerCurrency !== $storedCurrency)
                || ($initial !== null && $initial !== $storedCents)) {
                return null;
            }
            return ['cents' => $storedCents, 'currency' => $storedCurrency];
        }

        if ($answerCurrency === '') {
            return null;
        }
        if ($initial === null && $field('initial-amount') === ''
            && in_array(strtolower($field('transaction-type')), ['', 'sale'], true)) {
            $initial = self::cents($field('amount'));
        }

        return $initial !== null && $initial > 0 ? ['cents' => $initial, 'currency' => $answerCurrency] : null;
    }

    /**
     * A direct sale of the order without an answer (a marker without a gateway id): the gateway
     * is asked for the sale by the order number (a status request without the gateway id).
     * Returns the gateway id of a sale of this order that the order does not know yet, of the
     * amount and currency of the payment, a sale operation created around the time of the
     * marker: the marker takes it. Returns 'none' when the gateway has no other sale of the
     * order (ORDER_NOT_FOUND, or the only sale is an attempt the order knows: several sales are
     * answered without an id), MARK_HELD when the gateway has a sale of this order number that
     * is not the sale of this payment (operation, amount, currency or time): the marker is held
     * for the merchant and does not expire; null for any other answer.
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
                // A marker of a payment that is not in the order any more can not be compared
                if ($order && ((int)($row['payment_id'] ?? 0) <= 0 || $payment)) {
                    $amount = (float)($payment ? $payment->getSum() : $order->getPrice());
                    $currency = (string)(($payment && $payment->getField('CURRENCY')) ? $payment->getField('CURRENCY') : $order->getCurrency());
                }
            } catch (\Throwable $e) {
                $amount = null;
            }
            // Only a confirmed mismatch holds the marker: when the payment or the answer can not be
            // read completely now, the lookup decides nothing (it runs again next time)
            if ($amount === null || $currency === '' || $since <= 0
                || $field('transaction-type') === '' || self::cents($field('amount')) === null
                || $field('currency') === '' || !$created) {
                self::$logger->error("Order {$orderId}: the payment {$paynetOrderId} found by the order number could not be compared now, not attached");
                return null;
            }
            if (strtolower($field('transaction-type')) !== 'sale'
                || self::cents($field('amount')) !== (int)round($amount * 100)
                || strtoupper($field('currency')) !== strtoupper($currency)
                || $created < $since - 600 || $created > $since + 3600) {
                self::$logger->error("Order {$orderId}: the payment {$paynetOrderId} found by the order number is not the sale of this order (operation, amount, currency or time), not attached");
                // The marker is held: it does not expire, the merchant checks the payment. The
                // merchant gets one note for the marker (not on every page view). The note is
                // recorded first: a recorded note that is not delivered yet is retried later
                // (retryPendingNotes), and the hold never goes back. Without a recorded note the
                // marker is not held yet: this runs again next time.
                $noteKey = 'held|'.(int)$row['id'];
                $noteText = 'PaynetEasy: a card payment request of this order got no answer. The gateway has the payment '.$paynetOrderId
                            .' under this order number, but its operation, amount, currency or time does not match this payment, so it was not attached.'
                            .' Card payment of this payment stays blocked: check both payments in the PaynetEasy back office, then mark the payment paid'
                            .' or add a new payment to the order.';
                if (self::notifyMerchantOnce($orderId, $row['payment_id'] ?? null, $noteKey, $noteText, 'PAYNET_LOST_SALE_MISMATCH')
                    || self::isNoteRecorded($orderId, $noteKey)) {
                    $connection->query('UPDATE `payneteasy_payments` SET `final_status`=\''.self::MARK_HELD.'\' WHERE `id`='.(int)$row['id']
                        .' AND `paynet_order_id`=0 AND (`final_status` IS NULL OR `final_status` NOT IN (\'expired\', \''.self::MARK_HELD.'\'))');
                }
                return self::MARK_HELD;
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
                // A held marker does not expire
                .' AND (`created_at` >= (NOW() - INTERVAL '.(int)self::UNKNOWN_MINUTES.' MINUTE) OR `final_status`=\''.self::MARK_HELD.'\') LIMIT 1'
            )->fetch();
        } catch (\Throwable $e) {
            // A page view must not fail on this check; the sale itself is guarded by the marker
            return false;
        }
    }

    /**
     * TRUE when the payment has an attempt with a gateway id whose status is not a stored
     * decline: it may be paid, refunded or still open, so its status is asked for before
     * the card is asked for again. TRUE also when the check itself fails.
     */
    public static function hasOpenAttempt($orderId, $paymentId = null, $legacyRows = true)
    {
        if (!ctype_digit((string)$orderId) || (int)$orderId <= 0) {
            return false;
        }
        try {
            self::ensurePaymentsTable();

            return (bool)\Bitrix\Main\Application::getConnection()->query(
                'SELECT `id` FROM `payneteasy_payments` WHERE '.self::getAttemptsCondition($orderId, $paymentId, $legacyRows)
                .' AND `paynet_order_id`>0 AND (`final_status` IS NULL OR `final_status` NOT IN (\''.implode('\', \'', self::FINAL_DECLINED).'\')) LIMIT 1'
            )->fetch();
        } catch (\Throwable $e) {
            return true;
        }
    }

    /**
     * TRUE if the gateway id is a stored attempt of the order.
     */
    public static function isOrderAttempt($orderId, $paynetOrderId)
    {
        $paynetOrderId = trim((string)$paynetOrderId);
        if (!ctype_digit((string)$orderId) || !preg_match('/^[1-9][0-9]{0,18}$/', $paynetOrderId)) {
            return false;
        }
        self::ensurePaymentsTable();

        return (bool)\Bitrix\Main\Application::getConnection()->query(
            'SELECT `id` FROM `payneteasy_payments` WHERE `merchant_order_id`='.(int)$orderId.' AND `paynet_order_id`='.$paynetOrderId.' LIMIT 1'
        )->fetch();
    }

    /**
     * Tells the merchant (a marker on the order) to check the gateway account.
     *
     * @return bool FALSE if the notice was not added (it is logged)
     */
    private static function notifyMerchant($orderId, $paymentId, $text, $code)
    {
        try {
            $order = \Bitrix\Sale\Order::load((int)$orderId);
            if (!$order) {
                return false;
            }
            $payment = (int)$paymentId > 0 ? $order->getPaymentCollection()->getItemById((int)$paymentId) : null;
            $warning = new \Bitrix\Sale\Result();
            $warning->addWarning(new \Bitrix\Sale\ResultWarning($text, $code));
            \Bitrix\Sale\EntityMarker::addMarker($order, $payment ?: $order, $warning);
            // This order object is not saved: its marker is written here, and the notice counts
            // as delivered only when Bitrix reports both writes as successful
            if (!method_exists(\Bitrix\Sale\EntityMarker::class, 'saveMarkers')) {
                throw new \RuntimeException('EntityMarker::saveMarkers() is not available');
            }
            $saved = \Bitrix\Sale\EntityMarker::saveMarkers($order);
            if (!is_object($saved) || !method_exists($saved, 'isSuccess') || !$saved->isSuccess()) {
                throw new \RuntimeException('the order marker was not saved'
                    . (is_object($saved) && method_exists($saved, 'getErrorMessages') ? ': ' . implode('; ', $saved->getErrorMessages()) : ''));
            }
            // The flag that shows the order in the admin list as having a problem
            $marked = \Bitrix\Sale\Internals\OrderTable::update((int)$orderId, ['MARKED' => 'Y']);
            if (!is_object($marked) || !$marked->isSuccess()) {
                throw new \RuntimeException('the order was not flagged'
                    . (is_object($marked) ? ': ' . implode('; ', $marked->getErrorMessages()) : ''));
            }
        } catch (\Throwable $e) {
            self::$logger = PaynetEasyLogger::getInstance();
            self::$logger->error("Order {$orderId}: the merchant notice was not added: " . $e->getMessage());
            return false;
        }

        return true;
    }

    /**
     * Adds a merchant notice once per key (payment id, operation and status): a status
     * read again on every page view or repeated notification does not add it again.
     * The key is stored as pending with the text, and marked delivered only after the
     * notice is saved; pending notices are retried (retryPendingNotes).
     *
     * @return bool TRUE when the notice is delivered now or was delivered before; FALSE while
     *              it is not delivered (it is retried later)
     */
    public static function notifyMerchantOnce($orderId, $paymentId, $key, $text, $code)
    {
        $hash = sha1((int)$orderId.'|'.(string)$key);
        try {
            $connection = self::ensureNotesTable();
            $helper = $connection->getSqlHelper();
            $connection->query('INSERT IGNORE INTO `payneteasy_notes` (`note_key`, `order_id`, `payment_id`, `code`, `message`, `state`) VALUES (\''
                .$hash.'\', '.(int)$orderId.', '.((int)$paymentId > 0 ? (int)$paymentId : 'NULL').', \''
                .$helper->forSql(substr((string)$code, 0, 64)).'\', \''.$helper->forSql(substr((string)$text, 0, 2000)).'\', 0)');
        } catch (\Throwable $e) {
            self::$logger = PaynetEasyLogger::getInstance();
            self::$logger->error("Order {$orderId}: the merchant notice was not recorded ({$code}: {$text}): " . $e->getMessage());
            return false;
        }

        return self::deliverNote($hash, $orderId, $paymentId, $text, $code);
    }

    /**
     * TRUE if the notice with this key is recorded (delivered or pending).
     */
    private static function isNoteRecorded($orderId, $key)
    {
        try {
            return (bool)self::ensureNotesTable()->query('SELECT `state` FROM `payneteasy_notes` WHERE `note_key`=\''
                .sha1((int)$orderId.'|'.(string)$key).'\'')->fetch();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Retries the notices of the order that are not delivered yet.
     */
    public static function retryPendingNotes($orderId)
    {
        try {
            $connection = self::ensureNotesTable();
            $result = $connection->query('SELECT `note_key`, `payment_id`, `code`, `message` FROM `payneteasy_notes` WHERE `order_id`='.(int)$orderId
                .' AND `state`<>1 LIMIT 10');
            $pending = [];
            while ($row = $result->fetch()) {
                $pending[] = $row;
            }
        } catch (\Throwable $e) {
            return;
        }
        foreach ($pending as $row) {
            self::deliverNote((string)$row['note_key'], $orderId, $row['payment_id'], (string)$row['message'], (string)$row['code']);
        }
    }

    /**
     * Delivers one pending notice: it is claimed first, so two requests do not add it twice
     * (a claim older than 5 minutes is taken over), and marked delivered after it is saved.
     *
     * @return bool TRUE when the notice is delivered (now or before)
     */
    private static function deliverNote($hash, $orderId, $paymentId, $text, $code)
    {
        try {
            $connection = self::ensureNotesTable();
            $now = time();
            $connection->query('UPDATE `payneteasy_notes` SET `state`=2, `claimed_at`='.$now.' WHERE `note_key`=\''.$hash.'\''
                .' AND (`state`=0 OR (`state`=2 AND `claimed_at`<'.($now - 300).'))');
            if ($connection->getAffectedRowsCount() < 1) {
                $row = $connection->query('SELECT `state` FROM `payneteasy_notes` WHERE `note_key`=\''.$hash.'\'')->fetch();
                // Delivered before; or another request is delivering it (not delivered yet)
                return $row && (int)$row['state'] === 1;
            }
            $delivered = self::notifyMerchant($orderId, $paymentId, $text, $code);
            $connection->query('UPDATE `payneteasy_notes` SET `state`='.($delivered ? 1 : 0).' WHERE `note_key`=\''.$hash.'\'');

            return $delivered;
        } catch (\Throwable $e) {
            self::$logger = PaynetEasyLogger::getInstance();
            self::$logger->error("Order {$orderId}: the merchant notice was not delivered: " . $e->getMessage());
            return false;
        }
    }

    /**
     * The table of merchant notices: one row per key, state 0 pending, 2 being delivered,
     * 1 delivered. It is created by upgradeSchema(); while it is missing a notice is not
     * delivered (only logged), and a notification that needs it is repeated.
     *
     * @return \Bitrix\Main\DB\Connection
     */
    private static function ensureNotesTable()
    {
        self::ensurePaymentsTable();

        return \Bitrix\Main\Application::getConnection();
    }

    /**
     * The status answer of one attempt of the order, only when it names this order and this
     * attempt; NULL when it can not be read or verified.
     *
     * @param int|null $timeout Seconds for the request (the default timeout when NULL)
     * @return array|null
     */
    public static function getAttemptStatus($params, $orderId, $paynetOrderId, $timeout = null)
    {
        $paynetOrderId = trim((string)$paynetOrderId);
        if (!ctype_digit((string)$orderId) || (int)$orderId <= 0 || !preg_match('/^[1-9][0-9]{0,18}$/', $paynetOrderId)) {
            return null;
        }
        try {
            $sandbox = ($params['PAYNET_SANDBOX'] ?? '') === 'Y';
            $data = [
                'login' => $params['PAYNET_LOGIN'],
                'client_orderid' => (string)(int)$orderId,
                'orderid' => $paynetOrderId,
            ];
            $data['control'] = (new self)->signStatusRequest($data, $params['PAYNET_LOGIN'], $params['PAYNET_CONTROL_KEY']);
            $api = new PaynetApi($params['PAYNET_LOGIN'], $params['PAYNET_CONTROL_KEY'], $params['PAYNET_ENDPOINT_ID'], $params['PAYNET_PAYMENT_METHOD'], $sandbox);
            if ($timeout !== null) {
                $api->setTimeout($timeout);
            }
            $answer = (array)$api->status(
                $data,
                $params['PAYNET_PAYMENT_METHOD'],
                $sandbox,
                $sandbox ? $params['PAYNET_SANDBOX_URL'] : $params['PAYNET_LIVE_URL'],
                $params['PAYNET_ENDPOINT_ID']
            );
        } catch (\Throwable $e) {
            self::$logger = PaynetEasyLogger::getInstance();
            self::$logger->error("Order {$orderId}: the status of the payment {$paynetOrderId} was not read: " . $e->getMessage());
            return null;
        }
        if (self::answerOrderId($answer) !== (string)(int)$orderId
            || trim((string)($answer['paynet-order-id'] ?? '')) !== $paynetOrderId
            || trim((string)($answer['status'] ?? '')) === '') {
            return null;
        }

        return $answer;
    }

    /**
     * Version of the module tables. upgradeSchema() brings them to it once and records it
     * in the module option 'schema_version'.
     */
    const SCHEMA_VERSION = '1.1.20-1';

    const MODULE_ID = 'payneteasypayments.ecom';

    /**
     * TRUE when the module tables are up to date (a cached module option: no query of the
     * table structure and no DDL while a payment is processed).
     */
    public static function isSchemaReady()
    {
        static $ready = false;
        if (!$ready) {
            $ready = (string)\Bitrix\Main\Config\Option::get(self::MODULE_ID, 'schema_version', '') === self::SCHEMA_VERSION;
        }

        return $ready;
    }

    /**
     * Brings the module tables up to date once (CREATE/ALTER). Runs only where no order is
     * being changed and no transaction of the module is open: the module install, the module
     * settings page, and the very start of the payment page and of the result handler,
     * before an order is loaded or locked. Afterwards only the option is read.
     *
     * @return bool FALSE if the tables could not be brought up to date (it is logged)
     */
    public static function upgradeSchema()
    {
        if (self::isSchemaReady()) {
            return true;
        }
        try {
            $connection = \Bitrix\Main\Application::getConnection();
            $connection->query('CREATE TABLE IF NOT EXISTS `payneteasy_payments` (`id` int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,'
                .' `paynet_order_id` bigint unsigned NOT NULL, `merchant_order_id` int NOT NULL, `redirect_url` varchar(1024) DEFAULT NULL,'
                .' `final_status` varchar(16) DEFAULT NULL, `payment_id` int DEFAULT NULL, `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,'
                .' `amount` decimal(18,2) DEFAULT NULL, `currency` char(3) DEFAULT NULL, `refund_pending` tinyint NOT NULL DEFAULT 0,'
                .' INDEX `merchant_order_id` (`merchant_order_id`))');
            self::upgradePaymentsTable($connection);
            $connection->query('CREATE TABLE IF NOT EXISTS `payneteasy_notes` ('
                .'`note_key` char(40) NOT NULL PRIMARY KEY, `order_id` int NOT NULL, `payment_id` int DEFAULT NULL,'
                .' `code` varchar(64) NOT NULL DEFAULT \'\', `message` text, `state` tinyint NOT NULL DEFAULT 0,'
                .' `claimed_at` int unsigned NOT NULL DEFAULT 0, `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,'
                .' INDEX `order_state` (`order_id`, `state`))');
            // The window of the status requests (see claimWindow). The address counter table of
            // earlier versions (payneteasy_request_limit) is not used any more and is left as it is
            $connection->query('CREATE TABLE IF NOT EXISTS `payneteasy_status_window` ('
                .'`wkey` char(40) NOT NULL PRIMARY KEY, `asked` bigint unsigned NOT NULL, INDEX `asked` (`asked`))');
            \Bitrix\Main\Config\Option::set(self::MODULE_ID, 'schema_version', self::SCHEMA_VERSION);
        } catch (\Throwable $e) {
            self::$logger = PaynetEasyLogger::getInstance();
            self::$logger->error('PaynetEasy: the module tables were not updated: ' . $e->getMessage());
            return false;
        }

        return self::isSchemaReady();
    }

    /**
     * At runtime the tables are only checked (see upgradeSchema).
     *
     * @throws \Bitrix\Main\SystemException when the tables are not up to date
     */
    public static function ensurePaymentsTable()
    {
        if (!self::isSchemaReady()) {
            throw new \Bitrix\Main\SystemException('PaynetEasy: the module tables are not updated yet');
        }
    }

    /**
     * Brings the payments table of earlier versions up to date:
     * a key for the attempt order and 64-bit gateway ids. Only from upgradeSchema().
     */
    private static function upgradePaymentsTable($connection)
    {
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
        if (!isset($columns['amount'])) {
            // The amount and currency of the attempt: an open payment form is reused only for them
            $connection->query('ALTER TABLE `payneteasy_payments` ADD `amount` decimal(18,2) DEFAULT NULL');
        }
        if (!isset($columns['currency'])) {
            $connection->query('ALTER TABLE `payneteasy_payments` ADD `currency` char(3) DEFAULT NULL');
        }
        if (!isset($columns['refund_pending'])) {
            // A refund of the attempt that was sent and whose result is not known: no other
            // refund is sent until the gateway shows its result
            $connection->query('ALTER TABLE `payneteasy_payments` ADD `refund_pending` tinyint NOT NULL DEFAULT 0');
        }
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
     *
     * @return string 'adopted'; 'none' when there is nothing to adopt (no marker, or the id is
     *                known); 'rejected' when the gateway answer says the id is not a sale of
     *                this order; 'unknown' when the answer does not tell (a notification about
     *                it is repeated). A failed request throws.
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
            return 'none';
        }

        self::ensurePaymentsTable();
        $connection = \Bitrix\Main\Application::getConnection();
        $condition = self::getAttemptsCondition((int)$orderId, $paymentId);
        // Also an expired marker: a late approval of that attempt must not stay unseen
        $marker = $connection->query('SELECT `id`, `final_status` FROM `payneteasy_payments` WHERE '.$condition.' AND `paynet_order_id`=0 ORDER BY `id` DESC LIMIT 1')->fetch();
        $known = $connection->query('SELECT `id` FROM `payneteasy_payments` WHERE merchant_order_id='.(int)$orderId.' AND `paynet_order_id`='.$paynetOrderId.' LIMIT 1')->fetch();
        if (!$marker || $known) {
            return 'none';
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
        $status = (array)$status;
        $answerOrder = self::answerOrderId($status);
        $answerId = isset($status['paynet-order-id']) && is_scalar($status['paynet-order-id']) ? trim((string)$status['paynet-order-id']) : '';
        // The gateway names another order or another payment: not a sale of this order (the
        // operation type is not checked: a sale refunded since reports the refund)
        if (($answerOrder !== null && $answerOrder !== (string)(int)$orderId)
            || ($answerId !== '' && $answerId !== $paynetOrderId)) {
            return 'rejected';
        }
        if ($answerOrder === null || $answerId === '') {
            // An error answer or an incomplete one does not tell
            return 'unknown';
        }
        $connection->query('UPDATE `payneteasy_payments` SET `paynet_order_id`='.$paynetOrderId.', `final_status`=NULL WHERE `id`='.(int)$marker['id'].' AND `paynet_order_id`=0');
        if ($connection->getAffectedRowsCount() < 1) {
            // Another request changed the marker meanwhile
            return 'unknown';
        }
        if (trim((string)($marker['final_status'] ?? '')) === 'expired') {
            self::$logger = PaynetEasyLogger::getInstance();
            self::$logger->error("Order {$orderId}: the gateway brought the id {$paynetOrderId} of an attempt that had expired: check the order for a double payment");
            self::notifyMerchantOnce($orderId, $paymentId, 'late|'.$paynetOrderId,
                'PaynetEasy: a card payment attempt that had expired was confirmed later (gateway id '.$paynetOrderId.'). Check the order for a double payment.', 'PAYNET_LATE_PAYMENT');
        }

        return 'adopted';
    }

    /**
     * Marks (or clears) a refund of the attempt whose result is not known.
     */
    private static function setRefundPending($paynetOrderId, $pending)
    {
        $paynetOrderId = trim((string)$paynetOrderId);
        if (!preg_match('/^[1-9][0-9]{0,18}$/', $paynetOrderId)) {
            return;
        }
        \Bitrix\Main\Application::getConnection()->query(
            'UPDATE `payneteasy_payments` SET `refund_pending`='.($pending ? 1 : 0).' WHERE `paynet_order_id`='.$paynetOrderId
        );
    }

    /**
     * TRUE if the order has an attempt stored without a payment id (earlier versions) that may
     * be paid or open (not a stored decline, not an expired marker). TRUE also when the check
     * fails.
     */
    public static function hasLegacyOpenAttempts($orderId)
    {
        if (!ctype_digit((string)$orderId) || (int)$orderId <= 0) {
            return false;
        }
        try {
            self::ensurePaymentsTable();

            return (bool)\Bitrix\Main\Application::getConnection()->query(
                'SELECT `id` FROM `payneteasy_payments` WHERE `merchant_order_id`='.(int)$orderId.' AND `payment_id` IS NULL'
                .' AND NOT (`paynet_order_id`=0 AND `final_status` IS NOT NULL AND `final_status`=\'expired\')'
                .' AND (`final_status` IS NULL OR `final_status` NOT IN (\''.implode('\', \'', self::FINAL_DECLINED).'\')) LIMIT 1'
            )->fetch();
        } catch (\Throwable $e) {
            return true;
        }
    }

    /**
     * The Bitrix payment a stored attempt belongs to: ['found' => bool, 'payment_id' => int|null]
     * (payment_id NULL for an attempt stored by a version before payment ids).
     */
    public static function getAttemptPayment($orderId, $paynetOrderId)
    {
        $paynetOrderId = trim((string)$paynetOrderId);
        if (!ctype_digit((string)$orderId) || !preg_match('/^[1-9][0-9]{0,18}$/', $paynetOrderId)) {
            return ['found' => false, 'payment_id' => null];
        }
        self::ensurePaymentsTable();
        $row = \Bitrix\Main\Application::getConnection()->query(
            'SELECT `payment_id` FROM `payneteasy_payments` WHERE `merchant_order_id`='.(int)$orderId.' AND `paynet_order_id`='.$paynetOrderId.' ORDER BY `id` DESC LIMIT 1'
        )->fetch();

        return [
            'found' => (bool)$row,
            'payment_id' => $row && (int)$row['payment_id'] > 0 ? (int)$row['payment_id'] : null,
        ];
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
     * Return token of the order: the first 32 hex digits of HMAC-SHA256("return:" + order number)
     * with the control key. It is put into every customer address the module makes; nothing is
     * stored, and a new control key makes the old tokens invalid.
     */
    public static function returnToken($orderId, $key)
    {
        return substr(hash_hmac('sha256', 'return:'.(int)$orderId, (string)$key), 0, 32);
    }

    /**
     * TRUE when the token is the return token of the order for the key.
     */
    public static function isReturnTokenValid($orderId, $token, $key)
    {
        $token = is_scalar($token) ? (string)$token : '';

        return (string)$key !== '' && (int)$orderId > 0 && preg_match('/^[0-9a-f]{32}$/', $token) === 1
            && hash_equals(self::returnToken($orderId, $key), $token);
    }

    /**
     * TRUE when the order belongs to the visitor: the signed-in user of the order, or an order
     * placed in this session (orders started before the return token have no token).
     */
    public static function isOrderOfCurrentCustomer($order)
    {
        global $USER;

        if (!is_object($order)) {
            return false;
        }
        $userId = (int)$order->getUserId();
        if ($userId > 0 && is_object($USER) && $USER->IsAuthorized() && (int)$USER->GetID() === $userId) {
            return true;
        }
        // Orders placed in this session (the Bitrix checkout keeps their ids there)
        $placed = (isset($_SESSION['SALE_ORDER_ID']) && is_array($_SESSION['SALE_ORDER_ID'])) ? $_SESSION['SALE_ORDER_ID'] : [];

        return in_array((int)$order->getId(), array_map('intval', $placed), true);
    }

    /**
     * Takes the window of a key (an order for customer requests, a signed notification): FALSE
     * when the key was taken less than STATUS_WINDOW_MS ago, or when the window can not be read
     * in time. When the table can not be used the request is not limited.
     */
    public static function claimWindow($key)
    {
        // Once the table could not be used in this request, the request is not limited
        static $usable = true;
        if (!$usable) {
            return true;
        }

        $hash = sha1((string)$key);
        // The read and the write of the window are made under a lock of the key
        $lockName = 'payneteasy_w_'.substr($hash, 0, 24);
        if (!self::getNamedLock($lockName, 2)) {
            return false;
        }

        try {
            // The table is created by upgradeSchema()
            self::ensurePaymentsTable();
            $connection = \Bitrix\Main\Application::getConnection();
            $now = (int)floor(microtime(true) * 1000);
            $row = $connection->query('SELECT `asked` FROM `payneteasy_status_window` WHERE `wkey`=\''.$hash.'\'')->fetch();
            $last = $row ? (int)$row['asked'] : 0;
            if ($last > 0 && $now >= $last && $now - $last < self::STATUS_WINDOW_MS) {
                return false;
            }
            $connection->query('REPLACE INTO `payneteasy_status_window` (`wkey`, `asked`) VALUES (\''.$hash.'\', '.$now.')');
            // Old windows are removed now and then
            if (mt_rand(1, 100) === 1) {
                $connection->query('DELETE FROM `payneteasy_status_window` WHERE `asked` < '.($now - 3600000));
            }
        } catch (\Throwable $e) {
            $usable = false;
            self::$logger = PaynetEasyLogger::getInstance();
            self::$logger->error('PaynetEasy: the status window is not available, the request is not limited: ' . $e->getMessage());
        } finally {
            self::releaseNamedLock($lockName);
        }

        return true;
    }

    /**
     * TRUE when showing the payment of the order would ask the gateway: an attempt with a gateway
     * id whose status is not a stored decline, or a card sale without an answer that is looked up
     * by the order number. TRUE also when the check itself fails.
     */
    public static function needsStatusRequest($orderId, $paymentId = null, $legacyRows = true)
    {
        if (!ctype_digit((string)$orderId) || (int)$orderId <= 0) {
            return false;
        }
        try {
            self::ensurePaymentsTable();

            return (bool)\Bitrix\Main\Application::getConnection()->query(
                'SELECT `id` FROM `payneteasy_payments` WHERE '.self::getAttemptsCondition($orderId, $paymentId, $legacyRows)
                .' AND ((`paynet_order_id`>0 AND (`final_status` IS NULL OR `final_status` NOT IN (\''.implode('\', \'', self::FINAL_DECLINED).'\')))'
                .' OR (`paynet_order_id`=0 AND (`final_status` IS NULL OR `final_status` NOT IN (\'expired\', \''.self::MARK_HELD.'\')))) LIMIT 1'
            )->fetch();
        } catch (\Throwable $e) {
            return true;
        }
    }

    /**
     * Lock of one order: the return of the customer and the gateway callback
     * check and change the same order at the same time.
     *
     * @return bool FALSE if another request still holds the lock after the timeout.
     */
    public static function lockOrder($orderId, $timeout = 30)
    {
        return self::getNamedLock('payneteasy_order_'.(int)$orderId, $timeout);
    }

    public static function unlockOrder($orderId)
    {
        return self::releaseNamedLock('payneteasy_order_'.(int)$orderId);
    }

    /**
     * A MySQL named lock of this database.
     *
     * @return bool FALSE if another request still holds the lock after the timeout.
     */
    private static function getNamedLock($name, $timeout)
    {
        $connection = \Bitrix\Main\Application::getConnection();

        if (method_exists($connection, 'lock')) {
            return (bool)$connection->lock($name, (int)$timeout);
        }

        // Older Bitrix versions: the same MySQL lock, named for this database
        $name = md5($connection->getDatabase()).'_'.$name;
        $row = $connection->query("SELECT GET_LOCK('".$connection->getSqlHelper()->forSql($name)."', ".(int)$timeout.") AS L")->fetch();

        return $row && (string)$row['L'] === '1';
    }

    private static function releaseNamedLock($name)
    {
        $connection = \Bitrix\Main\Application::getConnection();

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
            return is_file($target) && self::isUsableToolsScript($name, $target);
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
        // A copy that cannot be replaced (read-only directory) is used only if it does what
        // this version needs
        return self::isUsableToolsScript($name, $target);
    }

    /**
     * A copy of a tools script that is not this version's: the card script must keep the card
     * out of the request log, the return script must mark the customer return (an outdated
     * one strips the mark: the return then goes to the result handler directly).
     */
    private static function isUsableToolsScript($name, $target)
    {
        $code = (string)@file_get_contents($target);
        if ($name === 'payneteasy_3ds.php') {
            return strpos($code, 'PAYNETEASY_CARD') !== false;
        }
        if ($name === 'payneteasy_return.php') {
            // A copy that does not pass the return token on is still used: it keeps the session
            // cookie, and the signed return gets the token on the way to the result page
            return strpos($code, "'PAYNET_RETURN'") !== false;
        }

        return false;
    }

    /**
     * The payment form of the latest attempt, if the gateway still waits for the card.
     * A new sale is not started while that form can be paid.
     *
     * @return string|null
     */
    public static function getOpenPaymentForm($params, $orderId, $paymentId = null, $legacyRows = true, $amount = null, $currency = null)
    {
        if (!ctype_digit((string)$orderId) || (int)$orderId <= 0) {
            return null;
        }
        self::ensurePaymentsTable();

        $row = \Bitrix\Main\Application::getConnection()->query(
            'SELECT `paynet_order_id`, `redirect_url`, `final_status`, `amount`, `currency` FROM `payneteasy_payments` WHERE '.self::getAttemptsCondition($orderId, $paymentId, $legacyRows).' ORDER BY `id` DESC LIMIT 1'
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

        if (trim((string)($status['status'] ?? '')) !== 'processing'
            || trim((string)($status['paynet-order-id'] ?? '')) !== (string)$row['paynet_order_id']) {
            return null;
        }

        // The form is reused only for the amount and currency of the payment now (the order may
        // have been changed). The stored amount of the attempt and the amount in the status answer
        // are compared where known; with neither of them known the form is not reused.
        $wantCents = self::cents(is_numeric($amount) ? number_format((float)$amount, 2, '.', '') : '');
        $wantCurrency = strtoupper(trim((string)$currency));
        if ($wantCents === null || $wantCurrency === '') {
            return null;
        }
        $known = false;
        foreach ([[$row['amount'] ?? '', $row['currency'] ?? ''], [$status['amount'] ?? '', $status['currency'] ?? '']] as $pair) {
            $cents = self::cents(is_scalar($pair[0]) ? $pair[0] : '');
            $pairCurrency = is_scalar($pair[1]) ? strtoupper(trim((string)$pair[1])) : '';
            // Any known value that differs rejects the form, also without its pair
            if (($cents !== null && $cents !== $wantCents) || ($pairCurrency !== '' && $pairCurrency !== $wantCurrency)) {
                return null;
            }
            if ($cents !== null && $pairCurrency !== '') {
                $known = true;
            }
        }

        return $known ? $row['redirect_url'] : null;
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