<?php

namespace App\Models\Concerns;

/** The schema cleaner of CleansStoredMarkup, callable without a model (migrations). */
final class CleansStoredMarkupStatic
{
    use CleansStoredMarkup;

    public static function clean($value): ?string
    {
        return self::cleanSchemaMarkup($value);
    }
}
