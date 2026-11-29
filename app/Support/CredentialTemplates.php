<?php

namespace App\Support;

use App\Models\Role;

/**
 * Templates that carry a secret: a password-reset link, a sign-in or verification code. Whoever
 * edits one can move the secret into a link or an image on a host of their choosing, and read
 * the super admin's reset link or a customer's code when the mail is opened. Only the
 * super admin edits these, as only the super admin edits the SMTP relay.
 */
final class CredentialTemplates
{
    public const EMAIL = ['forgot_password_admin', 'two_factor_code_admin', 'verify_email_customer'];

    public const SMS = ['otp_customer'];

    public static function editableBy($user, string $type, string $channel): bool
    {
        $list = $channel === 'sms' ? self::SMS : self::EMAIL;
        if (!in_array($type, $list, true)) {
            return true;
        }

        return $user && (int) $user->role_id === (int) Role::$roleSuperAdmin;
    }
}
