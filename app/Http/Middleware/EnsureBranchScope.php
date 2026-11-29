<?php

namespace App\Http\Middleware;

use App\Support\IdList;

use App\Helpers\CommonHelper;
use Closure;
use Illuminate\Http\Request;

/**
 * Branch-panel isolation + permission enforcement. For an authenticated branch user
 * (owner or sub-user):
 *   1. Force the branch's zone_id / country_id / branch_id onto the request,
 *      overriding any client value — every existing zone/branch filter auto-scopes.
 *   2. Block system / global modules and global-catalog mutations (default-deny).
 *   3. Enforce the user's ACTUAL permissions (role_has_permissions) per endpoint,
 *      so when an admin grants/revokes a permission on the branch, backend access
 *      changes with it — the module map is NOT a static free pass.
 * Non-branch users pass through untouched.
 */
class EnsureBranchScope
{
    use Concerns\SharedPanelRules;

    /** Request fields that name records the guard checks; each must be a plain id or id list. */
    private const ID_FIELDS = [
        'id', 'ids', 'order_id', 'order_ids', 'order_item_id', 'order_item_ids', 'item_id', 'item_ids',
        'return_request_id', 'product_id', 'delivery_boy_id', 'user_id',
    ];

    /** First path segment (after `api/`) a branch user may reach at all (isolation). */
    private array $allowed = [
        // shared panel infrastructure
        'dashboard', 'admin_settings', 'get_top_notifications', 'notification_read',
        'update_fcm_token', 'logout', 'broadcasting', 'create_slug', 'active_languages',
        'change_password', 'password_policy', 'bonus_settings', 'panel_notification',
        // branch modules
        'products', 'stock', 'media', 'orders', 'order_statuses', 'return_requests', 'shipments',
        'promo_code', 'home_layouts', 'home_layout_templates', 'page_layouts', 'customers',
        'transactions', 'wallet_transactions', 'delivery_boys', 'cash_collection',
        'salary_transactions', 'chat', 'reports', 'notifications', 'emails', 'zones',
        // read-only reference data the shared filters / product form need
        'countries', 'categories', 'attributes',
        // branch-panel self-management
        'branch_users', 'branch_roles', 'branch_panel',
        // AI helpers on the screens above (settings, usage and catalog writes denied below)
        'ai',
    ];

    /** Prefixes a branch user may only READ (GET) — shared reference data. */
    private array $readOnly = ['zones', 'customers', 'order_statuses', 'countries', 'categories', 'attributes'];

    /** Exact read-only paths under an otherwise-blocked prefix (GET only). */
    private array $allowedGetPaths = [
        '#^branches/for_channel(/|$)#',
        '#^products/brands(/|$)#',
        '#^products/addons(/|$)#',
        '#^products/taxes(/|$)#',
    ];

    /**
     * Global-catalog mutations a branch user must never perform (write methods only).
     */
    private array $deniedPatterns = [
        '#^products/(delete|multiple_delete|import|export|sample|bulk|approve_requests)(/|$)#',
        '#^products/taxes(/|$)#',
        '#^products/brands/(save|update|delete)(/|$)#',
        '#^products/addons/(save|copy|apply|upload_image)(/|$)#',
        // The AI key and its usage are the store's; new attribute values are global catalog.
        '#^ai/(models|test|product/add_values|settings|category)(/|$)#',
        // Store-wide records with no branch on them.
        '#^products/(tax_categories|tax_rules)/#',
        '#^notifications/delete(/|$)#',
        '#^emails/delete(/|$)#',
    ];

    /**
     * Per-endpoint permission map: ordered [regex, ['GET'=>[perms], 'WRITE'=>[perms]]].
     * '*' applies to both method classes. First matching rule decides. The user must
     * hold ANY of the listed permissions for the matched method class. A path with no
     * matching rule needs no permission (infra + reference reads).
     */
    private array $permissionRules = [
        ['#^dashboard(/|$)#', ['*' => ['manage_dashboard']]],


        // Products (per-branch, auto-scoped) + stock
        ['#^products/save(/|$)#', ['WRITE' => ['product_create']]],
        ['#^products/update(/|$)#', ['WRITE' => ['product_update']]],
        ['#^products/stock#', ['*' => ['stock_management']]],
        ['#^products#', ['GET' => ['product_list'], 'WRITE' => ['product_update']]],
        ['#^stock(/|$)#', ['*' => ['stock_management']]],

        // Orders
        // Either order family opens the endpoints; OrdersApiController then scopes what a
        // user without the other family's permission may see or change.
        ['#^orders/(delete|delete_item)(/|$)#', ['WRITE' => ['order_delete', 'self_pickup_order_delete']]],
        ['#^orders#', ['GET' => ['order_list', 'self_pickup_order_list'], 'WRITE' => ['order_update', 'self_pickup_order_update']]],

        ['#^shipments#', ['GET' => ['order_list'], 'WRITE' => ['order_update']]],

        // Return requests
        ['#^return_requests#', ['GET' => ['return_request_list'], 'WRITE' => ['return_request_update']]],

        // Promo codes
        ['#^promo_code/save(/|$)#', ['WRITE' => ['promo_code_create']]],
        ['#^promo_code/update(/|$)#', ['WRITE' => ['promo_code_update']]],
        ['#^promo_code/delete(/|$)#', ['WRITE' => ['promo_code_delete']]],
        ['#^promo_code#', ['GET' => ['promo_code_list'], 'WRITE' => ['promo_code_create', 'promo_code_update', 'promo_code_delete']]],

        // Page builder (the picker options are also needed while editing a home layout)
        ['#^page_layouts/options(/|$)#', ['GET' => ['page_builder_list', 'home_builder_create', 'home_builder_update']]],
        ['#^page_layouts/save(/|$)#', ['WRITE' => ['page_builder_create', 'page_builder_update']]],
        ['#^page_layouts/publish(/|$)#', ['WRITE' => ['page_builder_publish']]],
        ['#^page_layouts/delete(/|$)#', ['WRITE' => ['page_builder_delete']]],
        ['#^page_layouts/(clone|toggle_active|upload_image)(/|$)#', ['WRITE' => ['page_builder_update']]],
        ['#^page_layouts#', ['GET' => ['page_builder_list'], 'WRITE' => ['page_builder_create', 'page_builder_update', 'page_builder_delete', 'page_builder_publish']]],

        // Home builder
        ['#^home_layouts/save(/|$)#', ['WRITE' => ['home_builder_create']]],
        ['#^home_layouts/(publish|schedule)(/|$)#', ['WRITE' => ['home_builder_publish']]],
        ['#^home_layouts/delete(/|$)#', ['WRITE' => ['home_builder_delete']]],
        ['#^home_layouts/(clone|toggle_active|upload_image)(/|$)#', ['WRITE' => ['home_builder_update']]],
        ['#^home_layouts#', ['GET' => ['home_builder_list'], 'WRITE' => ['home_builder_create', 'home_builder_update', 'home_builder_delete', 'home_builder_publish']]],
        ['#^home_layout_templates/save(/|$)#', ['WRITE' => ['home_builder_create']]],
        ['#^home_layout_templates/delete(/|$)#', ['WRITE' => ['home_builder_delete']]],
        ['#^home_layout_templates#', ['GET' => ['home_builder_list'], 'WRITE' => ['home_builder_create', 'home_builder_delete']]],

        // Customers / transactions / wallet
        ['#^customers#', ['GET' => ['customer_list'], 'WRITE' => ['customer_list']]],
        ['#^transactions#', ['GET' => ['transaction_list']]],
        ['#^wallet_transactions#', ['*' => ['manage_customer_wallet']]],

        // Reports — each report type gated by its own permission (…/export included).
        ['#^reports/sales(/|$)#', ['*' => ['report_sales']]],
        ['#^reports/orders(/|$)#', ['*' => ['report_orders']]],
        ['#^reports/products(/|$)#', ['*' => ['report_products']]],
        ['#^reports/customers(/|$)#', ['*' => ['report_customers']]],
        ['#^reports/inventory(/|$)#', ['*' => ['report_inventory']]],
        ['#^reports/returns(/|$)#', ['*' => ['report_returns']]],
        ['#^reports/delivery(/|$)#', ['*' => ['report_delivery']]],
        ['#^reports/payment(/|$)#', ['*' => ['report_payment']]],
        ['#^reports/category(/|$)#', ['*' => ['report_category']]],
        ['#^reports/promo(/|$)#', ['*' => ['report_promo']]],
        ['#^reports#', ['*' => [
            'report_sales', 'report_orders', 'report_products', 'report_customers',
            'report_inventory', 'report_returns', 'report_delivery', 'report_payment',
            'report_category', 'report_promo',
        ]]],

        // Delivery boys
        // The bare list is also the rider picker on salary and return screens (names only there).
        ['#^delivery_boys$#', ['GET' => ['delivery_boy_list', 'delivery_boy_salary_list', 'delivery_boy_salary_create', 'return_request_list', 'return_request_update']]],
        ['#^delivery_boys/save(/|$)#', ['WRITE' => ['delivery_boy_create']]],
        ['#^delivery_boys/(update|update_delivery_boy_status)(/|$)#', ['WRITE' => ['delivery_boy_update']]],
        ['#^delivery_boys/delete(/|$)#', ['WRITE' => ['delivery_boy_delete']]],
        ['#^delivery_boys#', ['GET' => ['delivery_boy_list'], 'WRITE' => ['delivery_boy_create', 'delivery_boy_update', 'delivery_boy_delete']]],

        // Cash collection
        ['#^cash_collection/save(/|$)#', ['WRITE' => ['cash_collection_create']]],
        ['#^cash_collection#', ['GET' => ['cash_collection_list'], 'WRITE' => ['cash_collection_create']]],

        // Delivery-boy salary
        ['#^salary_transactions/(add|update)(/|$)#', ['WRITE' => ['delivery_boy_salary_create']]],
        ['#^salary_transactions/delete(/|$)#', ['WRITE' => ['delivery_boy_salary_delete']]],
        ['#^salary_transactions#', ['GET' => ['delivery_boy_salary_list'], 'WRITE' => ['delivery_boy_salary_create', 'delivery_boy_salary_delete']]],

        // Chat
        ['#^chat#', ['*' => ['chat']]],
        ['#^ai/chat(/|$)#', ['*' => ['chat']]],
        ['#^ai/product(/|$)#', ['WRITE' => ['product_create', 'product_update']]],
        ['#^ai/copy(/|$)#', ['WRITE' => ['send_notification', 'send_email', 'promo_code_create', 'promo_code_update']]],
        ['#^ai/(usage|settings)(/|$)#', ['GET' => ['manage_api_credentials']]],

        // Manual send notification / email
        ['#^notifications/save(/|$)#', ['WRITE' => ['send_notification']]],
        ['#^notifications/delete(/|$)#', ['WRITE' => ['notification_delete']]],
        ['#^notifications#', ['GET' => ['notification_list'], 'WRITE' => ['send_notification', 'notification_delete']]],
        ['#^emails/save(/|$)#', ['WRITE' => ['send_email']]],
        ['#^emails/delete(/|$)#', ['WRITE' => ['delete_send_email']]],
        ['#^emails#', ['GET' => ['manage_emails'], 'WRITE' => ['send_email', 'delete_send_email']]],

        // Branch-panel self-management
        ['#^branch_users#', ['*' => ['branch_user_manage']]],
        ['#^branch_roles#', ['*' => ['branch_role_manage']]],
    ];

    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        // A branch user is any admin bound to a branch (owner or sub-user).
        if (!$user || !$user->isBranchUser()) {
            return $next($request);
        }

        $branch = $user->branch;
        if (!$branch || (int) $branch->status !== 1) {
            return CommonHelper::responseError('your_branch_is_inactive_or_unavailable');
        }

        // 1. Force scope — overrides any client value.
        $request->merge([
            'branch_id'   => $branch->id,
            'branch'      => $branch->id, // the name the orders list filters by
            'zone_id'    => $branch->zone_id,
            'country_id' => optional($branch->zone)->country_id,
        ]);

        // Decoded, as the router sees it: blogs/%64elete runs blogs/delete and must be
        // checked as blogs/delete.
        $path = ltrim($request->decodedPath(), '/');
        if (str_starts_with($path, 'api/')) {
            $path = substr($path, 4);
        }
        $first = explode('/', $path)[0] ?? '';
        $isGet = in_array($request->method(), ['GET', 'HEAD'], true);

        // 2a. Explicit read-only sub-paths win over the first-segment block.
        foreach ($this->allowedGetPaths as $pattern) {
            if (preg_match($pattern, $path)) {
                return $isGet
                    ? $next($request)
                    : CommonHelper::responseError('you_do_not_have_access_to_this_section');
            }
        }

        // Bulk product tools are the store's, not a branch's: closed for reading too, since the
        // job status and catalog meta are store-wide.
        if (preg_match('#^products/bulk(/|$)#', $path)) {
            return CommonHelper::responseError('you_do_not_have_access_to_this_section');
        }

        // 2b. Isolation: only reachable prefixes, reference data read-only.
        if (!in_array($first, $this->allowed, true)) {
            return CommonHelper::responseError('you_do_not_have_access_to_this_section');
        }
        if (in_array($first, $this->readOnly, true) && !$isGet) {
            return CommonHelper::responseError('you_do_not_have_access_to_this_section');
        }

        // 2c. Global-catalog mutations are never allowed (writes only).
        if (!$isGet) {
            foreach ($this->deniedPatterns as $pattern) {
                if (preg_match($pattern, $path)) {
                    return CommonHelper::responseError('you_do_not_have_access_to_this_section');
                }
            }
        }

        // 2d. Object ownership: a record named by id must belong to this branch. The
        //     scope above filters lists, but an id sent to update/delete/view used to
        //     reach other branches' records.
        if (!$this->ownsTarget($request, $path, $branch)) {
            return CommonHelper::responseError('you_do_not_have_access_to_this_section');
        }

        // 3. Permission enforcement — driven by the user's real permission set, so an
        //    admin adding/removing a branch permission changes access immediately.
        $required = $this->requiredPermissions($path, $isGet);
        if ($required !== null) {
            $held = (array) ($user->allPermissions ?? []);
            // The same rules as for staff (SharedPanelRules): a save naming an existing record
            // needs _update, publish fields need the publish permission, and
            // the self-pickup permissions reach pickup orders only.
            if (!$isGet) {
                $required = $this->createOrUpdate($required, $path, $request);
            }
            if (empty(array_intersect($required, $held))) {
                return CommonHelper::responseError('you_do_not_have_access_to_this_section');
            }
            $this->stripUnpublishable($request, $path, $isGet, $held);
            if (preg_match('#^orders(/|$)#', $path) && !$this->withinPickupScope($request, $path, $isGet, $held)) {
                return CommonHelper::responseError('you_do_not_have_access_to_this_section');
            }
        }

        return $next($request);
    }

    /** Does the record this request targets belong to the branch? True when it names none. */
    private function ownsTarget(Request $request, string $path, $branch): bool
    {
        $branchId = (int) $branch->id;
        $zoneId = (int) $branch->zone_id;
        $routeId = (int) ($request->route('id') ?? 0);
        // Any id field that is not a plain id or list of ids is refused outright.
        if (IdList::fromRequest($request, self::ID_FIELDS) === null) {
            return false;
        }
        // idList, because media/multiple_delete sends ids as "12,99": cast whole, only 12 was checked.
        $ids = array_values(array_filter(array_merge(
            $this->idList($request, ['ids', 'id']),
            $routeId > 0 ? [$routeId] : []
        )));

        $itemInBranch = fn (array $orderItemIds) => empty($orderItemIds)
            || \App\Models\OrderItem::whereIn('id', $orderItemIds)->where('branch_id', '!=', $branchId)->doesntExist();

        if (preg_match('#^return_requests/#', $path)) {
            $returnIds = array_values(array_unique(array_merge($ids, $this->idList($request, ['return_request_id']))));
            if (empty($returnIds)) {
                return true;
            }
            $itemIds = \App\Models\ReturnRequest::whereIn('id', $returnIds)->pluck('order_item_id')->map(fn ($v) => (int) $v)->all();
            return count($itemIds) === count($returnIds) && $itemInBranch($itemIds);
        }

        // Product status and recommendations are shared: only a product only this branch sells.
        if (preg_match('#^products/(change|recommendations/save)(/|$)#', $path)) {
            $productIds = array_values(array_unique(array_merge($ids, $this->idList($request, ['product_id']))));
            // Sold here, and nowhere else: a product with no rows is nobody's to change.
            foreach ($productIds as $productId) {
                $rows = \App\Models\ProductVariantBranchStock::whereIn('product_variant_id', \App\Models\ProductVariant::where('product_id', $productId)->select('id'));
                if ((clone $rows)->where('branch_id', '!=', $branchId)->exists() || (clone $rows)->where('branch_id', $branchId)->doesntExist()) {
                    return false;
                }
            }
            return true;
        }

        // A customer's profile, orders and wallet: only one who has ordered from this branch.
        if (preg_match('#^customers/[0-9]+$#', $path)) {
            return \App\Models\OrderItem::where('user_id', $routeId)->where('branch_id', $branchId)->exists();
        }

        // Shared templates: only ones made by someone in this branch.
        if (preg_match('#^home_layout_templates/delete(/|$)#', $path)) {
            $createdBy = \App\Models\HomeLayoutTemplate::whereKey($ids)->pluck('created_by')->all();
            return \App\Models\Admin::whereIn('id', $createdBy)->where('branch_id', $branchId)->count() === count(array_unique($createdBy));
        }

        if (preg_match('#^promo_code/(update|delete|edit)(/|$)#', $path)) {
            foreach ($ids as $id) {
                $zones = array_map('intval', (array) (optional(\App\Models\PromoCode::find($id, ['id', 'zone_ids']))->zone_ids ?? []));
                if ($zones !== [$zoneId]) {
                    return false; // global promos and other branches' promos are not the branch's
                }
            }
            return true;
        }

        if (preg_match('#^media/(delete|multiple_delete)(/|$)#', $path)) {
            return empty($ids) || \App\Models\Media::whereIn('id', $ids)->where('branch_id', '!=', $branchId)->doesntExist();
        }

        if (preg_match('#^salary_transactions/(update|delete)(/|$)#', $path)) {
            if (empty($ids)) {
                return true;
            }
            $boyIds = \Illuminate\Support\Facades\DB::table('delivery_boy_salaries')->whereIn('id', $ids)->pluck('delivery_boy_id')->all();
            return \App\Models\DeliveryBoy::whereIn('id', $boyIds)->where('zone_id', '!=', $zoneId)->doesntExist();
        }

        // Orders and their items, on every order and shipping route: the record decides,
        // not a list of paths. Every item named, and the order named, must be ours.
        if (preg_match('#^orders/#', $path)) {
            // Two routes name their items in the generic fields instead.
            $itemFields = ['order_item_id', 'order_item_ids', 'item_id', 'item_ids'];
            if (preg_match('#^orders/delete_item(/|$)#', $path)) {
                $itemFields[] = 'id';
            } elseif (preg_match('#^orders/update_items_status(/|$)#', $path)) {
                $itemFields[] = 'ids';
            }
            $itemIds = array_values(array_unique($this->idList($request, $itemFields)));
            if (!empty($itemIds) && \App\Models\OrderItem::whereIn('id', $itemIds)->where('branch_id', $branchId)->count() !== count($itemIds)) {
                return false;
            }
            // Every id the routes read, together: a harmless order_id must not hide a foreign id.
            $orderIds = $this->idList($request, ['order_id']);
            if (preg_match('#^orders/(view|live_tracking|invoice_download|delivery_receipt_download|update_status|admin_cancel|assign_delivery_boy|save_order_tracking|delete)(/|$)#', $path)) {
                $orderIds = array_merge($orderIds, $this->idList($request, ['id']), $routeId > 0 ? [$routeId] : []);
            }
            // Reading an order needs one item of it here. Acting on the whole order (its status,
            // a cancel, the rider, tracking, a delete) needs all of them: on an order shared
            // with other branches, one item opened the others' items too. A branch works on such an order item by item.
            $wholeOrder = empty($itemIds) && !in_array($request->method(), ['GET', 'HEAD'], true)
                && preg_match('#^orders/(update_status|admin_cancel|assign_delivery_boy|save_order_tracking|delete)(/|$)#', $path);
            foreach ($orderIds as $orderId) {
                if (!\App\Models\OrderItem::where('order_id', $orderId)->where('branch_id', $branchId)->exists()) {
                    return false;
                }
                if ($wholeOrder && \App\Models\OrderItem::where('order_id', $orderId)->where('branch_id', '!=', $branchId)->exists()) {
                    return false;
                }
            }
            return true;
        }

        // Riders work a zone: a branch reaches only its own zone's riders.
        if (preg_match('#^(delivery_boys|salary_transactions/add|cash_collection/save|return_requests/delivery_boy)(/|$)#', $path)) {
            $boyIds = $this->idList($request, ['delivery_boy_id']);
            $deliveryBoy = json_decode((string) $request->input('deliveryBoy'), true);
            if (is_array($deliveryBoy) && !empty($deliveryBoy['id'])) {
                $boyIds[] = (int) $deliveryBoy['id'];
            }
            if (str_starts_with($path, 'delivery_boys/')) {
                $boyIds = array_merge($boyIds, $ids);
            }
            $boyIds = array_values(array_unique($boyIds));
            return empty($boyIds)
                || \App\Models\DeliveryBoy::whereIn('id', $boyIds)->where('zone_id', $zoneId)->count() === count($boyIds);
        }

        // Customer wallets: only a customer who has ordered from this branch.
        if (preg_match('#^wallet_transactions/save(/|$)#', $path)) {
            $customer = json_decode((string) $request->input('customer'), true);
            return \App\Models\OrderItem::where('user_id', (int) ($customer['id'] ?? 0))->where('branch_id', $branchId)->exists();
        }

        if (preg_match('#^(chat|ai/chat)/#', $path)) {
            return $this->ownsChatTarget($request, $branchId, $zoneId);
        }

        return true;
    }

    /** Conversations about one of the branch's orders, or with one of its zone's riders. */
    private function ownsChatTarget(Request $request, int $branchId, int $zoneId): bool
    {
        $orderInBranch = fn ($orderId) => (int) $orderId > 0
            && \App\Models\OrderItem::where('order_id', (int) $orderId)->where('branch_id', $branchId)->exists();
        $riderInZone = fn ($boyId) => (int) $boyId > 0
            && \App\Models\DeliveryBoy::whereKey((int) $boyId)->where('zone_id', $zoneId)->exists();

        // Every field the route may read, not just the first one filled in.
        if ($request->filled('conversation_id')) {
            $c = \App\Models\Conversation::find((int) $request->input('conversation_id'));
            if (!$c || !($orderInBranch($c->order_id) || $riderInZone($c->delivery_boy_id))) {
                return false;
            }
        }
        if ($request->filled('order_id') && !$orderInBranch($request->input('order_id'))) {
            return false;
        }
        if ($request->filled('delivery_boy_id') && !$riderInZone($request->input('delivery_boy_id'))) {
            return false;
        }
        if ($request->filled('user_id')
            && !\App\Models\OrderItem::where('user_id', (int) $request->input('user_id'))->where('branch_id', $branchId)->exists()) {
            return false;
        }
        return true;
    }

    /**
     * Integers from fields that may hold one id, an array, or a comma-separated list, read as
     * the handlers read them (IdList). A malformed list was checked flattened here and acted
     * on differently there, so ownsTarget() refuses one before this is reached.
     */
    private function idList(Request $request, array $fields): array
    {
        return IdList::fromRequest($request, $fields) ?? [];
    }

    /**
     * Permissions accepted for this path+method (ANY one grants access), or null
     * when the endpoint needs no permission (infra + reference reads).
     */
    private function requiredPermissions(string $path, bool $isGet): ?array
    {
        $key = $isGet ? 'GET' : 'WRITE';
        foreach ($this->permissionRules as [$pattern, $map]) {
            if (!preg_match($pattern, $path)) {
                continue;
            }
            if (isset($map['*'])) {
                return $map['*'];
            }
            if (isset($map[$key])) {
                return $map[$key];
            }
            // Rule matched but not for this method class -> not permitted.
            return ['__no_such_permission__'];
        }
        return null;
    }
}
