<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One AI call: which feature, which model, how long, whether it worked. */
class AiUsageLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'feature', 'provider', 'model', 'user_id', 'input_tokens', 'output_tokens',
        'duration_ms', 'ok', 'error',
    ];

    protected $casts = [
        'ok' => 'boolean',
    ];
}
