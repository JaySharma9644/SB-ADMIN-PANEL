<?php

namespace App\Services\AI;

use RuntimeException;

/**
 * Any AI failure the admin should read: not configured, provider refused, network,
 * unreadable answer. The message is a lang key or the provider's own words, so the
 * controller can hand it to CommonHelper::responseError() as is.
 *
 * Never put server-side detail in it (a transport error, a host, a path, a stack): it is
 * shown to the panel user. Log that and throw a lang key instead.
 */
class AiException extends RuntimeException
{
}
