<?php

namespace App\Http\Controllers\API;

use App\Helpers\CommonHelper;
use App\Http\Controllers\Controller;
use App\Models\Attribute;
use App\Models\AttributeValue;
use App\Models\Category;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\AI\AiException;
use App\Services\AI\AiManager;
use App\Services\AI\AiProviders;
use App\Services\AI\AiSettings;
use App\Services\LanguageService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * The AI settings card (status, model list, connection test, usage) and the AI
 * helpers in the panel: variant suggestions, product autofill, marketing copy and
 * chat replies.
 *
 * Every helper only suggests. Nothing is saved except new attribute values the admin
 * accepted (addValues); the admin applies the rest.
 */
class AiApiController extends Controller
{
    /** The most variants a suggestion may produce; past this the matrix is unusable. */
    private const MAX_COMBINATIONS = 50;

    /**
     * The most values per attribute put in the variant prompt. An attribute such as
     * "Pack Size" can hold hundreds of values store-wide, which alone overflows the
     * context of smaller models (Groq's free tier, local models).
     */
    private const MAX_PROMPT_VALUES = 40;

    public function __construct(private AiManager $ai, private LanguageService $languages) {}

    // ------------------------------------------------------------------
    // Settings card
    // ------------------------------------------------------------------

    /** Whether the AI buttons should show, for every panel page. */
    public function status()
    {
        return CommonHelper::responseWithData([
            'enabled'  => AiSettings::enabled(),
            'provider' => AiSettings::provider(),
            'model'    => AiSettings::model(),
        ]);
    }

    /**
     * The AI tab of the settings page: every provider in the catalogue with its saved
     * model, masked key and whether it is ready, plus which one is active.
     */
    public function settings()
    {
        return CommonHelper::responseWithData($this->settingsPayload());
    }

    /**
     * Save one provider's key, model and base URL; `activate` also makes it the one the
     * panel uses. A provider can only be activated once it is ready.
     */
    public function saveSettings(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'provider' => 'required|string',
            'api_key'  => 'nullable|string|max:500',
            'model'    => 'nullable|string|max:150',
            'base_url' => 'nullable|url|max:300',
            'activate' => 'nullable|boolean',
        ]);
        if ($validator->fails()) {
            return CommonHelper::responseError($validator->errors()->first());
        }
        $id = (string) $request->provider;
        if (!AiProviders::exists($id)) {
            return CommonHelper::responseError('ai_provider_invalid');
        }

        if (AiProviders::get($id)['base_url_editable'] && trim((string) $request->input('base_url', '')) !== ''
            && !AiManager::baseUrlAllowed((string) $request->input('base_url'))) {
            return CommonHelper::responseError('ai_base_url_not_allowed');
        }

        // Only the fields sent are changed, so "activate" alone needs no key re-entry.
        if ($request->hasAny(['api_key', 'model', 'base_url'])) {
            $current = AiSettings::config($id);
            // A saved key stays with the address it was saved for (see providerFromRequest).
            $typedKey = trim((string) $request->input('api_key', ''));
            $keepsKey = !$request->has('api_key') || AiSettings::isMask($typedKey);
            if (AiProviders::get($id)['base_url_editable'] && $request->has('base_url') && $keepsKey && $current['api_key'] !== ''
                && rtrim(trim((string) $request->input('base_url', '')), '/') !== rtrim($current['base_url'], '/')) {
                return CommonHelper::responseError('ai_reenter_key_for_new_url');
            }
            AiSettings::saveConfig(
                $id,
                $request->has('api_key') ? (string) $request->input('api_key', '') : null,
                $request->has('model') ? (string) $request->input('model', '') : $current['model'],
                $request->has('base_url') ? (string) $request->input('base_url', '') : $current['base_url']
            );
        }

        if ($request->boolean('activate')) {
            if (!AiSettings::configured($id)) {
                return CommonHelper::responseErrorWithData('ai_provider_not_ready', $this->settingsPayload());
            }
            AiSettings::activate($id);
        }

        return CommonHelper::responseWithData($this->settingsPayload());
    }

    /** AI on or off for the whole panel. */
    public function toggle(Request $request)
    {
        $on = $request->boolean('enabled');
        if ($on && !AiSettings::configured(AiSettings::provider())) {
            return CommonHelper::responseErrorWithData('ai_provider_not_ready', $this->settingsPayload());
        }
        AiSettings::setEnabled($on);
        return CommonHelper::responseWithData($this->settingsPayload());
    }

    private function settingsPayload(): array
    {
        $active = AiSettings::provider();
        $providers = [];
        foreach (array_keys(AiProviders::ALL) as $id) {
            $meta = AiProviders::get($id);
            $cfg = AiSettings::config($id);
            $providers[] = [
                'id'                => $id,
                'name'              => $meta['name'],
                'driver'            => $meta['driver'],
                'base_url'          => $cfg['base_url'],
                'base_url_editable' => $meta['base_url_editable'],
                'key_required'      => $meta['key_required'],
                'key_url'           => $meta['key_url'],
                'api_key'           => AiSettings::mask($cfg['api_key']),
                'model'             => $cfg['model'],
                'configured'        => AiSettings::configured($id),
                'active'            => $id === $active,
            ];
        }
        return [
            'enabled'   => (string) \App\Models\Setting::get_value('ai_enabled') !== '0' && AiSettings::configured($active),
            'active'    => $active,
            'providers' => $providers,
        ];
    }

    /**
     * Models the given key can use. The key field may still hold the stored key's
     * mask (or be empty); then that provider's stored key is used, so "load models"
     * works without retyping it.
     */
    public function models(Request $request)
    {
        try {
            $provider = $this->providerFromRequest($request);
            return CommonHelper::responseWithData($provider->listModels());
        } catch (AiException $e) {
            return CommonHelper::responseError($e->getMessage());
        }
    }

    /** One tiny prompt against the given provider, key and model. */
    public function test(Request $request)
    {
        if (trim((string) $request->input('model')) === '') {
            return CommonHelper::responseError('ai_model_not_selected');
        }
        try {
            $reply = $this->providerFromRequest($request)
                ->generate('Reply with the single word OK.', ['max_tokens' => 512, 'timeout' => 30]);
            return CommonHelper::responseWithData(['reply' => mb_substr(trim($reply->text), 0, 60), 'model' => $reply->model]);
        } catch (AiException $e) {
            return CommonHelper::responseError($e->getMessage());
        }
    }

    /** Calls per feature over the last 30 days. */
    public function usage()
    {
        try {
            $rows = DB::table('ai_usage_logs')
                ->where('created_at', '>=', now()->subDays(30))
                ->groupBy('feature')
                ->select(
                    'feature',
                    DB::raw('COUNT(*) as calls'),
                    DB::raw('SUM(CASE WHEN ok = 1 THEN 0 ELSE 1 END) as failed'),
                    DB::raw('COALESCE(SUM(input_tokens), 0) as input_tokens'),
                    DB::raw('COALESCE(SUM(output_tokens), 0) as output_tokens')
                )
                ->orderByDesc('calls')
                ->get();
        } catch (\Throwable $e) {
            $rows = collect();
        }
        return CommonHelper::responseWithData($rows);
    }

    private function providerFromRequest(Request $request)
    {
        $id = (string) $request->input('provider', AiSettings::provider());
        if (!AiProviders::exists($id)) {
            throw new AiException('ai_provider_invalid');
        }
        $stored = AiSettings::config($id);
        $key = trim((string) $request->input('api_key', ''));
        if ($key === '' || AiSettings::isMask($key)) {
            $key = $stored['api_key'];
        }
        if ($key === '' && AiProviders::get($id)['key_required']) {
            throw new AiException('ai_api_key_not_configured');
        }
        $base = trim((string) $request->input('base_url', '')) ?: $stored['base_url'];
        // The stored key only ever goes to the address it was saved for; a new address
        // needs the key typed again, so the key cannot be sent somewhere else.
        if (AiProviders::get($id)['base_url_editable'] && $key !== '' && $key === $stored['api_key']
            && rtrim($base, '/') !== rtrim($stored['base_url'], '/')) {
            throw new AiException('ai_reenter_key_for_new_url');
        }
        return AiManager::makeProvider($id, $key, trim((string) $request->input('model', '')), $base);
    }

    /** An AI field as plain text; a list becomes comma-joined (or line-joined) text. */
    private function textOf($value, string $glue = ', '): string
    {
        if (is_array($value)) {
            $value = implode($glue, array_filter(array_map(fn ($v) => is_scalar($v) ? trim((string) $v) : '', $value)));
        }
        return is_scalar($value) ? trim((string) $value) : '';
    }

    // ------------------------------------------------------------------
    // Products
    // ------------------------------------------------------------------

    /**
     * Which of the category's attribute values a product should come in, read from
     * its name, the category's own attributes, and how products already listed in
     * that category are split into variants. Also the category's specification fields
     * that hold for every variant, which the panel puts into the variants it creates.
     */
    public function productVariants(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'product_name' => 'required|string|max:255',
            'category_id'  => 'required|integer|exists:categories,id',
        ]);
        if ($validator->fails()) {
            return CommonHelper::responseError($validator->errors()->first());
        }

        $category = Category::find((int) $request->category_id);
        $attributes = $category->effectiveAttributes();

        $name = trim($request->product_name);
        $usage = $this->valueUsage($category);

        // Every value is known for checking the answer; only the likely ones are sent.
        $catalogue = [];
        $valueIndex = [];
        foreach ($attributes as $attr) {
            foreach ($attr->values as $v) {
                $valueIndex[$attr->id][$v->id] = (string) $v->value;
            }
            $catalogue[] = [
                'attribute_id' => $attr->id,
                'name'         => (string) $attr->name,
                // "id:label" keeps the list compact.
                'values'       => array_map(
                    fn ($id) => $id . ':' . $valueIndex[$attr->id][$id],
                    $this->likelyValueIds($valueIndex[$attr->id] ?? [], $usage, $name)
                ),
            ];
        }

        [$specFields, $fieldIndex] = $this->specFields($category);

        $prompt = "You set up product variants for an online store. Write text values in " . $this->languageName() . ".\n\n"
            . "Product name: \"{$name}\"\n"
            . "Category: \"" . $category->name . "\"\n\n"
            . "Attributes this category uses, with existing values as \"id:label\" (the most used ones; a value missing here may still exist, so put it in new_values and it is matched):\n"
            . json_encode($catalogue, JSON_UNESCAPED_UNICODE) . "\n\n"
            . "How similar products in this store are split into variants:\n"
            . json_encode($this->variantExamples($category), JSON_UNESCAPED_UNICODE) . "\n\n"
            . ($specFields ? "Specification fields for this category:\n" . json_encode($specFields, JSON_UNESCAPED_UNICODE) . "\n\n" : '')
            . "Rules:\n"
            . "1. Pick only values this product is really sold in. Use the product name first (a size or pack named in it means that one value), then what is typical for this kind of product.\n"
            . "2. Prefer existing value ids. Put a value in new_values only when no existing value means the same thing; write it in the same style as the existing values (same units, same casing).\n"
            . "3. Leave out attributes that do not apply to this product.\n"
            . "4. Suggest a new attribute only when the product clearly varies in a way none of the listed attributes covers.\n"
            . "5. Keep it realistic: at most " . self::MAX_COMBINATIONS . " combinations in total.\n"
            . "6. specs: only fields that are the same for every variant and that you are confident about. dropdown = one of its options exactly; checkbox = a list of its options; boolean = 1 or 0; number = a number; date = YYYY-MM-DD. Never invent certifications or exact nutrition values.\n"
            . "7. reason: one short sentence for the admin.\n"
            . "8. Return ONLY this JSON:\n"
            . '{"attributes":[{"attribute_id":0,"value_ids":[0],"new_values":[""]}],"new_attributes":[{"name":"","values":[""]}],"specs":[{"field_id":0,"value":""}],"reason":""}';

        try {
            // An explicit reply size: some services otherwise reserve the model's whole
            // window for the answer and reject the request as too long.
            $out = $this->ai->json($prompt, 'product_variants', ['max_tokens' => 2000]);
        } catch (AiException $e) {
            return CommonHelper::responseError($e->getMessage());
        }

        // Trust nothing: ids must exist on this category, new values must really be new.
        $suggested = [];
        foreach ((array) ($out['attributes'] ?? []) as $row) {
            $attrId = (int) ($row['attribute_id'] ?? 0);
            if (!isset($valueIndex[$attrId]) && !$attributes->contains('id', $attrId)) {
                continue;
            }
            $known = $valueIndex[$attrId] ?? [];
            $ids = array_values(array_unique(array_filter(
                array_map('intval', (array) ($row['value_ids'] ?? [])),
                fn ($id) => isset($known[$id])
            )));
            $new = [];
            foreach ((array) ($row['new_values'] ?? []) as $label) {
                $label = trim((string) $label);
                if ($label === '' || mb_strlen($label) > 100) {
                    continue;
                }
                $existingId = $this->matchValue($known, $label);
                if ($existingId) {
                    $ids[] = $existingId; // the model "invented" a value that exists
                } elseif (!in_array(mb_strtolower($label), array_map('mb_strtolower', $new), true)) {
                    $new[] = $label;
                }
            }
            $ids = array_values(array_unique($ids));
            if ($ids || $new) {
                $suggested[] = ['attribute_id' => $attrId, 'value_ids' => $ids, 'new_values' => $new];
            }
        }

        $newAttributes = [];
        foreach ((array) ($out['new_attributes'] ?? []) as $row) {
            $name = trim((string) ($row['name'] ?? ''));
            $values = array_values(array_unique(array_filter(array_map(fn ($v) => trim((string) $v), (array) ($row['values'] ?? [])))));
            if ($name === '' || !$values || mb_strlen($name) > 100) {
                continue;
            }
            // An attribute of that name that the category does not use yet is reused, not duplicated.
            $existing = Attribute::whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first();
            $newAttributes[] = ['name' => $name, 'existing_attribute_id' => $existing?->id, 'values' => array_slice($values, 0, 20)];
        }

        $combinations = 1;
        foreach ($suggested as $s) {
            $combinations *= max(1, count($s['value_ids']) + count($s['new_values']));
        }
        foreach ($newAttributes as $a) {
            $combinations *= max(1, count($a['values']));
        }

        return CommonHelper::responseWithData([
            'attributes'     => $suggested,
            'new_attributes' => $newAttributes,
            'combinations'   => $combinations,
            'too_many'       => $combinations > self::MAX_COMBINATIONS,
            'specs'          => $this->cleanSpecs((array) ($out['specs'] ?? []), $fieldIndex),
            'reason'         => mb_substr(trim((string) ($out['reason'] ?? '')), 0, 300),
        ]);
    }

    /**
     * Create the new values (and attributes) the admin accepted from a variant
     * suggestion, attach them to the category, and return their ids.
     */
    public function addValues(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'category_id'               => 'nullable|integer|exists:categories,id',
            'attributes'                => 'array',
            'attributes.*.attribute_id' => 'required|integer|exists:attributes,id',
            'attributes.*.values'       => 'array',
            'new_attributes'            => 'array',
            'new_attributes.*.name'     => 'required|string|max:100',
            'new_attributes.*.values'   => 'array',
        ]);
        if ($validator->fails()) {
            return CommonHelper::responseError($validator->errors()->first());
        }

        $langId = (int) ($this->languages->getDefaultLanguage()?->id ?? 0);
        // No category while a new category is still being set up: then the form selects
        // the attributes itself and they are linked when the category is saved.
        $category = $request->filled('category_id') ? Category::find((int) $request->category_id) : null;

        $result = DB::transaction(function () use ($request, $langId, $category) {
            $out = [];

            foreach ((array) $request->input('attributes', []) as $row) {
                $attr = Attribute::find((int) $row['attribute_id']);
                $out[] = ['attribute_id' => $attr->id, 'value_ids' => $this->ensureValues($attr, (array) ($row['values'] ?? []), $langId)];
                $category?->categoryAttributes()->syncWithoutDetaching([$attr->id => ['is_overridden_off' => 0]]);
            }

            foreach ((array) $request->input('new_attributes', []) as $row) {
                $name = trim((string) $row['name']);
                $attr = Attribute::whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first();
                if (!$attr) {
                    $slug = $base = Str::slug($name) ?: 'attribute';
                    for ($i = 2; Attribute::where('slug', $slug)->exists(); $i++) {
                        $slug = $base . '-' . $i;
                    }
                    $attr = Attribute::create(['name' => $name, 'slug' => $slug, 'status' => 1]);
                    if ($langId) {
                        $attr->saveTranslation($langId, ['name' => $name]);
                    }
                }
                $category?->categoryAttributes()->syncWithoutDetaching([$attr->id => ['is_overridden_off' => 0]]);
                $out[] = ['attribute_id' => $attr->id, 'value_ids' => $this->ensureValues($attr, (array) ($row['values'] ?? []), $langId)];
            }

            return $out;
        });

        return CommonHelper::responseWithData($result);
    }

    /**
     * Step 2 of the product form from the name: short and long description, tags,
     * manufacturer, country of origin and brand. Specifications belong to variants, so
     * they come with the variant suggestion instead.
     *
     * Brand in two steps: the model picks from a shortlist of the store's brands, and
     * also names the product's real brand from what it knows (a "Taaza Milk" is Amul
     * even when the name never says so). That name is then looked up across every
     * brand in the store. The store's own brand list is the only source of an id.
     */
    public function productAutofill(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'product_name' => 'required|string|max:255',
            'category_id'  => 'required|integer|exists:categories,id',
        ]);
        if ($validator->fails()) {
            return CommonHelper::responseError($validator->errors()->first());
        }

        $category = Category::find((int) $request->category_id);
        $name = trim($request->product_name);

        $brands = $this->candidateBrands($category, $name);

        $prompt = "You fill in product details for an online store. Write in " . $this->languageName() . ".\n\n"
            . "Product name: \"{$name}\"\n"
            . "Category: \"{$category->name}\"\n\n"
            . "Brands in the store (pick one only if the product is clearly that brand, else 0):\n"
            . json_encode($brands, JSON_UNESCAPED_UNICODE) . "\n\n"
            . "Rules:\n"
            . "1. short_description: plain text under 160 characters.\n"
            . "2. description: valid HTML (<p>, <ul>, <li>, <strong>), 80 to 300 words, no <h1>, no styles or links.\n"
            . "3. tags: 4 to 8 short search tags, comma separated.\n"
            . "4. brand_id: the id from the list above when the product is clearly that brand, else 0.\n"
            . "5. brand_name: the product's real brand as you know it from the product name, even if it is not in the list (for example a product line belongs to its parent brand); empty string if you do not know.\n"
            . "6. manufacturer (the company that makes it) and made_in (a country name): from what you know about this product, only when you are confident, else empty string.\n"
            . "7. Never invent facts such as certifications, awards or exact nutrition values.\n"
            . "8. Return ONLY this JSON:\n"
            . '{"short_description":"","description":"","tags":"","manufacturer":"","made_in":"","brand_id":0,"brand_name":""}';

        try {
            $out = $this->ai->json($prompt, 'product_autofill');
        } catch (AiException $e) {
            return CommonHelper::responseError($e->getMessage());
        }

        $brandId = (int) ($out['brand_id'] ?? 0);
        if (!in_array($brandId, array_column($brands, 'id'), true)) {
            $brandId = 0;
        }
        $brandName = mb_substr(trim((string) ($out['brand_name'] ?? '')), 0, 100);
        if (!$brandId && $brandName !== '') {
            $brandId = $this->findBrandByName($brandName);
        }

        $short = trim(strip_tags((string) ($out['short_description'] ?? '')));
        if (mb_strlen($short) > 160) {
            $short = mb_substr($short, 0, 157) . '...';
        }

        return CommonHelper::responseWithData([
            'short_description' => $short,
            'description'       => $this->textOf($out['description'] ?? '', "\n"),
            // Models often answer tags as a list though the prompt asks for text.
            'tags'              => mb_substr($this->textOf($out['tags'] ?? ''), 0, 500),
            'manufacturer'      => mb_substr($this->textOf($out['manufacturer'] ?? ''), 0, 191),
            'made_in'           => mb_substr($this->textOf($out['made_in'] ?? ''), 0, 191),
            'brand_id'          => $brandId,
            // The brand the AI recognised; when brand_id is 0 the store does not have it.
            'brand_name'        => $brandName,
        ]);
    }

    /**
     * Products to recommend with this one.
     *
     * cross_sell: what customers actually bought in the same orders (order history),
     * topped up with bestsellers from other categories when the history is thin; the
     * AI keeps the ones that go together and drops substitutes and odd pairs.
     * upsell: dearer products in the same category; the AI keeps real step-ups.
     * Only products the store sells are ever returned; the admin adds them.
     */
    public function productRecommendations(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'product_id' => 'required|integer|exists:products,id',
            'type'       => 'required|in:cross_sell,upsell',
        ]);
        if ($validator->fails()) {
            return CommonHelper::responseError($validator->errors()->first());
        }

        $product = DB::table('products')->where('id', (int) $request->product_id)->first(['id', 'name', 'category_id']);
        $categoryName = (string) DB::table('categories')->where('id', $product->category_id)->value('name');
        $cards = app(ProductApisController::class);
        $own = $cards->recommendationCards([$product->id])[$product->id] ?? ['price' => 0];

        $sellable = fn () => DB::table('products as p')->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->where('p.status', 1)->where('p.is_draft', 0)->whereNull('p.deleted_at')->where('p.id', '!=', $product->id);

        $candidates = [];
        if ($request->type === 'cross_sell') {
            // Orders that contained this product (not unpaid, cancelled or returned ones).
            $orderIds = DB::table('order_items as oi')->join('product_variants as pv', 'pv.id', '=', 'oi.product_variant_id')
                ->where('pv.product_id', $product->id)->whereNotIn('oi.active_status', [1, 7, 8])
                ->distinct()->orderByDesc('oi.order_id')->limit(2000)->pluck('oi.order_id');

            $together = $orderIds->isEmpty() ? collect() : DB::table('order_items as oi')
                ->join('product_variants as pv', 'pv.id', '=', 'oi.product_variant_id')
                ->whereIn('oi.order_id', $orderIds)->where('pv.product_id', '!=', $product->id)
                ->whereNotIn('oi.active_status', [1, 7, 8])
                ->groupBy('pv.product_id')
                ->select('pv.product_id', DB::raw('COUNT(DISTINCT oi.order_id) as orders'))
                ->orderByDesc('orders')->limit(40)->pluck('orders', 'pv.product_id');

            $rows = $sellable()->whereIn('p.id', $together->keys())->get(['p.id', 'p.name', 'c.name as category']);
            foreach ($rows as $r) {
                $candidates[$r->id] = ['id' => $r->id, 'name' => $r->name, 'category' => $r->category, 'bought_together_in_orders' => (int) $together[$r->id]];
            }

            // Thin history: add other categories' bestsellers for the AI to consider.
            if (count($candidates) < 15) {
                $best = DB::table('order_items as oi')->join('product_variants as pv', 'pv.id', '=', 'oi.product_variant_id')
                    ->whereNotIn('oi.active_status', [1, 7, 8])->groupBy('pv.product_id')
                    ->select('pv.product_id', DB::raw('COUNT(*) as c'))->orderByDesc('c')->limit(300)->pluck('pv.product_id');
                $rows = $sellable()->whereIn('p.id', $best)->where('p.category_id', '!=', $product->category_id)
                    ->whereNotIn('p.id', array_keys($candidates))->limit(60 - count($candidates))->get(['p.id', 'p.name', 'c.name as category']);
                foreach ($rows as $r) {
                    $candidates[$r->id] = ['id' => $r->id, 'name' => $r->name, 'category' => $r->category, 'bought_together_in_orders' => 0];
                }
            }
        } else {
            $ids = $sellable()->where('p.category_id', $product->category_id)->orderByDesc('p.id')->limit(150)->pluck('p.id')->all();
            foreach ($cards->recommendationCards($ids) as $id => $card) {
                if ((float) $card['price'] > (float) $own['price']) {
                    $candidates[$id] = ['id' => $id, 'name' => $card['name'], 'price' => (float) $card['price']];
                }
            }
            $candidates = array_slice($candidates, 0, 40, true);
        }

        if (!$candidates) {
            return CommonHelper::responseWithData(['products' => [], 'reason' => __('ai_no_recommendation_candidates')]);
        }

        $prompt = $request->type === 'cross_sell'
            ? "Pick products to show as \"frequently bought together\" with \"{$product->name}\" (category: {$categoryName}) in an online store.\n"
                . "Candidates from this store, with how many orders also contained them:\n" . json_encode(array_values($candidates), JSON_UNESCAPED_UNICODE) . "\n\n"
                . "Rules: pick up to 8 that a shopper buying this product is likely to add (accessories, things used together, a typical basket partner). "
                . "Prefer ones bought together more often. Leave out substitutes (another version of the same thing) and pairs that make no sense together. "
                . "Write reason as one short sentence in " . $this->languageName() . ".\n"
            : "Pick upsell products for \"{$product->name}\" (price {$own['price']}) in an online store: better, bigger or premium alternatives a shopper might choose instead.\n"
                . "Candidates from the same category, all priced higher:\n" . json_encode(array_values($candidates), JSON_UNESCAPED_UNICODE) . "\n\n"
                . "Rules: pick up to 6 that are the same kind of product but a real step up (bigger pack, better model, premium brand). Leave out unrelated products and anything far too expensive to be a natural step up. "
                . "Write reason as one short sentence in " . $this->languageName() . ".\n";
        $prompt .= 'Return ONLY this JSON: {"product_ids":[0],"reason":""}';

        try {
            $out = $this->ai->json($prompt, 'product_recommendations', ['max_tokens' => 1200]);
        } catch (AiException $e) {
            return CommonHelper::responseError($e->getMessage());
        }

        $picked = array_values(array_unique(array_filter(
            array_map('intval', (array) ($out['product_ids'] ?? [])),
            fn ($id) => isset($candidates[$id])
        )));
        $byId = $cards->recommendationCards($picked);

        return CommonHelper::responseWithData([
            'products' => array_values(array_filter(array_map(fn ($id) => $byId[$id] ?? null, $picked))),
            'reason'   => mb_substr(trim((string) ($out['reason'] ?? '')), 0, 300),
        ]);
    }

    // ------------------------------------------------------------------
    // Categories
    // ------------------------------------------------------------------

    /**
     * What a category should ask for when products are added to it: which of the
     * store's attributes to use (existing ones first), any attribute the store lacks,
     * and specification sections with their fields.
     */
    public function categorySetup(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'name'      => 'required|string|max:191',
            'parent_id' => 'nullable|integer',
        ]);
        if ($validator->fails()) {
            return CommonHelper::responseError($validator->errors()->first());
        }

        $name = trim($request->name);
        $parent = $request->filled('parent_id') ? Category::find((int) $request->parent_id) : null;
        $path = $parent ? collect($parent->ancestorChain())->push($parent)->pluck('name')->push($name)->implode(' > ') : $name;
        $inherited = $parent ? $parent->effectiveAttributes()->pluck('name', 'id')->all() : [];

        // The store's attributes with a few sample values, most used first, kept short.
        $usage = DB::table('product_variant_attribute_values')->groupBy('attribute_id')
            ->select('attribute_id', DB::raw('COUNT(*) as c'))->pluck('c', 'attribute_id')->all();
        $attrs = Attribute::with('values:id,attribute_id,value')->where('status', 1)->get(['id', 'name'])
            ->sortByDesc(fn ($a) => $usage[$a->id] ?? 0)->take(150);
        $catalogue = $attrs->map(fn ($a) => $a->id . ':' . $a->name
            . ($a->values->count() ? ' (' . $a->values->take(6)->pluck('value')->implode(', ') . ')' : ''))->values()->all();

        $prompt = "You set up a product category for an online store. Write names in " . $this->languageName() . ".\n\n"
            . "Category: \"{$path}\"\n"
            . ($inherited ? "Already inherited from the parent category (do not repeat): " . implode(', ', $inherited) . "\n" : '')
            . "\nAttributes the store already has, as \"id:name (sample values)\". Attributes are what a product is sold in different versions of (size, colour, pack size, storage):\n"
            . json_encode($catalogue, JSON_UNESCAPED_UNICODE) . "\n\n"
            . "Rules:\n"
            . "1. attribute_ids: existing attributes products in this category usually vary by. Prefer these over new ones.\n"
            . "2. new_attributes: only a variation the store has no attribute for, with 3 to 10 typical values.\n"
            . "3. sections: 1 to 3 specification groups shown on the product page (for example \"Product Details\", \"Nutrition\"), each with 2 to 8 fields. A field is the same for every version of the product (fabric, ingredients, warranty), never something listed in attributes.\n"
            . "4. field type: text, textarea, number, dropdown, checkbox, boolean or date. dropdown and checkbox need options (3 to 10).\n"
            . "5. Keep it to what most products in this category really need.\n"
            . "6. Return ONLY this JSON:\n"
            . '{"attribute_ids":[0],"new_attributes":[{"name":"","values":[""]}],"sections":[{"name":"","fields":[{"label":"","type":"text","options":[]}]}]}';

        try {
            $out = $this->ai->json($prompt, 'category_setup', ['max_tokens' => 2500]);
        } catch (AiException $e) {
            return CommonHelper::responseError($e->getMessage());
        }

        $known = $attrs->pluck('name', 'id')->all() + Attribute::whereIn('id', array_map('intval', (array) ($out['attribute_ids'] ?? [])))->pluck('name', 'id')->all();
        $ids = array_values(array_unique(array_filter(
            array_map('intval', (array) ($out['attribute_ids'] ?? [])),
            fn ($id) => isset($known[$id]) && !isset($inherited[$id])
        )));

        $newAttributes = [];
        foreach ((array) ($out['new_attributes'] ?? []) as $row) {
            $attrName = trim((string) ($row['name'] ?? ''));
            $values = array_values(array_unique(array_filter(array_map(fn ($v) => trim((string) $v), (array) ($row['values'] ?? [])))));
            if ($attrName === '' || mb_strlen($attrName) > 100 || !$values) {
                continue;
            }
            // A "new" attribute the store already has by that name is the existing one.
            $existing = Attribute::whereRaw('LOWER(name) = ?', [mb_strtolower($attrName)])->value('id');
            if ($existing) {
                if (!isset($inherited[$existing]) && !in_array($existing, $ids, true)) {
                    $ids[] = (int) $existing;
                    $known[$existing] = $attrName;
                }
                continue;
            }
            $newAttributes[] = ['name' => $attrName, 'values' => array_slice($values, 0, 15)];
        }

        $types = ['text', 'textarea', 'number', 'dropdown', 'checkbox', 'boolean', 'date'];
        $sections = [];
        foreach (array_slice((array) ($out['sections'] ?? []), 0, 4) as $sec) {
            $secName = trim((string) ($sec['name'] ?? ''));
            $fields = [];
            foreach (array_slice((array) ($sec['fields'] ?? []), 0, 10) as $f) {
                $label = trim((string) ($f['label'] ?? ''));
                $type = in_array($f['type'] ?? '', $types, true) ? $f['type'] : 'text';
                $options = array_values(array_unique(array_filter(array_map(fn ($o) => trim((string) $o), (array) ($f['options'] ?? [])))));
                if (in_array($type, ['dropdown', 'checkbox'], true) && count($options) < 2) {
                    $type = 'text'; // a list with nothing to pick from is a text field
                    $options = [];
                }
                if ($label !== '' && mb_strlen($label) <= 120) {
                    $fields[] = ['label' => $label, 'type' => $type, 'options' => in_array($type, ['dropdown', 'checkbox'], true) ? array_slice($options, 0, 15) : []];
                }
            }
            if ($secName !== '' && $fields) {
                $sections[] = ['name' => mb_substr($secName, 0, 120), 'fields' => $fields];
            }
        }

        return CommonHelper::responseWithData([
            'attributes'     => array_map(fn ($id) => ['id' => $id, 'name' => (string) $known[$id]], $ids),
            'new_attributes' => $newAttributes,
            'sections'       => $sections,
        ]);
    }

    // ------------------------------------------------------------------
    // Marketing copy
    // ------------------------------------------------------------------

    /**
     * Copy for a push notification, a promo code, or a message template.
     * kind: push | promo | template. Templates keep their {placeholders}.
     */
    public function copy(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'kind'    => 'required|in:push,promo,template',
            'brief'   => 'nullable|string|max:1000',
            'tone'    => 'nullable|in:friendly,professional,urgent,festive,playful',
            'context' => 'nullable|array',
        ]);
        if ($validator->fails()) {
            return CommonHelper::responseError($validator->errors()->first());
        }

        $brief = trim((string) $request->input('brief', ''));
        $current = ''; // the template kind fills it
        $tone = $request->input('tone', 'friendly');
        $context = (array) $request->input('context', []);
        $lang = $this->languageName();
        $store = trim((string) \App\Models\Setting::get_value('app_name'));

        switch ($request->kind) {
            case 'push':
                if ($brief === '') {
                    return CommonHelper::responseError('ai_brief_required');
                }
                $prompt = "Write 3 different push notifications for the shopping app" . ($store !== '' ? " \"{$store}\"" : '') . ". Language: {$lang}. Tone: {$tone}.\n"
                    . "What it is about: \"{$brief}\"\n"
                    . "Rules: title at most 45 characters, message at most 150 characters, plain text, at most one emoji per notification, no made-up numbers or dates beyond the brief.\n"
                    . 'Return ONLY this JSON: {"options":[{"title":"","message":""}]}';
                $feature = 'copy_push';
                break;

            case 'promo':
                $prompt = "Write a title and a short description for a promo code in a shopping app. Language: {$lang}. Tone: {$tone}.\n"
                    . "Promo details: " . json_encode($context, JSON_UNESCAPED_UNICODE) . "\n"
                    . ($brief !== '' ? "Extra notes: \"{$brief}\"\n" : '')
                    . "Rules: title at most 60 characters; description at most 250 characters, plain text, states the offer and its main condition (minimum order, dates) exactly as given. Never change a number.\n"
                    . 'Return ONLY this JSON: {"options":[{"title":"","description":""}]} with 3 options.';
                $feature = 'copy_promo';
                break;

            default: // template
                $channel = in_array($context['channel'] ?? '', ['email', 'sms', 'push'], true) ? $context['channel'] : 'email';
                $placeholders = array_values(array_filter(array_map('strval', (array) ($context['placeholders'] ?? []))));
                $current = trim((string) ($context['current'] ?? ''));
                $prompt = "Rewrite this {$channel} message template for a shopping app. Language: {$lang}. Tone: {$tone}.\n"
                    . "Template purpose: \"" . trim((string) ($context['name'] ?? '')) . "\"\n"
                    . ($current !== '' ? "Current text:\n\"\"\"\n{$current}\n\"\"\"\n" : '')
                    . ($brief !== '' ? "Notes: \"{$brief}\"\n" : '')
                    . "Placeholders you may use, copied exactly with their braces: " . json_encode($placeholders) . ". Keep every placeholder the current text uses.\n"
                    . ($channel === 'email'
                        ? "The body is simple HTML (<p>, <strong>, <br>, <ul>, <li>), no styles, no links you invent.\n"
                        : "Plain text. " . ($channel === 'sms' ? 'At most 300 characters.' : 'At most 150 characters.') . "\n")
                    . 'Return ONLY this JSON: {"subject":"","body":""}. subject is the email subject, or the notification title (at most 45 characters) for push; empty for sms.';
                $feature = 'copy_template';
        }

        try {
            $out = $this->ai->json($prompt, $feature, ['temperature' => 0.8]);
        } catch (AiException $e) {
            return CommonHelper::responseError($e->getMessage());
        }

        if ($request->kind === 'template') {
            // Some models answer in the options shape the other kinds use.
            if (!isset($out['body']) && isset($out['options'][0]) && is_array($out['options'][0])) {
                $out = $out['options'][0];
            }
            // Placeholders the current text used and the new one dropped: the panel warns.
            preg_match_all('/\{\{?\s*[\w.]+\s*\}?\}|\[[\w .]+\]|#\w+#/', $current, $m);
            $missing = [];
            foreach (array_unique($m[0]) as $ph) {
                if (!str_contains((string) ($out['body'] ?? '') . (string) ($out['subject'] ?? ''), $ph)) {
                    $missing[] = $ph;
                }
            }
            return CommonHelper::responseWithData([
                'subject'              => trim((string) ($out['subject'] ?? '')),
                'body'                 => trim((string) ($out['body'] ?? '')),
                'missing_placeholders' => $missing,
            ]);
        }

        $options = array_values(array_filter((array) ($out['options'] ?? []), 'is_array'));
        return CommonHelper::responseWithData(['options' => array_slice($options, 0, 3)]);
    }

    // ------------------------------------------------------------------
    // Chat
    // ------------------------------------------------------------------

    /**
     * AI help in a support chat, by mode:
     *  - reply:   a draft of the store's next message;
     *  - improve: the admin's own typed text, made clear and polite (same meaning);
     *  - summary: a short summary and the open points, for an admin picking it up.
     * Drafts go into the admin's input box; nothing is sent.
     */
    public function chatSuggest(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'conversation_id' => 'required|integer|exists:conversations,id',
            'mode'            => 'nullable|in:reply,improve,summary',
            'text'            => 'required_if:mode,improve|nullable|string|max:2000',
        ]);
        if ($validator->fails()) {
            return CommonHelper::responseError($validator->errors()->first());
        }

        $conversation = Conversation::find((int) $request->conversation_id);
        if (!in_array($conversation->type, [Conversation::TYPE_ADMIN_CUSTOMER, Conversation::TYPE_ADMIN_DELIVERY_BOY, Conversation::TYPE_ORDER_ADMIN], true)) {
            return CommonHelper::responseError('ai_chat_not_supported');
        }

        $mode = $request->input('mode', 'reply');
        $messages = Message::where('conversation_id', $conversation->id)
            ->whereNotNull('message')->where('message', '!=', '')
            ->orderByDesc('id')->limit($mode === 'summary' ? 80 : 20)
            ->get(['sender_type', 'message'])->reverse();

        // Improving the admin's own text needs no history; the other two do.
        if ($messages->isEmpty() && $mode !== 'improve') {
            return CommonHelper::responseError('ai_chat_no_messages');
        }

        $other = $conversation->type === Conversation::TYPE_ADMIN_DELIVERY_BOY ? 'delivery partner' : 'customer';
        $transcript = $messages->map(fn ($m) => ($m->sender_type === Message::SENDER_ADMIN ? 'Store' : ucfirst($other)) . ': ' . mb_substr(preg_replace('/\s+/', ' ', (string) $m->message), 0, 500))->implode("\n");

        $orderContext = $this->orderContext($conversation);
        $lang = $this->languageName();

        if ($mode === 'summary') {
            $prompt = "Summarize this support chat between a store and a {$other} for another admin, in {$lang}.\n"
                . ($orderContext ? "Order: {$orderContext}\n" : '')
                . "Chat:\n{$transcript}\n\n"
                . 'Return ONLY this JSON: {"summary":"2-4 sentences","open_points":["what is still unresolved"]}';
        } elseif ($mode === 'improve') {
            $text = trim((string) $request->input('text'));
            $prompt = "A store's support agent wrote this message to a {$other}. Improve it before it is sent.\n"
                . ($transcript !== '' ? "Recent chat, for context only:\n{$transcript}\n\n" : '')
                . "Message:\n\"\"\"\n{$text}\n\"\"\"\n\n"
                . "Rules: keep the same meaning, facts, numbers and language; fix spelling and grammar; make it clear, polite and friendly; keep it about as short; add nothing the agent did not say (no new promises, offers or dates).\n"
                . 'Return ONLY this JSON: {"reply":""}';
        } else {
            $prompt = "You help a store's support team reply to a {$other}. Draft the store's next message.\n"
                . ($orderContext ? "Order: {$orderContext}\n" : '')
                . "Chat so far:\n{$transcript}\n\n"
                . "Rules: reply in the language the {$other} writes in (fall back to {$lang}); polite, short (1 to 3 sentences); never promise refunds, discounts, delivery times or anything the chat and order do not support; if something must be checked, say the team will check.\n"
                . 'Return ONLY this JSON: {"reply":""}';
        }

        try {
            $out = $this->ai->json($prompt, ['summary' => 'chat_summary', 'improve' => 'chat_improve'][$mode] ?? 'chat_reply');
        } catch (AiException $e) {
            return CommonHelper::responseError($e->getMessage());
        }

        return CommonHelper::responseWithData($mode === 'summary'
            ? ['summary' => trim((string) ($out['summary'] ?? '')), 'open_points' => array_values(array_filter(array_map('strval', (array) ($out['open_points'] ?? []))))]
            : ['reply' => trim((string) ($out['reply'] ?? ''))]);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /** The admin's default language name, for "write in …". */
    private function languageName(): string
    {
        $lang = $this->languages->getDefaultLanguage();
        if (!$lang) {
            return 'English';
        }
        $name = DB::table('supported_languages')->where('id', $lang->supported_language_id)->value('name');
        return trim((string) ($name ?: $lang->display_name ?: 'English'));
    }

    /**
     * Up to 12 products in this category (or its parent's other children) and the
     * variants they are listed in, e.g. {"name":"Amul Milk","variants":["Size: 500 ml","Size: 1 L"]}.
     */
    private function variantExamples(Category $category): array
    {
        $categoryIds = [$category->id];
        if ($category->parent_id) {
            $categoryIds = array_merge($categoryIds, Category::where('parent_id', $category->parent_id)->pluck('id')->all());
        }

        $products = DB::table('products')
            ->whereIn('category_id', $categoryIds)
            ->whereNull('deleted_at')
            ->orderByRaw('category_id = ? DESC', [$category->id])
            ->orderByDesc('id')
            ->limit(40)
            ->pluck('name', 'id');
        if ($products->isEmpty()) {
            return [];
        }

        $rows = DB::table('product_variants as pv')
            ->join('product_variant_attribute_values as pvav', 'pvav.product_variant_id', '=', 'pv.id')
            ->join('attributes as a', 'a.id', '=', 'pvav.attribute_id')
            ->join('attribute_values as av', 'av.id', '=', 'pvav.attribute_value_id')
            ->whereIn('pv.product_id', $products->keys())
            ->whereNull('pv.deleted_at')
            ->orderBy('pv.id')
            ->get(['pv.product_id', 'pv.id as variant_id', 'a.name as attr', 'av.value']);

        $byProduct = [];
        foreach ($rows as $r) {
            $byProduct[$r->product_id][$r->variant_id][] = $r->attr . ': ' . $r->value;
        }

        $examples = [];
        foreach ($byProduct as $pid => $variants) {
            $examples[] = [
                'name'     => (string) $products[$pid],
                'variants' => array_slice(array_map(fn ($parts) => implode(', ', $parts), array_values($variants)), 0, 8),
            ];
            if (count($examples) >= 12) {
                break;
            }
        }
        return $examples;
    }

    /**
     * How many products in this category (and its siblings) use each attribute value,
     * by value id. Tells the model what this store actually sells.
     */
    private function valueUsage(Category $category): array
    {
        $categoryIds = [$category->id];
        if ($category->parent_id) {
            $categoryIds = array_merge($categoryIds, Category::where('parent_id', $category->parent_id)->pluck('id')->all());
        }
        return DB::table('product_variant_attribute_values as pvav')
            ->join('product_variants as pv', 'pv.id', '=', 'pvav.product_variant_id')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->whereIn('p.category_id', $categoryIds)
            ->whereNull('pv.deleted_at')
            ->groupBy('pvav.attribute_value_id')
            ->select('pvav.attribute_value_id', DB::raw('COUNT(DISTINCT pv.product_id) as c'))
            ->pluck('c', 'attribute_value_id')
            ->map(fn ($c) => (int) $c)->all();
    }

    /**
     * Up to MAX_PROMPT_VALUES value ids: the ones named in the product name first, then
     * the ones most used in this category, then the rest in their stored order.
     */
    private function likelyValueIds(array $values, array $usage, string $productName): array
    {
        if (count($values) <= self::MAX_PROMPT_VALUES) {
            return array_keys($values);
        }
        $norm = fn ($s) => mb_strtolower(preg_replace('/\s+/', '', (string) $s));
        $haystack = $norm($productName);

        $scored = [];
        $order = 0;
        foreach ($values as $id => $label) {
            $needle = $norm($label);
            $inName = $needle !== '' && mb_strlen($needle) >= 2 && str_contains($haystack, $needle);
            $scored[] = [$id, ($inName ? 1_000_000 : 0) + ($usage[$id] ?? 0) * 1000 - $order++];
        }
        usort($scored, fn ($a, $b) => $b[1] <=> $a[1]);

        return array_map(fn ($row) => $row[0], array_slice($scored, 0, self::MAX_PROMPT_VALUES));
    }

    /** Case- and space-insensitive match of a label against existing values. */
    private function matchValue(array $known, string $label): ?int
    {
        $norm = fn ($s) => mb_strtolower(preg_replace('/\s+/', '', (string) $s));
        $target = $norm($label);
        foreach ($known as $id => $value) {
            if ($norm($value) === $target) {
                return (int) $id;
            }
        }
        return null;
    }

    /** Value ids for these labels on the attribute, creating the missing ones. */
    private function ensureValues(Attribute $attr, array $labels, int $langId): array
    {
        $known = AttributeValue::where('attribute_id', $attr->id)->pluck('value', 'id')->all();
        $ids = [];
        foreach ($labels as $label) {
            // The attribute editor keeps values as one comma-separated list, so a comma
            // inside a value would split it in two there: "Kurta, Bottom" -> "Kurta / Bottom".
            $label = trim(preg_replace('/\s*[,،、，]\s*/u', ' / ', (string) $label));
            if ($label === '' || mb_strlen($label) > 100) {
                continue;
            }
            $id = $this->matchValue($known, $label);
            if (!$id) {
                $value = AttributeValue::create(['attribute_id' => $attr->id, 'value' => $label]);
                if ($langId) {
                    $value->saveTranslation($langId, ['value' => $label]);
                }
                $id = $value->id;
                $known[$id] = $label;
            }
            $ids[] = $id;
        }
        return array_values(array_unique($ids));
    }

    /**
     * Brands the model may choose from: any brand whose name appears in the product
     * name, plus the brands most used in this category. Keeps the prompt small on a
     * store with thousands of brands.
     */
    private function candidateBrands(Category $category, string $productName): array
    {
        $inName = DB::table('brands')->where('status', 1)
            ->whereRaw('? LIKE CONCAT("%", name, "%")', [$productName])
            ->limit(10)->get(['id', 'name']);

        $popular = DB::table('products as p')
            ->join('brands as b', 'b.id', '=', 'p.brand_id')
            ->where('p.category_id', $category->id)->where('b.status', 1)
            ->groupBy('b.id', 'b.name')
            ->orderByRaw('COUNT(*) DESC')
            ->limit(40)->get(['b.id', 'b.name']);

        return $inName->concat($popular)->unique('id')->map(fn ($b) => ['id' => (int) $b->id, 'name' => (string) $b->name])->values()->all();
    }

    /**
     * The category's specification fields as the prompt lists them, and the same
     * fields by id for checking the answer.
     */
    private function specFields(Category $category): array
    {
        $fields = [];
        $index = [];
        foreach ($category->effectiveCustomSections() as $section) {
            foreach ($section->fields ?? [] as $f) {
                $row = ['field_id' => $f->id, 'label' => (string) $f->field_label, 'type' => $f->field_type];
                if (in_array($f->field_type, ['dropdown', 'checkbox'], true)) {
                    $row['options'] = array_values((array) $f->options);
                }
                $fields[] = $row;
                $index[$f->id] = $f;
            }
        }
        return [$fields, $index];
    }

    /** Only answers for real fields, each in the shape its field accepts. */
    private function cleanSpecs(array $rows, array $fieldIndex): array
    {
        $specs = [];
        foreach ($rows as $row) {
            $f = $fieldIndex[(int) ($row['field_id'] ?? 0)] ?? null;
            if (!$f) {
                continue;
            }
            $value = $this->cleanSpecValue($f, $row['value'] ?? null);
            if ($value !== null) {
                $specs[] = ['field_id' => $f->id, 'field_type' => $f->field_type, 'label' => (string) $f->field_label, 'value' => $value];
            }
        }
        return $specs;
    }

    /**
     * An active brand of the store by name, in any language, ignoring case, accents,
     * spaces and punctuation ("Haldiram's" = "Haldirams", "Nestle" = "Nestlé"). A name that only starts the other
     * ("Amul" / "Amul Dairy") counts too when the shorter part has 4+ characters, so a
     * short word cannot match half the catalogue.
     */
    private function findBrandByName(string $name): int
    {
        $norm = function ($s) {
            $s = mb_strtolower((string) $s);
            // Accents too: "Nestle" finds "Nestlé" (intl is optional on hosts).
            if (class_exists(\Normalizer::class)) {
                $s = preg_replace('/\p{Mn}+/u', '', \Normalizer::normalize($s, \Normalizer::FORM_D));
            }
            return preg_replace('/[^\p{L}\p{N}]+/u', '', $s);
        };
        $target = $norm($name);
        if ($target === '') {
            return 0;
        }

        $candidates = DB::table('brands')->where('status', 1)->pluck('name', 'id')
            ->map(fn ($n) => [$n])->all();
        foreach (DB::table('brand_translations as t')->join('brands as b', 'b.id', '=', 't.brand_id')
            ->where('b.status', 1)->whereNotNull('t.name')->get(['t.brand_id', 't.name']) as $t) {
            $candidates[$t->brand_id][] = $t->name;
        }

        $partial = 0;
        foreach ($candidates as $id => $names) {
            foreach ($names as $n) {
                $candidate = $norm($n);
                if ($candidate === '') {
                    continue;
                }
                if ($candidate === $target) {
                    return (int) $id;
                }
                $shorter = mb_strlen($candidate) < mb_strlen($target) ? $candidate : $target;
                $longer = $shorter === $candidate ? $target : $candidate;
                if (!$partial && mb_strlen($shorter) >= 4 && str_starts_with($longer, $shorter)) {
                    $partial = (int) $id;
                }
            }
        }
        return $partial;
    }

    /** A spec value in the shape its field accepts, or null to skip it. */
    private function cleanSpecValue($field, $value)
    {
        $options = array_values((array) $field->options);
        switch ($field->field_type) {
            case 'dropdown':
                foreach ($options as $o) {
                    if (mb_strtolower((string) $o) === mb_strtolower(trim((string) $value))) {
                        return (string) $o;
                    }
                }
                return null;
            case 'checkbox':
                $picked = [];
                foreach ((array) $value as $v) {
                    foreach ($options as $o) {
                        if (mb_strtolower((string) $o) === mb_strtolower(trim((string) $v))) {
                            $picked[] = (string) $o;
                        }
                    }
                }
                return $picked ? array_values(array_unique($picked)) : null;
            case 'boolean':
                return in_array((string) $value, ['1', 'true', 'yes'], true) ? '1' : (in_array((string) $value, ['0', 'false', 'no'], true) ? '0' : null);
            case 'number':
                return is_numeric($value) ? $value + 0 : null;
            case 'date':
                return preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $value) ? (string) $value : null;
            default:
                $text = trim(strip_tags((string) $value));
                return $text !== '' ? mb_substr($text, 0, $field->field_type === 'textarea' ? 2000 : 255) : null;
        }
    }
    
    /** One line about the chat's order, for order-scoped conversations. */
    private function orderContext(Conversation $conversation): ?string
    {
        if (!$conversation->order_id) {
            return null;
        }
        $order = DB::table('orders')->where('id', $conversation->order_id)
            ->first(['id', 'order_number', 'active_status', 'final_total', 'currency_code', 'payment_method', 'created_at']);
        if (!$order) {
            return null;
        }
        $items = DB::table('order_items')->where('order_id', $order->id)->limit(10)
            ->get(['product_name', 'quantity', 'active_status'])
            ->map(fn ($i) => $i->quantity . ' x ' . $i->product_name . ' (' . $i->active_status . ')')->implode('; ');

        return '#' . ($order->order_number ?: $order->id) . ', status ' . $order->active_status
            . ', total ' . $order->final_total . ' ' . $order->currency_code
            . ', paid by ' . $order->payment_method . ', placed ' . $order->created_at
            . ($items !== '' ? ', items: ' . $items : '');
    }
}
