<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Passport\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;
use App\Traits\LogsActivity;
class User extends Authenticatable
{
    use SoftDeletes, LogsActivity;
    use HasApiTokens, HasFactory, Notifiable,HasRoles;

    protected $fillable = ['email','name','password','mobile','friends_code','language_id'];

    /**
     * The account a phone number or email opens. An account signed up with it; any other
     * must have proven it. One merely typed into a profile opens nothing.
     */
    /** How long an emailed code works. */
    public const EMAIL_CODE_MINUTES = 30;

    protected static function booted(): void
    {
        static::saving(function (User $user) {
            if ($user->isDirty('email_verification_code')) {
                $user->email_code_sent_at = $user->email_verification_code ? now() : null;
            }
        });
    }

    /** Is the emailed code on this account still in date? */
    public function emailCodeIsLive(): bool
    {
        return $this->email_code_sent_at
            && \Illuminate\Support\Carbon::parse($this->email_code_sent_at)->addMinutes(self::EMAIL_CODE_MINUTES)->isFuture();
    }

    /**
     * The account this address belongs to. An email account counts only once verified: one
     * registered and never verified used to hold the address for ever. A phone
     * account counts only for an address it proved.
     */
    public function scopeOwnsEmail($query, $email)
    {
        return $query->emailIs($email)
            ->where(fn ($q) => $q->whereIn('type', ['google', 'apple'])
                ->orWhere(fn ($q2) => $q2->where('type', 'email')->where('is_verified', 1))
                ->orWhere(fn ($q2) => $q2->where('type', 'phone')->whereNotNull('email_verified_at')));
    }

    /** Exact, apart from case: MySQL's collation also matched víctim@x to victim@x. */
    public function scopeEmailIs($query, $email)
    {
        return $query->where('email', $email)
            ->whereRaw('LOWER(email) = ? COLLATE utf8mb4_bin', [mb_strtolower(trim((string) $email))]);
    }

    /**
     * Is this address only ever typed into a phone account's profile, with nobody proving it?
     * It gets no customer mail, so nobody can have the store mail a stranger. A panel login
     * is never affected: otherwise typing an admin's address here would silence their mail.
     */
    public static function isUnprovenContactEmail(string $email): bool
    {
        return self::where('email', $email)->where('type', 'phone')->whereNull('email_verified_at')->exists()
            && !self::ownsEmail($email)->exists()
            && !Admin::where('email', $email)->exists();
    }

    public function scopeOwnsMobile($query, $mobile, $countryCode)
    {
        return $query->where('mobile', $mobile)
            ->where('country_code', $countryCode)
            ->where(fn ($q) => $q->where('type', 'phone')->orWhereNotNull('mobile_verified_at'));
    }

    protected $hidden = ['password', 'email_verification_code', 'email_code_sent_at'];


    public static $deactive = 0;
    public static $active = 1;
    public static $register = 2;

    public static $activeStatus = "Active";
    public static $deactiveStatus = "Deactive";
    public static $registerStatus = "Register";

    public function getProfileAttribute($value){
        if(trim((string) $value) == ""){
            return asset('images/user_default_profile.png');
        }
        return asset('storage/'.$value);
    }

    /**
     * Back-compat virtual balance: wallets are country-wise now (user_wallets).
     * Reads the user's registration-country wallet. Writes must use the country-aware
     * CommonHelper wallet helpers.
     */
    public function getBalanceAttribute()
    {
        return (float) (UserWallet::where('user_id', $this->id)
            ->where('country_id', (int) ($this->country_id ?? 0))
            ->value('balance') ?? 0);
    }

    public function language()
    {
        return $this->belongsTo(Language::class, 'language_id');
    }

    public function country()
    {
        return $this->belongsTo(Country::class, 'country_id');
    }

    public function wallets()
    {
        return $this->hasMany(UserWallet::class, 'user_id');
    }
}
