<?php

namespace App\Http\Controllers\API\Customer;

use App\Helpers\CommonHelper;
use App\Helpers\SmsHelper;
use App\Http\Controllers\Controller;
use App\Models\NotificationPreference;
use App\Models\Setting;
use App\Models\SmsVerification;
use App\Services\CustomerIdentityVerifier;
use App\Models\UserToken;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Auth;
use App\Models\User;
use Illuminate\Validation\Rule;

class CustomerAuthController extends Controller
{
    
    private function normalizeCountryCode($code): string
    {
        $default = Setting::where('variable', 'country_code')->value('value') ?? '+91';
        // Ensure default itself is normalized
        if ($default && !str_starts_with($default, '+')) {
            $default = '+' . ltrim(preg_replace('/\D/', '', $default), '0');
        }

        if (!$code) {
            return $default;
        }

        $digits = preg_replace('/\D/', '', (string) $code);

        if (!$digits) {
            return $default;
        }

        return '+' . ltrim($digits, '0');
    }

    /**
     * @param int|null $countryId When given, `balance` is that country's wallet; otherwise
     *                            the user's home-country balance (back-compat).
     */
    private function formatUserResponse($user, $accessToken = null, $countryId = null): array
    {
        $balance = $countryId
            ? CommonHelper::getUserWalletBalance($user->id, $countryId)
            : $user->balance;

        $data = [
            'id'            => $user->id,
            'name'          => $user->name,
            'email'         => $user->email,
            'country_code'  => $user->country_code,
            'country_id'    => (int) $user->country_id,
            'mobile'        => $user->mobile,
            'mobile_verified' => !empty($user->mobile) && ($user->type === 'phone' || !empty($user->mobile_verified_at)),
            'email_verified' => !empty($user->email) && ($user->type !== 'phone' || !empty($user->email_verified_at)),
            'profile'       => $user->profile,
            'balance'       => $balance,
            'wallets'       => CommonHelper::getUserWallets($user->id),
            'referral_code' => $user->referral_code ?? '',
            'type'          => $user->type,
        ];

        if ($accessToken !== null) {
            $data['access_token'] = $accessToken;
        }

        return $data;
    }

    /**
     * The phone or email a request names must be proven, not just typed.
     * There is no switch for this. Password logins prove themselves
     * with the password and are not affected. Returns the error response, or null.
     */
    private function identityNotProven(Request $request, string $flow)
    {
        $type = (string) $request->type;
        $token = $request->input('firebase_id_token');

        if ($type === 'phone') {
            $passwordLogin = $flow === 'login' && $request->phone_auth_type === 'phone_auth_password';
            if ($passwordLogin) {
                return null;
            }
            $cc = $this->normalizeCountryCode($request->input('country_code'));
            $mobile = (string) ($flow === 'login' ? $request->id : $request->mobile);
            // The public demo signs in with this shared number; demo mode only.
            if ($flow === 'login' && isDemoMode() && $mobile === '9876543210') {
                return null;
            }
            $ok = CustomerIdentityVerifier::phoneProven($token, $request->input('otp'), $cc, $mobile)
                || ($flow === 'register' && CustomerIdentityVerifier::consumeRegistrationToken($request->input('phone_verification_token'), $cc . $mobile));
        } elseif (in_array($type, ['google', 'apple'], true)) {
            $email = (string) ($flow === 'login' ? $request->id : $request->email);
            $ok = CustomerIdentityVerifier::emailProven($token, $email);
        } else {
            return null; // email + password
        }

        return $ok ? null : CommonHelper::responseError('identity_not_verified', 'IDENTITY_NOT_VERIFIED');
    }

    /** A referral code that belongs to another active customer, or nothing. */
    private function usableFriendsCode($code, ?User $self = null): ?string
    {
        $code = trim((string) $code);
        if ($code === '') {
            return null;
        }
        $owner = User::where('status', 1)->where('referral_code', $code)->first(['id']);

        return $owner && (!$self || (int) $owner->id !== (int) $self->id) ? $code : null;
    }

    /** Unique, so a bonus can only ever reach one person. */
    private function newReferralCode(): string
    {
        do {
            $code = strtoupper(bin2hex(random_bytes(4)));
        } while (User::where('referral_code', $code)->exists());

        return $code;
    }

    /** Is there an account this login could open? Password logins check theirs below. */
    private function loginAccountExists(Request $request): bool
    {
        if ($request->type === 'phone') {
            return User::ownsMobile($request->id, $this->normalizeCountryCode($request->input('country_code')))->exists();
        }
        if (in_array($request->type, ['google', 'apple'], true)) {
            return User::ownsEmail($request->id)->exists();
        }
        return true;
    }

    public function login(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'type'    => 'required|in:phone,google,apple,email',
            'id'      => 'required', // mobile for phone, email for google/apple/email
            'country_code' => 'required_if:type,phone|nullable|string',
            'phone_auth_type' => 'required_if:type,phone|in:phone_auth_otp,phone_auth_password',
            'password' => [
                'required_if:type,email',
            ],
        ], [
            'password.min' => 'invalid_password',
        ]);

        if ($validator->fails()) {
            $firstKey = $validator->errors()->first();
            return CommonHelper::responseError($firstKey, strtoupper($firstKey));
        }
        // A number or email with no account has nothing to protect: let it reach the normal
        // USER_NOT_EXIST answer below, so the app can move on to registration.
        if ($this->loginAccountExists($request) && ($denied = $this->identityNotProven($request, 'login')) !== null) {
            return $denied;
        }
        if ($request->type == 'phone') {
            $loginCountryCode = $this->normalizeCountryCode($request->input('country_code'));
            // Any account type, so an email-registered user who verified a mobile in their profile
            // can log in via phone. A number nobody proved is a contact number and opens nothing.
            $user = User::ownsMobile($request->id, $loginCountryCode)
                ->where('status', 0)
                ->first();
            if ($user) {
                return CommonHelper::responseError('user_deactivated', 'USER_DEACTIVATED');
            }
            $user = User::ownsMobile($request->id, $loginCountryCode)->first();

            if (!$user) {
                return CommonHelper::responseError('user_not_exist', 'USER_NOT_EXIST');
            }

            if ($request->phone_auth_type == 'phone_auth_password') {
                if (empty($user->password)) {
                    return CommonHelper::responseError('user_exist_password_blank', 'USER_EXIST_PASSWORD_BLANK');
                }
            }
            // No Auth::login: that is the panel's web guard (Admin provider), so a customer session there
            // resolved as the admin with the same id. Customers use tokens only.
            if (
                ($request->type == 'email' || ($request->type == 'phone' && $request->phone_auth_type == 'phone_auth_password'))
            ) {
                if (empty($user->password) || !password_verify($request->password, $user->password)) {
                    return CommonHelper::responseError(__('invalid_password'), 'INVALID_PASSWORD');
                }
            }
            $accessToken = $user->createToken(\App\Http\Middleware\EnsureTokenAudience::CUSTOMER)->accessToken;
            $res = $this->formatUserResponse($user, $accessToken);
            // **Update or create FCM token - match by user_id + fcm_token**
            if (isset($request->fcm_token)) {
                UserToken::updateOrCreate(
                    ['user_id' => $user->id, 'fcm_token' => $request->fcm_token],
                    ['type' => 'customer', 'platform' => $request->platform ?? 'android', 'language_id' => $request->input('language_id') ?: CommonHelper::getDefaultLanguageId()]
                );
            }

            return CommonHelper::responseSuccessWithData('user_already_exist', $res, 'USER_ALREADY_EXIST');
        }

        if ($request->type === 'email') {
            // Allow a phone-registered user (who has this email in their profile) to log in via email.
            // Social accounts (google/apple) still can't be password-logged.
            $existingUserWithDifferentType = User::where('email', $request->id)
                ->whereNotIn('type', [$request->type, 'phone'])
                ->first();

            if ($existingUserWithDifferentType) {
                $existType = $existingUserWithDifferentType->type;
                return CommonHelper::responseError('user_exist_with_' . $existType, 'USER_EXIST_WITH_' . strtoupper($existType));
            }

            $user =  User::where('email', $request->id)
                ->where('type', $request->type)
                ->where('status', 0)
                ->first();
            if ($user) {
                return CommonHelper::responseError('user_deactivated', 'USER_DEACTIVATED');
            }
            $user = User::where('email', $request->id)
                ->where('is_verified', 0)
                ->where('type', $request->type)
                ->first();

            if ($user) {
                // The password first: a code used to be mailed to the address for anyone who
                // typed it, which also re-armed a sign-up someone else had started.
                if (empty($user->password) || !password_verify((string) $request->password, (string) $user->password)) {
                    return CommonHelper::responseError(__('invalid_password'), 'INVALID_PASSWORD');
                }
                $verificationCode = random_int(100000, 999999);
                $user->email_verification_code = $verificationCode;
                $user->is_verified = false; // Initially not verified

                try {
                    CommonHelper::sendMailByTemplate($user->email, 'verify_email_customer', [
                        'customer_name' => $user->name ?? '',
                        'code'          => $verificationCode,
                    ], $user->language_id ? (int) $user->language_id : null);

                    $user->save();
                } catch (\Exception $e) {
                    Log::error('Failed to send verification email: ' . $e->getMessage());
                    return CommonHelper::responseError('failed_to_send_verification_email', 'FAILED_TO_SEND_VERIFICATION_EMAIL');
                }

                return CommonHelper::responseError('email_not_verified', 'EMAIL_NOT_VERIFIED');
            }
        }

        if (in_array($request->type, ['google', 'apple'])) {

            $user =  User::where('email', $request->id)
                ->where('type', $request->type)
                ->where('status', 0)
                ->first();
            if ($user) {
                return CommonHelper::responseError('user_deactivated', 'USER_DEACTIVATED');
            }
            $user = User::ownsEmail($request->id)->first();

            if ($user) {
                if (strtolower($user->type) !== strtolower($request->type)) {
                    return CommonHelper::responseError('user_exist_with_' . $user->type, 'USER_EXIST_WITH_' . strtoupper($user->type));
                }
            }
        }

        if ($request->type === 'phone') {
            $loginCountryCode = $this->normalizeCountryCode($request->input('country_code'));
            $user = User::select('id', 'name', 'email', 'email_verified_at', 'country_code', 'mobile', 'mobile_verified_at', 'profile', 'country_id', 'referral_code', 'status', 'type', 'password')
                ->where('type', $request->type)
                ->where('mobile', $request->id)
                ->where('country_code', $loginCountryCode)
                ->first();
        } elseif (in_array($request->type, ['google', 'apple'])) {
            $user = User::select('id', 'name', 'email', 'email_verified_at', 'country_code', 'mobile', 'mobile_verified_at', 'profile', 'country_id', 'referral_code', 'status', 'type')
                ->where('type', $request->type)
                ->where('email', $request->id)
                ->first();
        } elseif ($request->type === 'email') {
            // Match a verified email-registered user, OR a phone-registered user that owns this email.
            $user = User::select('id', 'name', 'email', 'email_verified_at', 'password', 'country_code', 'mobile', 'mobile_verified_at', 'profile', 'country_id', 'referral_code', 'status', 'type')
                ->where('email', $request->id)
                ->where(function ($q) {
                    $q->where(function ($q2) {
                        $q2->where('type', 'email')->where('is_verified', 1);
                    })->orWhere(fn ($q2) => $q2->where('type', 'phone')->whereNotNull('email_verified_at'));
                })
                ->first();
        }

        if ($user) {
            // **For email login and phone login with password**
            if (
                ($request->type == 'email' || ($request->type == 'phone' && $request->phone_auth_type == 'phone_auth_password'))
            ) {
                if (empty($user->password) || !password_verify($request->password, $user->password)) {
                    return CommonHelper::responseError(__('invalid_password'), 'INVALID_PASSWORD');
                }
            }

            // **Check if the user is inactive**
            if ($user->status == User::$deactive) {
                return CommonHelper::responseError(__('this_customer_account_is_deactivated_kindly_contact_admin'), 'ACCOUNT_DEACTIVATED');
            }

            // **Login user and create access token**
            $accessToken = $user->createToken(\App\Http\Middleware\EnsureTokenAudience::CUSTOMER)->accessToken;
            $res = $this->formatUserResponse($user, $accessToken);

            // **Update or create FCM token - match by user_id + fcm_token**
            if (isset($request->fcm_token)) {
                UserToken::updateOrCreate(
                    ['user_id' => $user->id, 'fcm_token' => $request->fcm_token],
                    ['type' => 'customer', 'platform' => $request->platform ?? 'android', 'language_id' => $request->input('language_id') ?: CommonHelper::getDefaultLanguageId()]
                );
            }

            return CommonHelper::responseSuccessWithData('success', $res, 'SUCCESS');
        } else {
            return CommonHelper::responseError(__('user_not_exist'), 'USER_NOT_EXIST');
        }
    }

    public function register(Request $request)
    {
        $requestData = $request->all();

        $registerCountryCode = $this->normalizeCountryCode($request->input('country_code'));
        $mobileRules = ['required_if:type,phone', 'nullable', 'numeric'];

        if ($request->filled('mobile')) {
            $mobileRules[] = Rule::unique('users', 'mobile')
                ->where(function ($query) use ($registerCountryCode) {
                    // A contact number nobody proved does not stop its real owner registering it.
                    $query->where('country_code', $registerCountryCode)
                        ->where(function ($q) {
                            $q->where(fn ($p) => $p->where('type', 'phone')->where('is_verified', 1))
                                ->orWhere(fn ($o) => $o->where('type', '!=', 'phone')->whereNotNull('mobile_verified_at'));
                        });
                })
                ->whereNull('deleted_at');
        }

        $validator = Validator::make($requestData, [
            'type'            => 'required|in:phone,apple,google,email',
            'country_code'    => 'required_if:type,phone|nullable|string',
            'mobile'          => $mobileRules,
            'email'           => 'required_if:type,apple,google,email|email',
            'phone_auth_type' => 'nullable|in:phone_auth_otp,phone_auth_password',
            'password'        => [
                'nullable',
                function ($attribute, $value, $fail) use ($request) {
                    if (
                        ($request->type == 'phone' && $request->phone_auth_type == 'phone_auth_password') ||
                        $request->type == 'email'
                    ) {
                        if (empty($value)) {
                            $fail('password_required');
                        }
                    }
                }
            ],
        ], [
            'mobile.unique' => 'mobile_number_already_registered_please_login',
            'email.unique' => 'email_already_taken',
        ]);


        if ($validator->fails()) {
            $firstKey = $validator->errors()->first();
            return CommonHelper::responseError($firstKey, strtoupper($firstKey));
        }
        if (($denied = $this->identityNotProven($request, 'register')) !== null) {
            return $denied;
        }

        // The contact an account signs in with is checked above. A second one sent alongside
        // it stays a contact number or contact email, which opens nothing, unless proven.
        $secondMobileProven = $request->type !== 'phone' && $request->filled('mobile')
            && CustomerIdentityVerifier::phoneProven($request->input('firebase_id_token'), $request->input('otp'), $registerCountryCode, (string) $request->mobile);
        $secondEmailProven = $request->type === 'phone' && $request->filled('email')
            && CustomerIdentityVerifier::emailProven($request->input('firebase_id_token'), (string) $request->email);

        // Enforce the configured password policy wherever a password is supplied.
        if ($request->filled('password')
            && ($pwErr = CommonHelper::validatePasswordPolicy($request->password)) !== null) {
            return CommonHelper::responseError($pwErr);
        }

        try {
            // Mobile + country_code is unique across ALL types. An unverified phone row
            // is an abandoned attempt, so it is reused rather than refused.
            $pendingUser = null;
            if ($request->type == 'phone') {
                $existing = User::ownsMobile($request->mobile, $registerCountryCode)->first();
                if ($existing) {
                    if ((int) $existing->is_verified === 1 || $existing->type !== 'phone') {
                        return CommonHelper::responseError('user_already_exist', 'USER_ALREADY_EXIST');
                    }
                    $pendingUser = $existing;
                }
            }

            /* Email started but never verified: the customer never typed the code, or
               closed the dialog. Send a fresh code and let them carry on — the old
               behaviour returned EMAIL_NOT_VERIFIED with no new mail, which left the
               address unusable from the register screen. */
            if ($request->type === 'email') {
                $pending = User::where('email', $request->email)
                    ->where('type', $request->type)
                    ->where('is_verified', 0)
                    ->first();

                if ($pending) {
                    if ($pending->status == User::$deactive) {
                        return CommonHelper::responseError(__('this_customer_account_is_deactivated_kindly_contact_admin'), 'ACCOUNT_DEACTIVATED');
                    }

                    // A retry proves nothing about who sends it, so it changes nothing on the
                    // pending account: it only sends a fresh code. Overwriting the password let
                    // anyone register the address again after its owner and have the owner
                    // verify an account with their password. A retry with another
                    // password marks the account, and verifying it then clears the password
                    // unless the owner sets one there.
                    if ($request->filled('password') && !password_verify((string) $request->password, (string) $pending->password)) {
                        Cache::put(self::contestedKey((int) $pending->id), 1, now()->addDays(8));
                    }

                    $verificationCode = random_int(100000, 999999);
                    $pending->email_verification_code = $verificationCode;
                    $pending->is_verified = false;

                    try {
                        CommonHelper::sendMailByTemplate($pending->email, 'verify_email_customer', [
                            'customer_name' => $pending->name ?? '',
                            'code'          => $verificationCode,
                        ], $pending->language_id ? (int) $pending->language_id : null);
                        $pending->save();
                    } catch (\Exception $e) {
                        Log::error('Failed to send verification email: ' . $e->getMessage());
                        return CommonHelper::responseError('failed_to_send_verification_email', 'FAILED_TO_SEND_VERIFICATION_EMAIL');
                    }

                    if ($request->hasFile('profile')) {
                        $pending->profile = CommonHelper::uploadFile($request, 'profile', 'customers', $pending->profile, 'public', \App\Support\SafeUpload::IMAGES);
                        $pending->save();
                    }

                    return CommonHelper::responseSuccess('verification_mail_sent_successfully', 'VERIFICATION_MAIL_SENT');
                }
            }

            if (in_array($request->type, ['google', 'apple', 'email'])) {
                $user = User::ownsEmail($request->email)->first();

                if ($user) {
                    return CommonHelper::responseError('user_exist_with_' . $user->type, 'USER_EXIST_WITH_' . strtoupper($user->type));
                }
            }

            // Also check if email is already used when registering via phone
            if ($request->type == 'phone' && $request->filled('email')) {
                $existingEmailUser = User::ownsEmail($request->email)->first();
                if ($existingEmailUser) {
                    return CommonHelper::responseError('user_exist_with_' . $existingEmailUser->type, 'USER_EXIST_WITH_' . strtoupper($existingEmailUser->type));
                }
            }

            if ($request->type == 'phone') {
                // Either the abandoned row from above, or none (a brand-new number).
                $user = $pendingUser;
            } elseif (in_array($request->type, ['google', 'apple', 'email'])) {
                $user = User::where('type', $request->type)
                    ->where('email', $request->email)
                    ->first();
            }

            $needsEmailVerificationReturn = false;
            if ($user) {
                if ($user->status == User::$deactive) {
                    return CommonHelper::responseError(__('this_customer_account_is_deactivated_kindly_contact_admin'), 'ACCOUNT_DEACTIVATED');
                }

                // Retried phone registration: refresh what they re-entered and treat the
                // number as verified (the OTP is checked before register is called).
                if ($request->type == 'phone' && $user === $pendingUser) {
                    if ($request->filled('name')) {
                        $user->name = $request->name;
                    }
                    if ($request->filled('email')) {
                        $user->email = $request->email;
                        $user->email_verified_at = $secondEmailProven ? now() : null;
                    }
                    if ($request->filled('password')) {
                        $user->password = bcrypt($request->password);
                    }
                    if ($request->filled('country_id')) {
                        $user->country_id = $request->country_id;
                    }
                    if ($request->filled('friends_code')) {
                        $user->friends_code = $this->usableFriendsCode($request->friends_code, $user);
                    }
                    $user->is_verified = true;
                    $user->save();
                    $this->releaseContactMobile((string) $user->mobile, (string) $user->country_code, (int) $user->id);
                }
            } else {
                // Create a new user
                $referral_code = $this->newReferralCode();

                $user = new User();
                $user->name = $request->input('name', '');
                $user->email = $request->input('email', '');
                $user->email_verified_at = $secondEmailProven ? now() : null;
                $user->referral_code = $referral_code;
                $user->status = 1;
                $user->country_code = $registerCountryCode;
                $user->country_id = $request->input('country_id') ?: null;
                $user->mobile = $request->input('mobile', '');
                $user->mobile_verified_at = $secondMobileProven ? now() : null;
                $user->password = $request->password ? bcrypt($request->password) : null;
                $user->type = $request->type;
                $user->friends_code = $this->usableFriendsCode($request->friends_code);
                $user->language_id = CommonHelper::getDefaultLanguageId();
                // Phone (OTP) and social identities arrive already proven; only email
                // has to verify here, and the block below sets its code.
                $user->is_verified = $request->type !== 'email';

                // Save user first to get ID (needed for profile filename)
                $user->save();
                if ($request->type !== 'email' && $request->type !== 'phone') {
                    $this->releaseContactEmail((string) $user->email, (int) $user->id);
                }
                if ($request->type === 'phone' || $secondMobileProven) {
                    $this->releaseContactMobile((string) $user->mobile, (string) $user->country_code, (int) $user->id);
                }

                // Welcome the freshly-registered customer.
                CommonHelper::sendWelcomeNotification($user);

                // Email Verification Process - defer return so profile can be processed first
                if ($request->type == 'email') {
                    $verificationCode = random_int(100000, 999999);
                    $user->email_verification_code = $verificationCode;
                    $user->is_verified = false;
                    $user->save();

                    try {
                        CommonHelper::sendMailByTemplate($user->email, 'verify_email_customer', [
                            'customer_name' => $user->name ?? '',
                            'code'          => $verificationCode,
                        ], $user->language_id ? (int) $user->language_id : null);
                        $needsEmailVerificationReturn = true;
                    } catch (\Exception $e) {
                        Log::error('Failed to send verification email: ' . $e->getMessage());
                        return CommonHelper::responseError('failed_to_send_verification_email', 'FAILED_TO_SEND_VERIFICATION_EMAIL');
                    }
                }
            }

            // Single profile upload block - runs for both new and existing users
            if ($request->hasFile('profile')) {
                $user->profile = CommonHelper::uploadFile($request, 'profile', 'customers', $user->profile, 'public', \App\Support\SafeUpload::IMAGES);
                $user->save();
            }

            if ($needsEmailVerificationReturn) {
                return CommonHelper::responseSuccess('verification_mail_sent_successfully', 'VERIFICATION_MAIL_SENT');
            }

            // Authenticate user
            $accessToken = $user->createToken(\App\Http\Middleware\EnsureTokenAudience::CUSTOMER)->accessToken;
            $res = $this->formatUserResponse($user, $accessToken);

            // Save FCM token if provided
            if ($request->has('fcm_token') && filled($request->fcm_token)) {
                $language_id = $request->input('language_id') ?: CommonHelper::getDefaultLanguageId();
                UserToken::updateOrCreate(
                    ['fcm_token' => $request->fcm_token],
                    [
                        'user_id' => $user->id,
                        'platform' => $request->platform ?? 'android',
                        'type' => 'customer',
                        'language_id' => $language_id,
                    ]
                );
            }

            return CommonHelper::responseSuccessWithData('success', $res, 'SUCCESS');
        } catch (\Exception $e) {
            Log::error('Register : ' . $e->getMessage());
            return CommonHelper::exceptionError($e, 'REGISTER_FAILED');
        }
    }

    public function logout(Request $request)
    {
        if (isset($request->fcm_token)) {
            UserToken::where('type', 'customer')
                ->where('user_id', $request->user()->id)
                ->where('fcm_token', $request->fcm_token)
                ->delete();
        }

        $token = $request->user()->token();
        $token->revoke();

        return CommonHelper::responseSuccess(__('you_have_been_successfully_logged_out'));
    }

    public function notLogin()
    {
        return CommonHelper::responseError(__('unauthorized'));
    }

    public function deleteAccount(Request $request)
    {
        try {
            $user_id = auth()->user()->id;
            $user = User::where('id', $user_id)->first();

            if (isDemoMode() && $user->mobile == '9876543210') {
                return CommonHelper::responseError("This function is not available in demo mode!");
            }
            if ($user->balance > 0) {
                return CommonHelper::responseError("cannot_delete_account_with_balance");
            }
            NotificationPreference::where('user_type', 0)->where('user_id', $user_id)->delete();
            UserToken::where('user_id', $user_id)->delete();
            // Deleting an account removes the person from it: the row stays (orders point
            // at it) but name, contact details, photo and password go.
            $user->forceFill([
                'name' => 'Deleted user',
                'email' => null,
                'mobile' => null,
                'profile' => null,
                'password' => \Illuminate\Support\Facades\Hash::make(\Illuminate\Support\Str::random(40)),
                'email_verification_code' => null,
                'referral_code' => null,
                'status' => 0,
            ])->save();
            \App\Models\UserAddress::where('user_id', $user_id)->delete();

            // A deleted account keeps no working session, old-style
            // tokens included.
            \App\Support\TokenRevoker::deletedCustomer((int) $user->id);

            $user->delete();
            return CommonHelper::responseSuccess("your_account_deleted_successfully");
        } catch (\Exception $e) {
            Log::error('Login : ' . $e->getMessage());
            return CommonHelper::exceptionError($e);
        }
    }

    public function editProfile(Request $request)
    {
        $user = auth()->user();
        $profileCountryCode = $this->normalizeCountryCode($request->input('country_code', $user->country_code));

        $emailRule = $user->type === 'phone'
            ? ['nullable', 'email', $this->emailFreeRule($user)]
            : 'nullable';
        $validator = Validator::make($request->all(), [
            // Bounded, and a plain value: an array mobile was a 500, an unbounded name a free
            // text box.
            'name'   => 'required|string|max:191',
            'email'  => $emailRule,
            'country_id' => 'nullable|integer|exists:countries,id',
            'country_code' => 'required_with:mobile|nullable|string|max:8',
            'mobile' => [
                'nullable',
                'numeric',
                'digits_between:4,16',
                Rule::unique('users', 'mobile')
                    ->ignore($user->id)
                    ->where(function ($query) use ($profileCountryCode) {
                        $query->where('country_code', $profileCountryCode);
                    })
                    ->whereNull('deleted_at'),
            ],
        ], [
            'email.unique'  => 'email_has_already_taken',
            'mobile.unique' => 'mobile_number_has_already_taken',
        ]);

        if ($validator->fails()) {
            return CommonHelper::responseError($validator->errors()->first());
        }
 
        if (isDemoMode() && $user->mobile == '9876543210') {
            return CommonHelper::responseError("This function is not available in demo mode!");
        }

        // A new phone or email is proven through its Verify call, which saves it. Login and
        // password reset find the account by these, so a claimed one would open the claimant's
        // account to its real owner. With no way to send a code on this store, a new one is
        // kept as a contact number or contact email, which opens nothing.
        $changesMobile = $user->type !== 'phone' && $request->filled('mobile')
            && ((string) $request->mobile !== (string) $user->mobile || $profileCountryCode !== (string) $user->country_code);
        if ($changesMobile && CustomerIdentityVerifier::phoneVerificationAvailable()) {
            return CommonHelper::responseError('verify_mobile_first', 'MOBILE_NOT_VERIFIED');
        }
        $changesEmail = $user->type === 'phone' && $request->filled('email')
            && strcasecmp(trim((string) $request->email), trim((string) $user->email)) !== 0;
        if ($changesEmail && CustomerIdentityVerifier::emailVerificationAvailable()) {
            return CommonHelper::responseError('verify_email_first', 'EMAIL_NOT_VERIFIED');
        }

        $user->name = $request->name;

        if ($user->type === 'phone') {
            if (!$request->filled('email') || $changesEmail) {
                $user->email_verified_at = null;
            }
            $user->email = $request->filled('email') ? $request->email : null;
        }

        if ($request->filled('country_id')) {
            $user->country_id = (int) $request->country_id;
        }

        if ($user->type !== 'phone') {
            if ($request->filled('mobile')) {
                if ($changesMobile) {
                    $user->mobile_verified_at = null;
                }
                $user->mobile = $request->mobile;
                $user->country_code = $profileCountryCode;
            } else {
                $user->mobile = null;
                $user->mobile_verified_at = null;
            }
        }

        if ($request->hasFile('profile')) {
            $user->profile = CommonHelper::uploadFile($request, 'profile', 'customers', $user->profile, 'public', \App\Support\SafeUpload::IMAGES);
        }

        if ($user->status == 2) {
            if (isset($request->referral_code)) {
                $user->friends_code = $this->usableFriendsCode($request->referral_code, $user) ?? $user->friends_code;
            }
            $user->status = 1;
        }

        $user->save();

        // Balance for the current-location country (when lat/long provided).
        $countryId = null;
        if ($request->filled('latitude') && $request->filled('longitude')) {
            $channel = strtolower(trim((string) $request->header('channel')));
            $channel = in_array($channel, ['quick', 'ecommerce'], true) ? $channel : null;
            $countryId = optional(CommonHelper::resolveCountry($request->latitude, $request->longitude, $channel))->id;
        }

        return CommonHelper::responseSuccessWithData('profile_updated_successfully', $this->formatUserResponse($user, null, $countryId), 'SUCCESS');
    }

    /** Free for this customer: no one else owns it. A contact email nobody proved owns nothing. */
    private function emailFreeRule(User $user)
    {
        // The same owners as User::ownsEmail: an email account nobody verified owns nothing.
        return Rule::unique('users', 'email')->ignore($user->id)->whereNull('deleted_at')->where(function ($query) {
            $query->where(fn ($q) => $q->whereIn('type', ['google', 'apple'])
                ->orWhere(fn ($q2) => $q2->where('type', 'email')->where('is_verified', 1))
                ->orWhere(fn ($q2) => $q2->where('type', 'phone')->whereNotNull('email_verified_at')));
        });
    }

    /**
     * Proven by someone: it comes off any profile that merely listed it as a contact email,
     * and an email account somebody registered with it and never verified is removed.
     */
    private function releaseContactEmail(string $email, int $exceptUserId): void
    {
        if ($email === '') {
            return;
        }
        User::where('email', $email)->where('id', '!=', $exceptUserId)->where('type', 'phone')
            ->whereNull('email_verified_at')->update(['email' => null]);
        User::where('email', $email)->where('id', '!=', $exceptUserId)->where('type', 'email')
            ->where('is_verified', 0)->get()->each(fn (User $pending) => $pending->delete());
    }

    /**
     * Proven by someone: the number comes off any other profile that merely listed it as a
     * contact number. Without this, a customer who registered by email with their number
     * typed in, and later signed up by phone OTP, showed as two customers with one number.
     * The email account itself is kept: nothing proves it belongs to the same person.
     */
    private function releaseContactMobile(string $mobile, string $countryCode, int $exceptUserId): void
    {
        if ($mobile === '') {
            return;
        }
        User::where('mobile', $mobile)->where('country_code', $countryCode)
            ->where('id', '!=', $exceptUserId)->where('type', '!=', 'phone')->whereNull('mobile_verified_at')
            ->update(['mobile' => null]);
    }

    /** Set when a repeated sign-up for a pending account came with another password. */
    private static function contestedKey(int $userId): string
    {
        return 'signup_password_contested:' . $userId;
    }

    /** Where the code for one customer changing to one email waits. */
    public static function emailChangeKey(int $userId, string $email): string
    {
        return 'email_change:' . $userId . ':' . sha1(strtolower(trim($email)));
    }

    private function emailChangeProven(Request $request, User $user): bool
    {
        $email = (string) $request->email;
        if (CustomerIdentityVerifier::emailProven($request->input('firebase_id_token'), $email, 300)) {
            return true;
        }
        $key = self::emailChangeKey((int) $user->id, $email);
        $expected = (string) Cache::get($key, '');
        // Counted per account, whichever spelling of the address was typed.
        if ($expected === '' || !\App\Support\CodeAttempts::matches('email-change:' . $user->id, trim((string) $request->input('email_code')), $expected)) {
            return false;
        }
        Cache::forget($key);

        return true;
    }

    /**
     * The profile's Verify button for a phone number: proves it and saves it. The code comes
     * from Firebase on the device (firebase_id_token) or from send_sms (otp).
     */
    public function verifyProfileMobile(Request $request)
    {
        $user = $request->user();
        $countryCode = $this->normalizeCountryCode($request->input('country_code'));
        $validator = Validator::make($request->all(), [
            'country_code' => 'required|string',
            'mobile' => [
                'required',
                'numeric',
                Rule::unique('users', 'mobile')->ignore($user->id)->whereNull('deleted_at')->where(function ($query) use ($countryCode) {
                    $query->where('country_code', $countryCode)->where(function ($q) {
                        $q->where(fn ($p) => $p->where('type', 'phone'))
                            ->orWhere(fn ($o) => $o->where('type', '!=', 'phone')->whereNotNull('mobile_verified_at'));
                    });
                }),
            ],
        ], ['mobile.unique' => 'mobile_number_has_already_taken']);
        if ($validator->fails()) {
            return CommonHelper::responseError($validator->errors()->first());
        }
        if (isDemoMode() && $user->mobile == '9876543210') {
            return CommonHelper::responseError("This function is not available in demo mode!");
        }
        if ($user->type === 'phone') {
            return CommonHelper::responseError('login_mobile_cannot_be_changed');
        }
        if (!CustomerIdentityVerifier::phoneVerificationAvailable()) {
            return CommonHelper::responseError('mobile_verification_not_available', 'MOBILE_VERIFICATION_NOT_AVAILABLE');
        }
        if (!CustomerIdentityVerifier::phoneProven($request->input('firebase_id_token'), $request->input('otp'), $countryCode, (string) $request->mobile, 300)) {
            return CommonHelper::responseError('identity_not_verified', 'IDENTITY_NOT_VERIFIED');
        }

        $user->mobile = $request->mobile;
        $user->country_code = $countryCode;
        $user->mobile_verified_at = now();
        $user->save();
        $this->releaseContactMobile((string) $request->mobile, (string) $countryCode, (int) $user->id);

        return CommonHelper::responseSuccessWithData('mobile_verified_successfully', $this->formatUserResponse($user));
    }

    /** The profile's Verify button for an email: proves it and saves it. */
    public function verifyProfileEmail(Request $request)
    {
        $user = $request->user();
        $validator = Validator::make($request->all(), [
            'email' => ['required', 'email', $this->emailFreeRule($user)],
        ], ['email.unique' => 'email_has_already_taken']);
        if ($validator->fails()) {
            return CommonHelper::responseError($validator->errors()->first());
        }
        if (isDemoMode() && $user->mobile == '9876543210') {
            return CommonHelper::responseError("This function is not available in demo mode!");
        }
        if ($user->type !== 'phone') {
            return CommonHelper::responseError('login_email_cannot_be_changed');
        }
        if (!CustomerIdentityVerifier::emailVerificationAvailable() && trim((string) $request->input('firebase_id_token')) === '') {
            return CommonHelper::responseError('email_verification_not_available', 'EMAIL_VERIFICATION_NOT_AVAILABLE');
        }
        if (!$this->emailChangeProven($request, $user)) {
            return CommonHelper::responseError('identity_not_verified', 'IDENTITY_NOT_VERIFIED');
        }

        $user->email = trim((string) $request->email);
        $user->email_verified_at = now();
        $user->save();
        $this->releaseContactEmail((string) $user->email, (int) $user->id);

        return CommonHelper::responseSuccessWithData('email_verified_successfully', $this->formatUserResponse($user));
    }

    /** Sends the code that lets a logged-in customer add or change their email. */
    public function sendEmailChangeCode(Request $request)
    {
        $user = $request->user();
        $validator = Validator::make($request->all(), [
            'email' => ['required', 'email', $this->emailFreeRule($user)],
        ], ['email.unique' => 'email_has_already_taken']);
        if ($validator->fails()) {
            return CommonHelper::responseError($validator->errors()->first());
        }

        if (!CustomerIdentityVerifier::emailVerificationAvailable()) {
            return CommonHelper::responseError('email_verification_not_available', 'EMAIL_VERIFICATION_NOT_AVAILABLE');
        }

        $code = (string) random_int(100000, 999999);
        try {
            // No profile name in it: the name is the customer's own text, and this mail goes to
            // any address they type, so it carried their message under the store's name.
            CommonHelper::sendMailByTemplate((string) $request->email, 'verify_email_customer', [
                'customer_name' => __('customer'),
                'code'          => $code,
            ], $user->language_id ? (int) $user->language_id : null);
        } catch (\Exception $e) {
            Log::error('Failed to send email change code: ' . $e->getMessage());
            return CommonHelper::responseError('failed_to_send_verification_email', 'FAILED_TO_SEND_VERIFICATION_EMAIL');
        }
        Cache::put(self::emailChangeKey((int) $user->id, (string) $request->email), $code, now()->addMinutes(15));

        return CommonHelper::responseSuccess('verification_mail_sent_successfully', 'VERIFICATION_MAIL_SENT');
    }

    public function ResetPassword(Request $request)
    {
        if (!$request->filled('new_password_confirmation') && $request->filled('password_confirmation')) {
            $request->merge(['new_password_confirmation' => $request->input('password_confirmation')]);
        }

        $validator = Validator::make($request->all(), [
            'old_password' => 'required',
            'new_password' => 'required|confirmed',
        ], [
            'new_password.confirmed' => __('The new password confirmation does not match.')
        ]);

        if ($validator->fails()) {
            return CommonHelper::responseError($validator->errors()->first());
        }

        if (($pwErr = CommonHelper::validatePasswordPolicy($request->new_password)) !== null) {
            return CommonHelper::responseError($pwErr);
        }

        $user = auth()->user();

        // Verify that the old password matches the current password in the database
        if (!Hash::check($request->old_password, $user->password)) {
            return CommonHelper::responseError(__('The old password is incorrect.'));
        }

        // Update password to new password
        $user->password = bcrypt($request->new_password);
        $user->save();
        // Changing the password ends the other sessions; this one stays signed in.
        $currentTokenId = optional($user->token())->id;
        \App\Support\TokenRevoker::customer((int) $user->id, $currentTokenId ? (string) $currentTokenId : null);

        // Security alert: tell the customer their password was just changed.
        CommonHelper::sendPasswordChangedNotification($user);

        return CommonHelper::responseSuccess(__('password_updated_successfully'));
    }

    public function addFcmToken(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'fcm_token' => 'required|string',
            'platform' => 'required|string|in:android,ios,web', // Adjust platform types as per your app
        ]);

        if ($validator->fails()) {
            return CommonHelper::responseError($validator->errors()->first());
        }

        $user = $request->user('api-customers');
        $user_id = $user ? $user->id : 0;

        $language_id = $request->input('language_id') ?: CommonHelper::getDefaultLanguageId();

        // Track the customer's preferred language on their account (drives language-wise SMS).
        if ($user_id && $request->has('language_id')) {
            User::where('id', $user_id)->update(['language_id' => $language_id]);
        }

        $token = UserToken::where('fcm_token', $request->fcm_token)->first();

        if ($token) {
            if ($token->user_id == 0 && $user_id != 0) {
                $token->user_id = $user_id;
                $token->platform = $request->platform;
                $token->language_id = $language_id;
                $token->save();
                return CommonHelper::responseSuccess(__('token_updated_successfully'));
            }
            if ($request->has('language_id')) {
                $token->language_id = $language_id;
                $token->save();
            }
            return CommonHelper::responseSuccess(__('token_already_exists'));
        }

        UserToken::create([
            'user_id' => $user_id,
            'type' => 'customer',
            'fcm_token' => $request->fcm_token,
            'platform' => $request->platform,
            'language_id' => $language_id,
        ]);

        return CommonHelper::responseSuccess(__('token_added_successfully'));
    }

    public function updateFcmToken(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'fcm_token' => 'required',
        ]);

        if ($validator->fails()) {
            return CommonHelper::responseError($validator->errors()->first());
        }

        $user_id = $request->user('api-customers') ? $request->user('api-customers')->id : 0;

        $token = UserToken::where('fcm_token', $request->fcm_token)->first();
        $language_id = $request->input('language_id') ?: CommonHelper::getDefaultLanguageId();

        // Track the customer's preferred language on their account (drives language-wise SMS).
        if ($user_id && $request->has('language_id')) {
            User::where('id', $user_id)->update(['language_id' => $language_id]);
        }

        // Assign guest token to user when they log in (user_id must be set)
        if ($token && ($token->user_id == 0 || $token->user_id == '') && $user_id) {
            $token->user_id = $user_id;
            $token->platform = $request->platform ?? 'android';
            $token->language_id = $language_id;
            $token->save();
            return CommonHelper::responseSuccess(__('token_updated_successfully'));
        }
        if ($token && $request->has('language_id')) {
            $token->language_id = $language_id;
            $token->save();
        }

        // Match by user_id + fcm_token - if same token exists, update it
        UserToken::updateOrCreate(
            ['user_id' => $user_id, 'fcm_token' => $request->fcm_token],
            ['type' => 'customer', 'platform' => $request->platform ?? 'android', 'language_id' => $language_id]
        );
        return CommonHelper::responseSuccess(__('token_added_successfully'));
    }

    public function getLoginUserDetails(Request $request)
    {
        $user_id = $request->user('api-customers') ? $request->user('api-customers')->id : '';
        $user = User::where('id', $user_id)->first();
        if (!empty($user)) {
            // Balance for the current-location country (when lat/long provided).
            $countryId = null;
            if ($request->filled('latitude') && $request->filled('longitude')) {
                $channel = strtolower(trim((string) $request->header('channel')));
                $channel = in_array($channel, ['quick', 'ecommerce'], true) ? $channel : null;
                $countryId = optional(CommonHelper::resolveCountry($request->latitude, $request->longitude, $channel))->id;
            }
            return CommonHelper::responseSuccessWithData('success', $this->formatUserResponse($user, null, $countryId), 'SUCCESS');
        } else {
            return CommonHelper::responseError(__('unauthorized'));
        }
    }

    public function verifyEmail(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
            'code' => 'required|numeric',
        ]);

        if ($validator->fails()) {
            return CommonHelper::responseError($validator->errors()->first());
        }

        // The email account this code was sent to, verified or not yet.
        $user = User::emailIs($request->email)->where('type', 'email')->first();

        if (!$user || !$user->emailCodeIsLive() || !\App\Support\CodeAttempts::matches('email-code:' . $user->id, (string) $request->code, (string) $user->email_verification_code)) {
            return CommonHelper::responseError(__('Invalid verification code'));
        }

        // The owner has proved the address here, so this is where a password can be set. A
        // password left by a sign-up someone else repeated is not kept: signing in then
        // goes through forgot password, which mails the owner.
        if ($request->filled('password')) {
            if (($pwErr = CommonHelper::validatePasswordPolicy((string) $request->password)) !== null) {
                return CommonHelper::responseError($pwErr);
            }
            $user->password = bcrypt((string) $request->password);
        } elseif (Cache::pull(self::contestedKey((int) $user->id))) {
            $user->password = null;
        }
        Cache::forget(self::contestedKey((int) $user->id));

        // Mark the user as verified
        $user->is_verified = true;
        $user->email_verification_code = null; // Clear the verification code
        $user->save();
        $this->releaseContactEmail((string) $user->email, (int) $user->id);

        $accessToken = $user->createToken(\App\Http\Middleware\EnsureTokenAudience::CUSTOMER)->accessToken;

        $res = $this->formatUserResponse($user, $accessToken);
        return CommonHelper::responseSuccessWithData('success', $res, 'SUCCESS');
    }
    
    public function forgetPasswordOtp(Request $request)
    {
        $requestData = $request->all();
        $validator = Validator::make($requestData, [
            'email' => 'required|email',
        ]);

        if ($validator->fails()) {
            return CommonHelper::responseError($validator->errors()->first());
        }

        $user = User::where('type', 'email')
            ->where('email', $request->email)
            ->where('is_verified', 1)
            ->first();

        if ($user) {
            $verificationCode = random_int(100000, 999999);

            $user->email_verification_code = $verificationCode;

            // Send forgot password code to email
            try {
                CommonHelper::sendMailByTemplate($user->email, 'verify_email_customer', [
                    'customer_name' => $user->name ?? '',
                    'code'          => $verificationCode,
                ], $user->language_id ? (int) $user->language_id : null);
                // Email sent successfully, you can log this or proceed as needed
                Log::info('Verification email sent to ' . $user->email);
                // Save the user record
                $user->save();
                return CommonHelper::responseSuccess('verification_mail_sent_successfully');
            } catch (\Exception $e) {
                // Handle any errors that occur during sending
                Log::error('Failed to send verification email: ' . $e->getMessage());
                return CommonHelper::responseError('Failed to send verification email.');
            }
        } else {
            return CommonHelper::responseError('email_is_not_registered');
        }
    }

    public function forgotPassword(Request $request)
    {
        $requestData = $request->all();

        // Validation rules
        $validator = Validator::make($requestData, [
            'type'    => 'required|in:phone,google,apple,email',
            'email'   => 'required_if:type,email|email',
            'mobile'  => 'required_if:type,phone|numeric',
            'country_code' => 'nullable|string',
            'otp_verify_method' => 'required_if:type,phone|in:twilio,firebase',
            'otp'               => 'required_if:otp_verify_method,twilio|integer',
            'password' => 'required|string|confirmed',
            'password_confirmation' => 'required'
        ]);

        if ($validator->fails()) {
            return CommonHelper::responseError($validator->errors()->first());
        }

        if ($request->type === 'email') {
            // The code must be sent and must match a code that was actually issued. A
            // missing code used to match every account whose code was empty, which let
            // anyone reset any password with just the email.
            $otp = trim((string) $request->input('otp', ''));
            $user = $otp === '' ? null : User::ownsEmail($request->email)->first();
            $issued = (string) ($user->email_verification_code ?? '');

            if (!$user || $issued === '' || !$user->emailCodeIsLive() || !\App\Support\CodeAttempts::matches('email-code:' . $user->id, $otp, $issued)) {
                return CommonHelper::responseError('Invalid or expired OTP');
            }
        } elseif ($request->type === 'phone') {
            $forgotCc = $this->normalizeCountryCode($request->input('country_code'));
            $otpPhoneKey = $forgotCc . $request->mobile;

            if ($request->otp_verify_method === 'twilio') {
                // Check OTP in sms_verifications table for phone
                // The latest unused, unexpired code for this phone; used once.
                $smsVerification = DB::table('sms_verifications')
                    ->where(function ($q) use ($otpPhoneKey, $request) {
                        CustomerIdentityVerifier::whereSmsPhone($q, $otpPhoneKey, (string) $request->mobile);
                    })
                    ->orderByDesc('id')
                    ->first();

                if (!$smsVerification || $smsVerification->status !== 'pending'
                    || ($smsVerification->expires_at && now()->greaterThan($smsVerification->expires_at))
                    || !\App\Support\CodeAttempts::matches($otpPhoneKey, (string) $request->otp, (string) $smsVerification->otp)) {
                    return CommonHelper::responseError('Invalid or expired OTP');
                }
                DB::table('sms_verifications')->where('id', $smsVerification->id)->update(['status' => 'verified', 'updated_at' => now()]);
            }

            // Firebase: the code was checked on the device, so the app must send the Firebase ID
            // token of that phone. Always: this sets a new password, so without it anyone could
            // take over any phone account by naming its number.
            if ($request->otp_verify_method === 'firebase'
                && !CustomerIdentityVerifier::phoneProven($request->input('firebase_id_token'), null, $forgotCc, (string) $request->mobile, 300)) {
                return CommonHelper::responseError('identity_not_verified', 'IDENTITY_NOT_VERIFIED');
            }
            // Find the user based on mobile after OTP verification (or directly for Firebase)
            $user = User::ownsMobile($request->mobile, $forgotCc)->first();

            if (!$user) {
                return CommonHelper::responseError('User not found');
            }
        }

        if (!$user) {
            return CommonHelper::responseError('Invalid request');
        }

        if (($pwErr = CommonHelper::validatePasswordPolicy($request->password)) !== null) {
            return CommonHelper::responseError($pwErr);
        }

        // Reset password
        $user->password = Hash::make($request->password);
        $user->email_verification_code = null; // Clear OTP for email
        $user->save();
        // A reset ends every session that used the old password.
        \App\Support\TokenRevoker::customer((int) $user->id);

        return CommonHelper::responseSuccess(__('password_updated_successfully'));
    }

    public function verifyUserExist(Request $request) //Used while forgot fassword
    {
        $validator = Validator::make($request->all(), [
            'mobile' => 'required|string',
            'country_code' => 'required|string',
            'type'    => 'required|in:phone,google,apple,email',
        ]);

        if ($validator->fails()) {
            return CommonHelper::responseError($validator->errors()->first());
        }

        $existCc = $this->normalizeCountryCode($request->country_code);
        $user = User::ownsMobile($request->mobile, $existCc)
            ->where('type', $request->type)
            ->first();

        if (!$user) {
            return response()->json(['status' => 1, 'message' => 'user_not_exist']);
        }

        return response()->json(['status' => 1, 'message' => 'user_already_exist']);
    }

    public function sendSms(Request $request)
    {
        try {
            $otp = random_int(100000, 999999);
            $request->validate([
                'mobile' => 'required|string',
            ]);
            $mobile = $request->input('mobile');
            // Each message costs the store money: only to countries it serves.
            if (!$this->smsCountryServed((string) $mobile)) {
                return CommonHelper::responseError('otp_could_not_be_sent', 'OTP_NOT_SENT');
            }
            $languageId = $request->input('language_id') ?: null;
            $success = SmsHelper::sendByTemplate($mobile, 'otp_customer', ['otp' => $otp], $languageId);
            if ($success == true) {
                $expiresAt = Carbon::now()->addMinutes(10);
                SmsVerification::insert([
                    'phone' => $mobile,
                    'otp' => $otp,
                    'status' => 'pending',
                    'expires_at' => $expiresAt,
                    'created_at' => Carbon::now(),
                    'updated_at' => Carbon::now(),
                ]);
                return CommonHelper::responseSuccess('otp_sent_successfully', 'OTP_SENT');
            }

            return CommonHelper::responseError('otp_could_not_be_sent', 'OTP_NOT_SENT');
        } catch (\Exception $e) {
            return CommonHelper::exceptionError($e, 'OTP_NOT_SENT');
        }
    }

    /**
     * Every number is checked, written however it is written. "+44..." and "0044..."
     * are international; so is a bare number long enough to carry a country code, which some
     * gateways dial as given. A short bare number is a local one, sent in the store's country.
     */
    private function smsCountryServed(string $mobile): bool
    {
        $raw = trim($mobile);
        $digits = (string) preg_replace('/\D+/', '', $raw);
        $international = str_starts_with($raw, '+') || str_starts_with($digits, '00');
        $digits = str_starts_with($digits, '00') ? substr($digits, 2) : $digits;
        if ($digits === '') {
            return false;
        }
        if (!$international && strlen($digits) <= 10) {
            return true;
        }
        // Countries the store has switched on only.
        foreach (\App\Models\Country::query()->where('status', 1)->pluck('dial_code') as $dial) {
            $code = preg_replace('/\D+/', '', (string) $dial);
            if ($code !== '' && str_starts_with($digits, $code)) {
                return true;
            }
        }

        return false;
    }

    public function verifyContact(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'mobile' => 'required|numeric',
            'otp' => 'required|string',
            'country_code' => 'required|string',
        ]);

        if ($validator->fails()) {
            $firstKey = $validator->errors()->first();
            return CommonHelper::responseError($firstKey, strtoupper($firstKey));
        }

        $phone = $request->input('country_code') . $request->input('mobile');
        $otp = $request->input('otp');

        $otpRecord = SmsVerification::where('phone', $phone)
            ->latest('created_at')
            ->first();

        if ($otpRecord && \App\Support\CodeAttempts::matches($phone, (string) $otp, (string) $otpRecord->otp) && $otpRecord->status == 'pending' && $otpRecord->expires_at > Carbon::now()) {
            $otpRecord->status = 'verified';
            $otpRecord->save();

            $normalizedCc = $this->normalizeCountryCode($request->input('country_code'));
            $user = User::ownsMobile($request->input('mobile'), $normalizedCc)->first();
            if ($user) {
                $accessToken = $user->createToken(\App\Http\Middleware\EnsureTokenAudience::CUSTOMER)->accessToken;
                $res = ['user' => $user, 'access_token' => $accessToken];
                return CommonHelper::responseSuccessWithData('otp_verified_successfully', $res, 'OTP_VERIFIED');
            } else {
                // Only this caller may now register the number, with this token.
                return CommonHelper::responseErrorWithData('otp_valid_but_user_not_found', [
                    'phone_verification_token' => CustomerIdentityVerifier::issueRegistrationToken($normalizedCc . $request->input('mobile')),
                ], 'USER_NOT_EXIST');
            }
        } else {
            return CommonHelper::responseError('otp_invalid_or_expired', 'OTP_INVALID_OR_EXPIRED');
        }
    }
}