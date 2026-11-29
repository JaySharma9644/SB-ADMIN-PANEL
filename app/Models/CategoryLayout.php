<?php

namespace App\Models;

use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Category Builder layout: the customer app's Categories screen as a tree of Home
 * Builder sections.
 *
 * Targets a set of zones and one channel (or both). Exactly one row is the default,
 * which serves every zone and channel without a layout of its own. Like HomeLayout it
 * deliberately avoids HasTranslations, which bypasses $casts on the JSON columns;
 * translatable text lives inside the tree as {langId: text} maps.
 */
class CategoryLayout extends Model
{
    use HasFactory, LogsActivity;

    public const CHANNEL_BOTH = 'both';
    public const CHANNELS = ['both', 'quick', 'ecommerce'];

    protected $table = 'category_layouts';

    protected $guarded = [];

    protected $casts = [
        'is_default'     => 'boolean',
        'is_active'      => 'boolean',
        'draft_json'     => 'array',
        'published_json' => 'array',
        'published_at'   => 'datetime',
    ];

    public function zones()
    {
        return $this->belongsToMany(Zone::class, 'category_layout_zones', 'category_layout_id', 'zone_id');
    }

    /** The concrete channels a layout claims: 'both' stands for the two of them. */
    public static function channelsOf(string $channel): array
    {
        return $channel === self::CHANNEL_BOTH ? ['quick', 'ecommerce'] : [$channel];
    }

    /**
     * The layout a customer in this zone, on this channel, should see: the published,
     * active layout that claims the zone for the channel, else the default.
     *
     * Save-time checks keep a (zone, channel) pair on at most one layout, so the first
     * query finds one row or none; the ordering is only a tie-break should the data ever
     * be edited by hand. The id is read first and the row loaded second, the same as the
     * home resolver, so MySQL never sorts JSON columns in its sort buffer.
     */
    public static function servedFor(?int $zoneId, string $channel): ?self
    {
        if ($zoneId) {
            $id = static::query()
                ->join('category_layout_zones as clz', 'clz.category_layout_id', '=', 'category_layouts.id')
                ->where('clz.zone_id', $zoneId)
                ->where('category_layouts.is_default', 0)
                ->where('category_layouts.status', 'published')
                ->where('category_layouts.is_active', 1)
                ->whereIn('category_layouts.channel', [$channel, self::CHANNEL_BOTH])
                ->orderByDesc('category_layouts.published_at')
                ->orderByDesc('category_layouts.id')
                ->value('category_layouts.id');
            if ($id) {
                return static::find($id);
            }
        }

        $id = static::where('is_default', 1)->orderBy('id')->value('id');

        return $id ? static::find($id) : null;
    }

    public function publishDraft(): void
    {
        $this->published_json = $this->draft_json;
        $this->status = 'published';
        $this->published_at = now();
        $this->save();
    }

    public function markPublished(): void
    {
        $this->status = 'published';
        $this->published_at = now();
        $this->save();
    }
}
