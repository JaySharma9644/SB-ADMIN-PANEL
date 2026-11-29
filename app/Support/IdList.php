<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * One reading of "a list of ids" for the permission guards and the handlers behind them.
 * The guards flattened nested arrays and checked the ids inside, while handlers
 * cast each element with intval(), which turns ['5'] into 1: a request passed the guard on
 * one item and acted on another. A nested element now makes the whole list invalid, for
 * both, and plain elements are cast the same way on both sides.
 */
final class IdList
{
    /**
     * Ids from one id, a flat array of ids, or "1,2,3", each cast as intval() casts it, with
     * 0 and below dropped. Null when an element is not a scalar (a nested array): that is the
     * shape the guards and handlers used to read two ways.
     */
    public static function parse($value): ?array
    {
        if ($value === null || $value === '' || $value === []) {
            return [];
        }
        if (!is_array($value) && !is_scalar($value)) {
            return null;
        }
        $parts = is_array($value) ? $value : explode(',', (string) $value);
        $out = [];
        foreach ($parts as $part) {
            if (!is_scalar($part) && $part !== null) {
                return null;
            }
            $id = (int) (is_string($part) ? trim($part) : $part);
            if ($id > 0) {
                $out[] = $id;
            }
        }

        return array_values(array_unique($out));
    }

    /** Ids from several request fields together; null when any of them is invalid. */
    public static function fromRequest(Request $request, array $fields): ?array
    {
        $out = [];
        foreach ($fields as $field) {
            $ids = self::parse($request->input($field));
            if ($ids === null) {
                return null;
            }
            $out = array_merge($out, $ids);
        }

        return array_values(array_unique($out));
    }
}
