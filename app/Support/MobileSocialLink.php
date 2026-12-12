<?php

namespace App\Support;

final class MobileSocialLink
{
    private const HOSTS = [
        'facebook' => ['www.facebook.com', 'facebook.com', 'm.facebook.com', 'fb.com', 'fb.watch'],
        'instagram' => ['www.instagram.com', 'instagram.com'],
        'youtube' => ['www.youtube.com', 'youtube.com', 'm.youtube.com', 'youtu.be'],
        'tiktok' => ['www.tiktok.com', 'tiktok.com', 'm.tiktok.com', 'vm.tiktok.com', 'vt.tiktok.com'],
        'app_store' => ['apps.apple.com'],
        'google_play' => ['play.google.com'],
    ];

    public static function channels(): array
    {
        return array_keys(self::HOSTS);
    }

    /** Resolve a portal entry to the HTTPS destination opened by the passenger app. */
    public static function resolve(string $channel, string $input): ?string
    {
        if ($channel === 'app_store' && preg_match('/\A(?:id)?([1-9][0-9]*)\z/', $input, $id)) {
            return 'https://apps.apple.com/app/id' . $id[1] . '?action=write-review';
        }
        if ($channel === 'google_play' && self::packageId($input)) {
            return 'https://play.google.com/store/apps/details?id=' . $input;
        }
        if (!in_array($channel, ['app_store', 'google_play'], true)
            && preg_match('/\A@?([\p{L}\p{N}._-]{1,100})\z/u', $input, $handle)
            && preg_match('/[\p{L}\p{N}]/u', $handle[1])) {
            $prefix = in_array($channel, ['youtube', 'tiktok'], true) ? '@' : '';
            return 'https://' . self::HOSTS[$channel][0] . '/' . $prefix . rawurlencode($handle[1]);
        }

        $url = strpos($input, '://') === false ? 'https://' . $input : $input;
        if (strpos($url, '\\') !== false || !filter_var($url, FILTER_VALIDATE_URL)) {
            return null;
        }
        $parts = parse_url($url);
        if (!$parts || !in_array(strtolower($parts['scheme'] ?? ''), ['https', 'http'], true)
            || !in_array(strtolower($parts['host'] ?? ''), self::HOSTS[$channel], true)
            || isset($parts['user']) || isset($parts['port']) || trim($parts['path'] ?? '', '/') === '') {
            return null;
        }
        if ($channel === 'app_store') {
            return preg_match('~/app/(?:[^/]+/)?id[1-9][0-9]*/?$~', $parts['path'])
                ? 'https://apps.apple.com' . $parts['path'] . '?action=write-review' : null;
        }
        if ($channel === 'google_play') {
            parse_str($parts['query'] ?? '', $query);
            return $parts['path'] === '/store/apps/details' && self::packageId($query['id'] ?? null)
                ? 'https://play.google.com/store/apps/details?id=' . $query['id'] : null;
        }
        return 'https' . substr($url, strpos($url, ':'));
    }

    private static function packageId($value): bool
    {
        return is_string($value) && preg_match('/\A[a-zA-Z][a-zA-Z0-9_]*(?:\.[a-zA-Z][a-zA-Z0-9_]*)+\z/', $value);
    }
}
