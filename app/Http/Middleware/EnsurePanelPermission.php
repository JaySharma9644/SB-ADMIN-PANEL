<?php

namespace App\Http\Middleware;

use App\Models\Admin;
use App\Models\Role;
use Closure;
use Illuminate\Http\Request;

/**
 * Server-side permission check for every panel API route.
 *
 * Permissions used to live in the Vue panel only: any panel token, an approved rider's
 * included, could call any /api route. Now:
 *
 * - super admin: everything.
 * - branch users: EnsureBranchScope already enforces their permissions; left to it.
 * - delivery boys: their app and panel use /delivery_boy/*; on /api they reach only
 *   the shared infrastructure below.
 * - every other panel user (Admin role and custom staff roles): the route must match a
 *   rule, and the user must hold ANY permission the rule lists for that method. A route
 *   no rule matches is refused, so a new route stays closed until it is mapped here.
 *
 * Rules are [regex on the path after "api/", ['GET' => perms, 'WRITE' => perms]], first
 * match wins. '*' covers both. ANY = any panel staff (reference data the forms share).
 * SUPER = super admin only. The permissions are the ones the panel router already
 * requires for the matching screen.
 */
class EnsurePanelPermission
{
    use Concerns\SharedPanelRules;

    private const ANY = ['__any__'];
    private const SUPER = ['__super__'];
    private const EDITOR = ['__editor__'];

    /** Reachable by every panel login, riders included. */
    private const INFRA = '#^(logout|update_fcm_token|admin_settings|get_top_notifications|notification_read|panel_notification|broadcasting/auth|setup_guide|ai/status)(/|$)#';

    private const SETTINGS_ANY = [
        'manage_general_settings', 'manage_login_settings', 'manage_cart_settings', 'manage_website_settings',
        'manage_app_settings', 'manage_deeplink_settings', 'manage_smtp_settings', 'manage_chat_settings',
        'manage_api_credentials', 'manage_invoice_settings', 'manage_system_updater', 'manage_seo_settings',
        'manage_firebase_settings', 'manage_sms_settings', 'manage_social_media',
    ];

    private const REPORTS = ['report_sales', 'report_orders', 'report_products', 'report_customers', 'report_inventory', 'report_returns',
        'report_delivery', 'report_payment', 'report_category', 'report_promo', 'report_tax', 'report_tax_orders'];

    private function rules(): array
    {
        $A = self::ANY;
        return [
            ['#^dashboard(/|$)#', ['*' => ['manage_dashboard']]],
            ['#^(create_slug|order_statuses|blog_tags)(/|$)#', ['GET' => $A]],
            ['#^clear(/|$)#', ['WRITE' => ['manage_general_settings', 'manage_system_updater']]],

            // System users and roles (role cap enforced in handle()).
            ['#^system_users(/|$)#', ['*' => ['manage_general_settings']]],
            ['#^role(/|$)#', ['*' => ['manage_general_settings']]],
            ['#^global_search$#', ['GET' => self::ANY]],
            ['#^database_backups(/|$)#', ['*' => self::SUPER]],
            ['#^system_health(/|$)#', ['GET' => ['manage_system_health']]],
            ['#^system_logs/(clear|bulk_delete)(/|$)#', ['WRITE' => self::SUPER]],
            ['#^system_logs/bulk_download(/|$)#', ['WRITE' => ['manage_system_logs']]],
            ['#^system_logs(/|$)#', ['GET' => ['manage_system_logs']]],
            ['#^activity_logs/clear(/|$)#', ['WRITE' => self::SUPER]],
            ['#^activity_logs(/|$)#', ['GET' => ['manage_activity_logs']]],

            // Settings
            ['#^store_settings/system_update(/|$)#', ['WRITE' => self::SUPER]],
            ['#^store_settings/broadcast_setting(/|$)#', ['GET' => ['manage_chat_settings']]],
            ['#^store_settings/invoice_setting(/|$)#', ['GET' => ['manage_invoice_settings']]],
            ['#^store_settings/maintenance_setting(/|$)#', ['GET' => ['manage_general_settings']]],
            ['#^store_settings/save_login_setting(/|$)#', ['WRITE' => ['manage_login_settings']]],
            ['#^store_settings/save_cart_setting(/|$)#', ['WRITE' => ['manage_cart_settings']]],
            ['#^store_settings/save_app_setting(/|$)#', ['WRITE' => ['manage_app_settings']]],
            ['#^store_settings/save_deeplink_setting(/|$)#', ['WRITE' => ['manage_deeplink_settings']]],
            // The relay carries the super admin's password-reset mail: whoever points it at their
            // own server reads the link. Super admin only, like the broadcast settings.
            ['#^store_settings/(save_smtp_mail_setting|test_mail)(/|$)#', ['WRITE' => self::SUPER]],
            ['#^store_settings/(save_third_party_api_setting|test_map_key)(/|$)#', ['WRITE' => ['manage_api_credentials']]],
            // Writes .env, and clients connect to the host it sets, so a chat role is not enough.
            ['#^store_settings/save_broadcast_setting(/|$)#', ['WRITE' => self::SUPER]],
            ['#^store_settings/(save_invoice_setting|invoice_setting_preview)(/|$)#', ['WRITE' => ['manage_invoice_settings']]],
            ['#^store_settings/(save_store_basic_setting|save_other_setting|save_address_setting|save_maintenance_setting|save_delivery_boy_setting)(/|$)#', ['WRITE' => ['manage_general_settings']]],
            ['#^store_settings(/|$)#', ['GET' => self::SETTINGS_ANY]],
            ['#^web_settings(/|$)#', ['GET' => $A, 'WRITE' => ['manage_website_settings']]],
            ['#^about_us(/|$)#', ['GET' => $A, 'WRITE' => ['manage_about_us']]],
            ['#^contact_us(/|$)#', ['GET' => $A, 'WRITE' => ['manage_contact_us']]],
            ['#^seo_settings(/|$)#', ['GET' => $A, 'WRITE' => ['manage_seo_settings']]],
            ['#^social_media(/|$)#', ['GET' => $A, 'WRITE' => ['manage_social_media']]],
            ['#^firebase(/|$)#', ['*' => ['manage_firebase_settings']]],
            // The SMS gateway carries every customer login and reset code: whoever sets its
            // account receives them. Super admin only, like the SMTP relay.
            ['#^sms_settings/save(/|$)#', ['WRITE' => self::SUPER]],
            ['#^sms_settings(/|$)#', ['GET' => ['manage_sms_settings', 'manage_login_settings'], 'WRITE' => ['manage_sms_settings']]],
            ['#^sms_templates(/|$)#', ['*' => ['manage_sms_templates']]],
            ['#^email_templates(/|$)#', ['*' => ['manage_email_templates']]],
            ['#^(notification_templates|notification_settings)(/|$)#', ['*' => ['manage_notification_templates']]],
            ['#^cron(/|$)#', ['*' => ['manage_cron_jobs']]],
            // A plugin is code that runs on the server, like the system updater.
            ['#^plugins/(install|uninstall)(/|$)#', ['WRITE' => self::SUPER]],
            ['#^plugins(/|$)#', ['*' => ['manage_plugins']]],
            ['#^storage_cleanup(/|$)#', ['*' => ['manage_media']]],
            ['#^popup(/|$)#', ['GET' => $A, 'WRITE' => ['popup_offer_update']]],

            // AI
            ['#^ai/(settings/save|settings/toggle|models|test)(/|$)#', ['WRITE' => ['manage_api_credentials']]],
            ['#^ai/(settings|usage)(/|$)#', ['GET' => ['manage_api_credentials']]],
            ['#^ai/product/add_values(/|$)#', ['WRITE' => ['attribute_create', 'attribute_update', 'product_create', 'product_update']]],
            ['#^ai/product(/|$)#', ['WRITE' => ['product_create', 'product_update']]],
            ['#^ai/category(/|$)#', ['WRITE' => ['category_create', 'category_update']]],
            ['#^ai/chat(/|$)#', ['WRITE' => ['chat']]],
            ['#^ai/copy(/|$)#', ['WRITE' => ['send_notification', 'send_email', 'promo_code_create', 'promo_code_update',
                'manage_notification_templates', 'manage_email_templates', 'manage_sms_templates']]],
            ['#^generate_seo(/|$)#', ['WRITE' => ['product_create', 'product_update', 'blog_create', 'blog_update', 'manage_seo_settings',
                'category_create', 'category_update', 'brand_create', 'brand_update']]],
            ['#^google_gemini(/|$)#', ['WRITE' => ['blog_create', 'blog_update']]],

            // Catalogue
            ['#^categories/save(/|$)#', ['WRITE' => ['category_create']]],
            ['#^categories/update(/|$)#', ['WRITE' => ['category_update']]],
            // The product form attaches an attribute it has just created to the product's category.
            ['#^categories/attach_attribute(/|$)#', ['WRITE' => ['category_update', 'attribute_create']]],
            ['#^categories/delete(/|$)#', ['WRITE' => ['category_delete']]],
            ['#^categories/updateOrder(/|$)#', ['WRITE' => ['manage_categories_order']]],
            ['#^categories(/|$)#', ['GET' => $A]],
            ['#^category_layouts/save(/|$)#', ['WRITE' => ['category_builder_create', 'category_builder_update']]],
            ['#^category_layouts/publish(/|$)#', ['WRITE' => ['category_builder_publish']]],
            ['#^category_layouts/delete(/|$)#', ['WRITE' => ['category_builder_delete']]],
            ['#^category_layouts/(clone|toggle_active|upload_image)(/|$)#', ['WRITE' => ['category_builder_update']]],
            ['#^category_layouts(/|$)#', ['GET' => ['category_builder_list', 'category_builder_create', 'category_builder_update']]],
            ['#^attributes/save(/|$)#', ['WRITE' => ['attribute_create']]],
            ['#^attributes/update(/|$)#', ['WRITE' => ['attribute_update']]],
            ['#^attributes/delete(/|$)#', ['WRITE' => ['attribute_delete']]],
            ['#^attributes(/|$)#', ['GET' => $A]],

            ['#^products/brands/save(/|$)#', ['WRITE' => ['brand_create', 'brands']]],
            ['#^products/brands/update(/|$)#', ['WRITE' => ['brand_update', 'brands']]],
            ['#^products/brands/delete(/|$)#', ['WRITE' => ['brand_delete', 'brands']]],
            ['#^products/(tax_categories|tax_rules)/save(/|$)#', ['WRITE' => ['tax_create', 'tax_update', 'taxes']]],
            ['#^products/(tax_categories|tax_rules)/delete(/|$)#', ['WRITE' => ['tax_delete', 'taxes']]],
            ['#^products/bulk(/|$)#', ['*' => ['manage_product_bulk_upload']]],
            ['#^products/stock/adjust(/|$)#', ['WRITE' => ['stock_management']]],
            ['#^products/stock(/|$)#', ['GET' => ['stock_management', 'manage_stock_alerts']]],
            ['#^products/ratings_list(/|$)#', ['GET' => ['product_ratings']]],
            ['#^products/addons(/|$)#', ['GET' => $A, 'WRITE' => ['product_create', 'product_update']]],
            ['#^products/recommendations/save(/|$)#', ['WRITE' => ['product_update']]],
            ['#^products/save(/|$)#', ['WRITE' => ['product_create']]],
            ['#^products/(update|change)(/|$)#', ['WRITE' => ['product_update']]],
            ['#^products/delete(/|$)#', ['WRITE' => ['product_delete']]],
            ['#^products/(generate_description|generate_seo)(/|$)#', ['WRITE' => ['product_create', 'product_update']]],
            ['#^products(/|$)#', ['GET' => $A]],
            ['#^media/(delete|multiple_delete)(/|$)#', ['WRITE' => ['manage_media']]],
            ['#^media/(save|editor_upload)(/|$)#', ['WRITE' => ['manage_media', 'product_create', 'product_update', 'blog_create', 'blog_update',
                'manage_email_templates', 'manage_about_us', 'manage_contact_us', 'manage_privacy_policy', 'send_email']]],
            ['#^media(/|$)#', ['GET' => $A]],
            ['#^stock_alerts(/|$)#', ['GET' => ['manage_stock_alerts']]],

            // Builders
            ['#^page_layouts/options(/|$)#', ['GET' => ['page_builder_list', 'page_builder_create', 'page_builder_update',
                'home_builder_list', 'home_builder_create', 'home_builder_update',
                'category_builder_list', 'category_builder_create', 'category_builder_update']]],
            ['#^page_layouts/save(/|$)#', ['WRITE' => ['page_builder_create', 'page_builder_update']]],
            ['#^page_layouts/publish(/|$)#', ['WRITE' => ['page_builder_publish']]],
            ['#^page_layouts/delete(/|$)#', ['WRITE' => ['page_builder_delete']]],
            ['#^page_layouts/(clone|toggle_active|upload_image)(/|$)#', ['WRITE' => ['page_builder_update']]],
            ['#^page_layouts(/|$)#', ['GET' => ['page_builder_list', 'page_builder_create', 'page_builder_update']]],
            ['#^home_layouts/save(/|$)#', ['WRITE' => ['home_builder_create', 'home_builder_update']]],
            ['#^home_layouts/(publish|schedule)(/|$)#', ['WRITE' => ['home_builder_publish']]],
            ['#^home_layouts/delete(/|$)#', ['WRITE' => ['home_builder_delete']]],
            ['#^home_layouts/(clone|toggle_active|upload_image)(/|$)#', ['WRITE' => ['home_builder_update']]],
            ['#^home_layouts(/|$)#', ['GET' => ['home_builder_list', 'home_builder_create', 'home_builder_update']]],
            // Templates are shared by the home, page and category builders.
            ['#^home_layout_templates/save(/|$)#', ['WRITE' => ['home_builder_create', 'home_builder_update', 'page_builder_create', 'page_builder_update',
                'category_builder_create', 'category_builder_update']]],
            ['#^home_layout_templates/delete(/|$)#', ['WRITE' => ['home_builder_delete', 'page_builder_delete', 'category_builder_delete']]],
            ['#^home_layout_templates(/|$)#', ['GET' => ['home_builder_list', 'home_builder_create', 'home_builder_update',
                'page_builder_list', 'page_builder_create', 'page_builder_update',
                'category_builder_list', 'category_builder_create', 'category_builder_update']]],
            ['#^spin_wheel/delete(/|$)#', ['WRITE' => ['spin_wheel_delete']]],
            ['#^spin_wheel/(save|upload_image)(/|$)#', ['WRITE' => ['spin_wheel_create', 'spin_wheel_update']]],
            ['#^spin_wheel(/|$)#', ['GET' => ['spin_wheel_list', 'spin_wheel_create', 'spin_wheel_update']]],

            // Content
            ['#^blogs/save(/|$)#', ['WRITE' => ['blog_create']]],
            ['#^blogs/update(/|$)#', ['WRITE' => ['blog_update']]],
            ['#^blogs/delete(/|$)#', ['WRITE' => ['blog_delete']]],
            ['#^blogs(/|$)#', ['GET' => ['blog_list'], 'WRITE' => ['blog_list']]],
            ['#^blog_categories/save(/|$)#', ['WRITE' => ['blog_category_create']]],
            ['#^blog_categories/update(/|$)#', ['WRITE' => ['blog_category_update']]],
            ['#^blog_categories/delete(/|$)#', ['WRITE' => ['blog_category_delete']]],
            ['#^blog_categories(/|$)#', ['GET' => $A]],
            ['#^faqs/save(/|$)#', ['WRITE' => ['faq_create']]],
            ['#^faqs/(update|update_order)(/|$)#', ['WRITE' => ['faq_update']]],
            ['#^faqs/delete(/|$)#', ['WRITE' => ['faq_delete']]],
            ['#^faqs(/|$)#', ['GET' => ['faq_list']]],
            // Spends the store's AI key, on behalf of whoever is editing something.
            // The Translate button on every content form (products, categories, blogs...), so any
            // editor. Bounded in size and rate, so it is not a general-purpose AI proxy.
            ['#^languages/translate(/|$)#', ['WRITE' => self::EDITOR]],
            ['#^languages/save(/|$)#', ['WRITE' => ['language_create']]],
            ['#^languages/(update|update_json)(/|$)#', ['WRITE' => ['language_update']]],
            ['#^languages/delete(/|$)#', ['WRITE' => ['language_delete']]],
            ['#^languages(/|$)#', ['GET' => $A]],

            // Locations
            ['#^countries/save(/|$)#', ['WRITE' => ['country_create']]],
            ['#^countries/import(/|$)#', ['WRITE' => ['country_create']]],
            ['#^countries/delete(/|$)#', ['WRITE' => ['country_delete']]],
            ['#^countries/regions$#', ['GET' => $A, 'WRITE' => ['country_update']]], // the state picker on zones and tax rules
            ['#^countries/regions(/|$)#', ['GET' => ['country_update', 'country_list'], 'WRITE' => ['country_update']]],
            ['#^countries/(update|set_default)(/|$)#', ['WRITE' => ['country_update']]],
            ['#^countries/plugin_payment_schemas(/|$)#', ['GET' => ['country_update', 'country_create', 'order_list', 'self_pickup_order_list']]],
            ['#^countries(/|$)#', ['GET' => $A]],
            ['#^zones/save(/|$)#', ['WRITE' => ['zone_create', 'zone_update']]],
            ['#^zones/delete(/|$)#', ['WRITE' => ['zone_delete']]],
            ['#^zones(/|$)#', ['GET' => $A]],
            ['#^delivery_cities/save(/|$)#', ['WRITE' => ['delivery_city_create', 'delivery_city_update']]],
            ['#^delivery_cities/delete(/|$)#', ['WRITE' => ['delivery_city_delete']]],
            ['#^delivery_areas/save(/|$)#', ['WRITE' => ['delivery_area_create', 'delivery_area_update']]],
            ['#^delivery_areas/delete(/|$)#', ['WRITE' => ['delivery_area_delete']]],
            ['#^branches/save(/|$)#', ['WRITE' => ['branch_create', 'branch_update']]],
            ['#^branches/save_permissions(/|$)#', ['WRITE' => ['branch_update']]],
            ['#^branches/register_pickup(/|$)#', ['WRITE' => ['branch_create', 'branch_update']]],
            ['#^branches/delete(/|$)#', ['WRITE' => ['branch_delete']]],
            ['#^branches/permission_catalog(/|$)#', ['GET' => ['branch_create', 'branch_update']]],
            ['#^branches(/|$)#', ['GET' => $A]],
            ['#^(branch_panel|branch_users|branch_roles)(/|$)#', ['*' => self::SUPER]], // branch users are handled by EnsureBranchScope

            // Orders, returns, shipping
            ['#^orders/(delete|delete_item)(/|$)#', ['WRITE' => ['order_delete', 'self_pickup_order_delete']]],
            ['#^orders(/|$)#', ['GET' => ['order_list', 'self_pickup_order_list'], 'WRITE' => ['order_update', 'self_pickup_order_update']]],
            ['#^shipments(/|$)#', ['GET' => ['order_list'], 'WRITE' => ['order_update']]],
            ['#^return_requests/delete(/|$)#', ['WRITE' => ['return_request_delete']]],
            ['#^return_requests(/|$)#', ['GET' => ['return_request_list'], 'WRITE' => ['return_request_update']]],
            ['#^promo_code/save(/|$)#', ['WRITE' => ['promo_code_create']]],
            ['#^promo_code/update(/|$)#', ['WRITE' => ['promo_code_update']]],
            ['#^promo_code/delete(/|$)#', ['WRITE' => ['promo_code_delete']]],
            ['#^promo_code(/|$)#', ['GET' => ['promo_code_list', 'promo_code_create', 'promo_code_update']]],
            ['#^notifications/save(/|$)#', ['WRITE' => ['send_notification']]],
            ['#^notifications/delete(/|$)#', ['WRITE' => ['notification_delete']]],
            ['#^notifications(/|$)#', ['GET' => ['notification_list']]],
            ['#^emails/save(/|$)#', ['WRITE' => ['send_email']]],
            ['#^emails/delete(/|$)#', ['WRITE' => ['delete_send_email']]],
            ['#^emails(/|$)#', ['GET' => ['manage_emails']]],
            ['#^chat(/|$)#', ['*' => ['chat']]],

            // People and money
            ['#^customers/set_status(/|$)#', ['WRITE' => ['customer_update']]],
            ['#^customers(/|$)#', ['GET' => ['customer_list']]],
            ['#^carts(/|$)#', ['*' => ['manage_carts']]],
            ['#^wishlists(/|$)#', ['GET' => ['manage_wishlists']]],
            ['#^transactions(/|$)#', ['GET' => ['transaction_list']]],
            ['#^wallet_transactions(/|$)#', ['GET' => ['manage_customer_wallet', 'delivery_boy_wallet_transactions_list'], 'WRITE' => ['manage_customer_wallet']]],
            ['#^withdrawal_requests/delete(/|$)#', ['WRITE' => ['withdrawal_request_delete']]],
            ['#^withdrawal_requests(/|$)#', ['GET' => ['withdrawal_request_list'], 'WRITE' => ['withdrawal_request_update']]],
            ['#^delivery_boys/save(/|$)#', ['WRITE' => ['delivery_boy_create']]],
            ['#^delivery_boys/(update|update_delivery_boy_status)(/|$)#', ['WRITE' => ['delivery_boy_update']]],
            ['#^delivery_boys/delete(/|$)#', ['WRITE' => ['delivery_boy_delete']]],
            ['#^delivery_boys/settlement_history(/|$)#', ['GET' => ['delivery_boy_wallet_transactions_list', 'delivery_boy_list']]],
            // The bare list is also the rider picker on salary and return screens; those callers
            // get id, name and phone only (DeliveryBoysApiController::getDeliveryBoy).
            ['#^delivery_boys$#', ['GET' => ['delivery_boy_list', 'manage_general_settings', 'delivery_boy_salary_list', 'delivery_boy_salary_create',
                'return_request_list', 'return_request_update']]],
            // General settings needs the bonus settings only, not a rider's date of birth, bank
            // account and ID documents.
            ['#^delivery_boys/bonus_settings(/|$)#', ['GET' => ['delivery_boy_list', 'delivery_boy_create', 'delivery_boy_update', 'manage_general_settings']]],
            ['#^delivery_boys(/|$)#', ['GET' => ['delivery_boy_list', 'delivery_boy_create', 'delivery_boy_update']]],
            ['#^cash_collection(/|$)#', ['GET' => ['cash_collection_list'], 'WRITE' => ['cash_collection_create']]],
            ['#^salary_transactions/delete(/|$)#', ['WRITE' => ['delivery_boy_salary_delete']]],
            ['#^salary_transactions(/|$)#', ['GET' => ['delivery_boy_salary_list'], 'WRITE' => ['delivery_boy_salary_create']]],

            // Reports
            ['#^reports/(sales|orders|products|customers|inventory|returns|delivery|payment|category|promo|tax|tax_orders)(/|$)#', ['GET' => 'REPORT']],
            ['#^reports(/|$)#', ['GET' => self::REPORTS]],
        ];
    }

    public function handle(Request $request, Closure $next)
    {
        $user = $request->user('api') ?? $request->user();
        if (!$user instanceof Admin) {
            return $next($request); // not a panel token; auth/audience already decided
        }
        $role = (int) $user->role_id;
        if ($role === (int) Role::$roleSuperAdmin || $user->isBranchUser()) {
            return $next($request);
        }

        // Decoded, as the router sees it: blogs/%64elete runs blogs/delete and must be
        // checked as blogs/delete.
        $path = ltrim($request->decodedPath(), '/');
        if (str_starts_with($path, 'api/')) {
            $path = substr($path, 4);
        }
        if (preg_match(self::INFRA, $path)) {
            return $next($request);
        }
        if ($role === (int) Role::$roleDeliveryBoy) {
            return $this->deny();
        }

        $isGet = in_array($request->method(), ['GET', 'HEAD'], true);
        $required = $this->required($path, $isGet);
        if ($required === null || $required === self::SUPER) {
            return $this->deny();
        }
        if (is_array($required) && !$isGet) {
            $required = $this->createOrUpdate($required, $path, $request);
        }
        $held = (array) ($user->allPermissions ?? []);
        if ($required === self::EDITOR) {
            if (empty(preg_grep('/(_create|_update)$|^manage_/', $held))) {
                return $this->deny();
            }
        } elseif ($required !== self::ANY && empty(array_intersect($required, $held))) {
            return $this->deny();
        }

        // Saving a layout is not publishing it; shared with EnsureBranchScope.
        $this->stripUnpublishable($request, $path, $isGet, $held);

        if (preg_match('#^orders(/|$)#', $path) && !$this->withinPickupScope($request, $path, $isGet, $held)) {
            return $this->deny();
        }

        // Nobody below super admin can create, promote to, edit or delete a super admin,
        // or change a role's permissions into super admin's.
        if (!$isGet && preg_match('#^(system_users|role)/#', $path)
            && ($this->touchesSuperAdmin($request, $path) || $this->grantsMoreThanCallerHolds($request, $path, $user))) {
            return $this->deny();
        }

        return $next($request);
    }

    /** Permissions accepted for this path and method; null when nothing matches. */
    private function required(string $path, bool $isGet): ?array
    {
        foreach ($this->rules() as [$pattern, $map]) {
            if (!preg_match($pattern, $path, $m)) {
                continue;
            }
            $perms = $map['*'] ?? ($map[$isGet ? 'GET' : 'WRITE'] ?? null);
            if ($perms === 'REPORT') {
                $type = explode('/', $path)[1] ?? '';
                return ['report_' . $type];
            }
            return $perms; // null: the rule exists but not for this method
        }
        return null;
    }

    /**
     * Nobody hands out permissions they do not hold themselves: a settings permission
     * used to be enough to build an all-permission role and take it.
     */
    private function grantsMoreThanCallerHolds(Request $request, string $path, Admin $user): bool
    {
        $held = (array) ($user->allPermissions ?? []);

        if (preg_match('#^role/(save|update)(/|$)#', $path)) {
            // Every id at any depth, exactly as sent: a nested [[99]] once read here as id 1
            // while the save granted 99. Anything that is not a plain id is refused.
            $ids = \Illuminate\Support\Arr::flatten((array) $request->input('permissions', []));
            foreach ($ids as $id) {
                if (!is_int($id) && !(is_string($id) && ctype_digit($id))) {
                    return true;
                }
            }
            $names = $ids ? \Illuminate\Support\Facades\DB::table('permissions')->whereIn('id', array_map('intval', $ids))->pluck('name')->all() : [];
            if (!empty(array_diff($names, $held))) {
                return true;
            }
            // An update goes on to the target check below. Returning here skipped it, so a
            // narrow role could rename or strip Admin as long as it granted nothing new.
        }

        // The role being changed or deleted, too: one the caller does not fully hold is out of
        // reach, or stripping or renaming Admin locks out everyone on it. The role
        // the caller is on is left alone here as well.
        if (preg_match('#^role/(update|delete)(/|$)#', $path)) {
            $targetId = (int) $request->input('id', 0);
            if ($targetId > 0) {
                if ($targetId === (int) $user->role_id) {
                    return true;
                }
                $target = \Illuminate\Support\Facades\DB::table('role_has_permissions')
                    ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
                    ->where('role_has_permissions.role_id', $targetId)
                    ->pluck('permissions.name')->all();
                if (!empty(array_diff($target, $held))) {
                    return true;
                }
            }
        }

        if (preg_match('#^system_users/(save|update)(/|$)#', $path) && (int) $request->input('role_id', 0) > 0) {
            $names = \Illuminate\Support\Facades\DB::table('role_has_permissions')
                ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
                ->where('role_has_permissions.role_id', (int) $request->input('role_id'))
                ->pluck('permissions.name')->all();
            return !empty(array_diff($names, $held));
        }

        return false;
    }

    private function touchesSuperAdmin(Request $request, string $path): bool
    {
        $super = (int) Role::$roleSuperAdmin;
        if (str_starts_with($path, 'role/')) {
            $id = (int) ($request->input('id') ?? $request->input('role_id') ?? 0);
            return $id === $super;
        }
        if ((int) $request->input('role_id', 0) === $super) {
            return true;
        }
        $id = (int) $request->input('id', 0);
        return $id > 0 && (int) Admin::whereKey($id)->value('role_id') === $super;
    }

    private function deny()
    {
        return response()->json(['status' => 0, 'message' => __('you_do_not_have_access_to_this_section'), 'data' => []], 403);
    }
}
