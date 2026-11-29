<?php

use App\Services\AI\AiSettings;
use Database\Seeders\CategoryLayoutSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Version 1.6.0.
 *
 * 1. Category Builder: the customer app's Categories screen, built from the same
 *    sections as the home and page builders.
 *
 *    Scoping differs from home layouts on purpose. A home layout targets exactly one
 *    zone; a category layout targets a SET of zones, because the Categories screen is
 *    usually the same design across a whole region and one layout per zone would mean
 *    editing the same thing a dozen times. A layout also names the channel it serves
 *    (quick, ecommerce or both). A (zone, channel) pair belongs to at most one layout,
 *    so resolution never has to choose between two.
 *
 *    Exactly one layout is the default: it serves every zone and channel that has no
 *    layout of its own, it cannot be deleted or switched off, and it is seeded with
 *    sections that work on any install (no hard-coded category or product ids).
 *
 *    The zone set lives in a pivot rather than a JSON column so the per-request lookup
 *    ("which layout claims this zone?") is an indexed read, not a JSON scan.
 *
 * 2. AI providers: AI content generation stops being "Gemini, one hard-coded model".
 *    The admin picks a provider and a model from that provider's own list; settings
 *    live in the settings table (see AiSettings), and the old `text_gen_key` stays as a
 *    fallback, so an upgraded install keeps what it ran before. Adds `ai_usage_logs`,
 *    one row per AI call.
 *
 * 3. Security hardening: login proof, verified contacts, one record per gateway payment,
 *    rider documents off the public disk, and cart stock that can be given back. Every
 *    step here checks first, so running it again changes nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Category Builder
        $this->layoutsTable();
        $this->layoutZonesTable();
        $this->syncPermissions();
        $this->seedDefaultLayout();

        // AI providers
        $this->usageLogsTable();

        // Login proof is always required now, so the old switch goes.
        if (Schema::hasTable('settings')) {
            DB::table('settings')->where('variable', 'require_verified_customer_login')->delete();
        }

        // Numbers and emails: proven or contact only. Only what an account logs in with
        // counts as proven on upgrade; any other number or email already saved stays a contact
        // until its owner verifies it, because the old code saved them unproven.
        $this->verifiedContactColumn('mobile_verified_at', 'mobile');
        $this->verifiedContactColumn('email_verified_at', 'email');

        // An emailed code now expires, so the moment it was issued has to be known.
        if (!Schema::hasColumn('users', 'email_code_sent_at')) {
            Schema::table('users', function (Blueprint $table) {
                $table->timestamp('email_code_sent_at')->nullable()->after('email_verification_code');
            });
        }

        // A cart line idle too long gives its stock back but stays in the cart.
        if (!Schema::hasColumn('carts', 'stock_held')) {
            Schema::table('carts', function (Blueprint $table) {
                $table->boolean('stock_held')->default(true)->after('qty');
            });
        }

        // What stock each order line holds, so it is committed or given back once.
        $this->orderLineStock();

        // Schema markup already stored with a < or & in it, re-encoded like new saves.
        $this->cleanStoredSchemaMarkup();

        // The Firebase service account once copied into settings leaves the database.
        $this->firebaseKeyOutOfSettings();

        // Each refund a gateway reports, once, so partial refunds add up.
        if (!Schema::hasTable('gateway_refunds')) {
            Schema::create('gateway_refunds', function (Blueprint $table) {
                $table->id();
                $table->string('gateway', 40);
                $table->string('refund_id', 191);
                $table->string('txn_id', 191)->index();
                $table->decimal('amount', 14, 2);
                $table->string('result', 40)->nullable();
                $table->timestamps();
                $table->unique(['gateway', 'refund_id']);
            });
        }

        // Wrong guesses at one-time codes, counted atomically.
        if (!Schema::hasTable('code_attempts')) {
            Schema::create('code_attempts', function (Blueprint $table) {
                $table->char('key', 40)->primary();
                $table->unsignedInteger('count')->default(0);
                $table->timestamp('expires_at')->index();
            });
        }

        // One gateway transaction is recorded once
        $this->uniqueGatewayTxn('transactions');
        $this->uniqueGatewayTxn('wallet_transactions');

        // Rider ID documents off the public disk
        $this->moveRiderDocumentsToPrivate();

        // Logins already out there follow the new 90-day limit
        if (Schema::hasTable('oauth_access_tokens')) {
            DB::table('oauth_access_tokens')->where('expires_at', '>', now()->addDays(90))->update(['expires_at' => now()->addDays(90)]);
        }

        // Settings → System Logs, System Health
        $this->syncSettingsPermissions();
    }

    public function down(): void
    {
        // Security hardening
        foreach (['transactions', 'wallet_transactions'] as $table) {
            if (Schema::hasColumn($table, 'txn_key')) {
                Schema::table($table, function (Blueprint $t) use ($table) {
                    $t->dropUnique($table . '_txn_key_unique');
                    $t->dropColumn('txn_key');
                });
            }
        }
        if (Schema::hasColumn('carts', 'stock_held')) {
            Schema::table('carts', function (Blueprint $table) {
                $table->dropColumn('stock_held');
            });
        }
        Schema::dropIfExists('code_attempts');
        Schema::dropIfExists('gateway_refunds');
        foreach (['stock_state', 'reserved_branch_id', 'reserved_qty'] as $column) {
            if (Schema::hasColumn('order_items', $column)) {
                Schema::table('order_items', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
        foreach (['mobile_verified_at', 'email_verified_at', 'email_code_sent_at'] as $column) {
            if (Schema::hasColumn('users', $column)) {
                Schema::table('users', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }

        // AI providers
        Schema::dropIfExists('ai_usage_logs');
        if (Schema::hasTable('settings')) {
            DB::table('settings')->whereIn('variable', AiSettings::KEYS)->delete();
        }

        // Category Builder
        Schema::dropIfExists('category_layout_zones');
        Schema::dropIfExists('category_layouts');

        if (Schema::hasTable('permissions')) {
            $ids = DB::table('permissions')->whereIn('name', self::PERMISSIONS)->pluck('id');
            if (Schema::hasTable('role_has_permissions')) {
                DB::table('role_has_permissions')->whereIn('permission_id', $ids)->delete();
            }
            DB::table('permissions')->whereIn('id', $ids)->delete();
        }
        if (Schema::hasTable('permission_categories')) {
            DB::table('permission_categories')->where('name', 'category_builder')->delete();
        }

        // Settings → System Logs, System Health
        if (Schema::hasTable('permissions')) {
            $ids = DB::table('permissions')->whereIn('name', self::SETTINGS_PERMISSIONS)->pluck('id');
            if (Schema::hasTable('role_has_permissions')) {
                DB::table('role_has_permissions')->whereIn('permission_id', $ids)->delete();
            }
            DB::table('permissions')->whereIn('id', $ids)->delete();
        }
    }

    private const SETTINGS_PERMISSIONS = ['manage_system_logs', 'manage_system_health'];

    private function syncSettingsPermissions(): void
    {
        if (!Schema::hasTable('permissions') || !Schema::hasTable('permission_categories') || !Schema::hasTable('roles')) {
            return;
        }
        if (!DB::table('permission_categories')->exists()) {
            return; // fresh install — the seeder owns this
        }

        $categoryId = DB::table('permission_categories')->where('name', 'settings')->value('id');
        $roleIds = DB::table('roles')->whereIn('name', ['Super Admin', 'Admin'])->pluck('id');

        foreach (self::SETTINGS_PERMISSIONS as $name) {
            $id = DB::table('permissions')->where('name', $name)->value('id')
                ?: DB::table('permissions')->insertGetId([
                    'name'        => $name,
                    'guard_name'  => 'web',
                    'category_id' => $categoryId,
                    'created_at'  => now(),
                    'updated_at'  => now(),
                ]);
            foreach ($roleIds as $roleId) {
                DB::table('role_has_permissions')->updateOrInsert(
                    ['permission_id' => $id, 'role_id' => $roleId],
                    ['permission_id' => $id, 'role_id' => $roleId]
                );
            }
        }

        try {
            app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        } catch (\Throwable $e) {
            // Not using the cached registrar: nothing to forget.
        }
    }

    private const PERMISSIONS = [
        'category_builder_list', 'category_builder_create', 'category_builder_update',
        'category_builder_delete', 'category_builder_publish',
    ];

    private function layoutsTable(): void
    {
        if (Schema::hasTable('category_layouts')) {
            return;
        }
        Schema::create('category_layouts', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->enum('status', ['draft', 'published'])->default('draft');
            $table->enum('channel', ['both', 'quick', 'ecommerce'])->default('both');
            $table->boolean('is_default')->default(0);
            $table->json('draft_json')->nullable();
            $table->json('published_json')->nullable();
            $table->boolean('is_active')->default(1);
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->index(['is_default', 'status', 'is_active'], 'category_layouts_resolution_idx');
        });
    }

    private function layoutZonesTable(): void
    {
        if (Schema::hasTable('category_layout_zones')) {
            return;
        }
        Schema::create('category_layout_zones', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('category_layout_id');
            $table->unsignedBigInteger('zone_id');

            $table->unique(['category_layout_id', 'zone_id'], 'category_layout_zones_unique');
            // The lookup a customer request makes: which layouts claim this zone.
            $table->index('zone_id', 'category_layout_zones_zone_idx');
        });
    }

    /**
     * An upgraded install already has its permission tables filled, so the new group
     * is added here. A fresh install gets it from PermissionSeeder instead.
     */
    private function syncPermissions(): void
    {
        if (!Schema::hasTable('permissions') || !Schema::hasTable('permission_categories') || !Schema::hasTable('roles')) {
            return;
        }
        if (!DB::table('permission_categories')->exists()) {
            return; // fresh install — the seeder owns this
        }

        $categoryId = DB::table('permission_categories')->where('name', 'category_builder')->value('id')
            ?: DB::table('permission_categories')->insertGetId(['name' => 'category_builder', 'guard_name' => 'web']);

        $roleIds = DB::table('roles')->whereIn('name', ['Super Admin', 'Admin'])->pluck('id');

        foreach (self::PERMISSIONS as $name) {
            $id = DB::table('permissions')->where('name', $name)->value('id')
                ?: DB::table('permissions')->insertGetId([
                    'name'        => $name,
                    'guard_name'  => 'web',
                    'category_id' => $categoryId,
                    'created_at'  => now(),
                    'updated_at'  => now(),
                ]);
            foreach ($roleIds as $rid) {
                DB::table('role_has_permissions')->updateOrInsert(
                    ['permission_id' => $id, 'role_id' => $rid],
                    ['permission_id' => $id, 'role_id' => $rid]
                );
            }
        }
    }

    /**
     * An upgraded install has its languages, so the default can be written now. On a
     * fresh install the languages table is still empty at this point; DatabaseSeeder
     * runs the same seeder after LanguageSeeder.
     */
    private function seedDefaultLayout(): void
    {
        if (!Schema::hasTable('languages') || !DB::table('languages')->exists()) {
            return;
        }
        (new CategoryLayoutSeeder())->run();
    }

    private function usageLogsTable(): void
    {
        if (Schema::hasTable('ai_usage_logs')) {
            return;
        }
        Schema::create('ai_usage_logs', function (Blueprint $table) {
            $table->id();
            $table->string('feature', 60);
            $table->string('provider', 20);
            $table->string('model', 120)->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedInteger('input_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->nullable();
            $table->unsignedInteger('duration_ms')->default(0);
            $table->boolean('ok')->default(1);
            $table->string('error', 500)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['created_at', 'feature'], 'ai_usage_logs_created_feature_idx');
        });
    }

    /**
     * Earlier uploads stored the whole service account in settings.jsonFile as well as in
     * config/firebase.json. A store that lost the file (it is no longer in git, and a git
     * deploy removes it) gets it back from that copy first; then the copy is cleared.
     */
    private function firebaseKeyOutOfSettings(): void
    {
        if (!Schema::hasTable('settings')) {
            return;
        }
        $stored = (string) DB::table('settings')->where('variable', 'jsonFile')->value('value');
        $account = json_decode($stored, true);
        if (!is_array($account) || ($account['type'] ?? '') !== 'service_account') {
            return;
        }
        $file = base_path('config/firebase.json');
        if (!is_file($file) && @file_put_contents($file, $stored) === false) {
            return; // could not restore it: keep the copy rather than lose the key
        }
        DB::table('settings')->where('variable', 'jsonFile')->update(['value' => '']);
    }

    private function cleanStoredSchemaMarkup(): void
    {
        $tables = ['products', 'product_translations', 'categories', 'category_translations', 'blogs', 'blog_translations',
            'blog_categories', 'blog_category_translations', 'seo_settings', 'seo_setting_translations'];
        foreach ($tables as $table) {
            if (!Schema::hasTable($table) || !Schema::hasColumn($table, 'schema_markup')) {
                continue;
            }
            DB::table($table)->where(fn ($q) => $q->where('schema_markup', 'like', '%<%')->orWhere('schema_markup', 'like', '%&%')
                ->orWhere('schema_markup', 'like', '%>%'))
                ->orderBy('id')->chunkById(200, function ($rows) use ($table) {
                    foreach ($rows as $row) {
                        DB::table($table)->where('id', $row->id)->update([
                            'schema_markup' => \App\Models\Concerns\CleansStoredMarkupStatic::clean($row->schema_markup),
                        ]);
                    }
                });
        }
    }

    /** NULL on lines placed before this: they keep the old rules (see App\Support\OrderStock). */
    private function orderLineStock(): void
    {
        if (!Schema::hasTable('order_items') || Schema::hasColumn('order_items', 'stock_state')) {
            return;
        }
        Schema::table('order_items', function (Blueprint $table) {
            $table->string('stock_state', 16)->nullable();
            $table->unsignedBigInteger('reserved_branch_id')->nullable();
            $table->unsignedInteger('reserved_qty')->nullable();
        });
    }

    /**
     * Adds the column, only the first time. The login identifier is marked verified: a phone
     * account's number, a verified email account's address, a Google or Apple account's email.
     * Nothing else: a contact saved under the old code was never proven.
     */
    private function verifiedContactColumn(string $column, string $contact): void
    {
        if (Schema::hasColumn('users', $column)) {
            return;
        }
        Schema::table('users', function (Blueprint $table) use ($column, $contact) {
            $table->timestamp($column)->nullable()->after($contact);
        });
        $this->markLoginIdentifiersVerified($column, $contact);
    }

    private function markLoginIdentifiersVerified(string $column, string $contact): void
    {
        DB::table('users')->whereNotNull($contact)->where($contact, '!=', '')
            ->where(function ($q) use ($contact) {
                if ($contact === 'mobile') {
                    $q->where('type', 'phone');
                } else {
                    $q->whereIn('type', ['google', 'apple'])
                        ->orWhere(fn ($q2) => $q2->where('type', 'email')->where('is_verified', 1));
                }
            })
            ->update([$column => now()]);
    }

    /**
     * Two callbacks for one payment (the gateway webhook and the app's own return call)
     * could both pass the "already recorded?" check and both settle: the same order paid
     * twice, the same recharge credited twice. txn_key holds the gateway's id and is
     * unique, so the second insert fails before any money moves.
     *
     * A store may already hold such duplicates; only the first row of each keeps the
     * key, so the index can be built without deleting history. Empty ids stay NULL.
     */
    private function uniqueGatewayTxn(string $table): void
    {
        if (!Schema::hasTable($table) || Schema::hasColumn($table, 'txn_key')) {
            return;
        }
        Schema::table($table, function (Blueprint $t) {
            $t->string('txn_key', 191)->nullable()->after('txn_id');
        });

        $firsts = DB::table($table)
            ->whereNotNull('txn_id')->where('txn_id', '!=', '')
            ->where('status', 'success') // a failed attempt may succeed later under the same id
            ->groupBy('txn_id')
            ->selectRaw('MIN(id) as id');
        DB::table($table)
            ->whereIn('id', DB::query()->fromSub($firsts, 'f')->select('id'))
            ->update(['txn_key' => DB::raw('LEFT(txn_id, 191)')]);

        Schema::table($table, function (Blueprint $t) use ($table) {
            $t->unique('txn_key', $table . '_txn_key_unique');
        });
    }

    /**
     * Driving licences and ID cards were stored under storage/app/public, reachable by
     * anyone with the URL. Move each to the private disk at the same relative path; the
     * panel now gets a signed 30 minute link instead. A file that cannot be moved is
     * left where it is and still served (by the signed route) from the public disk.
     */
    private function moveRiderDocumentsToPrivate(): void
    {
        if (!Schema::hasTable('delivery_boys')) {
            return;
        }
        $public = \Illuminate\Support\Facades\Storage::disk('public');
        $private = config('filesystems.disks.private')
            ? \Illuminate\Support\Facades\Storage::disk('private')
            : \Illuminate\Support\Facades\Storage::build([
                'driver' => 'local',
                'root' => storage_path('app/private'),
                'visibility' => 'private',
            ]);

        DB::table('delivery_boys')->select('id', 'driving_license', 'national_identity_card')
            ->orderBy('id')
            ->chunkById(200, function ($rows) use ($public, $private) {
                foreach ($rows as $row) {
                    foreach (['driving_license', 'national_identity_card'] as $field) {
                        $path = (string) ($row->{$field} ?? '');
                        if ($path === '' || str_contains($path, '..')) {
                            continue;
                        }
                        try {
                            if ($public->exists($path) && !$private->exists($path)) {
                                $private->writeStream($path, $public->readStream($path));
                            }
                            if ($private->exists($path) && $public->exists($path)) {
                                $public->delete($path);
                            }
                        } catch (\Throwable $e) {
                            \Illuminate\Support\Facades\Log::warning('1.6.0: rider document not moved', ['id' => $row->id, 'field' => $field, 'error' => $e->getMessage()]);
                        }
                    }
                }
            });
    }
};
