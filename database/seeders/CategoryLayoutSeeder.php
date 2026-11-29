<?php

namespace Database\Seeders;

use App\Models\CategoryLayout;
use App\Models\Language;
use App\Services\LanguageService;

/**
 * Seeds the one default Category Builder layout, so the Categories screen shows
 * something before any layout is built.
 *
 * Its one section is dynamic. The default ships to every install, and a section
 * that named a category id would point at nothing on most of them, so it lists
 * "all top-level categories". The resolver then drops every category with no
 * products in the customer's zone and channel, same as the categories API.
 *
 * Idempotent: does nothing once a default exists. Run by DatabaseSeeder on a fresh
 * install and by the 1.6.0 category-layouts migration on an upgrade.
 */
class CategoryLayoutSeeder extends HomeLayoutSeeder
{
    public function run(): void
    {
        if (CategoryLayout::where('is_default', 1)->exists()) {
            return;
        }

        $langId = (string) ((new LanguageService())->getDefaultLanguage()?->id
            ?: (Language::where('system_type', 4)->value('id') ?: 1));

        // One section: every top-level category as a list. The resolver drops the
        // ones with no products in the customer's zone and channel.
        $sections = [
            $this->section('category_section', [
                'category_source' => 'all',
                'variant'         => 'with_title',
                'section_title'   => [$langId => 'All Categories'],
            ], 'list'),
        ];

        $tree = [
            'sections'             => $sections,
            'background_theme'     => 'color',
            'background_color'     => '#FFFFFF',
            'background_image_url' => ['app' => '', 'web' => '', 'tablet' => ''],
            'text_color'           => '#111111',
        ];

        CategoryLayout::create([
            'name'           => 'Default Category Layout',
            'status'         => 'published',
            'channel'        => CategoryLayout::CHANNEL_BOTH,
            'is_default'     => 1,
            'draft_json'     => $tree,
            'published_json' => $tree,
            'is_active'      => 1,
            'published_at'   => now(),
        ]);
    }
}
