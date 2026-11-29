<?php

namespace App\Http\Middleware\Concerns;

use Illuminate\Http\Request;

/**
 * Rules both panel guards apply: EnsurePanelPermission for staff and EnsureBranchScope for
 * branch users. Each was first written in one of them, and branch roles went round it:
 * one copy here, so a fix reaches both.
 */
trait SharedPanelRules
{
    /**
     * A save route creates a record, or updates the one its id names. Which of the two is
     * asked for decides the permission: with only branch_create, a role posted an existing
     * branch's id and rewrote its owner's login. An id needs the matching _update
     * permission; no id needs _create.
     */
    protected function createOrUpdate(array $required, string $path, Request $request): array
    {
        if (!preg_match('#/(save|register_pickup)$#', $path) && $path !== 'products/addons') {
            return $required;
        }
        if (str_starts_with($path, 'media/')) {
            return $required;
        }
        $id = $request->input('id');
        // An id that is a list or an object names neither a new record nor one record: refused
        // (no permission matches an empty list), instead of being read as "create".
        if ($id !== null && !is_scalar($id)) {
            return [];
        }
        $namesRecord = $id !== null && trim((string) $id) !== '' && (string) $id !== '0';

        $out = [];
        foreach ($required as $perm) {
            if ($namesRecord && str_ends_with($perm, '_create')) {
                $out[] = substr($perm, 0, -7) . '_update';
            } elseif (!$namesRecord && str_ends_with($perm, '_update')
                && in_array(substr($perm, 0, -7) . '_create', $required, true)) {
                continue;
            } else {
                $out[] = $perm;
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * Saving a layout is not publishing it: without the publish permission, what is live and
     * whether it is switched on stay as they are. Removed from the body, the query
     * string and the merged input alike.
     */
    protected function stripUnpublishable(Request $request, string $path, bool $isGet, array $held): void
    {
        if ($isGet || !preg_match('#^(home|page|category)_layouts/save$#', $path, $lm)) {
            return;
        }
        $publish = ['home' => 'home_builder_publish', 'page' => 'page_builder_publish', 'category' => 'category_builder_publish'][$lm[1]];
        if (in_array($publish, $held, true)) {
            return;
        }
        foreach (['published_json', 'category_layouts_published', 'category_tabs_published', 'is_active'] as $field) {
            $request->request->remove($field);
            $request->query->remove($field);
            $request->offsetUnset($field);
        }
        // A new layout would take the column default, which is "on": it starts off instead,
        // and someone with the publish permission switches it on.
        $id = $request->input('id');
        if ($id === null || $id === '' || (string) $id === '0') {
            $request->merge(['is_active' => 0]);
        }
    }

    /**
     * The self-pickup order permissions are for pickup orders. A role with only those could
     * cancel, refund and move delivery orders, because no code looked at the order type.
     * Such a role sees only pickup orders, and acts only on them.
     */
    protected function withinPickupScope(Request $request, string $path, bool $isGet, array $held): bool
    {
        $full = $isGet ? 'order_list'
            : (preg_match('#^orders/(delete|delete_item)(/|$)#', $path) ? 'order_delete' : 'order_update');
        if (in_array($full, $held, true)) {
            return true;
        }

        // The list: pickup orders only, whatever filter the request asked for.
        if ($isGet && preg_match('#^orders/?$#', $path)) {
            $request->merge(['delivery_type' => 'pickup']);
            $request->query->set('delivery_type', 'pickup');

            return true;
        }

        // Read as the handlers read them: a malformed list is refused, not flattened.
        if (\App\Support\IdList::fromRequest($request, ['id', 'ids', 'order_id', 'order_ids', 'order_item_id', 'order_item_ids', 'item_id', 'item_ids']) === null) {
            return false;
        }
        $ids = fn (array $fields): array => \App\Support\IdList::fromRequest($request, $fields) ?? [];
        $itemFields = ['order_item_id', 'order_item_ids', 'item_id', 'item_ids'];
        if (preg_match('#^orders/delete_item(/|$)#', $path)) {
            $itemFields[] = 'id';
        } elseif (preg_match('#^orders/update_items_status(/|$)#', $path)) {
            $itemFields[] = 'ids';
        }
        $orderIds = array_merge(
            $ids(['order_id', 'order_ids']),
            \App\Models\OrderItem::whereIn('id', $ids($itemFields) ?: [0])->pluck('order_id')->map(fn ($v) => (int) $v)->all()
        );
        if (preg_match('#^orders/(view|live_tracking|invoice_download|delivery_receipt_download|update_status|admin_cancel|assign_delivery_boy|save_order_tracking|delete)(/|$)#', $path)) {
            $orderIds = array_merge($orderIds, $ids(['id']));
            $routeId = (int) optional($request->route())->parameter('id');
            if ($routeId > 0) {
                $orderIds[] = $routeId;
            }
        }
        $orderIds = array_values(array_unique($orderIds));
        if ($orderIds === []) {
            return false; // nothing it names can be shown to be a pickup order
        }

        return \App\Models\Order::whereIn('id', $orderIds)->where('delivery_type', 'pickup')->count() === count($orderIds);
    }
}
