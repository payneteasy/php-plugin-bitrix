<?php

namespace Sale\Handlers\PaySystem;

use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Context;
use Bitrix\Main\Request;
use Bitrix\Main\SystemException;
use Bitrix\Sale\Order;
use Bitrix\Sale\Payment;
use Bitrix\Sale\PaySystem\ServiceHandler;
use Bitrix\Sale\PaySystem\ServiceResult;
use Bitrix\Sale\PaySystem\IRefund;
use Bitrix\Sale\PaySystem;
use Paynet\Pay\PaynetHandler;
use Paynet\Pay\PaynetEasyLogger;

if (!Loader::includeModule('payneteasypayments.ecom')) {
    throw new SystemException('payneteasypayments.ecom module not found');
}

class payneteasypaymentsHandler extends ServiceHandler implements IRefund
{
    private $order;

    private $logger;

    private array $params;

    private bool $isRefund = true;

    /**
     * How long the status is asked again for the 3-D Secure page after a card sale (seconds)
     */
    const THREE_D_SECURE_WAIT = 10;


    public function initiatePay(Payment $payment, ?Request $request = null)
    {
        try {
            // The module tables are brought up to date once, before any order work (no DDL later)
            PaynetHandler::upgradeSchema();
            return $this->showPaymentBlock($payment, $request);
        } catch (\Throwable $e) {
            // The customer gets the fixed text, the details go to the log
            try {
                $this->setPayneteasyLogger();
                $this->logger->error("Order {$payment->getOrderId()}: the payment block was not shown: " . $e->getMessage());
            } catch (\Throwable $logError) {
                // Nothing else to do: the page is shown anyway
            }
            $this->setExtraParams([
                'ERROR' => 'GLOBAL',
                'WINDOW' => false,
            ]);
            return $this->showTemplate($payment, "template");
        }
    }


    private function showPaymentBlock(Payment $payment, ?Request $request = null)
    {
        $shopOrderId = $request['merchant_order']??$payment->getOrderId()??'';
        $paynetOrderId = $request['orderid']??'';
        $status = $request['status']??'';

        $merchant_order = $request['merchant_order']??'';
        $payment_order = $payment->getOrderId()??'';

        $this->order = Order::load($payment->getOrderId());

        if (empty($this->params)) {
            $this->params = $this->getPaymentParams($payment);
        }

        $this->setPayneteasyLogger();

        $orderId = $payment->getOrderId();

        $contextRequest = Context::getCurrent()->getRequest();

        // Return from the payment form: show the payment result in the site layout
        $isResultPage = $contextRequest->getQuery('PAYNET_RESULT') === '1';

        // The result page is only for the customer of the order: anyone else goes to the home
        // page, whatever the order and its payment are, and nothing is asked or written
        if ($isResultPage && !$this->isCustomerRequest($this->order, $orderId)) {
            $this->logger->debug("Order {$orderId}: the result page was asked for by someone who is not the customer of the order");
            self::answerOutsider(false);
        }

        if (empty($this->params['PAYNET_LOGIN']) || empty($this->params['PAYNET_CONTROL_KEY']) || empty($this->params['PAYNET_ENDPOINT_ID'])) {
            $this->logger->error('Module not configured');
            require __DIR__ . '/configure.php';
        }

        if ($payment->isPaid()) {
            // Paid: show the status, do not start another payment
            $this->setExtraParams([
                'ERROR' => 'PAID',
                'ORDER_ID' => $orderId,
                'AMOUNT' => CurrencyFormat($payment->getSum(), $this->order->getCurrency()),
                'WINDOW' => $isResultPage,
            ]);
            return $this->showTemplate($payment, "template");
        }

        $queryData = $contextRequest->getQueryList()->toArray(); // GET parameters

        $this->logger->setOption('additionalCommonText', 'init-' . rand(1111, 9999));

        $this->logger->debug(
            __FUNCTION__ . ' > init-data: ', [
            'arguments' => [
                'query' => $queryData,
                'paid' => $payment->getField('PAID')
            ]
        ]);

        $PaynetHandler = new PaynetHandler();

        foreach ($this->getCurrencyList() as $getCurrency) {
            if ($this->order->getCurrency() == $getCurrency) {
                $currency = $getCurrency;
            }
        }

        $orderAmount = CurrencyFormat($payment->getSum(), $currency);

        // The payment is still being processed by the gateway: do not start another one
        if ($isResultPage && $this->order->getField('STATUS_ID') === 'VP') {
            $this->setExtraParams([
                'ERROR' => 'PROCESSING',
                'NOTICE' => 'PROCESSING',
                'ORDER_ID' => $orderId,
                'WINDOW' => $isResultPage,
            ]);
            return $this->showTemplate($payment, "template");
        }

        $redirectUrl = '';
        // The payment block is shown again when the customer reloads: no gateway error
        // text reaches the page, the details go to the log
        $failure = false;
        if ($this->params['PAYNET_PAYMENT_METHOD'] == 'form') {
            // The result page asks the gateway about the order at most once in the window: within
            // it the payment is shown as being processed, without a request to the gateway
            if ($isResultPage
                && PaynetHandler::needsStatusRequest($orderId, $payment->getId(), $this->useLegacyAttempts($payment))
                && !PaynetHandler::claimWindow('o:' . (int)$orderId)) {
                $this->setExtraParams([
                    'ERROR' => 'PROCESSING',
                    'NOTICE' => 'PROCESSING',
                    'ORDER_ID' => $orderId,
                    'WINDOW' => $isResultPage,
                ]);
                return $this->showTemplate($payment, "template");
            }
            // Two views of the block at the same time must not create two forms
            if (!PaynetHandler::lockOrder($orderId)) {
                $this->logger->error("Order {$orderId}: another request is processing the order, no payment form made");
                $this->setExtraParams([
                    'ERROR' => 'PROCESSING',
                    'NOTICE' => 'PROCESSING',
                    'ORDER_ID' => $orderId,
                    'WINDOW' => $isResultPage,
                ]);
                return $this->showTemplate($payment, "template");
            }
            try {
                // The form of the previous attempt still waits for the card: use it,
                // do not start another sale for the same order
                // (only for the amount and currency of the payment now: otherwise no new form is
                // made while that one is open, see below)
                $redirectUrl = PaynetHandler::getOpenPaymentForm(
                    $this->params,
                    $orderId,
                    $payment->getId(),
                    $this->useLegacyAttempts($payment),
                    $payment->getSum(),
                    $payment->getField('CURRENCY') ?: $this->order->getCurrency()
                );
                if ($redirectUrl === null && isset($orderId)) {
                    // An earlier form may be paid already, with the result not recorded
                    // yet, or its status may not be known now: then no new form is made
                    try {
                        $priorAnswer = $this->getOrderStatus($payment, $orderId);
                    } catch (\Throwable $e) {
                        $priorAnswer = ['status' => PaynetHandler::STATUS_UNKNOWN];
                    }
                    $prior = trim((string)($priorAnswer['status'] ?? ''));
                    // A new form only when every earlier attempt is a declined sale, or there is none
                    if (!self::mayStartNewSale($priorAnswer)) {
                        $this->logger->error("Order {$orderId}: an earlier payment attempt is {$prior}, no new payment form");
                        $this->setExtraParams([
                            'ERROR' => $prior === 'processing' ? 'PROCESSING' : 'UNKNOWN',
                            'NOTICE' => $prior === 'processing' ? 'PROCESSING' : 'UNKNOWN',
                            'ORDER_ID' => $orderId,
                            'WINDOW' => $isResultPage,
                        ]);
                        return $this->showTemplate($payment, "template");
                    }
                    $paynetPaymentResponse = $PaynetHandler->getPaynetPaymentResponse(
                        $this->order,
                        $this->params,
                        $orderId,
                        $payment
                    );
                    $redirectUrl = $paynetPaymentResponse['redirect-url'] ?? '';
                }
            } catch (\Throwable $e) {
                $this->logger->error("Order {$orderId}: the payment form was not made: " . $e->getMessage());
                $failure = true;
            } finally {
                PaynetHandler::unlockOrder($orderId);
            }
        } elseif ($this->params['PAYNET_PAYMENT_METHOD'] == 'direct') {
            try {
                // An earlier card payment of this payment that may be paid or is still open (a card
                // payment without an answer is looked up by the order number in getOrderStatus):
                // its status is asked for and recorded under the order lock, the same way as on the
                // return of the customer. The card is asked for again only when every earlier
                // attempt is declined.
                $legacyAttempts = $this->useLegacyAttempts($payment);
                if ($this->hasAmbiguousLegacyAttempts($payment)) {
                    $this->setExtraParams([
                        'ERROR' => 'UNKNOWN',
                        'NOTICE' => 'UNKNOWN',
                        'ORDER_ID' => $orderId,
                        'WINDOW' => $isResultPage,
                    ]);
                    return $this->showTemplate($payment, "template");
                }
                if (PaynetHandler::hasUnknownAttempt($orderId, $payment->getId(), $legacyAttempts)
                    || PaynetHandler::hasOpenAttempt($orderId, $payment->getId(), $legacyAttempts)) {
                    // The result page asks the gateway about the order at most once in the window:
                    // within it the payment is shown as being processed
                    if ($isResultPage && !PaynetHandler::claimWindow('o:' . (int)$orderId)) {
                        $this->setExtraParams([
                            'ERROR' => 'PROCESSING',
                            'NOTICE' => 'PROCESSING',
                            'ORDER_ID' => $orderId,
                            'WINDOW' => $isResultPage,
                        ]);
                        return $this->showTemplate($payment, "template");
                    }
                    $prior = PaynetHandler::STATUS_UNKNOWN;
                    $applied = '';
                    $paidNow = false;
                    $considered = -1;
                    if (PaynetHandler::lockOrder($orderId)) {
                        try {
                            // The order may have been changed while waiting for the lock: read it again
                            $lockedOrder = Order::load($orderId);
                            $lockedPayment = $lockedOrder ? $lockedOrder->getPaymentCollection()->getItemById($payment->getId()) : null;
                            if ($lockedPayment) {
                                $priorStatus = $this->getOrderStatus($lockedPayment, $orderId);
                                $prior = trim((string)($priorStatus['status'] ?? ''));
                                $considered = (int)($priorStatus['module-attempts-considered'] ?? -1);
                                $applied = $this->applyPaymentStatus($lockedOrder, $lockedPayment, $priorStatus, $orderId);
                                // Paid only as saved: the order is read again from the database
                                if ($applied === 'approved') {
                                    $savedOrder = Order::load($orderId);
                                    $savedPayment = $savedOrder ? $savedOrder->getPaymentCollection()->getItemById($payment->getId()) : null;
                                    $paidNow = $savedPayment !== null && $savedPayment->isPaid();
                                }
                            }
                        } catch (\Throwable $e) {
                            $this->logger->error("Order {$orderId}: the earlier payment attempt was not checked: " . $e->getMessage());
                            $prior = PaynetHandler::STATUS_UNKNOWN;
                            $applied = '';
                        } finally {
                            PaynetHandler::unlockOrder($orderId);
                        }
                    }
                    if ($paidNow) {
                        $this->setExtraParams([
                            'ERROR' => 'PAID',
                            'ORDER_ID' => $orderId,
                            'AMOUNT' => CurrencyFormat($payment->getSum(), $this->order->getCurrency()),
                            'WINDOW' => $isResultPage,
                        ]);
                        return $this->showTemplate($payment, "template");
                    }
                    // Card form only after a recorded decline, or when no attempt is left to check (an
                    // attempt whose status could not be read is "not known")
                    $mayPayAgain = $applied === 'declined' || ($prior === '' && $applied === '' && $considered === 0);
                    if (!$mayPayAgain) {
                        // Still processing at the gateway; anything else (an approval that is not recorded
                        // as paid, a refund, an unverified attempt) is "result not known"
                        $inProgress = $prior === 'processing' && $applied === 'processing';
                        $this->setExtraParams([
                            'ERROR' => $inProgress ? 'PROCESSING' : 'UNKNOWN',
                            'NOTICE' => $inProgress ? 'PROCESSING' : 'UNKNOWN',
                            'ORDER_ID' => $orderId,
                            'WINDOW' => $isResultPage,
                        ]);
                        return $this->showTemplate($payment, "template");
                    }
                }
                if (PaynetHandler::hasUnknownAttempt($orderId, $payment->getId(), $this->useLegacyAttempts($payment))) {
                    $this->setExtraParams([
                        'ERROR' => 'UNKNOWN',
                        'NOTICE' => 'UNKNOWN',
                        'ORDER_ID' => $orderId,
                        'WINDOW' => $isResultPage,
                    ]);
                    return $this->showTemplate($payment, "template");
                }
                // The card form names the payment: an order may have several payments
                $formQuery = '?ORDER_ID='.(int)$orderId.'&PAYNET_PAYMENT='.(int)$payment->getId()
                    .'&rt='.PaynetHandler::returnToken($orderId, (string)($this->params['PAYNET_CONTROL_KEY'] ?? ''));
                $protocol = 'https';
                $host = \Paynet\Pay\PaynetHandler::getSiteHost();
                // The form goes to the module's own script in /bitrix/tools/: it takes the
                // card out of the request that the Bitrix payment handler writes to its log.
                // Without that script the card would reach the log: no card form is shown.
                if (PaynetHandler::ensureCardScript()) {
                    $redirectUrl = "{$protocol}://{$host}/bitrix/tools/payneteasy_3ds.php".$formQuery;
                } else {
                    $this->logger->error("Order {$orderId}: /bitrix/tools/payneteasy_3ds.php is missing and could not be copied, the card form is not shown. Copy install/bitrix/tools/payneteasy_3ds.php to /bitrix/tools/");
                    $failure = true;
                }
            } catch (\Throwable $e) {
                $this->logger->error("Order {$orderId}: the card form was not prepared: " . $e->getMessage());
                $failure = true;
            }
        }

        $requestError = 'OK';
        if ($failure) {
            $requestError = 'GLOBAL';
        } elseif (isset($paynetPaymentResponse['error-code']) && $paynetPaymentResponse['error-code'] > 0) {
            $requestError = 'REQUEST';
        }

        $args = [
            'ACTION_URL' => $redirectUrl,
            'PARAMS' => [],
            'AMOUNT' => $orderAmount,
            'ERROR' => $requestError
        ];

        $args['WINDOW'] = false;
        if ($this->params['PAYNET_NEW_WINDOW'] === 'Y' || $isResultPage) {
            $args['WINDOW'] = true;
        }

        // Back from the payment form, but the order is not paid
        if ($isResultPage) {
            $args['NOTICE'] = $this->order->getField('STATUS_ID') === 'VP' ? 'PROCESSING' : 'NOT_PAID';
            if ($args['NOTICE'] === 'NOT_PAID' && $contextRequest->getQuery('PAYNET_NOTICE') === 'PROCESSING') {
                $args['NOTICE'] = 'PROCESSING';
                $args['ERROR'] = 'PROCESSING';
            }
            if ($args['NOTICE'] === 'NOT_PAID' && PaynetHandler::hasUnknownAttempt($orderId, $payment->getId(), $this->useLegacyAttempts($payment))) {
                $args['NOTICE'] = 'UNKNOWN';
                $args['ERROR'] = 'UNKNOWN';
            }
            $args['ORDER_ID'] = $orderId;
        }

        $this->setExtraParams($args);

        return $this->showTemplate($payment, "template");
    }


    public function getPaymentIdFromRequest(Request $request)
    {
        $this->setPayneteasyLogger();

        // The customer returns through the module's return script, which marks the return
        // (PAYNET_RETURN): an outdated copy of the script is replaced first
        try {
            PaynetHandler::ensureReturnScript();
        } catch (\Throwable $e) {
            $this->logger->error('The return script was not checked: ' . $e->getMessage());
        }

        // The module tables are brought up to date once, before an order is loaded or locked
        // (no DDL later in the request); a failure shows up below as a temporary error
        PaynetHandler::upgradeSchema();

        // Gateway notifications of this version carry the flag in their address
        $flag = $request->get('PAYNET_CALLBACK');
        $flagged = is_scalar($flag) && (string)$flag === '1';

        // The kind of the request is found before the order is locked, the gateway is asked or
        // anything is written: a request signed by the gateway; the customer of the order (the
        // return token of the order, or the order of the signed-in user or of this session);
        // anyone else. The order is only read here (the Bitrix core has read it already to
        // find this payment system).
        try {
            $shopOrderId = self::getRequestOrderId($request);
            $order = $shopOrderId > 0 ? Order::load($shopOrderId) : null;
            $payment = $order ? self::findRequestPayment($order, $request) : null;
            if ($payment !== null && empty($this->params)) {
                $this->params = $this->getPaymentParams($payment);
            }
            $signed = $payment !== null && PaynetHandler::isSignedCallback($this->params, $shopOrderId, $request);
            // A request with the notification flag but without the gateway signature is not from
            // the gateway (the customer return never carries the flag)
            $owner = !$signed && !$flagged && $payment !== null
                && (PaynetHandler::isReturnTokenValid($shopOrderId, $request->get('rt'), (string)($this->params['PAYNET_CONTROL_KEY'] ?? ''))
                    || PaynetHandler::isOrderOfCurrentCustomer($order));
        } catch (\Throwable $e) {
            $this->logger->error('The result request was not read: ' . $e->getMessage());
            // A gateway notification is sent again; the customer gets no error page
            if ($flagged) {
                self::answerCallback(503);
            }
            self::answerOutsider(false);
        }

        if (!$signed && !$owner) {
            // Anyone else gets the same answer for any order number: nothing is locked, asked or
            // written (a payment of another module, a notification without a valid signature,
            // an address without the return token of the order)
            $this->logger->debug("Order {$shopOrderId}: a result request that is not signed and not from the customer of the order, not processed");
            self::answerOutsider($flagged);
        }

        // A notification signed by the gateway is answered with an HTTP code, not a page:
        // the gateway stops sending it only after HTTP 200.
        // Sales made before 1.1.17 get the notification without the flag. It is told from the
        // customer return: the gateway sends it as a GET request without cookies, and the
        // customer comes through the return script, which marks the return.
        $returnMark = $request->get('PAYNET_RETURN');
        $markedReturn = is_scalar($returnMark) && (string)$returnMark === '1';
        $legacyCallback = $signed && !$flagged && !$markedReturn
            && strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? '')) === 'GET'
            && empty($_COOKIE);
        $isCallback = $signed && ($flagged || $legacyCallback);

        // A signed notification is not limited by the window of the order, but the same
        // notification (the same signature) is processed at most once in the window: a repeat
        // is asked to come later
        if ($isCallback) {
            $control = $request->get('control');
            try {
                $fresh = PaynetHandler::claimWindow('n:' . strtolower(trim(is_scalar($control) ? (string)$control : '')));
            } catch (\Throwable $e) {
                $this->logger->error("Order {$shopOrderId}: the notification window was not checked: " . $e->getMessage());
                $fresh = true;
            }
            if (!$fresh) {
                $this->logger->debug("Order {$shopOrderId}: the same notification was processed a moment ago, the gateway is asked to repeat it");
                self::answerCallback(503, 3);
            }
        }

        // A notification is applied to the Bitrix payment its attempt belongs to (the payment id
        // stored with the attempt). An attempt stored without a payment id (earlier versions) is
        // used only when the order has a single PaynetEasy payment.
        if ($isCallback) {
            try {
                $value = $request->get('orderid');
                $notifiedId = is_scalar($value) ? trim((string)$value) : '';
                $attempt = PaynetHandler::getAttemptPayment($shopOrderId, $notifiedId);
                if ($attempt['found']) {
                    $owner = $attempt['payment_id'] !== null
                        ? $order->getPaymentCollection()->getItemById($attempt['payment_id'])
                        : (self::countPaynetPayments($order) === 1 ? $payment : null);
                    if ($owner === null || !self::isPaynetPayment($owner)
                        || (int)$owner->getField('PAY_SYSTEM_ID') !== (int)$payment->getField('PAY_SYSTEM_ID')) {
                        // Which payment it belongs to is not certain here: left to the merchant
                        $this->logger->error("Order {$shopOrderId}: the notified payment {$notifiedId} can not be bound to one payment of the order, order not changed");
                        $noted = PaynetHandler::notifyMerchantOnce($shopOrderId, null, 'unbound|' . $notifiedId,
                            'PaynetEasy: the gateway sent a notification about the payment ' . preg_replace('/\D/', '', $notifiedId)
                            . ', which can not be bound to one payment of this order. The order was not changed: check the payment in the PaynetEasy back office.',
                            'PAYNET_NOTIFICATION_NOT_BOUND');
                        self::answerCallback($noted ? 200 : 503);
                    }
                    $payment = $owner;
                }
            } catch (\Throwable $e) {
                $this->logger->error("Order {$shopOrderId}: the payment of the notification was not found: " . $e->getMessage());
                self::answerCallback(503);
            }
        }

        try {
            // After the status check the customer sees the payment page with the result
            // (a real page of the shop, it does not depend on the URL rewrite settings)
            $successUrl = '/personal/order/payment/?ORDER_ID='.(int)$shopOrderId
                .'&PAYMENT_ID='.urlencode((string)$payment->getField('ACCOUNT_NUMBER'))
                .'&PAYNET_RESULT=1'
                .'&rt='.PaynetHandler::returnToken($shopOrderId, (string)($this->params['PAYNET_CONTROL_KEY'] ?? ''));
            $failUrl = $successUrl;

            $protocol = PaynetHandler::getSiteScheme();
            $host = \Paynet\Pay\PaynetHandler::getSiteHost();
            $successUrl = "{$protocol}://{$host}{$successUrl}";
            $failUrl = "{$protocol}://{$host}{$failUrl}";
        } catch (\Throwable $e) {
            $this->logger->error("Order {$shopOrderId}: the result page address was not made: " . $e->getMessage());
            if ($isCallback) {
                self::answerCallback(503);
            }
            return false;
        }

        // The customer of the order (the return token or the session) asks the gateway about the
        // order at most once in the window: within it the result page shows the order as it is,
        // without a request to the gateway. A card sent by the signed-in customer of the order is
        // always processed and does not take the window (the return after 3-D Secure may come
        // within it); a new sale is guarded by the attempts of the payment. A customer return
        // signed by the gateway is always processed too (its status is applied only here): only
        // the same signed return repeated within the window is not.
        if (!$isCallback) {
            try {
                $cardRequest = ($this->params['PAYNET_PAYMENT_METHOD'] ?? '') == 'direct'
                    && count(PaynetHandler::getSubmittedCard()) === count(PaynetHandler::CARD_FIELDS)
                    && PaynetHandler::isOrderOwnerRequest($order);
                if ($cardRequest) {
                    $mayAsk = true;
                } elseif ($signed) {
                    $control = $request->get('control');
                    $mayAsk = PaynetHandler::claimWindow('r:' . strtolower(trim(is_scalar($control) ? (string)$control : '')));
                } else {
                    $mayAsk = PaynetHandler::claimWindow('o:' . (int)$shopOrderId);
                }
            } catch (\Throwable $e) {
                $this->logger->error("Order {$shopOrderId}: the status window was not checked: " . $e->getMessage());
                $mayAsk = true;
            }
            if (!$mayAsk) {
                $this->logger->debug("Order {$shopOrderId}: the gateway was asked about the order (or this signed return was processed) a moment ago, the order is shown as it is");
                // No notice in the address: the result page applies the window itself and shows
                // the payment as being processed only while the window is taken
                LocalRedirect($successUrl, true);
                return false;
            }
        }

        // The customer return and the gateway callback come at the same time:
        // one request at a time checks and changes an order.
        try {
            $locked = PaynetHandler::lockOrder($shopOrderId);
        } catch (\Throwable $e) {
            $this->logger->error("Order {$shopOrderId}: the order lock failed: " . $e->getMessage());
            $locked = false;
        }
        if (!$locked) {
            $this->logger->error("Order {$shopOrderId}: another request is processing the order, order not changed");
            // Not processed: the gateway sends the notification again
            if ($isCallback) {
                self::answerCallback(503);
            }
            LocalRedirect($failUrl, true);
            return false;
        }

        $status = '';
        $html = '';
        $callbackCode = 503;
        // The 3-D Secure page is only for the request that carried the card of the customer
        $cardSent = false;
        $cardResultUnknown = false;
        try {
            // The order may have been changed while waiting for the lock: read it again
            $paymentId = $payment->getId();
            $order = Order::load($shopOrderId);
            $payment = $order ? $order->getPaymentCollection()->getItemById($paymentId) : null;
            if (!$payment) {
                if ($isCallback) {
                    PaynetHandler::unlockOrder($shopOrderId);
                    self::answerCallback(503);
                }
                return false;
            }

            $isDirect = $this->params['PAYNET_PAYMENT_METHOD'] == 'direct';

            // A signed gateway notification may bring the gateway id of a direct sale
            // whose answer was lost; it is taken only after the gateway confirms it
            $adopted = 'none';
            if ($isDirect) {
                $adopted = PaynetHandler::adoptCallbackAttempt($this->params, $shopOrderId, $paymentId, $request);
            }

            if ($isDirect) {
                $PaynetHandler = new PaynetHandler();
                $hasCard = count(PaynetHandler::getSubmittedCard()) === count(PaynetHandler::CARD_FIELDS);
                // Only the customer of the order may start a payment with a card
                if ($hasCard && !PaynetHandler::isOrderOwnerRequest($order)) {
                    $this->logger->error("Order {$shopOrderId}: card payment request not from the order customer, ignored");
                    $hasCard = false;
                }
                // A repeated submit of the card form must not send another sale
                // A new sale only when every earlier attempt is a confirmed decline, or there is none
                if ($hasCard) {
                    if ($payment->isPaid()) {
                        $priorStatus = 'approved';
                    } elseif ($this->hasAmbiguousLegacyAttempts($payment)) {
                        $priorStatus = PaynetHandler::STATUS_UNKNOWN;
                    } else {
                        $priorAnswer = $this->getOrderStatus($payment, $shopOrderId);
                        $priorStatus = self::mayStartNewSale($priorAnswer) ? '' : (trim((string)($priorAnswer['status'] ?? '')) ?: PaynetHandler::STATUS_UNKNOWN);
                    }
                    if ($priorStatus !== '') {
                        $this->logger->error("Order {$shopOrderId}: a payment attempt is already {$priorStatus}, the card form is not sent again");
                        $hasCard = false;
                    }
                }
                if ($hasCard) {
                    $paynetPaymentResponse = $PaynetHandler->getPaynetPaymentResponse(
                        $order,
                        $this->params,
                        $shopOrderId,
                        $payment
                    );
                    $cardSent = true;
                    $this->logger->debug(
                        __FUNCTION__ . ' > direct: ', [
                        'arguments' => [
                            'paynetPaymentResponse' => $paynetPaymentResponse,
                        ]
                    ]);
                }
            }

            $paynetStatusOrder = $this->getOrderStatus($payment, $shopOrderId);

            // Right after the sale the gateway may not have the 3-D Secure page yet: the status
            // is asked again for a few seconds, until the page or a final status comes
            $saleId = $cardSent ? trim((string)($paynetPaymentResponse['paynet-order-id'] ?? '')) : '';
            // Only the sale of this request is asked, and each request is limited to the time left
            if ($saleId !== '' && trim((string)($paynetStatusOrder['status'] ?? '')) === 'processing'
                && empty($paynetStatusOrder['html'])
                && trim((string)($paynetStatusOrder['paynet-order-id'] ?? '')) === $saleId) {
                $deadline = microtime(true) + self::THREE_D_SECURE_WAIT;
                $saleFinal = false;
                while (true) {
                    $left = $deadline - microtime(true);
                    if ($left < 2) {
                        break;
                    }
                    usleep(1000000);
                    $answer = PaynetHandler::getAttemptStatus($this->params, $shopOrderId, $saleId, max(1, (int)floor($left - 1)));
                    if ($answer === null) {
                        // Not read: the payment stays "being processed"
                        break;
                    }
                    if (trim((string)$answer['status']) !== 'processing') {
                        $saleFinal = true;
                        break;
                    }
                    if (!empty($answer['html'])) {
                        $paynetStatusOrder['html'] = $answer['html'];
                        break;
                    }
                }
                if ($saleFinal) {
                    // The sale got a final status meanwhile: the payment status is read again
                    $paynetStatusOrder = $this->getOrderStatus($payment, $shopOrderId);
                }
            }

            $this->logger->debug(
                __FUNCTION__ . ' > direct: ', [
                'arguments' => [
                    'paynetStatusOrder' => $paynetStatusOrder,
                ]
            ]);

            $status = $this->applyPaymentStatus($order, $payment, $paynetStatusOrder, $shopOrderId);

            // The gateway asks for 3-D Secure for the sale of this request: show its page,
            // it returns the customer here
            if ($saleId !== '' && $status === 'processing' && !empty($paynetStatusOrder['html'])
                && trim((string)($paynetStatusOrder['paynet-order-id'] ?? '')) === $saleId) {
                $html = $paynetStatusOrder['html'];
            }

            if ($isCallback) {
                $callbackCode = $this->getCallbackAnswer($request, $order, $payment, $shopOrderId, $status, $paynetStatusOrder, $adopted);
            }
        } catch (\Throwable $e) {
            // The customer sees the result page, not an error page; the details are in the log
            $this->logger->error("Order {$shopOrderId}: the request was not completed: " . $e->getMessage());
            // A signed gateway notification gets an error answer: the gateway repeats it
            if ($isCallback) {
                PaynetHandler::unlockOrder($shopOrderId);
                self::answerCallback(503);
            }
            $status = '';
            $html = '';
            // The sale of this request got its id but the status is not known: not "pay again"
            if ($cardSent) {
                $cardResultUnknown = true;
            }
        } finally {
            PaynetHandler::unlockOrder($shopOrderId);
        }

        if ($isCallback) {
            self::answerCallback($callbackCode);
        }

        if ($html !== '') {
            echo $html;
            die();
        }

        // Show the result page (for a payment in progress: "being processed";
        // redirecting back to this handler would loop while the gateway keeps the status)
        if ($cardResultUnknown) {
            // Only a text on the result page: the payment of this request is being processed
            $failUrl .= '&PAYNET_NOTICE=PROCESSING';
        }
        LocalRedirect(in_array($status, ['approved', 'processing'], true) ? $successUrl : $failUrl, true);

        return false;
    }


    /**
     * HTTP answer to a signed gateway notification (agreed 15.12 and 22.12):
     * 200 when it is processed or left for the merchant with a note; 503 only when the status
     * of the notified attempt itself is not read or not final, or a final status was not
     * saved; 400 when the notified payment is not an attempt of the order. Other attempts of
     * the order that are open or can not be checked do not make the gateway repeat it.
     */
    private function getCallbackAnswer(Request $request, $order, $payment, $shopOrderId, string $applied, array $statusOrder, string $adopted = 'none'): int
    {
        $value = $request->get('orderid');
        $notified = is_scalar($value) ? trim((string)$value) : '';
        if (!PaynetHandler::isOrderAttempt($shopOrderId, $notified)) {
            // A lost sale that could not be checked now: the notification is repeated. 400 only
            // when there is nothing to adopt or the gateway says it is not a sale of this order.
            if ($adopted === 'unknown') {
                $this->logger->error("Order {$shopOrderId}: the notified payment could not be checked yet");
                return 503;
            }
            $this->logger->error("Order {$shopOrderId}: the notified payment is not an attempt of the order");
            return 400;
        }

        // The own verified status of the notified attempt
        $statuses = isset($statusOrder['module-attempt-statuses']) && is_array($statusOrder['module-attempt-statuses'])
            ? $statusOrder['module-attempt-statuses'] : [];
        $final = ['approved', 'declined', 'filtered', 'error', 'refunded'];
        if (!isset($statuses[$notified])) {
            // Not checked for the payment (another attempt decided it first, or its answer could
            // not be verified then): its own status is asked for directly and decides only the
            // answer. It is not applied over the payment state already saved (a late decline of
            // an old attempt must not change the state set by a newer one).
            $answer = PaynetHandler::getAttemptStatus($this->params, $shopOrderId, $notified);
            $ownStatus = $answer !== null ? trim((string)$answer['status']) : '';
            if (!in_array($ownStatus, $final, true)) {
                return 503;
            }
            $ownType = strtolower(trim((string)($answer['transaction-type'] ?? '')));
            if ($ownStatus === 'approved' && in_array($ownType, ['', 'sale'], true) && !$payment->isPaid()) {
                // An approved sale the payment state does not show: left to the merchant
                return $this->noteMerchant($shopOrderId, $payment, $answer,
                    'PaynetEasy: the payment ' . $this->gatewayId($answer) . ' is approved, but the order payment is not marked paid by it.'
                    . ' The order was not changed: check the payments in the PaynetEasy back office.',
                    'PAYNET_APPROVAL_NOT_RECORDED') ? 200 : 503;
            }

            return 200;
        }
        $own = (string)$statuses[$notified];
        if (!in_array($own, $final, true)) {
            // Not final yet
            return 503;
        }

        // A final status chosen for the payment that was not recorded (the order or a required
        // note was not saved) is repeated. Otherwise it is done, or the payment waits for
        // another attempt that this notification is not about.
        if ($applied === '' && in_array(trim((string)($statusOrder['status'] ?? '')), $final, true)) {
            return 503;
        }

        return 200;
    }


    /**
     * The payment of the order this request is about: the one named by the
     * plugin's own URLs, otherwise the order's unpaid PaynetEasy payment.
     */
    private static function findRequestPayment($order, Request $request)
    {
        $collection = $order->getPaymentCollection();

        $requested = $request->get('PAYNET_PAYMENT');
        if (is_scalar($requested) && ctype_digit((string)$requested)) {
            $item = $collection->getItemById((int)$requested);
            if ($item && self::isPaynetPayment($item)) {
                return $item;
            }
        }

        // Use the order's existing PaynetEasy payment; creating a new one on every
        // return or callback left the original payment unpaid and added duplicates
        $payment = null;
        foreach ($collection as $item) {
            if (self::isPaynetPayment($item)) {
                $payment = $item;
                if (!$item->isPaid()) {
                    break;
                }
            }
        }

        return $payment;
    }


    /**
     * TRUE when a new sale may start after the status of the earlier attempts: every attempt
     * is a declined sale (declined, filtered or error of a sale), or there is no attempt.
     */
    private static function mayStartNewSale(array $answer): bool
    {
        $status = trim((string)($answer['status'] ?? ''));
        if ($status === '') {
            return (int)($answer['module-attempts-considered'] ?? -1) === 0;
        }

        return in_array($status, PaynetHandler::FINAL_DECLINED, true)
            && in_array(strtolower(trim((string)($answer['transaction-type'] ?? ''))), ['', 'sale'], true);
    }


    private static function countPaynetPayments($order): int
    {
        $count = 0;
        foreach ($order->getPaymentCollection() as $item) {
            if (self::isPaynetPayment($item)) {
                $count++;
            }
        }

        return $count;
    }


    private static function isPaynetPayment($payment): bool
    {
        return $payment->getPaySystem() && $payment->getPaySystem()->getField('ACTION_FILE') === 'payneteasypayments';
    }


    /**
     * Applies the gateway status to the payment and the order.
     * Called under the order lock, with the order just read from the database.
     *
     * @return string approved, processing, refunded or declined; ignored for a final answer that
     *                is deliberately not applied; empty when there is no final answer or it was not saved
     */
    private function applyPaymentStatus($order, $payment, $paynetStatusOrder, $shopOrderId): string
    {
        $status = isset($paynetStatusOrder['status']) ? trim((string)$paynetStatusOrder['status']) : '';
        $type = strtolower(trim((string)($paynetStatusOrder['transaction-type'] ?? '')));

        // An approved refund, chargeback, cancel or void is never a payment. A refund whose
        // refunded total (total-reversal-amount) covers the paid amount is a completed refund
        // (e.g. one whose result was not known when it was sent); anything else is left to
        // the merchant with a note.
        if ($status === 'approved' && !in_array($type, ['', 'sale'], true)) {
            // The order is already refunded by the module (VR): nothing to reconcile, no note
            if ($type === 'reversal' && $order->getField('STATUS_ID') === 'VR') {
                return 'refunded';
            }
            if ($type === 'reversal' && $this->isRefundedInFull($payment, $paynetStatusOrder)) {
                $status = 'refunded';
            } else {
                $this->logger->error("Order {$shopOrderId}: an approved {$type} that is not a verified full refund, order not changed");
                // A note that was not saved: not recorded, a notification is repeated
                return $this->noteMerchant($shopOrderId, $payment, $paynetStatusOrder,
                    'PaynetEasy: the gateway reports an approved ' . $type . ' of the payment ' . $this->gatewayId($paynetStatusOrder)
                    . ' (refunded total: ' . $this->noteValue($paynetStatusOrder['total-reversal-amount'] ?? '') . ').'
                    . ' The order was not changed: check the payment in the PaynetEasy back office.',
                    'PAYNET_REFUND_NOT_RECONCILED') ? 'ignored' : '';
            }
        }

        if ($status === 'approved' && $this->isPaidInFull($payment, $paynetStatusOrder)) {
            // A declined attempt (VC) does not block a later approved payment;
            // a paid payment and the order status set since then are left as they are
            if (!$payment->isPaid() && $order->getField('STATUS_ID') !== 'VR'
                && !$this->setTransaction($payment, 'Y', $this->getPaidStatus())) {
                // Bitrix did not save the payment: the customer is not told it is paid
                return '';
            }
            return 'approved';
        }

        // Approved for another amount or currency, or not for the sale: a final answer that
        // the module does not apply (asking again does not change it)
        if ($status === 'approved') {
            $this->logger->error("Order {$shopOrderId}: the approved answer does not match the payment, order not changed");
            if (!$payment->isPaid() && !$this->noteMerchant($shopOrderId, $payment, $paynetStatusOrder,
                    'PaynetEasy: the payment ' . $this->gatewayId($paynetStatusOrder) . ' is approved for '
                    . $this->noteValue($paynetStatusOrder['amount'] ?? '') . ' ' . $this->noteValue($paynetStatusOrder['currency'] ?? '')
                    . ', which does not match this payment. The order was not changed: check the payment in the PaynetEasy back office.',
                    'PAYNET_AMOUNT_MISMATCH')) {
                return '';
            }
            return 'ignored';
        }

        // Statuses the module may replace: the new order status and its own ones.
        // A status set by the shop is kept, and a paid payment of the order is not
        // made unpaid by the result of another transaction (e.g. a declined refund).
        $mayChange = !$payment->isPaid() && in_array($order->getField('STATUS_ID'), ['N', 'VP', 'VC'], true);

        if ($status === 'processing') {
            // processing is not a final status: keep the payment unpaid, mark as pending
            if ($mayChange && $order->getField('STATUS_ID') !== 'VP'
                && !$this->setTransaction($payment, 'N', 'VP')) {
                return '';
            }
            return 'processing';
        }

        if ($status === 'refunded') {
            if ($order->getField('STATUS_ID') === 'VR') {
                return 'refunded';
            }
            // Several attempts of the order: a refund is not reconciled automatically
            if ((int)($paynetStatusOrder['module-attempt-count'] ?? 1) > 1) {
                $this->logger->error("Order {$shopOrderId}: a refund of one of several payment attempts, order not changed");
                return $this->noteMerchant($shopOrderId, $payment, $paynetStatusOrder,
                    'PaynetEasy: the payment ' . $this->gatewayId($paynetStatusOrder) . ' is refunded, and the order has several payment attempts.'
                    . ' The order was not changed: check the payments in the PaynetEasy back office.',
                    'PAYNET_REFUND_NOT_RECONCILED') ? 'ignored' : '';
            }
            // The order is cancelled only when this payment is its only payment: another payment
            // of the order (of any payment system) is left to the merchant
            $payments = 0;
            foreach ($order->getPaymentCollection() as $item) {
                $payments++;
            }
            if ($payments !== 1) {
                $this->logger->error("Order {$shopOrderId}: a full refund of a payment of an order with other payments, order not changed");
                return $this->noteMerchant($shopOrderId, $payment, $paynetStatusOrder,
                    'PaynetEasy: the payment ' . $this->gatewayId($paynetStatusOrder) . ' is refunded in full, and the order has other payments.'
                    . ' The order was not cancelled: check the order and the PaynetEasy back office.',
                    'PAYNET_REFUND_NOT_RECONCILED') ? 'ignored' : '';
            }
            if (!$this->setTransaction($payment, 'N', 'VR', 'Y')) {
                return '';
            }
            return 'refunded';
        }

        if (in_array($status, ['declined', 'error', 'filtered'], true)) {
            // Only a declined sale is a failed payment: a declined refund, chargeback, cancel and
            // so on is left to the merchant (no VC, no new sale)
            if (!in_array($type, ['', 'sale'], true)) {
                $this->logger->error("Order {$shopOrderId}: a {$status} {$type}, order not changed");
                return $this->noteMerchant($shopOrderId, $payment, $paynetStatusOrder,
                    'PaynetEasy: the gateway reports a ' . $this->noteValue($status) . ' ' . $type . ' of the payment ' . $this->gatewayId($paynetStatusOrder)
                    . '. The order was not changed: check the payment in the PaynetEasy back office.',
                    'PAYNET_OPERATION_NOT_RECONCILED') ? 'ignored' : '';
            }
            if ($mayChange && $order->getField('STATUS_ID') !== 'VC') {
                // Declined attempt: the order stays open for another payment
                if (!$this->setTransaction($payment, 'N', 'VC')) {
                    return '';
                }
            }
            return 'declined';
        }

        // status query failed or returned no final status: leave the order untouched
        $this->logger->error("Order {$shopOrderId}: no final status from gateway, order not changed");

        return '';
    }


    public function getCurrencyList()
    {
        return [
            'RUB',
            'EUR',
            'USD'
        ];
    }


    private static function getRequestOrderId(Request $request): int
    {
        $orderId = $request->get('merchant_order') ?? $request->get('ORDER_ID') ?? '';
        if (!ctype_digit((string)$orderId)) {
            return 0;
        }

        return (int)$orderId;
    }


    public static function isMyResponse(Request $request, $paySystemId)
    {
        $orderId = self::getRequestOrderId($request);
        if ($orderId <= 0) {
            return false;
        }

        $order = Order::load($orderId);
        if (!$order) {
            return false;
        }

        return in_array((int)$paySystemId, array_map('intval', $order->getPaymentSystemId()), true);
    }


    public function processRequest(Payment $payment, Request $request)
    {
        if (empty($this->params)) {
            $this->params = $this->getPaymentParams($payment);
        }

        $this->setPayneteasyLogger();
        $this->logger->setOption('additionalCommonText', 'webhook-' . rand(1111, 9999));

        $shopOrderId = self::getRequestOrderId($request) ?: (int)$payment->getOrderId();

        if (!PaynetHandler::lockOrder($shopOrderId)) {
            $this->logger->error("Order {$shopOrderId}: another request is processing the order, order not changed");
            return 'ok';
        }

        try {
            // The order may have been changed while waiting for the lock: read it again
            $order = Order::load($shopOrderId);
            $payment = $order ? $order->getPaymentCollection()->getItemById($payment->getId()) : null;
            if ($payment) {
                $paynetStatusOrder = $this->getOrderStatus($payment, $shopOrderId);
                $this->applyPaymentStatus($order, $payment, $paynetStatusOrder, $shopOrderId);
            }
        } catch (\Throwable $e) {
            $this->logger->error("Order {$shopOrderId}: the request was not completed: " . $e->getMessage());
        } finally {
            PaynetHandler::unlockOrder($shopOrderId);
        }

        return 'ok';
    }


    /**
     * Called by Bitrix from Payment::setReturn('P'): Bitrix itself marks the
     * payment unpaid when MONEY_LEAVING is returned and the caller saves the order.
     */
    public function refund(Payment $payment, $refundableSum): ServiceResult
    {
        $this->setPayneteasyLogger();
        $this->logger->setOption('additionalCommonText', 'refund-' . rand(1111, 9999));
        $result = new ServiceResult();
        if (empty($this->params)) {
            $this->params = $this->getParamsBusValue($payment);
        }

        $sum = (float)$refundableSum > 0 ? $refundableSum : $payment->getSum();
        try {
            $refund = PaynetHandler::setPaymentRefund($this->params, $payment->getOrderId(), $sum, $payment->getField('CURRENCY'), $payment->getId(),
                $payment->getSum(), $payment->getField('CURRENCY') ?: $payment->getCollection()->getOrder()->getCurrency());
        } catch (\Throwable $e) {
            // The refund request did not leave (a request that left without an answer is
            // reported as 'unknown' below), e.g. no connection, or the module tables are not
            // updated yet: no tables are changed here, since the refund may run inside the order save
            $this->logger->error("Order {$payment->getOrderId()}: the refund was not sent: " . $e->getMessage());
            $result->addError(new Error('PaynetEasy: the refund was not sent. Open the PaynetEasy module settings page once, then try again, or check the payment in the PaynetEasy back office.'));
            return $result;
        }

        if (isset($refund['error-code'])) {
            $result->addError(new Error((string)$refund['error-message']));
            return $result;
        }

        // The refund request left, but its answer was lost: the refund may have been made. The
        // payment stays paid, and the module sends no other refund of it until the gateway shows
        // the result (the attempt is marked refund pending)
        if (($refund['refund-state'] ?? '') === 'unknown') {
            $text = 'PaynetEasy: the refund request was sent, but its result is not known.'
                . ' Do not send it again: check the refund in the PaynetEasy back office.';
            $this->logger->error("Order {$payment->getOrderId()}: refund sent, result unknown");
            PaynetHandler::notifyMerchantOnce($payment->getOrderId(), $payment->getId(),
                'refund-unknown|' . $this->noteValue($refund['paynet-order-id'] ?? '') . '|' . time(), $text, 'PAYNET_REFUND_RESULT_UNKNOWN');
            $result->addError(new Error($text));
            return $result;
        }

        // The gateway accepted the request but has not confirmed the refund yet.
        // This is not an error (the request must not be sent again) and not a
        // completed refund: the payment stays paid, the order is marked for the admin.
        if (($refund['refund-state'] ?? '') !== 'approved') {
            $this->logger->error("Order {$payment->getOrderId()}: refund accepted by the gateway, result unknown");
            $this->markRefundPending($payment);
            return $result;
        }

        $result->setOperationType(ServiceResult::MONEY_LEAVING);

        // VR keeps the order from being marked paid again by the approved reversal status
        $order = $payment->getCollection()->getOrder();
        if ($order->getField('STATUS_ID') !== 'VR') {
            $order->setField('STATUS_ID', 'VR');
        }

        return $result;
    }


    /**
     * Tells the admin (a marker on the order) that the refund result is unknown.
     */
    private function markRefundPending(Payment $payment): void
    {
        try {
            $warning = new \Bitrix\Sale\Result();
            $warning->addWarning(new \Bitrix\Sale\ResultWarning(
                'PaynetEasy: the refund request was accepted by the gateway, the result is not known yet.'
                . ' Do not send it again: check the transaction in the PaynetEasy back office.',
                'PAYNET_REFUND_RESULT_UNKNOWN'
            ));
            \Bitrix\Sale\EntityMarker::addMarker($payment->getCollection()->getOrder(), $payment, $warning);
            $payment->setField('MARKED', 'Y');
        } catch (\Throwable $e) {
            $this->logger->error("Order {$payment->getOrderId()}: the refund notice was not added: " . $e->getMessage());
        }
    }


    /**
     * Payment attempts stored by earlier versions have no payment id. They are used for a
     * payment only when it is the order's single PaynetEasy payment: otherwise it is not
     * certain which payment such an attempt belongs to (see hasAmbiguousLegacyAttempts).
     */
    private function useLegacyAttempts($payment): bool
    {
        return self::countPaynetPayments($payment->getCollection()->getOrder()) === 1;
    }

    /**
     * TRUE when the order has several PaynetEasy payments and an attempt stored without a
     * payment id that may be paid or open: its owner is not certain, so the payment neither
     * takes it nor starts a new sale ("result not known"; the merchant gets a note).
     */
    private function hasAmbiguousLegacyAttempts($payment): bool
    {
        $order = $payment->getCollection()->getOrder();
        if (self::countPaynetPayments($order) === 1 || !PaynetHandler::hasLegacyOpenAttempts($order->getId())) {
            return false;
        }
        PaynetHandler::notifyMerchantOnce($order->getId(), $payment->getId(), 'legacy-ambiguous|' . (int)$payment->getId(),
            'PaynetEasy: this order has several PaynetEasy payments and a card payment attempt stored by an earlier module version'
            . ' without the payment it belongs to. Card payment of this payment is blocked: check the payments in the PaynetEasy back office.',
            'PAYNET_ATTEMPT_NOT_BOUND');

        return true;
    }


    private function setPayneteasyLogger(): void
    {
        $logger = PaynetEasyLogger::getInstance();
        $this->logger = $logger
            ->setOption('showBacktrace', true)
            ->setOption('maskSensitiveData', true)
            ->setLogFilePath(dirname(__DIR__, 1) . '/logs/payneteasy-' . date('d-m-Y') . '.log')
            ->setCustomRecording(function($message) use ($logger) {
                if (
                    isset($this->params['PAYNET_DEBUG_MODE']) &&
                    $this->params['PAYNET_DEBUG_MODE'] === 'Y'
                ) $logger->writeToFile($message);
            }, PaynetEasyLogger::LOG_LEVEL_DEBUG);
    }


    private function getPaymentParams(Payment $payment): array
    {
        if (empty($this->params)) {
            $this->params = $this->getParamsBusValue($payment);
        }
        $service = $this->service->getFieldsValues();

        return [
            'PAYNET_DEBUG_MODE' => $this->params['PAYNET_DEBUG_MODE'],
            'PAYNET_LOGIN' => $this->params['PAYNET_LOGIN'],
            'PAYNET_CONTROL_KEY' => $this->params['PAYNET_CONTROL_KEY'],
            'PAYNET_ENDPOINT_ID' => $this->params['PAYNET_ENDPOINT_ID'],
            'PAYNET_SANDBOX' => $this->params['PAYNET_SANDBOX'],
            'PAYNET_ORDER_STATUS' => $this->params['PAYNET_ORDER_STATUS'],
            'PAYNET_PAYMENT_METHOD' => $this->params['PAYNET_PAYMENT_METHOD'],
            'PAYNET_THREE_D_SECURE' => $this->params['PAYNET_THREE_D_SECURE'],
            'PAYNET_LIVE_URL' => $this->params['PAYNET_LIVE_URL'],
            'PAYNET_SANDBOX_URL' => $this->params['PAYNET_SANDBOX_URL'],
            'PAYNET_NEW_WINDOW' => $service['NEW_WINDOW'],
        ];
    }


    private function getOrderStatus($payment, $orderId)
    {
        $this->setPayneteasyLogger();

        if (empty($orderId)) {
            $orderId = $payment->getField('ORDER_ID');
        }

        if (empty($this->params)) {
            $this->params = $this->getPaymentParams($payment);
        }
        
        // Only the attempts of this payment: an order may have several payments
        $response = PaynetHandler::getOrderInfo(
            $this->params,
            $orderId,
            $payment->getId(),
            $this->useLegacyAttempts($payment)
        );

        return $response;
    }


    /**
     * True if the approved sale covers this payment: same amount and currency.
     * Otherwise the payment is not marked paid (the order may have been changed).
     */
    private function isPaidInFull($payment, array $status): bool
    {
        $amount = trim((string)($status['amount'] ?? ''));
        $currency = strtoupper(trim((string)($status['currency'] ?? '')));
        // Only an approved sale is a payment (not a refund, chargeback, cancel or void)
        if (!in_array(strtolower(trim((string)($status['transaction-type'] ?? ''))), ['', 'sale'], true)) {
            $this->logger->error("Order {$payment->getOrderId()}: the approved transaction is not a sale, not marked paid");
            return false;
        }
        $paid = is_numeric($amount)
            && $currency === strtoupper((string)($payment->getField('CURRENCY') ?: $payment->getCollection()->getOrder()->getCurrency()))
            && (int)round((float)$amount * 100) === (int)round((float)$payment->getSum() * 100);
        if (!$paid) {
            $this->logger->error("Order {$payment->getOrderId()}: approved {$amount} {$currency} does not match the payment {$payment->getSum()}, not marked paid");
        }
        return $paid;
    }


    /**
     * TRUE if the refunded total of the gateway covers the sale (its amount and currency:
     * stored with the attempt, otherwise the gateway's initial-amount, see
     * PaynetHandler::getSaleAmount), and that sale is the amount and currency of this
     * payment. No amount known, or another one: FALSE (the merchant gets a note instead).
     */
    private function isRefundedInFull($payment, array $status): bool
    {
        $totalValue = is_scalar($status['total-reversal-amount'] ?? null) ? trim((string)$status['total-reversal-amount']) : '';
        if (!preg_match('/^[0-9]+(\.[0-9]+)?$/', $totalValue)) {
            return false;
        }
        $sale = PaynetHandler::getSaleAmount($status);
        if ($sale === null) {
            return false;
        }
        $paymentCurrency = strtoupper((string)($payment->getField('CURRENCY') ?: $payment->getCollection()->getOrder()->getCurrency()));

        return $sale['currency'] === $paymentCurrency
            && $sale['cents'] === (int)round((float)$payment->getSum() * 100)
            && (int)round((float)$totalValue * 100) >= $sale['cents'];
    }

    /**
     * One private note for the merchant per payment id, operation and status.
     */
    private function noteMerchant($shopOrderId, $payment, array $status, string $text, string $code): bool
    {
        $key = 'status|' . $this->gatewayId($status)
            . '|' . strtolower(trim((string)($status['transaction-type'] ?? '')))
            . '|' . trim((string)($status['status'] ?? ''));

        return PaynetHandler::notifyMerchantOnce($shopOrderId, $payment->getId(), $key, $text, $code);
    }

    /**
     * The gateway id of a status answer, for a note (digits only).
     */
    private function gatewayId(array $status): string
    {
        return $this->noteValue($status['paynet-order-id'] ?? '');
    }

    /**
     * A short gateway value for a note: letters, digits and a few signs only.
     */
    private function noteValue($value): string
    {
        $value = is_scalar($value) ? preg_replace('/[^A-Za-z0-9 ._-]/', '', substr(trim((string)$value), 0, 32)) : '';

        return $value !== '' ? $value : '?';
    }


    /**
     * Order status for a paid order: the "Order status" setting of the payment system,
     * or P when it is not set or names the new order status or a status of the module.
     */
    private function getPaidStatus(): string
    {
        $status = trim((string)($this->params['PAYNET_ORDER_STATUS'] ?? ''));

        return $status === '' || in_array($status, ['N', 'VP', 'VC', 'VR'], true) ? 'P' : $status;
    }

    /**
     * Changes the payment and the order status and saves the order.
     *
     * @return bool FALSE if Bitrix did not accept or save the change (it is logged)
     */
    private function setTransaction($payment, $isPaid, $statusId, $isCanceled = null): bool
    {
        $this->logger->debug(
            __FUNCTION__ . " Status for order {$payment->getOrderId()} change to {$statusId}", );

        // Complete transaction, change payment status and mark order to paid
        $results = [$payment->setPaid($isPaid)];
        $payment->setField('PAID', $isPaid);
        if ($isCanceled == 'Y') $payment->getOrder()->setField('CANCELED', $isCanceled);
        $payment->getOrder()->setField('STATUS_ID', $statusId);
        $results[] = $payment->getOrder()->save();

        foreach ($results as $result) {
            if (is_object($result) && method_exists($result, 'isSuccess') && !$result->isSuccess()) {
                $this->logger->error(
                    "Order {$payment->getOrderId()}: the change to {$statusId} was not saved: " . implode('; ', $result->getErrorMessages())
                );
                return false;
            }
        }

        return true;
    }


    /**
     * Answers a gateway notification with an HTTP code and ends the request.
     * 200: processed; 503: not processed, the gateway sends it again;
     * 400: not a valid notification of the order.
     *
     * @param int $retryAfter Seconds for the Retry-After header of a 503 answer
     * @return never
     */
    private static function answerCallback(int $code, int $retryAfter = 60)
    {
        http_response_code($code);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        if ($code === 503) {
            header('Retry-After: ' . max(1, $retryAfter));
        }
        echo $code === 200 ? 'OK' : ($code === 503 ? 'RETRY' : 'BAD REQUEST');
        die();
    }

    /**
     * The answer to a result request of anyone else (no valid gateway signature, no valid return
     * token, not the customer of the order): the same for any order number, given without
     * locking the order, asking the gateway or writing anything. A notification gets 400, a
     * browser goes to the home page of the site.
     *
     * @return never
     */
    private static function answerOutsider(bool $notification)
    {
        if ($notification) {
            self::answerCallback(400);
        }
        LocalRedirect(defined('SITE_DIR') ? SITE_DIR : '/', true);
        die();
    }

    /**
     * TRUE when this request comes from the customer of the order: the return token of the order
     * in the address, or the order of the signed-in user or of this session.
     */
    private function isCustomerRequest($order, $orderId): bool
    {
        $token = Context::getCurrent()->getRequest()->get('rt');

        return PaynetHandler::isReturnTokenValid($orderId, $token, (string)($this->params['PAYNET_CONTROL_KEY'] ?? ''))
            || PaynetHandler::isOrderOfCurrentCustomer($order);
    }

    private function checkPayGatewayAnswer($orderStatus, $orderId)
    {
        if (isset($orderStatus['error-message'])) {
            $this->logger->error("Order {$orderId} take error code: {$orderStatus['error-code']}");
            $failUrl = '/bitrix/tools/sale_ps_fail.php?ORDER_ID='.$orderId;
            $protocol = PaynetHandler::getSiteScheme();
            $host = \Paynet\Pay\PaynetHandler::getSiteHost();
            $failUrl = "{$protocol}://{$host}{$failUrl}";
            LocalRedirect($failUrl, true);
        } else {
            $this->logger->error("Order {$orderId} not paid");
        }
    }

}