<?php

namespace App\Support;

use App\Models\Setting;

/**
 * Links that open a device in the installed RustDesk client.
 *
 * The ID goes in the path. `rustdesk://<id>` puts it in the host part, which
 * the client lowercases, so a mixed-case custom ID came out "ID not found"
 * (issue #105). The client registers its app name, lowercased, as the scheme,
 * so a renamed rdgen build needs its own: Settings -> Server sets it.
 */
class ClientLink
{
    public const SETTING = 'client_url_scheme';

    public const DEFAULT = 'rustdesk';

    public static function to(?string $id): string
    {
        return self::scheme().'://connection/new/'.self::encode((string) $id);
    }

    /**
     * The client reads the path as it arrives, without decoding it, so "@",
     * ":" and "/" stay as they are: "id@public", "id@host:21116", "id/r"
     * (issue #214). A "?key=" part is a real query, which the client does
     * decode and then puts back on the ID.
     */
    private static function encode(string $id): string
    {
        [$path, $query] = array_pad(explode('?', $id, 2), 2, '');
        $path = str_replace(['%40', '%3A', '%2F'], ['@', ':', '/'], rawurlencode($path));
        if ($query === '') {
            return $path;
        }

        $pairs = array_map(function (string $pair): string {
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, null);

            return rawurlencode($name).($value === null ? '' : '='.rawurlencode($value));
        }, explode('&', $query));

        return $path.'?'.implode('&', $pairs);
    }

    public static function scheme(): string
    {
        // Device lists build a link per row; read the setting once.
        return once(fn () => self::normalize(
            (string) Setting::get(self::SETTING, (string) config('cortendesk.client_url_scheme'))
        ) ?: self::DEFAULT);
    }

    /** "Level1-Tech-Support://" -> "level1-tech-support"; '' when it can't be a scheme. */
    public static function normalize(string $value): string
    {
        $scheme = strtolower(trim(explode(':', trim($value), 2)[0]));

        return preg_match('/^[a-z][a-z0-9+.-]*$/', $scheme) === 1 ? $scheme : '';
    }
}
