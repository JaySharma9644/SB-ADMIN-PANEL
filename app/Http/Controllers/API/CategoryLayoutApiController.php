<?php

namespace App\Http\Controllers\API;

use App\Helpers\CommonHelper;
use App\Http\Controllers\Controller;
use App\Models\CategoryLayout;
use App\Models\Zone;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Category Builder: the customer app's Categories screen, built from Home Builder
 * sections.
 *
 * A layout claims a set of zones for one channel or both, and a (zone, channel) pair
 * belongs to at most one layout. The single default layout claims nothing: it serves
 * whatever no other layout claims, so it is never deleted, never switched off and
 * never narrowed to a channel or zone.
 *
 * Admin-panel only. Branch users never reach these routes — EnsureBranchScope's
 * allow-list is default-deny — because a layout spanning several zones cannot be
 * owned by a branch that serves one.
 */
class CategoryLayoutApiController extends Controller
{
    public function getLayouts()
    {
        $layouts = CategoryLayout::with('zones:id,name,sales_channel')
            ->select(['id', 'name', 'status', 'channel', 'is_default', 'is_active', 'published_at', 'created_at', 'updated_at'])
            ->orderByDesc('is_default')
            ->orderByDesc('id')
            ->get();

        return CommonHelper::responseWithData($layouts);
    }

    public function edit($id)
    {
        $layout = CategoryLayout::with('zones:id,name,sales_channel')->find($id);
        if (!$layout) {
            return CommonHelper::responseError('category_layout_not_found');
        }

        $data = $layout->toArray();
        $data['zone_ids'] = $layout->zones->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

        return CommonHelper::responseWithData($data);
    }

    public function save(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'id'             => 'nullable|integer',
            'name'           => 'required|string|max:191',
            'channel'        => 'nullable|in:' . implode(',', CategoryLayout::CHANNELS),
            'zone_ids'       => 'nullable|array',
            'zone_ids.*'     => 'integer|exists:zones,id',
            'is_active'      => 'nullable|boolean',
            'draft_json'     => 'nullable|array',
            'published_json' => 'nullable|array',
        ]);
        if ($validator->fails()) {
            return CommonHelper::responseError($validator->errors()->first());
        }

        $existing = $request->filled('id') ? CategoryLayout::find($request->id) : null;
        if ($request->filled('id') && !$existing) {
            return CommonHelper::responseError('category_layout_not_found');
        }

        $isDefault = $existing?->is_default ?? false;

        // The default serves every zone and channel and must always be live, so none of
        // those three can be changed on it, whatever the request says.
        $channel = $isDefault
            ? CategoryLayout::CHANNEL_BOTH
            : ($request->input('channel') ?: ($existing?->channel ?? CategoryLayout::CHANNEL_BOTH));
        $zoneIds = $isDefault
            ? []
            : ($request->has('zone_ids')
                ? array_values(array_unique(array_map('intval', (array) $request->input('zone_ids'))))
                : ($existing ? $existing->zones()->pluck('zones.id')->map(fn ($id) => (int) $id)->all() : []));

        if (!$isDefault) {
            $problem = $this->zoneProblem($zoneIds, $channel, $existing?->id);
            if ($problem) {
                return CommonHelper::responseError($problem);
            }
        }

        return DB::transaction(function () use ($request, $existing, $isDefault, $channel, $zoneIds) {
            $layout = $existing ?: new CategoryLayout();

            $layout->name = $request->input('name');
            $layout->channel = $channel;
            if ($request->has('is_active')) {
                $layout->is_active = $isDefault ? 1 : (int) $request->boolean('is_active');
            }
            foreach (['draft_json', 'published_json'] as $field) {
                if ($request->has($field)) {
                    $layout->{$field} = HomeLayoutApiController::normalizeImagePaths($request->input($field));
                }
            }

            if (!$layout->exists) {
                $layout->status = 'draft';
                $layout->is_default = 0;
                $layout->is_active = 1;
            }

            $layout->save();
            $layout->zones()->sync($zoneIds);

            return CommonHelper::responseSuccessWithData('category_layout_saved_successfully', $this->shaped($layout));
        });
    }

    /**
     * Why these zones cannot go on this layout, or null when they can.
     *
     * A zone has to serve the channel the layout is for, and a (zone, channel) pair may
     * only be claimed once. 'both' claims the pair for each channel, so it clashes with
     * a quick-only and an ecommerce-only layout alike.
     */
    private function zoneProblem(array $zoneIds, string $channel, ?int $selfId): ?string
    {
        if (!$zoneIds) {
            return null; // a draft may be saved before its zones are chosen; publish checks
        }

        $zones = Zone::whereIn('id', $zoneIds)->get(['id', 'name', 'sales_channel']);

        if ($channel !== CategoryLayout::CHANNEL_BOTH) {
            $wrong = $zones->filter(fn ($z) => !$z->servesChannel($channel));
            if ($wrong->isNotEmpty()) {
                return __('zones_do_not_serve_channel', ['zones' => $this->zoneNames($wrong)]);
            }
        }

        $channels = CategoryLayout::channelsOf($channel);

        $clashes = DB::table('category_layout_zones as clz')
            ->join('category_layouts as cl', 'cl.id', '=', 'clz.category_layout_id')
            ->whereIn('clz.zone_id', $zoneIds)
            ->where('cl.is_default', 0)
            ->when($selfId, fn ($q) => $q->where('cl.id', '!=', $selfId))
            ->whereIn('cl.channel', array_merge($channels, [CategoryLayout::CHANNEL_BOTH]))
            ->get(['clz.zone_id', 'cl.name']);

        if ($clashes->isEmpty()) {
            return null;
        }

        $taken = $zones->whereIn('id', $clashes->pluck('zone_id')->map(fn ($id) => (int) $id)->all());

        return __('zones_already_have_category_layout', [
            'zones'  => $this->zoneNames($taken),
            'layout' => $clashes->pluck('name')->unique()->implode(', '),
        ]);
    }

    private function zoneNames($zones): string
    {
        return $zones->map(fn ($z) => $z->getRawOriginal('name') ?: ('#' . $z->id))->implode(', ');
    }

    public function publish(Request $request)
    {
        $layout = $request->filled('id') ? CategoryLayout::find($request->id) : null;
        if (!$layout) {
            return CommonHelper::responseError('category_layout_not_found');
        }

        // Published with no zones, a layout would be live and still reach nobody.
        if (!$layout->is_default && !$layout->zones()->exists()) {
            return CommonHelper::responseError('select_at_least_one_zone_to_publish');
        }

        if ($request->input('from') === 'published') {
            $layout->markPublished();
        } else {
            $layout->publishDraft();
        }

        return CommonHelper::responseSuccessWithData('category_layout_published_successfully', $this->shaped($layout->fresh()));
    }

    /**
     * Copies a layout as a new draft with NO zones: the source's zones are already
     * claimed, so carrying them over would make the copy unsaveable. The admin picks
     * the copy's zones in the editor.
     */
    public function clone(Request $request)
    {
        $source = $request->filled('id') ? CategoryLayout::find($request->id) : null;
        if (!$source) {
            return CommonHelper::responseError('category_layout_not_found');
        }

        $copy = $source->replicate(['published_at']);
        $copy->name           = $request->filled('name') ? $request->input('name') : $source->name . ' (copy)';
        $copy->is_default     = 0;
        $copy->status         = 'draft';
        $copy->published_at   = null;
        $copy->draft_json     = $source->published_json ?: $source->draft_json;
        $copy->published_json = null;
        $copy->is_active      = 1;
        $copy->save();

        return CommonHelper::responseWithData([
            'id'      => $copy->id,
            'message' => __('category_layout_cloned_successfully'),
        ]);
    }

    public function toggleActive(Request $request)
    {
        $layout = $request->filled('id') ? CategoryLayout::find($request->id) : null;
        if (!$layout) {
            return CommonHelper::responseError('category_layout_not_found');
        }
        if ($layout->status !== 'published') {
            return CommonHelper::responseError('only_published_layout_can_be_activated');
        }
        $active = $request->boolean('is_active');
        if (!$active && $layout->is_default) {
            return CommonHelper::responseError('default_category_layout_cannot_be_deactivated');
        }
        $layout->is_active = (int) $active;
        $layout->save();

        return CommonHelper::responseSuccessWithData('category_layout_status_updated', $this->shaped($layout));
    }

    public function delete(Request $request)
    {
        $layout = $request->filled('id') ? CategoryLayout::find($request->id) : null;
        if (!$layout) {
            return CommonHelper::responseSuccess('category_layout_deleted_successfully');
        }
        if ($layout->is_default) {
            return CommonHelper::responseError('default_category_layout_cannot_be_deleted');
        }

        DB::transaction(function () use ($layout) {
            $layout->zones()->detach();
            $layout->delete();
        });

        return CommonHelper::responseSuccess('category_layout_deleted_successfully');
    }

    /** Category layout images live in their own folder, apart from home layouts and pages. */
    public function uploadImage(Request $request)
    {
        return (new HomeLayoutApiController())->uploadImage($request, 'category_builder');
    }

    private function shaped(CategoryLayout $layout): array
    {
        $layout->load('zones:id,name,sales_channel');
        $data = $layout->toArray();
        $data['zone_ids'] = $layout->zones->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
        return $data;
    }
}
