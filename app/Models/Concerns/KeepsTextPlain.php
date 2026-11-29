<?php

namespace App\Models\Concerns;

/**
 * Brand names, attribute names and attribute values are plain text, shown in the panel, the
 * apps and the storefront. They were stored as sent, markup included: tags are
 * stripped at the write, on the main row and on every translation.
 */
trait KeepsTextPlain
{
    protected static function plainText($value): ?string
    {
        if ($value === null) {
            return null;
        }
        // A list or an object is not a name; (string) on an array is "Array" and a warning.
        if (!is_scalar($value)) {
            return '';
        }
        // Control characters out too: they are invisible in the panel and break exports.
        $text = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', (string) $value);

        return trim(strip_tags($text));
    }
}
