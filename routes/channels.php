<?php

use App\Models\Admin;
use App\Models\Conversation;
use App\Models\Role;
use App\Models\User;
use App\Support\ChannelAudience;
use Illuminate\Support\Facades\Broadcast;

/*
|--------------------------------------------------------------------------
| Broadcast Channels
|--------------------------------------------------------------------------
|
| Here you may register all of the event broadcasting channels that your
| application supports. The given channel authorization callbacks are
| used to check if an authenticated user can listen to the channel.
|
*/

// A customer's own channel: a panel login with the same number id is not that customer.
Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return ChannelAudience::isCustomer($user) && (int) $user->id === (int) $id;
});

/**
 * Private chat channel — authorized for any of the three actors that belong to
 * the conversation. Guards: web/api (admins + delivery boys) and api-customers.
 */
Broadcast::channel('chat.conversation.{id}', function ($user, $id) {
    $conversation = Conversation::find($id);
    if (!$conversation) {
        return false;
    }

    // Customer (api-customers guard resolves App\Models\User).
    if ($user instanceof User) {
        return ChannelAudience::isCustomer($user) && (int) $conversation->user_id === (int) $user->id;
    }

    // Admin / Delivery boy (both are App\Models\Admin; delivery boy = role 3).
    if ($user instanceof Admin) {
        if (!ChannelAudience::isPanel($user)) {
            return false;
        }
        if ((int) $user->role_id === Role::$roleDeliveryBoy) {
            $deliveryBoyId = optional($user->deliveryBoy)->id;
            return $deliveryBoyId && (int) $conversation->delivery_boy_id === (int) $deliveryBoyId;
        }
        // A branch user only hears conversations about an order of its own branch; it
        // used to hear every conversation in the store.
        if ($user->isBranchUser()) {
            return $conversation->order_id
                && \App\Models\OrderItem::where('order_id', $conversation->order_id)->where('branch_id', $user->branch_id)->exists();
        }
        // The same rule as the chat screen and its API.
        return (int) $user->role_id === Role::$roleSuperAdmin
            || in_array('chat', (array) ($user->allPermissions ?? []), true);
    }

    return false;
}, ['guards' => ['web', 'api', 'api-customers']]);

/** Admin inbox — any super admin / admin (sidebar unread badge). */
// The store-wide inbox carries every conversation's last message, so not for branch
// users (they keep polling their own).
Broadcast::channel('chat.admins', function ($user) {
    return ChannelAudience::isPanel($user) && !$user->isBranchUser()
        && ((int) $user->role_id === Role::$roleSuperAdmin
            || in_array('chat', (array) ($user->allPermissions ?? []), true));
}, ['guards' => ['web', 'api']]);

/** Delivery-boy inbox — only that delivery boy. */
Broadcast::channel('chat.delivery_boy.{id}', function ($user, $id) {
    return ChannelAudience::isPanel($user)
        && (int) $user->role_id === Role::$roleDeliveryBoy
        && (int) optional($user->deliveryBoy)->id === (int) $id;
}, ['guards' => ['web', 'api']]);

/** Customer inbox. */
Broadcast::channel('chat.user.{id}', function ($user, $id) {
    return ChannelAudience::isCustomer($user) && (int) $user->id === (int) $id;
}, ['guards' => ['api-customers']]);

/** Admin orders feed — any panel admin (not delivery boys) for live new-order updates. */
// Every new order in the store: panel staff who may see orders, not branch users (they
// see their own orders through the scoped lists).
Broadcast::channel('admin.orders', function ($user) {
    if (!ChannelAudience::isPanel($user) || (int) $user->role_id === Role::$roleDeliveryBoy || $user->isBranchUser()) {
        return false;
    }
    return (int) $user->role_id === Role::$roleSuperAdmin
        || array_intersect(['order_list', 'self_pickup_order_list'], (array) ($user->allPermissions ?? [])) !== [];
}, ['guards' => ['web', 'api']]);
