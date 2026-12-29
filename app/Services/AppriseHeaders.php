<?php

namespace App\Services;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/** Authentication headers only: routing, framing and JSON belong to the client. */
final class AppriseHeaders
{
    public const MAX_ROWS = 8;

    private const RESERVED = [
        'accept', 'accept-encoding', 'connection', 'cookie', 'cookie2', 'expect',
        'forwarded', 'host', 'http2-settings', 'keep-alive', 'max-forwards', 'origin',
        'proxy', 'referer', 'set-cookie', 'te', 'trailer', 'transfer-encoding',
        'upgrade', 'user-agent', 'via',
        'x-forwarded', 'x-http-method', 'x-http-method-override', 'x-method-override', 'x-real-ip',
        'x-rewrite-url',
    ];

    /** A missing setting is opt-out. Corruption or a different target must fail closed. */
    public static function forUrl(#[\SensitiveParameter] string $url, #[\SensitiveParameter] string $stored): ?array
    {
        if ($stored === '') {
            return [];
        }

        try {
            $data = json_decode(Crypt::decryptString($stored), true);
        } catch (DecryptException) {
            return null;
        }
        if (($data['url'] ?? null) !== $url || ! is_array($data['rows'] ?? null)) {
            return null;
        }

        return self::parse($data['rows'], $url) ?: null;
    }

    /** @return array<string, string>|null Null means reject the entire set. */
    public static function parse(#[\SensitiveParameter] array $rows, #[\SensitiveParameter] string $url): ?array
    {
        if (! array_is_list($rows) || count($rows) > self::MAX_ROWS) {
            return null;
        }

        $headers = [];
        $seen = [];
        $bytes = 0;
        foreach ($rows as $row) {
            if (! is_array($row) || ! array_is_list($row) || count($row) !== 2) {
                return null;
            }
            [$name, $value] = $row;
            if ($name === '' && $value === '') {
                continue;
            }
            if (! is_string($name) || ! preg_match('/\A[A-Za-z][A-Za-z0-9-]{0,127}\z/', $name)
                || ! is_string($value) || ! preg_match('/\A[\x20-\x7e]{1,2048}\z/', $value) || trim($value) === '') {
                return null;
            }

            $key = strtolower($name);
            $bytes += strlen($name) + strlen($value);
            if ($bytes > 8192 || isset($seen[$key]) || in_array($key, self::RESERVED, true)
                || ($key === 'authorization' && parse_url($url, PHP_URL_USER) !== null)
                || preg_match('/^(content|proxy|sec|x-forwarded|x-original|x-accel)-/', $key)) {
                return null;
            }
            $seen[$key] = true;
            $headers[$name] = trim($value);
        }

        return $headers;
    }
}
