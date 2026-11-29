<?php

namespace App\Services\Payments;

use App\Helpers\CommonHelper;

use App\Helpers\Paystack;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Razorpay\Api\Api;

/**
 * Asks a gateway, with the store's own credentials, what really happened to a payment.
 * The app only tells us which payment to look at; amount, currency, reference and state
 * all come from here.
 *
 * Every method answers in the same shape, or null when the gateway cannot be reached:
 *   state:     'paid' | 'pending' | 'failed'
 *   amount:    major units (100.50), as charged by the gateway
 *   currency:  ISO code from the gateway, or null
 *   reference: what the payment was tied to when it was created, or null if nothing was
 *   payment_id: the gateway's own id for this payment
 */
class GatewayPaymentLookup
{
    public function razorpay(string $paymentId, array $gateways): ?array
    {
        try {
            $api = new Api($gateways['razorpay_key'] ?? '', $gateways['razorpay_secret_key'] ?? '');
            $payment = $api->payment->fetch($paymentId);
            $status = (string) ($payment->status ?? '');

            $receipt = null;
            if (!empty($payment->order_id)) {
                $receipt = (string) ($api->order->fetch($payment->order_id)->receipt ?? '');
            }

            return [
                // Authorized is not paid yet: the caller captures it once it has checked it.
                'state'     => $status === 'captured' ? 'paid' : ($status === 'authorized' ? 'authorized' : 'failed'),
                'amount'    => ((float) ($payment->amount ?? 0)) / CommonHelper::gatewayUnit('razorpay', $payment->currency ?? null),
                'currency'  => $payment->currency ?? null,
                'reference' => $receipt,
                'payment_id' => (string) ($payment->id ?? ''),
            ];
        } catch (\Throwable $e) {
            Log::error('Razorpay payment lookup failed: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * Takes the money of an authorized payment. Razorpay refunds it if it is never captured,
     * and capturing is final, so only after the payment passed every check.
     */
    public function captureRazorpay(string $paymentId, array $gateways): bool
    {
        try {
            $api = new Api($gateways['razorpay_key'] ?? '', $gateways['razorpay_secret_key'] ?? '');
            $payment = $api->payment->fetch($paymentId);
            if ((string) ($payment->status ?? '') === 'captured') {
                return true;
            }
            $payment = $payment->capture(['amount' => $payment->amount, 'currency' => $payment->currency]);

            return (string) ($payment->status ?? '') === 'captured';
        } catch (\Throwable $e) {
            Log::error('Razorpay capture failed: ' . $e->getMessage());

            return false;
        }
    }

    public function paystack(string $reference, array $gateways): ?array
    {
        try {
            $body = (new Paystack($gateways))->verify_transaction(rawurlencode($reference));
            $data = json_decode((string) $body, true)['data'] ?? null;
            if (!is_array($data)) {
                return null;
            }

            return [
                'state'     => ($data['status'] ?? '') === 'success' ? 'paid' : 'failed',
                'amount'    => ((float) ($data['amount'] ?? 0)) / CommonHelper::gatewayUnit('paystack', $data['currency'] ?? null),
                'currency'  => $data['currency'] ?? null,
                'reference' => isset($data['reference']) ? (string) $data['reference'] : null,
                'payment_id' => isset($data['reference']) ? (string) $data['reference'] : '',
            ];
        } catch (\Throwable $e) {
            Log::error('Paystack payment lookup failed: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * PhonePe order status, called with a token only the server holds. metaInfo is what
     * createOrderonPhonepe sent, so it can be trusted once this call is ours. Adds
     * meta (type, order_id, user_id, country_id) and txn_id to the usual shape.
     */
    public function phonepe(string $merchantOrderId, array $gateways): ?array
    {
        $token = self::phonepeToken($gateways);
        if ($token === null) {
            return null;
        }
        $host = ($gateways['phonepay_mode'] ?? '') === 'production'
            ? 'https://api.phonepe.com/apis/pg'
            : 'https://api-preprod.phonepe.com/apis/pg-sandbox';

        try {
            $response = Http::timeout(20)->withoutRedirecting()
                ->withHeaders(['Authorization' => 'O-Bearer ' . $token, 'Content-Type' => 'application/json'])
                ->get($host . '/checkout/v2/order/' . rawurlencode($merchantOrderId) . '/status');
            $payload = $response->json();
            if (!is_array($payload)) {
                return null;
            }
            $payload = $payload['data'] ?? $payload;
            $details = $payload['paymentDetails'] ?? [];
            $last = is_array($details) && $details ? end($details) : [];

            // The order's own state decides: one failed attempt inside a still-open order
            // is not a failed order, and anything we do not recognise changes nothing.
            $state = strtoupper((string) ($payload['state'] ?? $last['state'] ?? ''));

            return [
                'state'     => ['COMPLETED' => 'paid', 'FAILED' => 'failed'][$state] ?? 'pending',
                'raw_state' => $state,
                'amount'    => ((float) ($payload['amount'] ?? $last['amount'] ?? 0)) / 100,
                'currency'  => null,
                'reference' => $merchantOrderId,
                'txn_id'    => (string) ($last['transactionId'] ?? ''),
                'meta'      => is_array($payload['metaInfo'] ?? null) ? $payload['metaInfo'] : [],
            ];
        } catch (\Throwable $e) {
            Log::error('PhonePe status lookup failed: ' . $e->getMessage());

            return null;
        }
    }

    /** The merchant's OAuth token. Stays on the server; never sent to an app. */
    public static function phonepeToken(array $gateways): ?string
    {
        $clientId = (string) ($gateways['phonepay_client_id'] ?? '');
        if ($clientId === '') {
            return null;
        }
        $production = ($gateways['phonepay_mode'] ?? '') === 'production';

        return Cache::remember('phonepe_token:' . md5($clientId . (int) $production), now()->addMinutes(10), function () use ($gateways, $clientId, $production) {
            $url = $production
                ? 'https://api.phonepe.com/apis/identity-manager/v1/oauth/token'
                : 'https://api-preprod.phonepe.com/apis/pg-sandbox/v1/oauth/token';
            try {
                return Http::asForm()->timeout(20)->post($url, [
                    'client_id'      => $clientId,
                    'client_version' => $gateways['phonepay_client_version'] ?? '',
                    'client_secret'  => $gateways['phonepay_client_secret'] ?? '',
                    'grant_type'     => 'client_credentials',
                ])->json('access_token') ?: null;
            } catch (\Throwable $e) {
                Log::error('PhonePe token request failed: ' . $e->getMessage());

                return null;
            }
        });
    }

    /**
     * A PhonePe refund, from PhonePe, by our merchantRefundId: the webhook's own word is checked
     * against it (GET /payments/v2/refund/{id}/status). Amount in major units; null when unknown.
     *
     * @return array{state: string, amount: float, original: string, refund_id: string}|null
     */
    public function phonepeRefund(string $merchantRefundId, array $gateways): ?array
    {
        $token = self::phonepeToken($gateways);
        if ($token === null || !preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $merchantRefundId)) {
            return null;
        }
        $host = ($gateways['phonepay_mode'] ?? '') === 'production'
            ? 'https://api.phonepe.com/apis/pg'
            : 'https://api-preprod.phonepe.com/apis/pg-sandbox';
        try {
            $payload = Http::timeout(20)->withoutRedirecting()
                ->withHeaders(['Authorization' => 'O-Bearer ' . $token, 'Content-Type' => 'application/json'])
                ->get($host . '/payments/v2/refund/' . rawurlencode($merchantRefundId) . '/status')->json();
            if (!is_array($payload)) {
                return null;
            }

            return [
                'state'     => strtoupper((string) ($payload['state'] ?? '')),
                'amount'    => ((float) ($payload['amount'] ?? 0)) / 100,
                'original'  => (string) ($payload['originalMerchantOrderId'] ?? ''),
                'refund_id' => (string) ($payload['refundId'] ?? ''),
            ];
        } catch (\Throwable $e) {
            Log::error('PhonePe refund status lookup failed: ' . $e->getMessage());

            return null;
        }
    }
}
