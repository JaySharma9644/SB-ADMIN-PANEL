<?php

namespace App\Support;

use App\Http\Middleware\EnsureTokenAudience;
use Illuminate\Support\Facades\DB;

/**
 * Ends one side's sessions only. Customers and panel users share the token table and its
 * user_id; new tokens carry the side in their name, older ones ("authToken") do not. An old
 * token counts as this side's only when nobody on the other side has the same id, so a
 * customer resetting a password no longer logs out the admin with the same number.
 */
final class TokenRevoker
{
    public static function customer(int $userId, ?string $exceptTokenId = null): void
    {
        self::revoke($userId, EnsureTokenAudience::CUSTOMER, 'admins', $exceptTokenId);
    }

    public static function panel(int $adminId, ?string $exceptTokenId = null): void
    {
        self::revoke($adminId, EnsureTokenAudience::PANEL, 'users', $exceptTokenId);
    }

    /**
     * An account that is being deleted: every token of its own side and every old-style one,
     * whoever else has the id. Its old-style tokens used to be left alone when the other side
     * shared the id, and once the account was gone the audience check no longer saw it, so a
     * deleted admin's old token passed as the customer with that number. A customer who shared the id logs in again once.
     */
    public static function deletedPanelUser(int $adminId): void
    {
        self::revokeAll($adminId, EnsureTokenAudience::CUSTOMER);
    }

    public static function deletedCustomer(int $userId): void
    {
        self::revokeAll($userId, EnsureTokenAudience::PANEL);
    }

    private static function revokeAll(int $id, string $otherSide): void
    {
        $ids = DB::table('oauth_access_tokens')->where('user_id', $id)
            ->where(fn ($q) => $q->where('name', '!=', $otherSide)->orWhereNull('name'))
            ->pluck('id');
        if ($ids->isEmpty()) {
            return;
        }
        DB::table('oauth_access_tokens')->whereIn('id', $ids)->update(['revoked' => true]);
        DB::table('oauth_refresh_tokens')->whereIn('access_token_id', $ids)->update(['revoked' => true]);
    }

    private static function revoke(int $id, string $side, string $otherTable, ?string $exceptTokenId): void
    {
        $otherSideHasId = DB::table($otherTable)->where('id', $id)->exists();
        DB::table('oauth_access_tokens')
            ->where('user_id', $id)
            ->where(function ($q) use ($side, $otherSideHasId) {
                $q->where('name', $side);
                if (!$otherSideHasId) {
                    $q->orWhereNotIn('name', [EnsureTokenAudience::PANEL, EnsureTokenAudience::CUSTOMER])
                        ->orWhereNull('name');
                }
            })
            ->when($exceptTokenId !== null, fn ($q) => $q->where('id', '!=', $exceptTokenId))
            ->update(['revoked' => true]);
    }
}
