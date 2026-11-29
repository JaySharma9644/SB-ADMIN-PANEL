<?php

namespace App\Support;

/**
 * Download an image from a URL an admin typed (bulk import), without turning the
 * server into a proxy for files or internal services.
 *
 * - http and https only (no file://, php://, gopher://, ...)
 * - the host must resolve to public addresses only; the request is pinned to the
 *   checked address so DNS cannot switch to an internal one in between
 * - no redirects (a public URL could otherwise bounce to an internal one)
 * - capped size and time
 * - the file type is read from its bytes, not from the URL, and must be an image
 */
final class SafeRemoteImage
{
    public const MAX_BYTES = 10 * 1024 * 1024;

    private const TYPES = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/gif'  => 'gif',
        'image/webp' => 'webp',
    ];

    /** @return array{contents:string, ext:string}|null */
    public static function fetch(string $url): ?array
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');
        if (!in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));

        $ip = self::publicAddress(trim($host, '[]'));
        if ($ip === null) {
            return null;
        }

        $body = '';
        $tooBig = false;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_RESOLVE        => [$host . ':' . $port . ':' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip)],
            CURLOPT_WRITEFUNCTION  => function ($ch, $chunk) use (&$body, &$tooBig) {
                $body .= $chunk;
                if (strlen($body) > self::MAX_BYTES) {
                    $tooBig = true;
                    return 0; // abort the transfer
                }
                return strlen($chunk);
            },
        ]);
        curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($tooBig || $status !== 200 || $body === '') {
            return null;
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($body) ?: '';
        if (!isset(self::TYPES[$mime]) || @getimagesizefromstring($body) === false) {
            return null;
        }

        return ['contents' => $body, 'ext' => self::TYPES[$mime]];
    }

    /** The host's address, only when every address it resolves to is public. */
    private static function publicAddress(string $host): ?string
    {
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : array_merge(
            gethostbynamel($host) ?: [],
            array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6')
        );
        if (empty($ips)) {
            return null;
        }
        foreach ($ips as $ip) {
            if (!self::isPublicIp($ip)) {
                return null;
            }
        }
        return $ips[0];
    }

    /**
     * Public internet only. PHP's private and reserved flags miss carrier-grade NAT
     * (100.64.0.0/10, which holds a cloud metadata address) and the IPv6 forms that wrap
     * an IPv4 address (NAT64 64:ff9b::/96, 6to4, Teredo, IPv4-mapped).
     */
    public static function isPublicIp(string $ip): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }
        foreach (['100.64.0.0/10', '192.0.0.0/24', '198.18.0.0/15', '::ffff:0:0/96', '64:ff9b::/96', '64:ff9b:1::/48', '2002::/16', '2001::/32', '2001:db8::/32', '100::/64', 'fec0::/10'] as $cidr) {
            if (self::inCidr($ip, $cidr)) {
                return false;
            }
        }
        return true;
    }

    private static function inCidr(string $ip, string $cidr): bool
    {
        [$net, $bits] = explode('/', $cidr);
        $a = @inet_pton($ip);
        $b = @inet_pton($net);
        if ($a === false || $b === false || strlen($a) !== strlen($b)) {
            return false;
        }
        $bits = (int) $bits;
        $whole = intdiv($bits, 8);
        if (substr($a, 0, $whole) !== substr($b, 0, $whole)) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = chr((0xFF << (8 - $rest)) & 0xFF);
        return (substr($a, $whole, 1) & $mask) === (substr($b, $whole, 1) & $mask);
    }

    /**
     * For a server-to-server call to an admin-typed URL: the curl option that pins its
     * host to a public address it resolved to now, so DNS cannot swap it for an internal
     * one between check and call. Null when the URL is not plain http(s) on a public host.
     */
    public static function pinFor(string $url): ?array
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = trim((string) ($parts['host'] ?? ''), '[]');
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return null;
        }
        $ip = self::publicAddress($host);
        if ($ip === null) {
            return null;
        }
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));

        return [CURLOPT_RESOLVE => [$host . ':' . $port . ':' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip)]];
    }
}
