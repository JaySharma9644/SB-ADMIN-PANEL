<?php

namespace App\Http\Controllers;

use App\Helpers\CommonHelper;
use App\Http\Controllers\Controller;
use App\Models\Country;
use App\Models\Order;
use App\Models\OrderStatusList;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\WalletTransaction;
use App\Plugins\Dto\PaymentOutcome;
use App\Services\Payments\GatewayPaymentLookup;
use App\Services\Payments\PaymentSettlementService;
use App\Services\PaypalService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use App\Support\WebhookLog;
class WebhookController extends Controller
{
    private static function wlog(string $level, string $message, array $context = []): void
    {
        WebhookLog::write($level, $message, $context);
    }

    /**
     * Payment failed / expired: record a FAILED transaction row (mirroring the
     * success branch, which previously left failures with no ledger entry) and
     * notify the customer that their order was cancelled. Shared across every
     * gateway webhook — pass the gateway's Transaction::$type* constant.
     */
    private static function recordFailedPayment($order_id, string $txn_id, string $message, ?string $txnType = null): void
    {
        // Behaviour moved verbatim into PaymentSettlementService so plugin gateways
        // record a failure exactly the way the core ones do. Every existing caller
        // keeps working through this wrapper.
        app(PaymentSettlementService::class)->orderPaymentFailed($order_id, $txn_id, $message, $txnType);
    }

    /**
     * Wallet recharge payment failed via a gateway webhook: record a FAILED
     * wallet_transaction row (the success path branches one; failures stored nothing)
     * and notify the customer. Shared across every gateway — pass the gateway's
     * Transaction::$paymentType* constant. Idempotent on txn_id.
     */
    private static function recordFailedWalletRecharge($userId, $amount, string $txnId, string $paymentType, $countryId): void
    {
        // Same move as recordFailedPayment: one implementation, in the settlement service.
        app(PaymentSettlementService::class)->walletRechargeFailed($userId, $amount, $txnId, $paymentType, $countryId);
    }

    private static function gatewaySecrets(string $key): array
    {
        $out = [];
        foreach (Country::query()->get(['id', 'payment_gateways']) as $country) {
            $value = trim((string) (CommonHelper::countryPaymentGateways($country)[$key] ?? ''));
            if ($value !== '') {
                $out[$value] = true;
            }
        }
        return array_keys($out);
    }

    /** Midtrans: signature_key = sha512(order_id . status_code . gross_amount . server key). */
    private static function midtransSigned(array $n): bool
    {
        $sig = (string) ($n['signature_key'] ?? '');
        if ($sig === '') {
            return false;
        }
        $base = (string) ($n['order_id'] ?? '') . (string) ($n['status_code'] ?? '') . (string) ($n['gross_amount'] ?? '');
        foreach (self::gatewaySecrets('midtrans_server_key') as $key) {
            if (hash_equals(hash('sha512', $base . $key), $sig)) {
                return true;
            }
        }
        return false;
    }

    /** Cashfree: x-webhook-signature = base64(hmac_sha256(timestamp . raw body, secret key)). */
    private static function cashfreeSigned(Request $request): bool
    {
        $sig = (string) $request->header('x-webhook-signature', '');
        $ts = (string) $request->header('x-webhook-timestamp', '');
        if ($sig === '' || $ts === '') {
            return false;
        }
        $raw = (string) $request->getContent();
        foreach (self::gatewaySecrets('cashfree_secret_key') as $key) {
            if (hash_equals(base64_encode(hash_hmac('sha256', $ts . $raw, $key, true)), $sig)) {
                return true;
            }
        }
        return false;
    }

    /** PayTabs: the "signature" header = hmac_sha256(raw body, server key). */
    private static function paytabsSigned(Request $request): bool
    {
        $sig = strtolower((string) $request->header('signature', ''));
        if ($sig === '') {
            return false;
        }
        $raw = (string) $request->getContent();
        foreach (self::gatewaySecrets('paytabs_secret_key') as $key) {
            if (hash_equals(hash_hmac('sha256', $raw, $key), $sig)) {
                return true;
            }
        }
        return false;
    }

    /** 'paid', 'pending' or 'failed', from the fields Midtrans documents for this. */
    private static function midtransState(array $n): string
    {
        // The signature covers status_code, not transaction_status, so both must agree.
        $status = strtolower((string) ($n['transaction_status'] ?? ''));
        if (in_array($status, ['settlement', 'capture'], true) && (string) ($n['status_code'] ?? '') !== '200') {
            return 'pending';
        }
        if ($status === 'settlement' || ($status === 'capture' && strtolower((string) ($n['fraud_status'] ?? 'accept')) === 'accept')) {
            return 'paid';
        }
        return in_array($status, ['deny', 'cancel', 'expire', 'failure'], true) ? 'failed' : 'pending';
    }

    /**
     * A first filter only: is this a currency any country has this gateway set to charge in?
     * The decision is the settlement's, which compares the payment's currency with that one
     * order's (or wallet country's) currency (PaymentSettlementService::currencyRefused).
     */
    private static function currencyConfigured(string $settingKey, ?string $currency): bool
    {
        $configured = array_map('strtoupper', self::gatewaySecrets($settingKey));

        return empty($currency) || empty($configured) || in_array(strtoupper($currency), $configured, true);
    }

    private static function stripeCurrency($event): ?string
    {
        $currency = $event->data->object->currency ?? null;

        return $currency ? strtoupper((string) $currency) : null;
    }

    /** The gateway gave money back: for a recharge, or for an order. One path for all gateways. */
    private static function applyGatewayRefund(int $orderId, string $txnId, float $refunded, bool $isFull, ?string $refundId = null): void
    {
        app(PaymentSettlementService::class)->applyGatewayRefund($orderId, $txnId, $refunded, $isFull, $refundId);
    }

    private static function unsigned(string $gateway)
    {
        self::wlog('error', "{$gateway} callback refused: missing or invalid signature.");
        return response()->json(['status' => 0, 'message' => 'invalid_signature'], 401);
    }

    public function stripeWebhook(Request $request)
    {

        // Stripe credentials are country-wise now, but the webhook endpoint is global.
        // Identify the country by trying each Stripe-enabled country's webhook secret
        // until the signature verifies — that country's keys are right for this event.
        $payload = @file_get_contents('php://input');
        $sig_header = $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '';
        $event = null;
        $stripe_secret_key = '';

        $peek = json_decode((string) $payload, true);
        $metaCountryId = $peek['data']['object']['metadata']['country_id'] ?? null;
        if ($metaCountryId) {
            $c = Country::find($metaCountryId);
            if ($c) {
                $g = CommonHelper::countryPaymentGateways($c);
                $endpoint_secret = $g['stripe_webhook_secret_key'] ?? '';
                $secret = $g['stripe_secret_key'] ?? '';
                if ($endpoint_secret && $secret) {
                    try {
                        $event = \Stripe\Webhook::constructEvent($payload, $sig_header, $endpoint_secret);
                        $stripe_secret_key = $secret;
                    } catch (\Stripe\Exception\SignatureVerificationException $e){}
                }
            }
        }

        foreach ($event ? [] : Country::whereNotNull('payment_gateways')->get() as $c) {
            $g = CommonHelper::countryPaymentGateways($c);
            $endpoint_secret = $g['stripe_webhook_secret_key'] ?? '';
            $secret = $g['stripe_secret_key'] ?? '';
            if (!$endpoint_secret || !$secret) {
                continue;
            }
            try {
                $event = \Stripe\Webhook::constructEvent($payload, $sig_header, $endpoint_secret);
                $stripe_secret_key = $secret;
                break;
            } catch (\UnexpectedValueException $e) {
                // Malformed payload — same for every zone, bail out.
                http_response_code(400);
                exit();
            } catch (\Stripe\Exception\SignatureVerificationException $e) {
                // Wrong zone's secret — try the next zone.
                continue;
            } 
        }

        if (!$event && !empty($peek['id']) && str_starts_with((string) $peek['id'], 'evt_')) {
            $eventId = (string) $peek['id'];
            $candidates = [];
            if ($metaCountryId && ($mc = Country::find($metaCountryId))) {
                $candidates[$mc->id] = $mc;
            }
            foreach (Country::whereNotNull('payment_gateways')->get() as $cc) {
                $candidates[$cc->id] = $cc;
            }
            foreach ($candidates as $cc) {
                $sk = CommonHelper::countryPaymentGateways($cc)['stripe_secret_key'] ?? '';
                if (!$sk) {
                    continue;
                }
                try {
                    \Stripe\Stripe::setApiKey($sk);
                    $fetched = \Stripe\Event::retrieve($eventId);
                    if ($fetched && ($fetched->id ?? '') === $eventId) {
                        $event = $fetched;
                        $stripe_secret_key = $sk;
                        self::wlog('info', 'Stripe Webhook : verified via event re-fetch (country ' . $cc->id . ').');
                        break;
                    }
                } catch (\Throwable $e) {
                    // Wrong account's key for this event id — try the next country.
                    continue;
                }
            }
        }

        if (!$event) {
            self::wlog('info', "Stripe Webhook : no zone secret verified the signature. Skip.");
            http_response_code(400);
            exit();
        }

        \Stripe\Stripe::setApiKey($stripe_secret_key);

        // Resolve metadata - for charge events, metadata lives on the payment intent, not the charge
        $metadata = $event->data->object->metadata ?? null;
        $txn_id = "";
        $order_id = 0;
        $user_id = 0;
        $amount = 0;
        $transaction = null;

        if (!empty($event->data->object)) {
            $txn_id = $event->data->object->payment_intent ?? $event->data->object->id ?? "";
            $amount = $event->data->object->amount ?? 0;
            $event->data->object->balance_transaction ?? 0;

            // For charge events, metadata is on the payment intent - fetch it via Stripe API
            if (!empty($txn_id) && (empty($metadata) || count((array)$metadata) === 0) && isset($event->data->object->payment_intent)) {
                try {
                    $stripe = new \Stripe\StripeClient($stripe_secret_key);
                    $paymentIntent = $stripe->paymentIntents->retrieve($txn_id);
                    $metadata = $paymentIntent->metadata ?? null;
                } catch (\Exception $e) {
                    self::wlog('error', 'Stripe Webhook: Failed to fetch payment intent metadata: ' . $e->getMessage());
                }
            }

            // Try to find existing transaction by txn_id
            if (!empty($txn_id)) {
                $transaction = Transaction::where('txn_id', $txn_id)->first();
                if ($transaction) {
                    $order_id = $transaction['order_id'];
                    $user_id = $transaction['user_id'];
                }
            }

            if (!$transaction && !empty($metadata)) {
                $order_id = $metadata->order_id ?? 0;
                $user_id = $metadata->user_id ?? 0;

                if (!empty($order_id) && is_numeric($order_id) && empty($user_id)) {
                    $order_data = Order::where('id', $order_id)->first();
                    $user_id = $order_data['user_id'] ?? 0;
                }
            }
        }

        // Handle wallet refill pattern: wallet-refill-user-{user_id}-{timestamp}-{random}
        if (!empty($order_id) && !is_numeric($order_id) && strpos($order_id, "wallet-refill-user") !== false) {
            $temp = explode("-", $order_id);
            if (isset($temp[3]) && is_numeric($temp[3]) && !empty($temp[3])) {
                $user_id = $temp[3];
            }
        }

        if (in_array($event->type, ['charge.succeeded', 'payment_intent.succeeded'])) {
            // Stripe charges in the currency the store configured.
            if (!self::currencyConfigured('stripe_currency_code', self::stripeCurrency($event))) {
                self::wlog('error', 'Stripe payment in an unexpected currency refused', ['txn' => $txn_id]);
                echo json_encode(['error' => true, 'transaction_status' => $event->type, 'message' => 'unexpected_currency']);
                return false;
            }
            if (!empty($order_id)) {
                /* Wallet recharge — credit the current-location country wallet. */
                if (strpos($order_id, "wallet-refill-user") !== false) {
                    // Country from the metadata (or the identifier marker), current-location.
                    $rechargeCid = ($metadata->country_id ?? null) ?: CommonHelper::parseRechargeCountryId($order_id);
                    $rechargeMeta = CommonHelper::rechargeWalletMeta($rechargeCid, $user_id);
                    $walletAmount = (float) $amount / CommonHelper::stripeUnit(self::stripeCurrency($event));

                    // Through the shared path, so only a successful row counts as already done:
                    // a declined try must not swallow the credit of the retry that worked.
                    if ($user_id && $walletAmount > 0) {
                        $reference = 'wallet-' . date('YmdHis') . '-' . $user_id . CommonHelper::rechargeCountrySuffix($rechargeMeta['country_id']);
                        $result = app(PaymentSettlementService::class)->settle(
                            PaymentOutcome::success($reference, (string) $txn_id, $walletAmount, [], self::stripeCurrency($event)),
                            Transaction::$typeStripe,
                            Transaction::$paymentTypeStripe
                        );
                        if (empty($result['ok'])) {
                            self::wlog('error', 'Stripe wallet recharge refused: ' . ($result['message'] ?? ''), ['user' => $user_id]);
                        }
                    }
                } else {
                    /* process the order and mark it as received, through the shared guards */
                    $order = Order::withTrashed()->where('id', $order_id)->first();
                    if ($order) {
                        $result = app(PaymentSettlementService::class)->settle(
                            PaymentOutcome::success('order-' . $order->id . '-' . $order->user_id, (string) $txn_id, ((float) $amount) / CommonHelper::stripeUnit(self::stripeCurrency($event)), [], self::stripeCurrency($event)),
                            Transaction::$typeStripe,
                            Transaction::$paymentTypeStripe
                        );
                        if (empty($result['ok'])) {
                            self::wlog('error', 'Stripe settlement refused: ' . ($result['message'] ?? ''), ['order' => $order->id]);
                        }
                    }
                }
            } else {
                self::wlog('info', "Stripe Webhook Order id not found : ", [$event]);
            }
            $response['error'] = false;
            $response['transaction_status'] = $event->type;
            $response['message'] = "Transaction successfully done";
            echo json_encode($response);
            return false;
            exit();
        } elseif (in_array($event->type, ['charge.failed', 'payment_intent.payment_failed', 'payment_intent.canceled'])) {
            if (!empty($order_id) && strpos((string) $order_id, 'wallet-refill-user') !== false) {
                $cid = ($metadata->country_id ?? null) ?: CommonHelper::parseRechargeCountryId($order_id);
                self::recordFailedWalletRecharge($user_id, $amount / CommonHelper::stripeUnit(self::stripeCurrency($event)), $txn_id, Transaction::$paymentTypeStripe, $cid);
            } else {
                // Cancels only while the order still waits for payment (see the service).
                self::recordFailedPayment($order_id, $txn_id, 'txn_payment_failed');
            }

            $response['error'] = true;
            $response['transaction_status'] = $event->type;
            $response['message'] = "Transaction is failed. ";
            self::wlog('info', 'Stripe Webhook | Transaction is failed --> ', [$event]);
            echo json_encode($response);
            return false;
            exit();
        } elseif ($event->type == 'charge.pending') {
            $response['error'] = false;
            $response['transaction_status'] = $event->type;
            $response['message'] = "Waiting customer to finish transaction ";
            self::wlog('info', 'Stripe Webhook | Waiting customer to finish transaction --> ', [$event]);
            echo json_encode($response);
            return false;
            exit();
        } elseif ($event->type == 'charge.expired') {
            if (!empty($order_id) && strpos((string) $order_id, 'wallet-refill-user') !== false) {
                $cid = ($metadata->country_id ?? null) ?: CommonHelper::parseRechargeCountryId($order_id);
                self::recordFailedWalletRecharge($user_id, $amount / CommonHelper::stripeUnit(self::stripeCurrency($event)), $txn_id, Transaction::$paymentTypeStripe, $cid);
            } elseif (!empty($order_id)) {
                // Cancels only while the order still waits for payment (see the service).
                self::recordFailedPayment($order_id, $txn_id, 'txn_payment_expired');
            }

            $response['error'] = true;
            $response['transaction_status'] = $event->type;
            $response['message'] = "Transaction is expired.";
            self::wlog('info', 'Stripe Webhook | Transaction is expired --> ', [$event]);
            echo json_encode($response);
            return false;
            exit();
        } elseif ($event->type == 'charge.refunded') {
            // Only a full refund of a paid order that has not reached the customer cancels it.
            $object = $event->data->object;
            self::applyGatewayRefund(
                is_numeric($order_id) ? (int) $order_id : 0,
                (string) $txn_id,
                ((float) ($object->amount_refunded ?? 0)) / CommonHelper::stripeUnit(self::stripeCurrency($event)),
                !empty($object->refunded)
            );

            $response['error'] = true;
            $response['transaction_status'] = $event->type;
            $response['message'] = "Transaction is refunded.";
            self::wlog('info', 'Stripe Webhook | Transaction is refunded --> ', [$event]);
            echo json_encode($response);
            return false;
            exit();
        } elseif (in_array($event->type, ['payment_intent.requires_action', 'payment_intent.created', 'payment_intent.processing', 'charge.updated'])) {
            // Informational events - no action needed
            self::wlog('info', 'Stripe Webhook | Acknowledged event: ' . $event->type);
            $response['error'] = false;
            $response['transaction_status'] = $event->type;
            $response['message'] = "Event acknowledged.";
            echo json_encode($response);
            return false;
            exit();
        } else {
            $response['error'] = true;
            $response['transaction_status'] = $event->type;
            $response['message'] = "Transaction could not be detected.";
            self::wlog('info', 'Stripe Webhook | Unhandled event type: ' . $event->type);
            echo json_encode($response);
            return false;
            exit();
        }

        http_response_code(200);
    }

    /* ================= Midtrans ================= */

    public function midtransWebhook(Request $request)
    {
        $notification = $request->all();
        if (!self::midtransSigned($notification)) {
            return self::unsigned('Midtrans');
        }

        try {
            $refundStatus = strtolower((string) ($notification['transaction_status'] ?? ''));
            if (in_array($refundStatus, ['refund', 'partial_refund'], true)) {
                $parts = explode('-', (string) ($notification['order_id'] ?? ''));
                $orderId = ($parts[0] ?? '') === 'order' ? (int) ($parts[1] ?? 0) : 0;
                $amount = (float) ($notification['refund_amount'] ?? $notification['gross_amount'] ?? 0);
                self::applyGatewayRefund(
                    $orderId,
                    (string) ($notification['transaction_id'] ?? ''),
                    $amount,
                    $refundStatus === 'refund',
                    isset($notification['refund_key']) ? (string) $notification['refund_key'] : null
                );

                return CommonHelper::responseSuccess('refund_recorded');
            }

            $midtransState = self::midtransState($notification);
            if ($midtransState === 'pending') {
                return CommonHelper::responseSuccess('payment_pending');
            }
            // Midtrans only charges rupiah; anything else is not a payment we asked for.
            if ($midtransState === 'paid' && strtoupper((string) ($notification['currency'] ?? 'IDR')) !== 'IDR') {
                self::wlog('error', 'Midtrans payment in an unexpected currency refused');

                return CommonHelper::responseError('unexpected_currency');
            }
            if ($midtransState === 'paid') {
                $result = app(PaymentSettlementService::class)->settle(
                    PaymentOutcome::success(
                        (string) $notification['order_id'],
                        (string) ($notification['transaction_id'] ?? ''),
                        (float) ($notification['gross_amount'] ?? 0),
                        $notification,
                        strtoupper((string) ($notification['currency'] ?? 'IDR'))
                    ),
                    Transaction::$typeMidtrans,
                    Transaction::$paymentTypeMidtrans
                );
                if (empty($result['ok'])) {
                    self::wlog('error', 'Midtrans settlement refused: ' . ($result['message'] ?? ''));

                    return CommonHelper::responseError("Invalid Order Id");
                }

                return CommonHelper::responseSuccess($result['message'] ?? 'payment_settled');
            } else {
                $order_id = $notification['order_id'];
                $explode = explode('-', $order_id);
                if ($explode[0] == 'order') {
                    // recordFailedPayment cancels only an order still waiting for payment.
                    self::recordFailedPayment($explode[1], $notification['transaction_id'] ?? '', 'txn_payment_failed', Transaction::$typeMidtrans);
                } elseif ($explode[0] == 'wallet') {
                    self::recordFailedWalletRecharge($explode[2] ?? null, (float) ($notification['gross_amount'] ?? 0), $notification['transaction_id'] ?? '', Transaction::$paymentTypeMidtrans, CommonHelper::parseRechargeCountryId($explode));
                }
            }
        } catch (\Exception $e) {
            self::wlog('error', "Error processing Midtrans callback: " . $e->getMessage());
            return CommonHelper::responseError("An error occurred while processing the callback.");
        }
    }

    /* ================= Cashfree ================= */

    public function cashfreeWebhook(Request $request)
    {

        $notification = $request->all();
        if (!self::cashfreeSigned($request)) {
            return self::unsigned('Cashfree');
        }

        // Cashfree sends REFUND_STATUS_WEBHOOK with data.refund, and
        // AUTO_REFUND_STATUS_WEBHOOK with data.auto_refund; both name the original payment by
        // cf_payment_id, the id our payment success recorded. Amounts are in rupees, one
        // refund each; cf_refund_id makes a repeat delivery count once. These events used to
        // fall into the payment-failure branch and fail on a missing field.
        $eventType = strtoupper((string) ($notification['type'] ?? ''));
        if (in_array($eventType, ['REFUND_STATUS_WEBHOOK', 'AUTO_REFUND_STATUS_WEBHOOK'], true)) {
            $refund = $notification['data']['refund'] ?? $notification['data']['auto_refund'] ?? [];
            if (strtoupper((string) ($refund['refund_status'] ?? '')) !== 'SUCCESS') {
                return CommonHelper::responseSuccess('refund_not_final');
            }
            $result = app(PaymentSettlementService::class)->gatewayRefundById(
                'cashfree',
                (string) ($refund['cf_refund_id'] ?? $refund['refund_id'] ?? ''),
                (string) ($refund['cf_payment_id'] ?? ''),
                (float) ($refund['refund_amount'] ?? 0)
            );
            self::wlog('info', 'Cashfree refund: ' . $result, ['payment' => (string) ($refund['cf_payment_id'] ?? '')]);

            return CommonHelper::responseSuccess('refund_' . $result);
        }
        if (str_starts_with($eventType, 'DISPUTE')) {
            // Chargebacks are settled with the bank, not here: a person looks at them.
            self::wlog('warning', 'Cashfree dispute received', ['type' => $eventType]);

            return CommonHelper::responseSuccess('dispute_logged');
        }

        try {
            // NOTE: '??' binds looser than '==', so the old inline condition mis-parsed.
            // Read the status explicitly (order status, else payment status).
            $paymentStatus = $notification['data']['order']['transaction_status']
                ?? $notification['data']['payment']['payment_status']
                ?? '';
            if ($paymentStatus === 'SUCCESS') {
                // transaction
                $order_id = $notification['data']['link_id'] ?? $notification['data']['order']['order_tags']['link_id'] ?? $notification['data']['order']['order_id'] ?? '';

                self::wlog('info', "Cashfree Callback - link_id/order_id: " . $order_id);

                $explode = explode('-', $order_id);
                self::wlog('info', "Cashfree Callback - Exploded parts: " . json_encode($explode));

                // Idempotency: Cashfree delivers the webhook more than once (retries +
                // separate order/payment events). Skip if this txn is already recorded,
                // returning 200 so Cashfree stops retrying.
                $cfTxnId = $notification['data']['order']['transaction_id'] ?? $notification['data']['payment']['cf_payment_id'] ?? '';
                if ($cfTxnId && app(PaymentSettlementService::class)->alreadyRecorded((string) $cfTxnId)) {
                    self::wlog('info', "Cashfree Callback - duplicate ignored for txn_id: " . $cfTxnId);
                    return CommonHelper::responseSuccess('already_processed');
                }

                if ($explode[0] == 'order' || $explode[0] == 'wallet') {
                    self::wlog('info', "Cashfree Callback {$explode[0]}: " . print_r($notification, true));

                    // One settle path for every gateway, core and plugin alike: this is
                    // the code that used to live inline here (see
                    // PaymentSettlementService), so behaviour is unchanged.
                    $amount = (float) ($notification['data']['order']['order_amount']
                        ?? $notification['data']['payment']['payment_amount'] ?? 0);

                    $result = app(PaymentSettlementService::class)->settle(
                        PaymentOutcome::success($order_id, (string) $cfTxnId, $amount, $notification, $notification['data']['order']['order_currency'] ?? null),
                        Transaction::$typeCashfree,
                        Transaction::$paymentTypeCashfree
                    );

                    if (empty($result['ok'])) {
                        self::wlog('error', 'Cashfree settlement failed: ' . ($result['message'] ?? ''));

                        return CommonHelper::responseError($result['message'] ?? 'settlement_failed');
                    }
                }
            } else {
                $order_id = $notification['data']['order']['order_tags']['link_id'];
                $explode = explode('-', $order_id);
                if ($explode[0] == 'order') {
                    // recordFailedPayment cancels only an order still waiting for payment.
                    $cfTxnId = $notification['data']['payment']['cf_payment_id'] ?? ($notification['data']['order']['transaction_id'] ?? '');
                    self::recordFailedPayment($explode[1], (string) $cfTxnId, 'txn_payment_failed', Transaction::$typeCashfree);
                } elseif ($explode[0] == 'wallet') {
                    $cfAmt = $notification['data']['order']['order_amount'] ?? ($notification['data']['payment']['payment_amount'] ?? 0);
                    $cfTxnId = $notification['data']['payment']['cf_payment_id'] ?? ($notification['data']['order']['transaction_id'] ?? '');
                    self::recordFailedWalletRecharge($explode[2] ?? null, $cfAmt, (string) $cfTxnId, Transaction::$paymentTypeCashfree, CommonHelper::parseRechargeCountryId($explode));
                }
            }
        } catch (\Exception $e) {
            self::wlog('error', "Error processing Cashfree callback: " . $e->getMessage());
            return CommonHelper::responseError("An error occurred while processing the callback.");
        }
    }

    public function cashfreeRedirect(Request $request)
    {
        $order_id = (string) $request->order;
        self::wlog('info', 'Cashfree Redirect - received', ['order' => $order_id]);
        $explode = explode('-', $order_id);
        $status = Transaction::$statusFailed; // safe default when the ref can't be parsed
        try {
            if (($explode[0] ?? '') === 'order' && isset($explode[1], $explode[2])) {
                $order_status = Order::where('id', $explode[1])->where('user_id', $explode[2])->value('active_status');
                $status = $order_status != OrderStatusList::$cancelled
                    ? (Transaction::where('order_id', $explode[1])->where('user_id', $explode[2])->value('status') ?? Transaction::$statusFailed)
                    : Transaction::$statusFailed;
            } elseif (($explode[0] ?? '') === 'wallet' && isset($explode[1], $explode[2])) {
                $formattedDateTime = Carbon::createFromFormat('YmdHis', $explode[1])->format('Y-m-d H:i:s');
                $status = WalletTransaction::where('transaction_date', $formattedDateTime)->where('user_id', $explode[2])->value('status') ?? 'failed';
            } else {
                self::wlog('error', 'Cashfree Redirect - unparseable ref', ['order' => $order_id]);
            }
        } catch (\Throwable $e) {
            self::wlog('error', 'Cashfree Redirect - error: ' . $e->getMessage(), ['order' => $order_id]);
        }

        self::wlog('info', 'Cashfree Redirect - resolved', ['order' => $order_id, 'status' => $status]);

        $website_url = Setting::get_value('website_url') ?? "";
        if (isset($website_url) && !empty($website_url)) {
            $redirect_url = $website_url . '/web-payment-status?status=' . $status . '&type=' . ($explode[0] ?? '') . '&order_id=' . ($explode[1] ?? '') . '&payment_method=Cashfree';
            return redirect($redirect_url);
        } else {
            return redirect()->route('/', ['status' => $status]);
        }
    }

    /* ================= Paytabs ================= */

    public function paytabsWebhook(Request $request)
    {

        $notification = $request->all();
        if (!self::paytabsSigned($request)) {
            return self::unsigned('PayTabs');
        }
        $website_url = Setting::get_value('website_url') ?? "";

        try {

            $tranType = strtolower((string) ($notification['tran_type'] ?? 'sale'));
            // A refund (or a void, always of the whole amount) arrives as its own transaction:
            // tran_ref is the refund's, previous_tran_ref the sale's, tran_total this refund
            // in major units. Approved ones are applied once, by their own tran_ref.
            if (in_array($tranType, ['refund', 'void'], true)) {
                $approved = strtoupper((string) ($notification['payment_result']['response_status'] ?? $notification['response_status'] ?? '')) === 'A';
                $original = (string) ($notification['previous_tran_ref'] ?? '');
                if (!$approved || $original === '') {
                    self::wlog('warning', 'PayTabs ' . $tranType . ' not applied', ['approved' => $approved, 'tran_ref' => $notification['tran_ref'] ?? '']);

                    return CommonHelper::responseSuccess('refund_not_applied');
                }
                $sale = Transaction::where('txn_id', $original)->where('status', Transaction::$statusSuccess)->value('amount')
                    ?? WalletTransaction::where('txn_id', $original)->where('type', 'credit')->value('amount');
                $amount = $tranType === 'void' ? (float) $sale : (float) ($notification['tran_total'] ?? $notification['cart_amount'] ?? 0);
                $result = app(PaymentSettlementService::class)->gatewayRefundById('paytabs', (string) ($notification['tran_ref'] ?? ''), $original, $amount);
                self::wlog('info', 'PayTabs ' . $tranType . ': ' . $result, ['sale' => $original]);

                return CommonHelper::responseSuccess('refund_' . $result);
            }
            if (!in_array($tranType, ['sale', 'capture'], true)) {
                self::wlog('info', 'PayTabs callback ignored: ' . $tranType);

                return CommonHelper::responseSuccess('ignored');
            }
            if ($notification['payment_result']['response_status'] == 'A') {
                $order_id = (string) $notification['cart_id'];
                $explode = explode('-', $order_id);
                $isWallet = $explode[0] === 'wallet';

                // One settle path for every gateway: same guards as the rest.
                $result = app(PaymentSettlementService::class)->settle(
                    PaymentOutcome::success(
                        $order_id,
                        (string) ($notification['tran_ref'] ?? ''),
                        (float) ($notification['tran_total'] ?? 0),
                        $notification,
                        $notification['tran_currency'] ?? null
                    ),
                    Transaction::$typePaytabs,
                    Transaction::$paymentTypePaytabs
                );
                if (empty($result['ok'])) {
                    self::wlog('error', 'Paytabs settlement refused: ' . ($result['message'] ?? ''));

                    return CommonHelper::responseError("Invalid Order Id");
                }

                $status = $notification['payment_result']['response_status'];
                if (!empty($website_url)) {
                    return redirect($website_url . '/web-payment-status?status=' . $status . '&type=' . ($isWallet ? 'wallet' : 'order') . '&payment_method=Paytabs');
                }

                return redirect()->route('paytabs.redirect', ['order' => $isWallet ? $order_id : ($explode[1] ?? '')]);
            } else {
                // PayTabs names the order in cart_id (this used to read Cashfree's field).
                $order_id = (string) ($notification['cart_id'] ?? '');
                $explode = explode('-', $order_id);
                if ($explode[0] == 'order') {
                    // recordFailedPayment cancels only an order still waiting for payment.
                    $ptTxnId = $notification['tran_ref'] ?? ($notification['payment_result']['tran_ref'] ?? '');
                    self::recordFailedPayment($explode[1], (string) $ptTxnId, 'txn_payment_failed', Transaction::$typePaytabs);
                } elseif ($explode[0] == 'wallet') {
                    $ptTxnId = $notification['tran_ref'] ?? ($notification['payment_result']['tran_ref'] ?? '');
                    self::recordFailedWalletRecharge($explode[2] ?? null, $notification['tran_total'] ?? 0, (string) $ptTxnId, Transaction::$paymentTypePaytabs, CommonHelper::parseRechargeCountryId($explode));
                }
            }
        } catch (\Exception $e) {
            self::wlog('error', "Error processing Paytabs callback: " . $e->getMessage());
            return CommonHelper::responseError("An error occurred while processing the callback.");
        }
    }

    public function paytabsRedirect(Request $request)
    {
        $order_id = (string) $request->order;
        self::wlog('info', 'Paytabs Redirect - received', ['order' => $order_id]);
        $explode = explode('-', $order_id);
        $status = Transaction::$statusFailed; // safe default when the ref can't be parsed
        try {
            if (($explode[0] ?? '') === 'order' && isset($explode[1], $explode[2])) {
                $order_status = Order::where('id', $explode[1])->where('user_id', $explode[2])->value('active_status');
                $status = $order_status != OrderStatusList::$cancelled
                    ? (Transaction::where('order_id', $explode[1])->where('user_id', $explode[2])->value('status') ?? Transaction::$statusFailed)
                    : Transaction::$statusFailed;
            } elseif (($explode[0] ?? '') === 'wallet' && isset($explode[1], $explode[2])) {
                $formattedDateTime = Carbon::createFromFormat('YmdHis', $explode[1])->format('Y-m-d H:i:s');
                $status = WalletTransaction::where('transaction_date', $formattedDateTime)->where('user_id', $explode[2])->value('status') ?? 'failed';
            } else {
                self::wlog('error', 'Paytabs Redirect - unparseable ref', ['order' => $order_id]);
            }
        } catch (\Throwable $e) {
            self::wlog('error', 'Paytabs Redirect - error: ' . $e->getMessage(), ['order' => $order_id]);
        }

        self::wlog('info', 'Paytabs Redirect - resolved', ['order' => $order_id, 'status' => $status]);

        $website_url = Setting::get_value('website_url') ?? "";
        if (isset($website_url) && !empty($website_url)) {
            $redirect_url = $website_url . '/web-payment-status?status=' . $status . '&type=' . ($explode[0] ?? '') . '&payment_method=Paytabs&order_id=' . ($explode[1] ?? '');
            return redirect($redirect_url);
        } else {
            return redirect()->route('/', ['status' => $status]);
        }
    }

    /* ================= PayPal (Orders v2 + webhooks) ================= */

    /**
     * Where PayPal returns the buyer after approval. The payment is CAPTURED here, so
     * the outcome is known before the customer sees a page — the old IPN flow could
     * only redirect with "pending" and hope the notification arrived.
     *
     * Query: custom (order id or wallet marker), type, request_from, plus PayPal's
     * own `token` (the v2 order id).
     */
    public function paypalReturn(Request $request)
    {
        $customId = (string) $request->input('custom', '');
        $paypalOrderId = (string) $request->input('token', '');
        $type = $request->input('type') === 'wallet' ? 'wallet' : 'order';

        $gateways = self::paypalGatewaysFor($customId);
        $service = new PaypalService($gateways);

        // A webview can load this URL more than once (Flutter logs the navigation twice).
        // If the payment already settled, answer from our own records instead of
        // capturing again.
        if (self::paypalAlreadySettled($customId)) {
            return self::paypalFinishRedirect($request, 'success', $type, $customId);
        }

        $status = 'failed';
        if ($paypalOrderId !== '' && $service->isConfigured()) {
            $capture = $service->captureOrder($paypalOrderId);
            if ($capture && strtoupper($capture['status']) === 'COMPLETED') {
                // Trust the capture's own custom_id when PayPal echoes it back.
                $settleId = $capture['custom_id'] !== '' ? $capture['custom_id'] : $customId;
                // Taken from the buyer and not settled is not a success: say so, and leave the log.
                $status = self::paypalSettleSuccess($settleId, $capture['capture_id'], $capture['amount'], $capture['currency'] ?? null) ? 'success' : 'failed';
            } else {
                // Report the failure, but do NOT cancel anything here: a capture can fail
                // for reasons that say nothing about the payment (a network blip, a second
                // return hitting an order mid-capture). Only an explicit buyer cancel or a
                // DENIED/REVERSED webhook cancels an order.
                self::wlog('error', 'PayPal capture not completed', [
                    'paypal_order' => $paypalOrderId,
                    'status'       => $capture['status'] ?? null,
                    'custom_id'    => $customId,
                ]);
            }
        }

        return self::paypalFinishRedirect($request, $status, $type, $customId);
    }

    /** Has this payment already been recorded? Makes a repeated return harmless. */
    private static function paypalAlreadySettled(string $customId): bool
    {
        if ($customId === '') {
            return false;
        }

        if (is_numeric($customId)) {
            $order = Order::find((int) $customId);

            return $order && (int) $order->active_status === (int) OrderStatusList::$received;
        }

        return WalletTransaction::where('order_id', $customId)
            ->where('status', Transaction::$statusSuccess)
            ->exists();
    }

    /**
     * Signature on the PayPal return and cancel links. The cancel link used to take any
     * order id, so anyone could open paypal/cancel?custom=<id> and cancel another
     * customer's order that was waiting for payment.
     */
    public static function paypalLinkSignature(string $customId): string
    {
        return hash_hmac('sha256', 'paypal-link|' . $customId, (string) config('app.key'));
    }

    /** The buyer backed out on PayPal's side. Nothing was captured. */
    public function paypalCancel(Request $request)
    {
        $customId = (string) $request->input('custom', '');
        $type = $request->input('type') === 'wallet' ? 'wallet' : 'order';
        // Guard the double-load case here too: a cancel must never undo a settled payment.
        if (self::paypalAlreadySettled($customId)) {
            return self::paypalFinishRedirect($request, 'success', $type, $customId);
        }
        // Without the link's signature nothing is cancelled; the order stays waiting
        // for payment and the customer can still retry or cancel it from the app.
        if (!hash_equals(self::paypalLinkSignature($customId), (string) $request->input('sig', ''))) {
            self::wlog('warning', 'PayPal cancel without a valid link signature ignored', ['custom' => $customId]);

            return self::paypalFinishRedirect($request, 'failed', $type, $customId);
        }
        self::paypalSettleFailure($customId, '');

        return self::paypalFinishRedirect($request, 'failed', $type, $customId);
    }

    /**
     * Asynchronous safety net: a buyer who closes the tab after paying never hits the
     * return URL, so the capture event settles the payment here instead. Signature is
     * verified with PayPal before anything is written.
     */
    public function paypalWebhook(Request $request)
    {
        $event = $request->all();
        $eventType = (string) ($event['event_type'] ?? '');
        $resource = $event['resource'] ?? [];
        $customId = (string) ($resource['custom_id'] ?? '');

        self::wlog('info', 'PayPal webhook received', ['event' => $eventType, 'custom_id' => $customId]);

        $service = new PaypalService(self::paypalGatewaysFor($customId));
        if (!$service->verifyWebhook($request->headers->all(), $event)) {
            self::wlog('error', 'PayPal webhook signature rejected', ['event' => $eventType]);

            return response()->json(['status' => 'invalid'], 400);
        }

        $txnId = (string) ($resource['id'] ?? '');
        $amount = (float) ($resource['amount']['value'] ?? 0);

        switch ($eventType) {
            case 'PAYMENT.CAPTURE.COMPLETED':
                self::paypalSettleSuccess($customId, $txnId, $amount, $resource['amount']['currency_code'] ?? null);
                break;
            case 'PAYMENT.CAPTURE.DENIED':
                self::paypalSettleFailure($customId, $txnId);
                break;
            case 'PAYMENT.CAPTURE.REVERSED':
            case 'PAYMENT.CAPTURE.REFUNDED':
                // Paid money coming back: a recharge is taken back, an order follows the refund.
                $captureId = $txnId;
                foreach ((array) ($resource['links'] ?? []) as $link) {
                    if (($link['rel'] ?? '') === 'up') {
                        $captureId = basename((string) ($link['href'] ?? '')) ?: $txnId;
                    }
                }
                $paidOrder = is_numeric($customId) ? Order::find((int) $customId) : null;
                self::applyGatewayRefund(
                    $paidOrder ? (int) $paidOrder->id : 0,
                    $captureId,
                    $amount,
                    $paidOrder && $amount + 0.01 >= (float) $paidOrder->final_total,
                    $txnId
                );
                if ($paidOrder && (int) $paidOrder->active_status === OrderStatusList::$paymentPending) {
                    self::paypalSettleFailure($customId, $txnId);
                }
                break;
        }

        // 200 for every verified event: PayPal retries anything else for days.
        return response()->json(['status' => 'ok']);
    }

    /**
     * The country's PayPal credentials for a payment. An order carries its zone; a
     * wallet recharge carries its country in the marker.
     */
    private static function paypalGatewaysFor(string $customId): array
    {
        if (is_numeric($customId)) {
            $order = Order::find((int) $customId);

            return $order ? CommonHelper::countryPaymentGateways(CommonHelper::resolveOrderZone($order)?->country) : [];
        }

        $countryId = CommonHelper::parseRechargeCountryId($customId);

        return $countryId ? CommonHelper::countryPaymentGateways(Country::find($countryId)) : [];
    }

    /**
     * Website goes to its own status page; the app is sent to a fixed URL carrying the
     * result, so a webview can decide by watching the address bar.
     */
    private static function paypalFinishRedirect(Request $request, string $status, string $type, string $customId)
    {
        $websiteUrl = rtrim((string) Setting::where('variable', 'website_url')->value('value'), '/');

        $query = 'status=' . $status . '&type=' . $type . '&payment_method=Paypal';
        if ($type === 'order' && is_numeric($customId)) {
            $query .= '&order_id=' . (int) $customId;
        }

        if ($request->input('request_from') === 'website' && $websiteUrl !== '') {
            return redirect()->away($websiteUrl . '/web-payment-status?' . $query);
        }

        // App: one predictable landing URL — /paypal/status?status=success|failed — that a
        // webview can match on. Capture already happened, so this is only the hand-off.
        return redirect()->to(url('paypal/status?' . $query));
    }

    /**
     * The app's landing page. Carries the outcome in the URL (for a webview watching
     * navigations) and posts it to an opener when there is one (popup flows).
     */
    public function paypalStatus(Request $request)
    {
        $status = $request->input('status') === 'success' ? 'success' : 'failed';
        $websiteUrl = rtrim((string) Setting::where('variable', 'website_url')->value('value'), '/');
        $title = $status === 'success' ? __('payment_successful') : __('payment_failed');

        return response(
            '<html><head><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . e($title) . '</title></head>'
            . '<body style="font-family:sans-serif;text-align:center;padding:48px 16px">'
            . '<h3>' . e($title) . '</h3>'
            . '<script>'
            . 'window.paypalPaymentStatus = "' . $status . '";'
            . 'window.addEventListener("load", function(){'
            . 'if (window.opener) { window.opener.postMessage("' . $status . '", "' . addslashes($websiteUrl ?: '*') . '"); window.close(); }'
            . '});'
            . '</script></body></html>'
        )->header('Content-Type', 'text/html');
    }

    /**
     * Mark a captured payment as paid — order or wallet recharge. Idempotent: PayPal
     * can deliver the capture twice (return + webhook), and the same txn id must not
     * credit a wallet or place an order twice.
     */
    private static function paypalSettleSuccess(string $customId, string $txnId, float $amount, ?string $currency = null): bool
    {
        if ($customId === '' || $txnId === '') {
            return false;
        }
        // PayPal charges in the currency the store configured, not necessarily the order's.
        if (!self::currencyConfigured('paypal_currency_code', $currency)) {
            self::wlog('error', 'PayPal payment in an unexpected currency refused', ['txn' => $txnId]);

            return false;
        }
        if (app(PaymentSettlementService::class)->alreadyRecorded($txnId)) {
            self::wlog('info', 'PayPal duplicate settle ignored', ['txn_id' => $txnId]);

            return true;
        }

        // --- wallet recharge ---
        if (!is_numeric($customId) && str_contains($customId, 'wallet_recharge')) {
            $parts = explode('-', $customId);
            $userId = isset($parts[1]) && is_numeric($parts[1]) ? (int) $parts[1] : 0;
            if (!$userId) {
                return false;
            }

            $countryId = CommonHelper::parseRechargeCountryId($customId);
            $reference = 'wallet-' . date('YmdHis') . '-' . $userId . CommonHelper::rechargeCountrySuffix($countryId);
            $result = app(PaymentSettlementService::class)->settle(
                PaymentOutcome::success($reference, $txnId, $amount, [], $currency),
                Transaction::$typePaypal,
                Transaction::$paymentTypePaypal
            );
            if (empty($result['ok'])) {
                self::wlog('error', 'PayPal wallet recharge refused: ' . ($result['message'] ?? ''), ['user' => $userId]);
            }

            return !empty($result['ok']);
        }

        // --- order --- through the shared guards, like every other gateway.
        $order = Order::withTrashed()->find((int) $customId);
        if (!$order) {
            self::wlog('error', 'PayPal settle: order not found', ['custom_id' => $customId]);

            return false;
        }
        $result = app(PaymentSettlementService::class)->settle(
            PaymentOutcome::success('order-' . $order->id . '-' . $order->user_id, $txnId, $amount, [], $currency),
            Transaction::$typePaypal,
            Transaction::$paymentTypePaypal
        );
        if (empty($result['ok'])) {
            self::wlog('error', 'PayPal settlement refused: ' . ($result['message'] ?? ''), ['order' => $order->id]);
        }

        return !empty($result['ok']);
    }

    /** Declined, reversed or abandoned: cancel the order / record the failed recharge. */
    private static function paypalSettleFailure(string $customId, string $txnId): void
    {
        if ($customId === '') {
            return;
        }

        if (!is_numeric($customId) && str_contains($customId, 'wallet_recharge')) {
            $parts = explode('-', $customId);
            $userId = isset($parts[1]) && is_numeric($parts[1]) ? (int) $parts[1] : 0;
            if ($userId) {
                self::recordFailedWalletRecharge($userId, 0, $txnId, Transaction::$paymentTypePaypal, CommonHelper::parseRechargeCountryId($customId));
            }

            return;
        }

        self::recordFailedPayment((int) $customId, $txnId, 'txn_payment_failed', Transaction::$typePaypal);
    }

    /* ================= PhonePe (status poll) ================= */

    /**
     * The app asks whether its PhonePe payment went through. Everything that decides comes
     * from PhonePe, asked with a token only the server holds; the caller only names the
     * payment, and it must be their own.
     */
    /**
     * PhonePe webhook (Standard Checkout v2). Configured in the PhonePe dashboard with a
     * username and password; PhonePe sends Authorization = SHA256 hex of "username:password".
     *
     *  - checkout.order.completed / checkout.order.failed: a customer who paid and closed the
     *    app before it asked for the status used to leave a paid order to the unpaid-order
     *    expiry. The payment is settled here too, from PhonePe's status API, never from the body.
     *  - pg.refund.completed: refunds made in PhonePe.
     */
    public function phonepeWebhook(Request $request)
    {
        $auth = strtolower(trim((string) $request->header('Authorization', '')));
        $gateways = null;
        if ($auth !== '') {
            foreach (Country::query()->get(['id', 'payment_gateways']) as $country) {
                $g = CommonHelper::countryPaymentGateways($country);
                $user = (string) ($g['phonepay_webhook_username'] ?? '');
                $pass = (string) ($g['phonepay_webhook_password'] ?? '');
                if ($user !== '' && $pass !== '' && hash_equals(hash('sha256', $user . ':' . $pass), $auth)) {
                    $gateways = $g;
                    break;
                }
            }
        }
        if ($gateways === null) {
            return self::unsigned('PhonePe');
        }

        $body = $request->all();
        $event = strtolower((string) ($body['event'] ?? ''));
        $payload = is_array($body['payload'] ?? null) ? $body['payload'] : $body;

        if (in_array($event, ['checkout.order.completed', 'checkout.order.failed'], true)) {
            $merchantOrderId = (string) ($payload['merchantOrderId'] ?? '');
            $status = $merchantOrderId !== '' ? app(GatewayPaymentLookup::class)->phonepe($merchantOrderId, $gateways) : null;
            $type = (string) ($status['meta']['type'] ?? '');
            if ($status === null || !in_array($type, ['order', 'wallet'], true) || (int) ($status['meta']['user_id'] ?? 0) <= 0) {
                self::wlog('warning', 'PhonePe payment event could not be confirmed', ['merchant_order' => $merchantOrderId]);

                return CommonHelper::responseSuccess('payment_not_confirmed');
            }
            $result = self::applyPhonepeStatus($status, $merchantOrderId);
            self::wlog('info', 'PhonePe payment event: ' . $result, ['merchant_order' => $merchantOrderId]);

            return CommonHelper::responseSuccess('payment_' . $result);
        }

        if ($event !== 'pg.refund.completed' && !($event === '' && strtoupper((string) ($payload['state'] ?? '')) === 'COMPLETED' && isset($payload['originalMerchantOrderId'], $payload['refundId']))) {
            return CommonHelper::responseSuccess('ignored'); // failed or accepted refunds, other events
        }

        $original = (string) ($payload['originalMerchantOrderId'] ?? '');
        $refundId = (string) ($payload['refundId'] ?? '');
        $merchantRefundId = (string) ($payload['merchantRefundId'] ?? '');
        $amount = ((float) ($payload['amount'] ?? 0)) / 100; // paisa
        $lookup = app(GatewayPaymentLookup::class);

        // Our own refund id when there is one: PhonePe's record decides, not the delivery.
        if ($merchantRefundId !== '') {
            $check = $lookup->phonepeRefund($merchantRefundId, $gateways);
            if (!$check || $check['state'] !== 'COMPLETED' || ($check['original'] !== '' && $check['original'] !== $original)) {
                self::wlog('warning', 'PhonePe refund not confirmed by PhonePe', ['refund' => $merchantRefundId]);

                return CommonHelper::responseSuccess('refund_not_confirmed');
            }
            $amount = $check['amount'] > 0 ? $check['amount'] : $amount;
            $refundId = $refundId !== '' ? $refundId : ($check['refund_id'] ?: $merchantRefundId);
        }

        // The payment it refunds: our records hold PhonePe's transaction id, which the refund
        // does not carry, so the original order is asked for it.
        $order = $original !== '' ? $lookup->phonepe($original, $gateways) : null;
        $txnId = (string) ($order['txn_id'] ?? '');
        if ($txnId === '' || $refundId === '') {
            self::wlog('warning', 'PhonePe refund could not be matched to a payment', ['original' => $original]);

            return CommonHelper::responseSuccess('refund_unmatched');
        }
        $result = app(PaymentSettlementService::class)->gatewayRefundById('phonepe', $refundId, $txnId, $amount);
        self::wlog('info', 'PhonePe refund: ' . $result, ['original' => $original]);

        return CommonHelper::responseSuccess('refund_' . $result);
    }

    /**
     * Razorpay webhook: refunds made in the Razorpay dashboard. Per Razorpay's docs the
     * X-Razorpay-Signature header is the HMAC-SHA256 hex of the raw body, keyed with the webhook
     * secret set when the webhook was created (not the API key secret). Payments keep settling
     * through add_transaction: an authorized payment nobody confirms is refunded by Razorpay.
     */
    public function razorpayWebhook(Request $request)
    {
        $raw = (string) $request->getContent();
        $signature = strtolower(trim((string) $request->header('X-Razorpay-Signature', '')));
        $signed = false;
        if ($raw !== '' && $signature !== '') {
            foreach (Country::query()->get(['id', 'payment_gateways']) as $country) {
                $secret = (string) (CommonHelper::countryPaymentGateways($country)['razorpay_webhook_secret'] ?? '');
                if ($secret !== '' && hash_equals(hash_hmac('sha256', $raw, $secret), $signature)) {
                    $signed = true;
                    break;
                }
            }
        }
        if (!$signed) {
            return self::unsigned('Razorpay');
        }

        $body = json_decode($raw, true);
        if (!is_array($body) || ($body['event'] ?? '') !== 'refund.processed') {
            return CommonHelper::responseSuccess('ignored');
        }
        $refund = $body['payload']['refund']['entity'] ?? [];
        if (!is_array($refund) || ($refund['status'] ?? '') !== 'processed') {
            return CommonHelper::responseSuccess('refund_not_final');
        }
        $result = app(PaymentSettlementService::class)->gatewayRefundById(
            'razorpay',
            (string) ($refund['id'] ?? ''),
            (string) ($refund['payment_id'] ?? ''),
            ((float) ($refund['amount'] ?? 0)) / CommonHelper::gatewayUnit('razorpay', (string) ($refund['currency'] ?? ''))
        );
        self::wlog('info', 'Razorpay refund: ' . $result, ['payment' => (string) ($refund['payment_id'] ?? '')]);

        return CommonHelper::responseSuccess('refund_' . $result);
    }

    /**
     * Paystack webhook: refunds made in the Paystack dashboard. Signature, per
     * paystack.com/docs/payments/webhooks ("Verify event origin"): see paystackSignedBy().
     * Per paystack.com/docs/payments/refunds: refund.processed carries data.status "processed",
     * data.transaction_reference (the payment's reference, which is the txn id we store) and
     * data.amount in the currency's subunit, as a string.
     *
     * charge.success settles an order whose customer paid and closed the app before it called
     * add_transaction (Paystack never refunds such a payment by itself). Only the reference is
     * taken from the event: the payment is asked of Paystack, and the settlement checks owner,
     * amount, currency and once-only as for the app. Wallet recharges stay with the app, since
     * their reference does not say which country's wallet to credit.
     */
    public function paystackWebhook(Request $request)
    {
        $raw = (string) $request->getContent();
        $gateways = self::paystackSignedBy($raw, (string) $request->header('Paystack-Signature', ''), (string) $request->header('x-paystack-signature', ''));
        if ($gateways === null) {
            return self::unsigned('Paystack');
        }

        $body = json_decode($raw, true);
        $event = is_array($body) ? (string) ($body['event'] ?? '') : '';
        if ($event === 'charge.success') {
            return self::paystackChargeSuccess((string) ($body['data']['reference'] ?? ''), $gateways);
        }
        if ($event !== 'refund.processed') {
            return CommonHelper::responseSuccess('ignored'); // pending, processing, failed, others
        }
        $refund = is_array($body['data'] ?? null) ? $body['data'] : [];
        if (($refund['status'] ?? '') !== 'processed') {
            return CommonHelper::responseSuccess('refund_not_final');
        }
        // What makes a repeat delivery count once: the refund reference, which the documented
        // refund.processed sample carries (it has no id); an id is used if one ever comes.
        $refundId = (string) ($refund['refund_reference'] ?? $refund['id'] ?? '');
        $reference = (string) ($refund['transaction_reference'] ?? '');
        if ($refundId === '' || $reference === '') {
            self::wlog('warning', 'Paystack refund without an id or a transaction reference', ['reference' => $reference]);

            return CommonHelper::responseSuccess('refund_unmatched');
        }
        $result = app(PaymentSettlementService::class)->gatewayRefundById(
            'paystack',
            $refundId,
            $reference,
            ((float) ($refund['amount'] ?? 0)) / CommonHelper::gatewayUnit('paystack', (string) ($refund['currency'] ?? '')) // subunit (kobo, pesewas, cents)
        );
        self::wlog('info', 'Paystack refund: ' . $result, ['reference' => $reference]);

        return CommonHelper::responseSuccess('refund_' . $result);
    }

    /**
     * The country gateways whose secret signed this Paystack event, or null.
     *
     *  - Paystack-Signature: t=<unix>,v1=<kid>:<hex>[,v1=...]. HMAC-SHA512 of "t.rawBody" keyed
     *    with the webhook signing secret (whsec_...), lowercase hex, 128 characters. Refused when
     *    t is more than 300 seconds from now (replay). During a secret rotation two v1 arrive.
     *  - x-paystack-signature: HMAC-SHA512 of the raw body keyed with the secret key, no
     *    timestamp. Paystack sends it only while the account still has a secret key, so it is
     *    accepted until the store sets a signing secret; after that only the new header counts.
     */
    private static function paystackSignedBy(string $raw, string $header, string $legacy): ?array
    {
        if ($raw === '') {
            return null;
        }
        $t = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            $pair = array_map('trim', explode('=', $part, 2));
            if (count($pair) !== 2) {
                continue;
            }
            if ($pair[0] === 't') {
                if ($t !== null || !preg_match('/^[0-9]+$/D', $pair[1])) {
                    $t = -1; // malformed or repeated: nothing in this header counts
                    continue;
                }
                $t = (int) $pair[1];
            } elseif ($pair[0] === 'v1') {
                $kidAndHex = explode(':', $pair[1], 2);
                if (count($kidAndHex) === 2 && preg_match('/^[0-9a-f]{128}$/D', $kidAndHex[1])) {
                    $signatures[] = $kidAndHex[1];
                }
            }
        }
        $fresh = $t !== null && $t > 0 && abs(time() - $t) <= 300 && $signatures !== [];
        $legacy = strtolower(trim($legacy));

        foreach (Country::query()->get(['id', 'payment_gateways']) as $country) {
            $g = CommonHelper::countryPaymentGateways($country);
            $signing = (string) ($g['paystack_webhook_secret'] ?? '');
            if ($signing !== '') {
                if ($fresh) {
                    $expected = hash_hmac('sha512', $t . '.' . $raw, $signing);
                    foreach ($signatures as $hex) {
                        if (hash_equals($expected, $hex)) {
                            return $g;
                        }
                    }
                }
                continue;
            }
            $secret = (string) ($g['paystack_secret_key'] ?? '');
            if ($legacy !== '' && $secret !== '' && hash_equals(hash_hmac('sha512', $raw, $secret), $legacy)) {
                return $g;
            }
        }

        return null;
    }

    private static function paystackChargeSuccess(string $reference, array $gateways)
    {
        // Ours for an order: order-{order}-{user}-{unique}. Anything else is not ours to settle.
        if (!preg_match('/^order-(\d+)-(\d+)-[A-Za-z0-9_.=-]+$/D', $reference, $m)) {
            return CommonHelper::responseSuccess('ignored');
        }
        $payment = app(GatewayPaymentLookup::class)->paystack($reference, $gateways);
        if ($payment === null || $payment['state'] !== 'paid' || (string) ($payment['payment_id'] ?? '') !== $reference) {
            self::wlog('warning', 'Paystack charge not confirmed by Paystack', ['reference' => $reference]);

            return CommonHelper::responseSuccess('payment_not_confirmed');
        }
        $result = app(PaymentSettlementService::class)->settle(
            PaymentOutcome::success('order-' . $m[1] . '-' . $m[2], $reference, (float) $payment['amount'], [], $payment['currency'] ?? null),
            Transaction::$typePaystack,
            Transaction::$paymentTypePaystack
        );
        self::wlog('info', 'Paystack charge: ' . ($result['message'] ?? ''), ['reference' => $reference]);

        return CommonHelper::responseSuccess('payment_' . (!empty($result['ok']) ? 'settled' : 'refused'));
    }

    public function getOrderStatusPhonepe(Request $request)
    {
        $request->validate([
            'transaction_id' => 'required|string'
        ]);

        $merchantOrderId = (string) $request->transaction_id;
        $userId = (int) auth()->id();

        // Order payments name their order; only the caller's own order counts.
        $orderId = $request->input('order_id');
        if (empty($orderId) && preg_match('/^TXN\d+-order-(\d+)-/', $merchantOrderId, $m)) {
            $orderId = $m[1];
        }

        $zone = null;
        $country = null;
        if (!empty($orderId)) {
            $order = Order::withTrashed()->where('id', (int) $orderId)->where('user_id', $userId)->first();
            if (!$order) {
                return CommonHelper::responseError('Invalid Order Id');
            }
            $zone = CommonHelper::resolveOrderZone($order);
            $country = $zone?->country;
        } elseif ($request->filled('latitude') && $request->filled('longitude')) {
            $zone = CommonHelper::getDeliverableCity($request->latitude, $request->longitude, strtolower(trim((string) $request->header('channel'))) ?: null);
            $country = $zone?->country;
        }
        $country = $country ?: Country::find((int) (auth()->user()->country_id ?? 0));

        $status = app(GatewayPaymentLookup::class)->phonepe($merchantOrderId, $country ? CommonHelper::countryPaymentGateways($country) : []);
        if ($status === null) {
            self::wlog('error', 'PhonePe status unavailable', ['merchant_order' => $merchantOrderId]);

            return CommonHelper::responseError('PhonePe status not available yet. Try again.');
        }

        $meta = $status['meta'];
        $type = (string) ($meta['type'] ?? '');
        if ((int) ($meta['user_id'] ?? 0) !== $userId || !in_array($type, ['order', 'wallet'], true)
            || ($type === 'order' && !empty($orderId) && (int) ($meta['order_id'] ?? 0) !== (int) $orderId)) {
            self::wlog('error', 'PhonePe status for another user or order refused', ['merchant_order' => $merchantOrderId, 'user' => $userId]);

            return CommonHelper::responseError('Invalid Order Id');
        }

        $answer = ['status' => $status['raw_state'], 'order_id' => $meta['order_id'] ?? null, 'user_id' => $userId, 'type' => $type];

        if (self::applyPhonepeStatus($status, $merchantOrderId) === 'refused') {
            return CommonHelper::responseError('Invalid Order Id');
        }

        return CommonHelper::responseWithData($answer);
    }

    /**
     * Acts on what PhonePe's status API answered, for the app's status check and for the
     * webhook alike: pending changes nothing, failed records the failure, paid settles once
     * (the transaction id makes a second arrival, from the other path, a no-op).
     *
     * @param  array  $status  GatewayPaymentLookup::phonepe() for this merchant order
     * @return string pending | failed | settled | refused
     */
    private static function applyPhonepeStatus(array $status, string $merchantOrderId): string
    {
        if ($status['state'] === 'pending') {
            return 'pending';
        }
        $meta = $status['meta'];
        $type = (string) ($meta['type'] ?? '');
        $userId = (int) ($meta['user_id'] ?? 0);
        $txnId = $status['txn_id'] !== '' ? $status['txn_id'] : $merchantOrderId;
        $countryId = $meta['country_id'] ?? null;

        if ($status['state'] === 'failed') {
            if ($type === 'order') {
                self::recordFailedPayment($meta['order_id'] ?? 0, $txnId, 'txn_payment_failed', Transaction::$typePhonepe);
            } else {
                self::recordFailedWalletRecharge($userId, $status['amount'], $txnId, Transaction::$paymentTypePhonepe, $countryId);
            }

            return 'failed';
        }

        $reference = $type === 'order'
            ? 'order-' . (int) ($meta['order_id'] ?? 0) . '-' . $userId
            : 'wallet-' . date('YmdHis') . '-' . $userId . CommonHelper::rechargeCountrySuffix($countryId);
        $result = app(PaymentSettlementService::class)->settle(
            PaymentOutcome::success($reference, $txnId, (float) $status['amount'], [], 'INR'),
            Transaction::$typePhonepe,
            Transaction::$paymentTypePhonepe
        );
        if (empty($result['ok'])) {
            self::wlog('error', 'PhonePe settlement refused: ' . ($result['message'] ?? ''), ['merchant_order' => $merchantOrderId]);

            return 'refused';
        }

        return 'settled';
    }
}
