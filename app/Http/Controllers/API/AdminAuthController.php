<?php

namespace App\Http\Controllers\API;

use App\Helpers\CommonHelper;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureTokenAudience;
use App\Http\Middleware\PanelTokenCookie;
use App\Models\Admin;
use App\Models\DeliveryBoy;
use App\Models\Role;
use App\Models\AdminToken;
use App\Services\Auth\PanelTwoFactorService;
use App\Services\LanguageService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;

class AdminAuthController extends Controller
{
    public function __construct(private PanelTwoFactorService $twoFactor)
    {
    }

    public function login(Request $request)
    {
        $requestData = $request->all();
        $validator = Validator::make($requestData, [
            'email' => 'email|required',
            'password' => 'required'
        ]);

        if ($validator->fails()) {
            return CommonHelper::responseError($validator->errors()->first());
        }

        $user = $request->type == 3
            ? Admin::with('deliveryBoy')->where('email', request()->email)->first()
            : Admin::where('email', request()->email)->first();
        $hash = $user->password ?? '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';
        $passwordOk = Hash::check((string) request()->password, $hash);
        if (!$user || !$passwordOk || ($request->type == 3 && !$user->deliveryBoy)) {
            return CommonHelper::responseError('email_password_is_wrong');
        }

        /* Panel separation: each login page accepts only its own kind of user. The Branch
           Login takes branch users, the Delivery Boy Login takes riders, and the admin
           login takes neither.*/
        $panel = $request->input('type');
        if ($panel === 'branch') {
            if (!$user->isBranchUser()) {
                return CommonHelper::responseError('user_is_not_register_with_this_email_address');
            }
        } elseif ($panel != 3) {
            if ($user->isBranchUser()) {
                return CommonHelper::responseError('please_login_from_the_branch_login_page');
            }
            if ($user->role_id == Role::$roleDeliveryBoy) {
                return $user->deliveryBoy
                    ? CommonHelper::responseError('please_login_from_the_delivery_boy_login_page')
                    : CommonHelper::responseError('account_deactivated');
            }
        }

        if ($user->role_id == Role::$roleDeliveryBoy && isset($user->deliveryBoy) && $user->deliveryBoy->status == DeliveryBoy::$statusRegistered) {
            return CommonHelper::responseError('your_request_under_review_you_will_get_notification_after_get_approval');
        }

        if ($user->role_id == Role::$roleDeliveryBoy && isset($user->deliveryBoy) && $user->deliveryBoy->status == DeliveryBoy::$statusRejected) {
            $data["status"] = $user->deliveryBoy->status;
            $data["remark"] = $user->deliveryBoy->remark ?? "";
            return CommonHelper::responseErrorWithData('your_request_rejected_please_contact_to_administrator_for_approval', $data);
        }

        if ($user->role_id == Role::$roleDeliveryBoy && isset($user->deliveryBoy) && $user->deliveryBoy->status == DeliveryBoy::$statusBlocked) {
            return CommonHelper::responseError('your_account_is_blocked_please_contact_to_administrator_for_activate');
        }

        // Branch-panel users are disabled when their branch is deactivated/deleted.
        if ($user->isBranchUser()) {
            if ((int) $user->status !== 1) {
                return CommonHelper::responseError('your_account_is_deactivated_please_contact_administrator');
            }
            // Login is refused while the branch itself is inactive (or removed).
            if (!$user->branch || (int) $user->branch->status !== 1) {
                return CommonHelper::responseError('your_branch_is_inactive_or_unavailable');
            }
        }

        /* Password accepted, but not a session yet. When two-factor is on, the login
           stops here with a short-lived challenge instead of a token: the shopper of a
           leaked password gets nothing without the mailbox too. */
        if ($this->twoFactor->appliesTo($user)) {
            $challenge = $this->twoFactor->start($user, $request);

            return CommonHelper::responseWithData([
                'two_factor_required' => true,
                'method' => 'email',
                'challenge_token' => $challenge['token'],
                'email_hint' => $user->email,
                'expires_in' => $challenge['expires_in'],
                'sends_left' => $challenge['sends_left'],
                'resend_after' => PanelTwoFactorService::RESEND_COOLDOWN,
            ]);
        }

        return $this->issueSession($user, $request);
    }

    /** Verify the emailed code and finish a login that stopped at the challenge. */
    public function verifyLoginOtp(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'challenge_token' => 'required|string',
            'code' => 'required|string',
        ]);

        if ($validator->fails()) {
            return CommonHelper::responseError($validator->errors()->first());
        }

        $result = $this->twoFactor->verify(
            (string) $request->input('challenge_token'),
            trim((string) $request->input('code')),
            $request
        );

        if (!$result['ok']) {
            $data = [];
            if (isset($result['attempts_left'])) {
                $data['attempts_left'] = $result['attempts_left'];
            }
            // A burned challenge has to send the browser back to the password screen.
            $data['restart'] = !isset($result['attempts_left']);

            return CommonHelper::responseErrorWithData($result['message'], $data);
        }

        return $this->issueSession($result['user'], $request);
    }

    /** Email the code again for a challenge that is still open. */
    public function resendLoginOtp(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'challenge_token' => 'required|string',
        ]);

        if ($validator->fails()) {
            return CommonHelper::responseError($validator->errors()->first());
        }

        $result = $this->twoFactor->resend((string) $request->input('challenge_token'), $request);

        if (!$result['ok']) {
            return CommonHelper::responseErrorWithData($result['message'], [
                'retry_after' => $result['retry_after'] ?? 0,
                'restart' => !isset($result['retry_after']),
            ]);
        }

        return CommonHelper::responseSuccessWithData($result['message'], [
            'sends_left' => $result['sends_left'],
            'resend_after' => PanelTwoFactorService::RESEND_COOLDOWN,
        ]);
    }

    /**
     * Log the user in and hand back the access token.
     *
     * Shared by the one-step login and the two-factor second step, so both return the
     * identical payload and the panel's own `Auth.login()` path never has to care which
     * route the user took.
     */
    private function issueSession(Admin $user, Request $request)
    {
        Auth::login($user, false);
        if ($request->hasSession()) {
            $request->session()->put('panel_password_hash', hash('sha256', (string) $user->password));
        }

        if (isset($request->fcm_token) && !empty($request->fcm_token)) {
            $type = "";
            $user_id = $user->id;

            if ($user->role_id == Role::$roleDeliveryBoy) {
                $type = Role::$roleNameDeliveryBoy;
            } elseif ($user->role_id == Role::$roleAdmin) {
                $type = Role::$roleNameAdmin;
            } elseif ($user->role_id == Role::$roleSuperAdmin) {
                $type = Role::$roleNameSuperAdmin;
            } elseif ($user->isBranchUser()) {
                $type = Role::$roleNameBranch;
            }

            // Store the selected language: prefer explicit id, else resolve from the code.
            $language_id = $request->input('language_id');
            if (empty($language_id) && $request->filled('language_code')) {
                $lang = app(LanguageService::class)->getLanguageByCode($request->language_code);
                $language_id = $lang ? $lang->id : null;
            }
            $language_id = $language_id ?: CommonHelper::getDefaultLanguageId();

            AdminToken::updateOrCreate(
                ['user_id' => $user_id, 'fcm_token' => $request->fcm_token],
                ['type' => $type, 'platform' => $request->platform ?? 'web', 'language_id' => $language_id]
            );
        }

        $isRider = (int) $user->role_id === (int) Role::$roleDeliveryBoy;
        $default = Passport::personalAccessTokensExpireIn();
        if (!$isRider) {
            Passport::personalAccessTokensExpireIn(now()->addMinutes((int) config('session.lifetime', 1440)));
        }
        try {
            $tokenResult = $user->createToken(EnsureTokenAudience::PANEL);
        } finally {
            Passport::personalAccessTokensExpireIn($default);
        }
        $accessToken = $tokenResult->accessToken;

        if ($user->role_id == Role::$roleDeliveryBoy && $user->deliveryBoy) {
            $deliveryBoy = $user->deliveryBoy;
            $data = $deliveryBoy->makeHidden(['admin', 'translations'])->toArray();
            $data['email'] = $user->email;
            $data['username'] = $user->username;
            $data['allPermissions'] = $user->allPermissions;
            return $this->panelLoginResponse($request, $tokenResult, $data, false);
        }

        // Branch users carry their branch (with zone) so the panel can auto-scope
        // without a zone picker.
        if ($user->isBranchUser()) {
            $user->load(['branch:id,name,zone_id', 'branch.zone:id,country_id']);
        }

        $userArray = $user->toArray();
        return $this->panelLoginResponse($request, $tokenResult, ['user' => $userArray]);
    }

    private function panelLoginResponse(Request $request, $tokenResult, array $data, bool $wrap = true)
    {
        if ($request->header(PanelTokenCookie::WEB_HEADER)) {
            $expires = $tokenResult->token->expires_at ?? null;
            $cookie = PanelTokenCookie::make($tokenResult->accessToken, $expires ? $expires->toDateTime() : null);

            return ($wrap ? CommonHelper::responseWithData($data) : CommonHelper::responseWithData($data, false))->withCookie($cookie);
        }

        $data['access_token'] = $tokenResult->accessToken;

        return $wrap ? CommonHelper::responseWithData($data) : CommonHelper::responseWithData($data, false);
    }

    /**
     * Ends the panel's browser session, whatever state it is in. No login required: the
     * screen may be logging out because the token has already gone, and the cookie still
     * has to be cleared. Nothing can be done with it except signing yourself out.
     */
    public function endPanelSession(Request $request)
    {
        $token = auth('api')->user()?->token();
        if ($token) {
            $token->revoke();
        }
        Auth::guard('web')->logout();
        if ($request->hasSession()) {
            $request->session()->forget('panel_password_hash');
            $request->session()->regenerate(true);
        }

        return response()->json(['status' => 1, 'message' => '', 'data' => []])
            ->withCookie(PanelTokenCookie::forget());
    }

    public function logout(Request $request)
    {
        $token = $request->user()->token();
        if($token){
            $token->revoke();
        }
        if (isset($request->fcm_token)) {
            AdminToken::where('user_id', $request->user()->id)
                ->where('fcm_token', $request->fcm_token)
                ->delete();
        }

        Auth::guard('web')->logout();
        if ($request->hasSession()) {
            // Keep the chosen language across logout — only the auth session is cleared.
            $lang = $request->session()->get('lang');
            $appLocale = $request->session()->get('app_locale');
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            if ($lang !== null) {
                $request->session()->put('lang', $lang);
            }
            if ($appLocale !== null) {
                $request->session()->put('app_locale', $appLocale);
            }
        }
        return CommonHelper::responseSuccess(__('you_have_been_successfully_logged_out'));
    }

    public function forgetPassword(Request $request)
    {

        $requestData = $request->all();
        $validator = Validator::make($requestData, [
            'email' => 'required|email',
        ]);

        if ($validator->fails()) {
            return CommonHelper::responseError($validator->errors()->first());
        }

        if (!Admin::where('email', $request->email)->exists()) {
            return CommonHelper::responseSuccess('we_have_e_mailed_your_password_reset_link');
        }

        $token = Str::random(64);
        DB::table('password_resets')->where('email', $request->email)->delete();
        DB::table('password_resets')->insert([
            'email' => $request->email,
            'token' => hash('sha256', $token),
            'created_at' => Carbon::now()
        ]);

        CommonHelper::sendMailByTemplate($request->email, 'forgot_password_admin', [
            'reset_link' => CommonHelper::appUrl('/reset-password?token=' . $token),
        ]);

        return CommonHelper::responseSuccess('we_have_e_mailed_your_password_reset_link');
    }

    public function resetPassword(Request $request)
    {

        $requestData = $request->all();
        $validator = Validator::make($requestData, [
            'password' => 'required|string|confirmed',
            'password_confirmation' => 'required'
        ]);

        if ($validator->fails()) {
            return CommonHelper::responseError($validator->errors()->first());
        }

        if (($pwErr = CommonHelper::validatePasswordPolicy($request->password)) !== null) {
            return CommonHelper::responseError($pwErr);
        }

        $updatePassword = DB::table('password_resets')
            ->where(['token' => hash('sha256', (string) $request->token)])
            ->first();

        if (!$updatePassword || Carbon::parse($updatePassword->created_at)->lt(Carbon::now()->subMinutes(60))) {
            return CommonHelper::responseError('invalid_token');
        }

        Admin::where('email', $updatePassword->email)->update(['password' => bcrypt($request->password)]);

        DB::table('password_resets')->where(['email' => $updatePassword->email])->delete();

        // Every session signed in with the old password ends here.
        $adminIds = Admin::where('email', $updatePassword->email)->pluck('id');
        foreach ($adminIds as $adminId) {
            \App\Support\TokenRevoker::panel((int) $adminId);
        }

        return CommonHelper::responseSuccess('password_updated_successfully');
    }

    /*Delivery Boy*/
    public function deliveryBoyRegister(Request $request)
    {

        $requestData = $request->all();
        $validator = Validator::make($requestData, [
            'name' => 'required',
            'email' => 'email|required|unique:admins',
            'mobile' => 'required',
            'dob' => 'required',
            'password' => 'required_with:confirm_password|same:confirm_password',
            'bonus_type' => 'required',
            'bonus_percentage' => $request->bonus_type == 1 ? 'required' : '',
            'return_bonus_type' => 'required',
            'return_bonus_percentage' => $request->return_bonus_type == 1 ? 'required' : '',
            'country_id' => 'required|integer|exists:countries,id',
            'zone_id' => 'required|integer|exists:zones,id',
            'country_code' => 'required|string',
            'driving_license' => 'required|mimes:jpeg,jpg,png,gif,pdf|max:5120',
            'national_identity_card' => 'required|mimes:jpeg,jpg,png,gif,pdf|max:5120',
            'profile' => 'nullable|mimes:jpeg,jpg,png,gif,webp|max:5120',
        ], [
            'email.unique' => __('could_not_register_with_these_details'),
        ]);

        if ($validator->fails()) {
            return CommonHelper::responseError($validator->errors()->first());
        }

        // Mobile length must match the selected country's configured bounds.
        if (($mobErr = CommonHelper::validateMobileForCountry($request->country_id, $request->mobile)) !== null) {
            return CommonHelper::responseError($mobErr);
        }

        if (($pwErr = CommonHelper::validatePasswordPolicy($request->password)) !== null) {
            return CommonHelper::responseError($pwErr);
        }

        DB::beginTransaction();
        try {
            $data = array();
            $data['username'] = $request->name;
            $data['email'] = $request->email;
            $data['password'] = bcrypt($request->password);
            $data['role_id'] = Role::$roleDeliveryBoy;
            $data['created_by'] = 0;
            $admin = Admin::create($data);

            $deliveryBoy = new DeliveryBoy();
            $deliveryBoy->admin_id = $admin->id;
            $deliveryBoy->country_id = (int) $request->country_id;
            $deliveryBoy->zone_id = (int) $request->zone_id;
            $deliveryBoy->name = $request->name;
            if ($request->hasFile('profile')) {
                $deliveryBoy->profile = CommonHelper::uploadFile($request, 'profile', 'delivery_boy/profile', null, 'public', \App\Support\SafeUpload::IMAGES);
            }
            $deliveryBoy->country_code = $request->country_code;
            $deliveryBoy->mobile = $request->mobile;
            $deliveryBoy->address = '';
            $deliveryBoy->dob = $request->dob;
            $defaults = CommonHelper::getDeliveryBoyBonusSettings();
            $deliveryBoy->bonus_type = (int) ($defaults['delivery_boy_bonus_type'] ?? 0);
            $deliveryBoy->bonus_percentage = (float) ($defaults['delivery_boy_bonus_percentage'] ?? 0);
            $deliveryBoy->bonus_min_amount = (float) ($defaults['delivery_boy_bonus_min_amount'] ?? 0);
            $deliveryBoy->bonus_max_amount = (float) ($defaults['delivery_boy_bonus_max_amount'] ?? 0);
            $deliveryBoy->return_bonus_type = 0;
            $deliveryBoy->return_bonus_percentage = 0;

            $deliveryBoy->status = DeliveryBoy::$statusRegistered;

            $deliveryBoy->driving_license = DeliveryBoy::storeDocument($request, 'driving_license') ?? '';
            $deliveryBoy->national_identity_card = DeliveryBoy::storeDocument($request, 'national_identity_card') ?? '';
            $deliveryBoy->save();


            try {
                CommonHelper::sendDeliveryBoyStatusNotification($deliveryBoy);
            } catch (\Exception $e) {
                Log::error("Register delivery_boy status notification error", [$e->getMessage()]);
            }

            DB::commit();
            return CommonHelper::responseSuccess('delivery_boy_registration_successful');
        } catch (\Exception $e) {
            Log::info("Delivery Boy Register Error : ", [$e->getMessage()]);
            DB::rollBack();
            return CommonHelper::responseError('something_went_wrong');
        }
    }

    public function addFcmToken(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'fcm_token' => 'required|string',
        ]);

        if ($validator->fails()) {
            return CommonHelper::responseError($validator->errors()->first());
        }

        $user = $request->user('api');
        $user_id = $user ? $user->id : 0;
        $type = $this->getAdminRoleType($user);
        $language_id = $request->input('language_id') ?: CommonHelper::getDefaultLanguageId();

        $token = AdminToken::where('fcm_token', $request->fcm_token)->first();

        if ($token) {
            if ($token->user_id == 0 && $user_id != 0) {
                $token->user_id = $user_id;
                $token->type = $type;
                $token->platform = $request->platform ?? 'android';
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

        AdminToken::create([
            'user_id' => $user_id,
            'type' => $type,
            'fcm_token' => $request->fcm_token,
            'platform' => $request->platform ?? 'android',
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

        $user = $request->user('api');
        $user_id = $user ? $user->id : 0;
        $type = $this->getAdminRoleType($user);

        $token = AdminToken::where('fcm_token', $request->fcm_token)->first();
        $language_id = $request->input('language_id') ?: CommonHelper::getDefaultLanguageId();

        if ($token && ($token->user_id == 0 || $token->user_id == '')) {
            $token->user_id = $user_id;
            $token->type = $type;
            $token->platform = $request->platform ?? 'android';
            $token->language_id = $language_id;
            $token->save();
            return CommonHelper::responseSuccess(__('token_updated_successfully'));
        }
        if ($token && $request->has('language_id')) {
            $token->language_id = $language_id;
            $token->save();
        }

        AdminToken::updateOrCreate(
            ['user_id' => $user_id, 'fcm_token' => $request->fcm_token],
            ['type' => $type, 'platform' => $request->platform ?? 'android', 'language_id' => $language_id]
        );
        return CommonHelper::responseSuccess(__('token_added_successfully'));
    }

    private function getAdminRoleType($user)
    {
        if (!$user || !isset($user->role_id)) {
            return Role::$roleNameAdmin;
        }
        if ($user->role_id == Role::$roleDeliveryBoy) {
            return Role::$roleNameDeliveryBoy;
        }
        if ($user->role_id == Role::$roleSuperAdmin) {
            return Role::$roleNameSuperAdmin;
        }
        if ($user->isBranchUser()) {
            return Role::$roleNameBranch;
        }
        return Role::$roleNameAdmin;
    }
}
