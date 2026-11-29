<?php

namespace App\Services\AI;

/** One provider answer, plus what it cost when the provider says. */
final class AiResult
{
    public function __construct(
        public readonly string $text,
        public readonly string $model,
        public readonly ?int $inputTokens = null,
        public readonly ?int $outputTokens = null,
    ) {}
}
