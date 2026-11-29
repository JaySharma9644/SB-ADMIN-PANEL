<?php

namespace App\Services\Payments;

use App\Plugins\Dto\PaymentOutcome;
use App\Helpers\CommonHelper;
use App\Jobs\SendEmailJob;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusList;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Support\OrderStock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use App\Support\WebhookLog;

/**
 * Turns a gateway's verdict into money moved.
 *
 * Lifted from WebhookController's Cashfree branch — the cleanest copy of the ~60-line
 * success path — so a payment plugin settles through exactly the code that has been
 * settling core gateways, rather than its own approximation. Cashfree now calls this
 * too, which is the point: one settle path, one place to fix.
 *
 * Three invariants, all of which existed before and are preserved here:
 *
 *  - **idempotent on the gateway's txn id** — gateways retry, and a replay must not
 *    write a second transaction or credit a wallet twice;
 *  - **the reference decides what is paid for** — `order-{id}-{userId}` settles an
 *    order, `wallet-{YmdHis}-{userId}[-c{countryId}]` a recharge; nothing else is touched;
 *  - **notifications go out after the response**, so a slow SMTP or FCM cannot make a
 *    gateway's webhook time out and retry.
 */
final class PaymentSettlementService
{
    /** Failed-row message when the wallet could not cover its part; never settled afterwards. */
    private const WALLET_SHORT = 'txn_payment_wallet_short';

    /** How long a second request for one payment waits for the first to finish. */
    private const CLAIM_WAIT_SECONDS = 5;

    /**
     * Settle whatever the gateway reported.
     *
     * @param  string $txnType      `transactions.type`, e.g. Transaction::$typeCashfree or an plugin's own
     * @param  string $paymentType  `Transaction::$paymentType*`-style label for wallet rows
     * @return array{ok:bool, message:string, duplicate?:bool}
     */
    public function settle(PaymentOutcome $outcome, string $txnType, string $paymentType): array
    {
        if ($outcome->status === PaymentOutcome::IGNORE || $outcome->status === PaymentOutcome::PENDING) {
            return ['ok' => true, 'message' => 'ignored'];
        }
        if ($outcome->status === PaymentOutcome::REFUNDED) {
            $ref = $this->parseReference($outcome->reference);

            return ['ok' => true, 'message' => $this->applyGatewayRefund(
                (int) ($ref['order_id'] ?? 0),
                (string) $outcome->gatewayTxnId,
                (float) $outcome->amount,
                $outcome->fullRefund,
                $outcome->refundId
            )];
        }

        // A success with no gateway id cannot be told apart from a repeat of itself: it skipped
        // the once-only lock and the duplicate check.
        if ($outcome->isSuccess() && trim((string) $outcome->gatewayTxnId) === '') {
            WebhookLog::warning('[Payments] success without a gateway transaction id for ' . $outcome->reference . '; not settled.');

            return ['ok' => false, 'message' => 'missing_transaction_id'];
        }

        /* txn_key is unique per table, so an order claim and a wallet claim for one payment
         * arriving together could each pass alreadyRecorded() and each be written. They take
         * turns on the payment's id; the second then finds the first's row. A caller told
         * "busy" has settled nothing and a gateway will simply retry. */
        $txnId = (string) $outcome->gatewayTxnId;
        $locks = $txnId !== '' && in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
        if ($locks && (int) DB::selectOne('SELECT GET_LOCK(?, ?) AS l', [self::claimLockName($txnId), self::CLAIM_WAIT_SECONDS])->l !== 1) {
            WebhookLog::warning('[Payments] another request is settling txn ' . $txnId);

            return ['ok' => false, 'message' => 'payment_in_progress'];
        }

        try {
            return $this->settleClaimed($outcome, $txnType, $paymentType);
        } finally {
            if ($locks) {
                DB::selectOne('SELECT RELEASE_LOCK(?) AS l', [self::claimLockName($txnId)]);
            }
        }
    }

    /** The lock one gateway payment is settled under. MySQL limits its name to 64 characters. */
    public static function claimLockName(string $gatewayTxnId): string
    {
        return 'pay:' . sha1($gatewayTxnId);
    }

    private function settleClaimed(PaymentOutcome $outcome, string $txnType, string $paymentType): array
    {
        // A payment of nothing settles nothing: a missing amount used to skip the check.
        if ($outcome->isSuccess() && (float) $outcome->amount <= 0) {
            WebhookLog::warning('[Payments] success reported with no amount for ' . $outcome->reference);

            return ['ok' => false, 'message' => 'amount_mismatch'];
        }


        $ref = $this->parseReference($outcome->reference);
        if (!$ref) {
            WebhookLog::warning('[Payments] unrecognised reference: ' . $outcome->reference);

            return ['ok' => false, 'message' => 'invalid_payment_reference'];
        }

        if ($outcome->gatewayTxnId && $this->alreadyRecorded($outcome->gatewayTxnId)) {
            WebhookLog::info('[Payments] duplicate settlement ignored for txn ' . $outcome->gatewayTxnId);

            return ['ok' => true, 'message' => 'already_processed', 'duplicate' => true];
        }

        if ($ref['purpose'] === 'order') {
            return $outcome->isSuccess()
                ? $this->orderPaid($ref, $outcome, $txnType, $paymentType)
                : $this->orderFailed($ref, $outcome, $txnType);
        }

        return $outcome->isSuccess()
            ? $this->walletRecharged($ref, $outcome, $paymentType)
            : $this->walletFailed($ref, $outcome, $paymentType);
    }

    /**
     * `order-12-34` → order 12, user 34.
     * `wallet-20260928153000-34[-c1]` → a recharge for user 34 in country 1.
     *
     * The formats are core's own, already used by every gateway's return URLs.
     *
     * @return array{purpose:string, order_id:?int, user_id:?int, parts:array}|null
     */
    /**
     * Money given back at a gateway, for every gateway and plugin. A recharge refund
     * takes the credit back; a full refund of the payment that paid an order cancels what has
     * not reached the customer. Anything else (a partial refund of an order, a refund of a
     * payment that did not settle the order) is left to a person, who is told.
     * Answers what was done: wallet_reversed, order_cancelled or left_for_review.
     */
    public function applyGatewayRefund(int $orderId, string $txnId, float $refunded, bool $isFull, ?string $refundId = null): string
    {
        if ($txnId === '') {
            return 'left_for_review';
        }
        if ($this->reverseWalletRecharge($txnId, $refunded, $refundId)) {
            return 'wallet_reversed';
        }
        // Only a refund of the payment that paid the order cancels it.
        if ($orderId > 0 && $isFull && $this->isSettlingPayment($orderId, $txnId)) {
            // The gateway gave the whole payment back, including the card share of items
            // already cancelled or returned and refunded to the wallet: those are taken back
            // from the wallet, or the customer was paid twice.
            $short = $this->takeBackWalletRefundsOf($orderId);
            if (app(\App\Http\Controllers\API\OrdersApiController::class)->cancelForGatewayRefund($orderId) && $short <= 0) {
                return 'order_cancelled';
            }
        }
        WebhookLog::warning('[Payments] gateway refund left for a person to review', ['order' => $orderId, 'txn' => $txnId, 'full' => $isFull, 'amount' => $refunded]);
        if ($orderId > 0 && Order::whereKey($orderId)->exists()) {
            try {
                foreach (\App\Models\Admin::where('role_id', \App\Models\Role::$roleSuperAdmin)->get() as $admin) {
                    $admin->notify(new \App\Notifications\OrderNotification($orderId, 'gateway_refund_review'));
                }
            } catch (\Throwable $e) {
                WebhookLog::error('[Payments] refund review notice failed: ' . $e->getMessage());
            }
        }

        return 'left_for_review';
    }

    /**
     * The card share already refunded to the wallet for this order's cancelled and returned
     * items, debited back once (keyed by order) and never below zero. Answers what could not
     * be taken back, which a person then settles.
     */
    private function takeBackWalletRefundsOf(int $orderId): float
    {
        return (float) DB::transaction(function () use ($orderId) {
            $order = Order::withTrashed()->whereKey($orderId)->lockForUpdate()->first();
            $key = 'gateway-refund-takeback-' . $orderId;
            if (!$order || WalletTransaction::where('txn_id', $key)->exists()) {
                return 0.0;
            }
            $cardShare = round((float) \App\Models\OrderItem::where('order_id', $orderId)
                ->whereIn('active_status', [OrderStatusList::$cancelled, OrderStatusList::$returned])
                ->where('refund_amount', '>', 0)
                ->get(['refund_amount', 'wallet_balance'])
                ->sum(fn ($i) => max(0, (float) $i->refund_amount - (float) $i->wallet_balance)), 2);
            if ($cardShare <= 0) {
                return 0.0;
            }
            $before = (float) CommonHelper::getUserWalletBalance($order->user_id, $order->country_id);
            $after = (float) CommonHelper::deductUserWalletBalance($cardShare, $order->user_id, $order->country_id);
            $taken = round($before - $after, 2);
            WalletTransaction::create([
                'user_id'          => $order->user_id,
                'order_id'         => $order->id,
                'type'             => 'debit',
                'payment_type'     => 'wallet',
                'txn_id'           => $key,
                'amount'           => $taken,
                'status'           => WalletTransaction::$statusSuccess,
                'message'          => 'wallet_refund_taken_back_gateway_refunded',
                'transaction_date' => now()->toDateTimeString(),
                'country_id'       => $order->country_id,
            ]);
            $short = round($cardShare - $taken, 2);
            if ($short > 0) {
                WebhookLog::warning("[Payments] order {$orderId}: gateway refunded in full; {$short} already refunded to the wallet could not be taken back.");
            }

            return $short;
        });
    }

    /**
     * A refund a gateway reported by its own refund id, applied once. Partial refunds of one
     * payment add up: the last one that brings the total to the payment's amount is the full
     * refund. The payment is found by its gateway id among recorded order payments and wallet
     * recharges. Answers what was done, or 'duplicate' / 'unknown_payment'.
     */
    public function gatewayRefundById(string $gateway, string $refundId, string $txnId, float $amount): string
    {
        $txnId = trim($txnId);
        $refundId = trim($refundId);
        if ($txnId === '' || $refundId === '' || $amount <= 0) {
            return 'unknown_payment';
        }
        $orderTxn = Transaction::where('txn_id', $txnId)->where('status', Transaction::$statusSuccess)->first();
        $walletTxn = $orderTxn ? null : WalletTransaction::where('txn_id', $txnId)->where('type', 'credit')
            ->where('status', WalletTransaction::$statusSuccess)->first();
        if (!$orderTxn && !$walletTxn) {
            WebhookLog::warning("[Payments] {$gateway} refund {$refundId} names an unknown payment {$txnId}");

            return 'unknown_payment';
        }

        try {
            DB::table('gateway_refunds')->insert(['gateway' => $gateway, 'refund_id' => $refundId, 'txn_id' => $txnId,
                'amount' => round($amount, 2), 'created_at' => now(), 'updated_at' => now()]);
        } catch (\Illuminate\Database\QueryException $e) {
            return 'duplicate'; // the same refund delivered again
        }

        $paid = (float) ($orderTxn->amount ?? $walletTxn->amount ?? 0);
        $refundedSoFar = (float) DB::table('gateway_refunds')->where('gateway', $gateway)->where('txn_id', $txnId)->sum('amount');
        $isFull = $paid > 0 && $refundedSoFar + 0.01 >= $paid;
        $result = $this->applyGatewayRefund((int) ($orderTxn->order_id ?? 0), $txnId, $amount, $isFull, $gateway . ':' . $refundId);
        DB::table('gateway_refunds')->where('gateway', $gateway)->where('refund_id', $refundId)->update(['result' => $result, 'updated_at' => now()]);

        return $result;
    }

    /** Is this gateway id the payment behind orders.transaction_id? */
    public function isSettlingPayment(int $orderId, string $txnId): bool
    {
        if ($txnId === '') {
            return false;
        }
        $settling = (int) Order::whereKey($orderId)->value('transaction_id');

        return $settling > 0 && Transaction::whereKey($settling)->where('order_id', (string) $orderId)
            ->where('status', Transaction::$statusSuccess)->value('txn_id') === $txnId;
    }

    public function parseReference(string $reference): ?array
    {
        $parts = explode('-', trim($reference));
        $purpose = strtolower($parts[0] ?? '');

        if ($purpose === 'order' && isset($parts[1], $parts[2]) && is_numeric($parts[1])) {
            return ['purpose' => 'order', 'order_id' => (int) $parts[1], 'user_id' => (int) $parts[2], 'parts' => $parts];
        }
        if ($purpose === 'wallet' && isset($parts[1], $parts[2]) && is_numeric($parts[2])) {
            return ['purpose' => 'wallet', 'order_id' => null, 'user_id' => (int) $parts[2], 'parts' => $parts];
        }

        return null;
    }

    /**
     * The gateway took back a wallet recharge: take the credit back too. The balance may
     * already be spent, so it stops at zero and the statement shows what was really taken.
     *
     * $amount is the total refunded so far (Stripe sends that). With $refundId it is this one
     * refund instead (PayPal sends each on its own), and the id stops a retry counting twice.
     */
    public function reverseWalletRecharge(string $gatewayTxnId, ?float $amount = null, ?string $refundId = null): bool
    {
        if ($gatewayTxnId === '') {
            return false;
        }

        return DB::transaction(function () use ($gatewayTxnId, $amount, $refundId) {
            $credit = WalletTransaction::where('txn_id', $gatewayTxnId)->where('type', 'credit')
                ->where('status', WalletTransaction::$statusSuccess)->lockForUpdate()->first();
            if (!$credit) {
                return false;
            }
            $prefix = 'reversal-' . $gatewayTxnId . '-';
            $earlier = WalletTransaction::where('txn_id', 'like', addcslashes($prefix, '%_\\') . '%')->get(['txn_id', 'amount']);
            if ($refundId !== null && $earlier->contains('txn_id', $prefix . $refundId)) {
                return false;
            }
            $already = (float) $earlier->sum('amount');
            $wanted = $amount === null || $amount <= 0 ? (float) $credit->amount : ($refundId !== null ? $already + $amount : $amount);
            $take = round(min($wanted, (float) $credit->amount) - $already, 2);
            if ($take <= 0) {
                return false;
            }
            $before = (float) CommonHelper::getUserWalletBalance($credit->user_id, $credit->country_id);
            $after = (float) CommonHelper::deductUserWalletBalance($take, $credit->user_id, $credit->country_id);
            $taken = round($before - $after, 2);
            if ($taken <= 0) {
                return false;
            }
            WalletTransaction::create([
                'user_id'          => $credit->user_id,
                'order_id'         => '',
                'type'             => 'debit',
                'payment_type'     => $credit->payment_type,
                'txn_id'           => $prefix . ($refundId ?? ($earlier->count() + 1)),
                'amount'           => $taken,
                'status'           => WalletTransaction::$statusSuccess,
                'message'          => 'wallet_recharge_reversed',
                'transaction_date' => now()->toDateTimeString(),
                'country_id'       => $credit->country_id,
                'currency'         => $credit->currency,
                'currency_code'    => $credit->currency_code,
            ]);

            return true;
        });
    }

    /** Has this gateway transaction already brought money in? A failed attempt does not count. */
    public function alreadyRecorded(string $gatewayTxnId): bool
    {
        if ($gatewayTxnId === '') {
            return false;
        }

        return Transaction::where('txn_id', $gatewayTxnId)->where('status', Transaction::$statusSuccess)->exists()
            || WalletTransaction::where('txn_id', $gatewayTxnId)->where('status', WalletTransaction::$statusSuccess)->exists();
    }

    /* -------------------------------------------------------------- order paid */

    private function orderPaid(array $ref, PaymentOutcome $outcome, string $txnType, string $paymentType): array
    {
        $order = Order::withTrashed()->find($ref['order_id']);
        if (!$order) {
            return ['ok' => false, 'message' => 'invalid_order_id'];
        }
        // The reference is built by us but travels through the gateway and back, so it
        // is checked against the order: same customer, and enough money for it.
        if ((int) $order->user_id !== (int) $ref['user_id']) {
            WebhookLog::warning("[Payments] reference user {$ref['user_id']} does not own order {$order->id}; not settled.");

            return ['ok' => false, 'message' => 'invalid_order_id'];
        }
        if ((float) $outcome->amount + 0.01 < (float) $order->final_total) {
            WebhookLog::warning("[Payments] paid {$outcome->amount} is below order {$order->id} total {$order->final_total}; not settled.");
            // The customer was still charged: the money stays theirs, in the wallet, as for a
            // payment that arrives after the order was cancelled. It used to be dropped.
            // Not when the currency is wrong: that is not a sum
            // the wallet can hold, and a person settles it.
            // ok only when this payment has its own credit row: a second underpaid
            // payment for the same order used to answer ok while nothing was credited.
            if (!$this->currencyRefused($outcome, $paymentType, (int) $order->country_id, $order->currency_code)
                && $this->keepInWallet($order, $outcome)) {
                return ['ok' => true, 'message' => 'underpaid_payment_kept_in_wallet'];
            }

            return ['ok' => false, 'message' => 'amount_mismatch'];
        }

        if ($this->currencyRefused($outcome, $paymentType, (int) $order->country_id, $order->currency_code)) {
            WebhookLog::warning("[Payments] paid in {$outcome->currency}, not what order {$order->id} is charged in; not settled.");

            return ['ok' => false, 'message' => 'currency_mismatch'];
        }

        /* One commit, or none, under a lock on the order so two callbacks for one payment
         * run one after the other. The money record and the order's state are the same
         * fact; written separately they can disagree, and a failure in here rolls the
         * whole lot back so the gateway's own retry settles it properly.
         *
         * Only an order still waiting for payment is settled. A signed "paid" event must
         * not bring back an order that was cancelled, refunded or returned, with
         * one exception: the gateway reported this same payment as failed and has now
         * changed its answer, as Stripe does when the shopper retries a declined card. */
        try {
            $state = DB::transaction(function () use ($ref, $order, $outcome, $txnType) {
                $locked = Order::withTrashed()->whereKey($order->id)->lockForUpdate()->first();
                $txnId = (string) $outcome->gatewayTxnId;

                $failedRow = $txnId === '' ? null : Transaction::where('txn_id', $txnId)
                    ->where('order_id', (string) $locked->id)
                    ->where('status', Transaction::$statusFailed)
                    ->where('message', '!=', self::WALLET_SHORT)
                    ->first();

                $waiting = (int) $locked->active_status === OrderStatusList::$paymentPending && !$locked->trashed();
                $changedAnswer = (int) $locked->active_status === OrderStatusList::$cancelled && !$locked->trashed() && $failedRow;
                // Only the gateway's own failure may be taken back. An order someone cancelled,
                // with items cancelled and stock returned, stays cancelled.
                if ($changedAnswer && OrderItem::where('order_id', $locked->id)->where('active_status', OrderStatusList::$cancelled)->exists()) {
                    $changedAnswer = false;
                }

                if (!$waiting && !$changedAnswer) {
                    return 'not_payable';
                }

                if ($failedRow) {
                    $failedRow->status = Transaction::$statusSuccess;
                    $failedRow->message = 'txn_order_payment';
                    $failedRow->amount = $outcome->amount ?: (float) $locked->final_total;
                    $failedRow->txn_key = mb_substr($txnId, 0, 191);
                    $failedRow->save();
                    $transaction = $failedRow;
                } else {
                    $transaction = Transaction::create([
                        'user_id'          => $ref['user_id'],
                        'order_id'         => $locked->id,
                        'type'             => $txnType,
                        'txn_id'           => $txnId,
                        'payu_txn_id'      => '',
                        'amount'           => $outcome->amount ?: (float) $locked->final_total,
                        'status'           => Transaction::$statusSuccess,
                        'message'          => 'txn_order_payment',
                        'transaction_date' => now(),
                    ]);
                }

                $order->active_status = OrderStatusList::$received;
                $order->transaction_id = $transaction->id ?? 0;

                // Coming back from a failure: undo what the failure did, so tax reports count
                // this sale and the promo use counts against its limit.
                if ($changedAnswer) {
                    DB::table('order_item_taxes')->where('order_id', $locked->id)->where('is_reversal', 1)->delete();
                    $promoCode = strstr((string) $locked->promo_code, '(', true) ?: (string) $locked->promo_code;
                    if ($promoCode !== '') {
                        $order->promo_code_id = (int) \App\Models\PromoCode::where('promo_code', $promoCode)->value('id');
                    }
                }

                // Part-paid by wallet: that part is taken only now, and it must really be
                // there. One balance can no longer discount several pending orders.
                if ((float) ($locked->wallet_balance ?? 0) > 0) {
                    if (CommonHelper::deductUserWalletBalance($locked->wallet_balance, $ref['user_id'], $locked->country_id, true) === null) {
                        throw new \UnderflowException('wallet_short');
                    }
                    CommonHelper::addWalletTransaction(
                        $locked->id,
                        0,
                        $ref['user_id'],
                        'debit',
                        $locked->wallet_balance,
                        'wallet_used_against_order_placement',
                        1,
                        // The wallet is what moved this money; $paymentType paid the rest.
                        Transaction::$paymentTypeWallet
                    );
                }

                $order->save();

                // Items follow the order, except the ones already out of the flow.
                OrderItem::where('order_id', $order->id)
                    ->whereNotIn('active_status', [OrderStatusList::$cancelled, OrderStatusList::$returned])
                    ->update(['active_status' => $order->active_status]);

                return 'settled';
            });
        } catch (\UnderflowException $e) {
            // The rest of the order cannot be covered: cancel it, keep the customer's money.
            $order->refresh();
            WebhookLog::warning("[Payments] order {$order->id}: wallet no longer covers its part; cancelled and the payment kept in the wallet.");
            $this->orderPaymentFailed($order->id, (string) $outcome->gatewayTxnId, self::WALLET_SHORT, $txnType);
            $this->keepInWallet($order, $outcome);

            return ['ok' => true, 'message' => 'wallet_short_payment_kept_in_wallet'];
        }

        if ($state === 'not_payable') {
            return $this->paidButNotPayable($order, $ref, $outcome, $txnType);
        }

        // Stock was reserved at placement; payment confirmed commits it and clears the cart.
        CommonHelper::finalizeOnlineOrderSuccess($order);

        // Paid more than the order now costs: an item was cancelled while the order waited for
        // payment, and the gateway still had the old total. The difference is the customer's,
        // once per order.
        $over = round((float) $outcome->amount - (float) Order::withTrashed()->whereKey($order->id)->value('final_total'), 2);
        if ((float) $outcome->amount > 0 && $over > 0.01
            && CommonHelper::creditWalletOnce($over, $order->user_id, $order->id, 0, 'wallet_order_overpayment_returned', $order->country_id)) {
            CommonHelper::notifyWalletRecharge($order->user_id, $over, $order->country_id, $outcome->gatewayTxnId);
        }

        $this->notifyOrderPaid($order);

        return ['ok' => true, 'message' => 'payment_settled'];
    }

    /**
     * Money arrived for an order that is no longer waiting for it. The order stays as it
     * is. A second payment on an order already paid is recorded for the admin to refund;
     * a payment on a cancelled or deleted order goes to the customer's wallet, because
     * nothing else would ever give it back.
     */
    private function paidButNotPayable(Order $order, array $ref, PaymentOutcome $outcome, string $txnType): array
    {
        $alreadyPaid = Transaction::where('order_id', (string) $order->id)
            ->where('status', Transaction::$statusSuccess)
            ->exists();

        WebhookLog::warning("[Payments] order {$order->id} is not waiting for payment (status {$order->active_status}); txn "
            . $outcome->gatewayTxnId . ' recorded without settling.');

        Transaction::create([
            'user_id'          => $ref['user_id'],
            'order_id'         => $order->id,
            'type'             => $txnType,
            'txn_id'           => (string) $outcome->gatewayTxnId,
            'payu_txn_id'      => '',
            'amount'           => $outcome->amount ?: (float) $order->final_total,
            'status'           => Transaction::$statusSuccess,
            'message'          => $alreadyPaid ? 'txn_order_payment_duplicate' : 'txn_order_payment_not_settled',
            'transaction_date' => now(),
        ]);

        if (!$alreadyPaid) {
            $this->keepInWallet($order, $outcome);
        }

        return ['ok' => true, 'message' => 'already_processed', 'duplicate' => true];
    }

    /**
     * True when this gateway payment has a credit in the wallet: written now, or by an earlier
     * delivery of the same callback. Keyed by the gateway's id, so each payment gets its own
     * credit; the id also lets a refund at the gateway take the credit back.
     */
    private function keepInWallet(Order $order, PaymentOutcome $outcome): bool
    {
        $txnId = (string) $outcome->gatewayTxnId;
        $amount = $outcome->amount ?: (float) $order->final_total;
        $credit = CommonHelper::creditWalletOnce($amount, $order->user_id, $order->id, 0, 'wallet_unsettled_order_payment', $order->country_id, 'credit', null, $txnId);
        if ($credit) {
            CommonHelper::notifyWalletRecharge($order->user_id, $amount, $order->country_id, $outcome->gatewayTxnId);

            return true;
        }

        return $txnId !== '' && WalletTransaction::where('user_id', $order->user_id)
            ->where('txn_id', $txnId)
            ->where('message', 'wallet_unsettled_order_payment')
            ->exists();
    }

    /** Push + admin panel, mail and SMS — each isolated so one channel cannot break the rest. */
    private function notifyOrderPaid(Order $order): void
    {
        try {
            dispatch(function () use ($order) {
                CommonHelper::sendNotificationOrderStatus($order);
                CommonHelper::sendOrderNotificationsToAdmins($order, 'new_order', $order->delivery_boy_id ?? null);
            })->afterResponse();
        } catch (\Throwable $e) {
            WebhookLog::error('[Payments] order notification error: ' . $e->getMessage());
        }

        try {
            dispatch(new SendEmailJob($order))->afterResponse();
        } catch (\Throwable $e) {
            WebhookLog::error('[Payments] order mail error: ' . $e->getMessage());
        }

        try {
            dispatch(function () use ($order) {
                CommonHelper::sendSmsOrderStatus($order, $order->active_status);
            })->afterResponse();
        } catch (\Throwable $e) {
            WebhookLog::error('[Payments] order SMS error: ' . $e->getMessage());
        }
    }

    /* ------------------------------------------------------------ order failed */

    /**
     * Payment refused: the order is cancelled, its tax reversed and the customer told.
     * Same behaviour as WebhookController::recordFailedPayment, which now calls this.
     */
    public function orderPaymentFailed($orderId, string $gatewayTxnId, string $message, ?string $txnType = null, bool $notify = true): void
    {
        try {
            if (empty($orderId) || !is_numeric($orderId)) {
                return;
            }
            // Locked, then every check: a payment settling between the "paid?" check and the
            // save used to be overwritten, leaving an order paid, cancelled and not refunded.
            // orderPaid locks the same row, so one of the two waits for the other.
            $order = DB::transaction(function () use ($orderId, $gatewayTxnId, $message, $txnType) {
                $order = Order::whereKey((int) $orderId)->lockForUpdate()->first();
                if (!$order) {
                    return null;
                }
                // Only an order still waiting for its payment can fail to be paid. A COD,
                // wallet, shipped or delivered order is left alone, whatever a late or forged
                // failure event says.
                if ((int) $order->active_status !== OrderStatusList::$paymentPending) {
                    WebhookLog::warning("[Payments] ignoring failure for order {$order->id}: it is not waiting for payment.");

                    return null;
                }
                /* Already paid? Then this is a late or duplicate failure event: gateways do
                   send both, and a redirect can arrive after the server callback. */
                $paid = Transaction::where('order_id', (string) $order->id)
                    ->where('status', Transaction::$statusSuccess)
                    ->exists();
                if ($paid) {
                    WebhookLog::warning("[Payments] ignoring failure for order {$order->id}: a successful payment is already recorded.");

                    return null;
                }

                $transaction = $gatewayTxnId !== '' ? Transaction::where('txn_id', $gatewayTxnId)->first() : null;
                if ($transaction) {
                    $transaction->status = Transaction::$statusFailed;
                    $transaction->message = $message;
                    $transaction->save();
                } else {
                    $transaction = Transaction::create([
                        'user_id'          => $order->user_id,
                        'order_id'         => $order->id,
                        'type'             => $txnType,
                        'txn_id'           => $gatewayTxnId,
                        'payu_txn_id'      => '',
                        'amount'           => $order->total,
                        'status'           => Transaction::$statusFailed,
                        'message'          => $message,
                        'transaction_date' => date('Y-m-d H:i:s'),
                    ]);
                }

                $order->transaction_id = $transaction->id ?? $order->transaction_id;
                $order->active_status = OrderStatusList::$cancelled;
                $order->promo_code_id = 0;
                $order->save();

                // Payment failed or expired: the timeline shows the cancellation too.
                CommonHelper::recordCancelledTimeline($order, [], true);

                // The units this order reserved go back, once. Lines placed before
                // this release left their reservation with the cart, which keeps it.
                foreach (OrderItem::where('order_id', $order->id)->where('stock_state', OrderStock::RESERVED)->get() as $item) {
                    OrderStock::giveBack($item);
                }

                return $order;
            });
            if (!$order) {
                return;
            }

            CommonHelper::reverseOrderTax($order);

            try {
                if (!$notify) {
                    return;
                }
                dispatch(function () use ($order) {
                    CommonHelper::sendPaymentFailedNotification($order);
                })->afterResponse();
            } catch (\Throwable $e) {
                WebhookLog::error('[Payments] payment failed notification error: ' . $e->getMessage());
            }
        } catch (\Throwable $e) {
            WebhookLog::error('[Payments] orderPaymentFailed error: ' . $e->getMessage());
        }
    }

    private function orderFailed(array $ref, PaymentOutcome $outcome, string $txnType): array
    {
        $this->orderPaymentFailed(
            $ref['order_id'],
            (string) $outcome->gatewayTxnId,
            $outcome->message ?: 'txn_payment_failed',
            $txnType
        );

        return ['ok' => true, 'message' => 'payment_failure_recorded'];
    }

    /* ----------------------------------------------------------------- wallet */

    /**
     * Paid in a currency this payment could not be in, for this order's or wallet's country:
     * the order's own, the one a gateway always charges (PhonePe rupees, Midtrans
     * rupiah), or the one the store set for that gateway in that country. The webhooks
     * used to check only the union of every country's settings.
     */
    private function currencyRefused(PaymentOutcome $outcome, string $paymentType, int $countryId, ?string $ownCurrency): bool
    {
        $paid = strtoupper(trim((string) $outcome->currency));
        if ($paid === '') {
            return false;
        }
        $accepted = [strtoupper((string) $ownCurrency)];
        $fixed = [Transaction::$paymentTypePhonepe => 'INR', Transaction::$paymentTypeMidtrans => 'IDR'];
        if (isset($fixed[$paymentType])) {
            $accepted[] = $fixed[$paymentType];
        }
        $keys = [
            Transaction::$paymentTypeStripe   => 'stripe_currency_code',
            Transaction::$paymentTypePaypal   => 'paypal_currency_code',
            Transaction::$paymentTypePaystack => 'paystack_currency_code',
        ];
        if (isset($keys[$paymentType]) && $countryId > 0 && ($country = \App\Models\Country::find($countryId))) {
            $accepted[] = strtoupper(trim((string) (CommonHelper::countryPaymentGateways($country)[$keys[$paymentType]] ?? '')));
        }
        $accepted = array_filter($accepted);

        return $accepted !== [] && !in_array($paid, $accepted, true);
    }

    private function walletRecharged(array $ref, PaymentOutcome $outcome, string $paymentType): array
    {
        $parts = $ref['parts'];
        $userId = $ref['user_id'];
        $meta = CommonHelper::rechargeWalletMeta(CommonHelper::parseRechargeCountryId($parts), $userId);
        if ($this->currencyRefused($outcome, $paymentType, (int) ($meta['country_id'] ?? 0), $meta['currency_code'] ?? null)) {
            WebhookLog::warning("[Payments] recharge paid in {$outcome->currency}, not this wallet's currency; not credited.");

            return ['ok' => false, 'message' => 'currency_mismatch'];
        }

        // The reference carries the moment the recharge was started (YmdHis).
        $date = now()->toDateTimeString();
        try {
            $date = Carbon::createFromFormat('YmdHis', (string) ($parts[1] ?? ''))->format('Y-m-d H:i:s');
        } catch (\Throwable $e) {
            // Keep now() — a malformed timestamp must not lose the recharge.
        }

        // The statement line and the balance are one fact, same as an order's are.
        $walletTransaction = DB::transaction(function () use ($userId, $paymentType, $outcome, $date, $meta) {
            $walletTransaction = WalletTransaction::create([
                'user_id'          => $userId,
                'order_id'         => '',
                'type'             => 'credit',
                'payment_type'     => $paymentType,
                'txn_id'           => (string) $outcome->gatewayTxnId,
                'amount'           => $outcome->amount,
                'status'           => Transaction::$statusSuccess,
                'message'          => 'wallet_successfully_recharged',
                'transaction_date' => $date,
                'country_id'       => $meta['country_id'],
                'currency'         => $meta['currency'],
                'currency_code'    => $meta['currency_code'],
            ]);

            CommonHelper::addUserWalletBalance($outcome->amount, $userId, $meta['country_id']);

            return $walletTransaction;
        });
        CommonHelper::notifyWalletRecharge($userId, $outcome->amount, $meta['country_id'], $walletTransaction->txn_id ?? null);

        return ['ok' => true, 'message' => 'wallet_recharged'];
    }

    /**
     * A failed recharge is recorded too — before this existed, a failure stored nothing
     * and the customer saw no reason their money had not arrived.
     * Same behaviour as WebhookController::recordFailedWalletRecharge.
     */
    public function walletRechargeFailed($userId, $amount, string $gatewayTxnId, string $paymentType, $countryId): void
    {
        try {
            $amount = round((float) $amount, 2);
            if (empty($userId) || !is_numeric($userId) || $amount <= 0) {
                return;
            }
            if ($gatewayTxnId !== '' && WalletTransaction::where('txn_id', $gatewayTxnId)->exists()) {
                return;
            }

            $meta = CommonHelper::rechargeWalletMeta($countryId, $userId);
            WalletTransaction::create([
                'user_id'          => $userId,
                'order_id'         => '',
                'type'             => 'credit',
                'payment_type'     => $paymentType,
                'txn_id'           => $gatewayTxnId,
                'amount'           => $amount,
                'status'           => WalletTransaction::$statusFailed,
                'message'          => 'wallet_recharge_failed',
                'transaction_date' => date('Y-m-d H:i:s'),
                'country_id'       => $meta['country_id'],
                'currency'         => $meta['currency'],
                'currency_code'    => $meta['currency_code'],
            ]);

            $cid = $meta['country_id'];
            dispatch(function () use ($userId, $amount, $cid) {
                CommonHelper::sendWalletRechargeFailedNotification($userId, $amount, $cid);
            })->afterResponse();
        } catch (\Throwable $e) {
            WebhookLog::error('[Payments] walletRechargeFailed error: ' . $e->getMessage());
        }
    }

    private function walletFailed(array $ref, PaymentOutcome $outcome, string $paymentType): array
    {
        $this->walletRechargeFailed(
            $ref['user_id'],
            $outcome->amount,
            (string) $outcome->gatewayTxnId,
            $paymentType,
            CommonHelper::parseRechargeCountryId($ref['parts'])
        );

        return ['ok' => true, 'message' => 'payment_failure_recorded'];
    }
}
