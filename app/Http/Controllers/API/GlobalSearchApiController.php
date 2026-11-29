<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\Role;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * The header search (⌘K) looking into records: orders, customers, products and riders.
 *
 * Each kind is searched only when the admin may open its list, at most LIMIT hits each,
 * and only the fields the result row shows are returned. Branch users get nothing here:
 * their panel scopes records to the branch elsewhere, and this endpoint does not.
 */
class GlobalSearchApiController extends Controller
{
    private const LIMIT = 5;

    public function index(Request $request)
    {
        $q = trim((string) $request->input('q', ''));
        $user = $request->user('api') ?? $request->user();

        $empty = ['orders' => [], 'customers' => [], 'products' => [], 'delivery_boys' => []];
        if (mb_strlen($q) < 2 || mb_strlen($q) > 100 || !$user instanceof Admin || $user->isBranchUser()) {
            return response()->json(['status' => 1, 'message' => 'ok', 'data' => $empty]);
        }

        $isSuper = (int) $user->role_id === (int) Role::$roleSuperAdmin;
        $held = (array) ($user->allPermissions ?? []);
        $may = fn (string $perm) => $isSuper || in_array($perm, $held, true);

        // LIKE wildcards in what was typed are literal.
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
        $digits = preg_replace('/\D+/', '', $q);

        return response()->json([
            'status'  => 1,
            'message' => 'ok',
            'data'    => [
                'orders'        => $may('order_list') ? $this->orders($q, $like, $digits) : [],
                'customers'     => $may('customer_list') ? $this->customers($q, $like, $digits) : [],
                'products'      => $may('product_list') ? $this->products($q, $like) : [],
                'delivery_boys' => $may('delivery_boy_list') ? $this->deliveryBoys($like, $digits) : [],
            ],
        ]);
    }

    private function orders(string $q, string $like, string $digits): array
    {
        $rows = DB::table('orders as o')
            ->leftJoin('users as u', 'u.id', '=', 'o.user_id')
            ->whereNull('o.deleted_at')
            ->where(function ($w) use ($q, $like, $digits) {
                $w->where('o.order_number', 'like', $like);
                // "1236" finds SB-ORD-01236 and order #1236.
                if ($digits !== '' && strlen($digits) <= 10) {
                    $w->orWhere('o.id', (int) $digits)
                        ->orWhere('o.order_number', 'like', '%' . $digits);
                }
                if (strlen($digits) >= 6) {
                    $w->orWhere('o.mobile', 'like', '%' . $digits . '%');
                }
                if (!ctype_digit(str_replace([' ', '-', '#'], '', $q))) {
                    $w->orWhere('u.name', 'like', $like);
                }
            })
            ->orderByDesc('o.id')
            ->limit(self::LIMIT)
            ->get(['o.id', 'o.order_number', 'o.final_total', 'o.currency', 'o.active_status', 'o.created_at', 'u.name as customer']);

        return $rows->map(fn ($r) => [
            'id'          => (int) $r->id,
            'title'       => $r->order_number ?: '#' . $r->id,
            'customer'    => $r->customer,
            'total'       => (float) $r->final_total,
            'currency'    => $r->currency,
            'status_id'   => (int) $r->active_status,
            'created_at'  => $r->created_at,
        ])->all();
    }

    private function customers(string $q, string $like, string $digits): array
    {
        $rows = DB::table('users')
            ->whereNull('deleted_at')
            ->where(function ($w) use ($like, $digits) {
                $w->where('name', 'like', $like)->orWhere('email', 'like', $like);
                if (strlen($digits) >= 4) {
                    $w->orWhere('mobile', 'like', '%' . $digits . '%');
                }
            })
            ->orderByRaw('CASE WHEN name LIKE ? THEN 0 WHEN name LIKE ? THEN 1 ELSE 2 END', [$this->prefix($q), '% ' . $this->prefix($q)])
            ->orderByDesc('id')
            ->limit(self::LIMIT)
            ->get(['id', 'name', 'email', 'country_code', 'mobile', 'profile', 'status']);

        return $rows->map(fn ($r) => [
            'id'           => (int) $r->id,
            'title'        => $r->name ?: ($r->email ?: $r->mobile),
            'email'        => $r->email,
            'mobile'       => $r->mobile,
            'country_code' => $r->country_code,
            'image'        => $this->url($r->profile, 'public'),
            'active'       => (int) $r->status === 1,
        ])->all();
    }

    private function products(string $q, string $like): array
    {
        $ids = DB::table('products as p')
            ->whereNull('p.deleted_at')
            ->where(function ($w) use ($q, $like) {
                $w->where('p.name', 'like', $like)
                    ->orWhereIn('p.id', DB::table('product_translations')->select('product_id')->where('name', 'like', $like))
                    ->orWhereIn('p.id', DB::table('product_variants')->select('product_id')->whereNull('deleted_at')->where('sku', 'like', $like));
                if (ctype_digit($q)) {
                    $w->orWhere('p.id', (int) $q);
                }
            })
            // Names starting with what was typed first, then a word starting with it.
            ->orderByRaw('CASE WHEN p.name LIKE ? THEN 0 WHEN p.name LIKE ? THEN 1 ELSE 2 END', [$this->prefix($q), '% ' . $this->prefix($q)])
            ->orderByDesc('p.id')
            ->limit(self::LIMIT)
            ->pluck('p.id');

        if ($ids->isEmpty()) {
            return [];
        }

        $rows = DB::table('products')->whereIn('id', $ids)->get(['id', 'name', 'image', 'status', 'is_draft', 'sales_channel'])->keyBy('id');
        $skus = DB::table('product_variants')->whereIn('product_id', $ids)->whereNull('deleted_at')
            ->whereNotNull('sku')->where('sku', 'like', $like)->pluck('sku', 'product_id');

        return $ids->map(function ($id) use ($rows, $skus) {
            $r = $rows[$id];

            return [
                'id'            => (int) $r->id,
                'title'         => $r->name,
                'sku'           => $skus[$id] ?? null,
                'image'         => $this->url($r->image, 'public'),
                'draft'         => (int) $r->is_draft === 1,
                'active'        => (int) $r->status === 1,
                'sales_channel' => $r->sales_channel,
            ];
        })->values()->all();
    }

    private function deliveryBoys(string $like, string $digits): array
    {
        $rows = DB::table('delivery_boys')
            ->whereNull('deleted_at')
            ->where(function ($w) use ($like, $digits) {
                $w->where('name', 'like', $like);
                if (strlen($digits) >= 4) {
                    $w->orWhere('mobile', 'like', '%' . $digits . '%');
                }
            })
            ->orderByDesc('id')
            ->limit(self::LIMIT)
            ->get(['id', 'name', 'country_code', 'mobile', 'profile', 'status']);

        return $rows->map(fn ($r) => [
            'id'           => (int) $r->id,
            'title'        => $r->name,
            'mobile'       => $r->mobile,
            'country_code' => $r->country_code,
            'image'        => $this->url($r->profile, 'public'),
            'active'       => (int) $r->status === 1,
        ])->all();
    }

    private function prefix(string $q): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
    }

    /** A stored path as a public URL; a full URL is passed through. */
    private function url(?string $path, string $disk): ?string
    {
        if (!$path) {
            return null;
        }
        if (preg_match('#^https?://#i', $path)) {
            return $path;
        }

        return Storage::disk($disk)->url(ltrim($path, '/'));
    }
}
