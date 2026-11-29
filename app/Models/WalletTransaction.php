<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class WalletTransaction extends Model
{
    use HasFactory;

    /**
     * Unique gateway key, for money that really arrived. A failed attempt keeps
     * NULL: the same id may succeed on a retry, and that must still be recorded.
     */
    protected static function booted(): void
    {
        static::creating(function ($model) {
            $id = trim((string) ($model->txn_id ?? ''));
            $model->txn_key = ($id === '' || $model->status !== self::$statusSuccess) ? null : mb_substr($id, 0, 191);
        });
    }
    public static $statusSuccess = "success";
    public static $statusFailed = "failed";

    public static $paymentTypeCod = "COD";

    public static $paymentTypeStripe = "Stripe";
    public static $paymentTypeRazorpay = "Razorpay";
    public static $paymentTypePaystack = "Paystack";
    public static $paymentTypePaypal = "Paypal";

    protected $fillable = [
        'user_id',
        'country_id',
        'zone_id',
        'txn_id',
        'payment_type',
        'transaction_date',
        'status',
        'type',
        'amount',
        'message',
        'currency',
        'currency_code',
    ];

     protected $casts = [
        'amount' => 'decimal:2',
    ];

    // Force output as float
    public function getAmountAttribute($value)
    {
        return (float) $value;
    }

}
