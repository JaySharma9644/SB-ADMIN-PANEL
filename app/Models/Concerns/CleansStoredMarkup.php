<?php

namespace App\Models\Concerns;

use App\Support\SafeHtml;

/**
 * One cleaner at the write, for every path that saves these fields: the product, category,
 * blog and SEO forms, their translations and the bulk import. Each path used
 * to clean its own copy, or none.
 *
 * - description: rich text, through the HTML allow-list.
 * - schema_markup: JSON-LD, printed inside a <script> tag. Re-encoded so no string in it can
 *   close that tag; anything that is not JSON is dropped.
 */
trait CleansStoredMarkup
{
    public function setDescriptionAttribute($value): void
    {
        $this->attributes['description'] = $value === null ? null : SafeHtml::clean((string) $value);
    }

    public function setSchemaMarkupAttribute($value): void
    {
        $this->attributes['schema_markup'] = self::cleanSchemaMarkup($value);
    }

    public static function cleanSchemaMarkup($value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_array($value)) {
            $decoded = $value;
        } else {
            $text = trim((string) $value);
            if ($text === '') {
                return '';
            }
            $decoded = json_decode($text, true);
            // Pasted with its <script type="application/ld+json"> wrapper: keep what is inside.
            if (!is_array($decoded) && preg_match('#^<script[^>]*>(.*)</script>$#is', $text, $m)) {
                $decoded = json_decode(trim($m[1]), true);
            }
            if (!is_array($decoded)) {
                return '';
            }
        }

        return (string) json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    }
}
