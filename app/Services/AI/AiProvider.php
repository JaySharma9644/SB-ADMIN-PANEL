<?php

namespace App\Services\AI;

/**
 * One AI vendor. Kept to what every vendor can do: answer a prompt and list the
 * models a key may use. Anything vendor-specific stays inside its class.
 */
interface AiProvider
{
    /**
     * @param array{json?:bool, max_tokens?:int, temperature?:float, system?:string, timeout?:int} $opts
     *
     * @throws AiException
     */
    public function generate(string $prompt, array $opts = []): AiResult;

    /**
     * Models this key can generate text with, best first where the vendor says.
     *
     * @return array<int, array{id:string, name:string}>
     *
     * @throws AiException
     */
    public function listModels(): array;
}
