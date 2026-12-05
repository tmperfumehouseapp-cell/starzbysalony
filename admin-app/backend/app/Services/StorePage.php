<?php
/**
 * StorePage (owner, 1 Dec 2026): the "Visit our store" page (/pages/store), set in Admin > Online Store > Store page.
 *   - 1 video at the top (mp4 / webm / mov, kept as it is), 5 photos with a short caption (made into WebP)
 *   - the map location (what Google Maps searches for), the address, the opening hours, the two phone numbers
 * Setting "store.page" (JSON). Files: uploads/store/ (never touched by a deploy). The page reads window.TM_STORE.
 */

declare(strict_types=1);

namespace App\Services;

use App\Api\ApiException;

final class StorePage
{
    private const KEY = 'store.page';
    public const SLOTS = 5;

    public const DEFAULTS = [
        'title' => 'Visit our store in Surat',
        'address' => 'Shop G8, Eco Commerz, Vesu, Surat, Gujarat',
        'map' => 'TMPerfumehouse Store G8 Eco Commerz Vesu Surat',
        'hours_week' => '9 AM - 2 AM',
        'hours_sun' => '9 AM - 7 PM',
        'phone' => '1800 889 1071',
        'whatsapp' => '919712359275',
        'video' => '',
        'hero' => '',          // the top photo (right side of the page)
        'show' => 'photo',     // photo | video: what the top shows
        'photos' => [],
    ];
    private const CAPTIONS = ['Perfume wall', 'Trying a scent', 'Gift boxes', 'Our team', 'Counter'];

    public static function get(): array
    {
        $s = json_decode(Orders::get(self::KEY, ''), true);
        $s = is_array($s) ? $s + self::DEFAULTS : self::DEFAULTS;
        $photos = [];
        for ($i = 0; $i < self::SLOTS; $i++) {
            $p = $s['photos'][$i] ?? [];
            $photos[] = ['src' => (string) ($p['src'] ?? ''), 'caption' => (string) ($p['caption'] ?? self::CAPTIONS[$i])];
        }
        $s['photos'] = $photos;
        return $s;
    }

    /** Text fields + photo captions. */
    public static function save(array $in): array
    {
        $s = self::get();
        $txt = static fn($v, int $max): string => mb_substr(trim(preg_replace('/\s+/u', ' ', (string) $v) ?? ''), 0, $max);
        foreach (['title' => 80, 'address' => 250, 'map' => 200, 'hours_week' => 40, 'hours_sun' => 40, 'phone' => 30] as $k => $max) {
            if (array_key_exists($k, $in)) {
                $s[$k] = $txt($in[$k], $max) !== '' ? $txt($in[$k], $max) : self::DEFAULTS[$k];
            }
        }
        if (array_key_exists('whatsapp', $in)) {
            $wa = preg_replace('/\D/', '', (string) $in['whatsapp']) ?? '';
            if ($wa !== '' && strlen($wa) === 10) {
                $wa = '91' . $wa;
            }
            if ($wa !== '' && !preg_match('/^\d{11,13}$/', $wa)) {
                throw new ApiException('The WhatsApp number needs the country code, like 919712359275.', 422);
            }
            $s['whatsapp'] = $wa !== '' ? $wa : self::DEFAULTS['whatsapp'];
        }
        foreach ((array) ($in['captions'] ?? []) as $i => $c) {
            if (is_int($i) && $i >= 0 && $i < self::SLOTS) {
                $s['photos'][$i]['caption'] = $txt($c, 40);
            }
        }
        return self::put($s);
    }

    /** One photo in slot 0..4. */
    public static function photo(int $slot, string $raw): array
    {
        if ($slot < 0 || $slot >= self::SLOTS) {
            throw new ApiException('Unknown photo place.', 422);
        }
        $path = (new ImageStore())->saveWebp($raw, 'store', 'store-' . $slot . '-' . hash('sha256', $raw));
        if ($path === null) {
            throw new ApiException('This file is not a usable picture. Use JPG, PNG or WEBP.', 422);
        }
        $s = self::get();
        $s['photos'][$slot]['src'] = $path;
        return self::put($s);
    }

    /** The top photo (right side of the page). */
    public static function hero(string $raw): array
    {
        $path = (new ImageStore())->saveWebp($raw, 'store', 'store-hero-' . hash('sha256', $raw));
        if ($path === null) {
            throw new ApiException('This file is not a usable picture. Use JPG, PNG or WEBP.', 422);
        }
        $s = self::get();
        $s['hero'] = $path;
        $s['show'] = 'photo';
        return self::put($s);
    }

    /** What the top shows: "photo" or "video". */
    public static function show(string $what): array
    {
        $s = self::get();
        $s['show'] = $what === 'video' && $s['video'] !== '' ? 'video' : 'photo';
        return self::put($s);
    }

    /** Turns a photo a quarter to the right ($slot 0..4, or -1 = the top photo). Saved as a new file, so phones load the new one. */
    public static function rotate(int $slot): array
    {
        $s = self::get();
        $src = $slot === -1 ? (string) $s['hero'] : (string) ($s['photos'][$slot]['src'] ?? '');
        $file = PUBLIC_PATH . $src;
        if ($src === '' || !str_starts_with($src, '/uploads/') || str_contains($src, '..') || !is_file($file)) {
            throw new ApiException('Add the photo first.', 422);
        }
        $im = @imagecreatefromstring((string) file_get_contents($file));
        if (!$im instanceof \GdImage) {
            throw new ApiException('This photo could not be turned.', 422);
        }
        $r = imagerotate($im, -90, 0);
        imagedestroy($im);
        if (!$r instanceof \GdImage) {
            throw new ApiException('This photo could not be turned.', 422);
        }
        ob_start();
        imagewebp($r, null, 86);
        $raw = (string) ob_get_clean();
        imagedestroy($r);
        $path = (new ImageStore())->saveWebp($raw, 'store', 'store-rot-' . $slot . '-' . hash('sha256', $raw));
        if ($path === null) {
            throw new ApiException('This photo could not be saved.', 422);
        }
        if ($slot === -1) {
            $s['hero'] = $path;
        } else {
            $s['photos'][$slot]['src'] = $path;
        }
        return self::put($s);
    }

    /** The top video, kept as it is (mp4 is best for phones). */
    public static function video(string $raw, string $ext): array
    {
        $ext = strtolower($ext);
        if (!in_array($ext, ['mp4', 'webm', 'mov'], true)) {
            throw new ApiException('Use an MP4 video (WEBM or MOV also work).', 422);
        }
        $store = new ImageStore();
        $path = $store->saveRaw($raw, 'store', 'store-video-' . hash('sha256', $raw), $ext);
        if ($path === null) {
            throw new ApiException('The video could not be saved: ' . $store->lastError . '.', 422);
        }
        $s = self::get();
        $s['video'] = $path;
        $s['show'] = 'video';
        return self::put($s);
    }

    /** Takes away the video ("video") or a photo ("photo", slot). The file stays on the disk. */
    public static function remove(string $what, int $slot = 0): array
    {
        $s = self::get();
        if ($what === 'video') {
            $s['video'] = '';
            $s['show'] = 'photo';
        } elseif ($what === 'hero') {
            $s['hero'] = '';
        } elseif ($what === 'photo' && $slot >= 0 && $slot < self::SLOTS) {
            $s['photos'][$slot]['src'] = '';
        }
        return self::put($s);
    }

    /** For the page: <script>window.TM_STORE = {...}</script> with the picture addresses ready to use. */
    public static function tag(): string
    {
        $s = self::get();
        $s['photos'] = array_map(static fn($p) => $p + ['img' => self::img((string) $p['src'], 1200), 'thumb' => self::img((string) $p['src'], 500)], $s['photos']);
        $s['hero_img'] = $s['hero'] !== '' ? self::img((string) $s['hero'], 1400) : '';
        $json = json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        return $json === false ? '' : '<script>window.TM_STORE=' . $json . ';</script>';
    }

    /** A saved photo through the picture service (/cdn/img/... ?width=), like the menu circles. */
    public static function img(string $src, int $w): string
    {
        return str_starts_with($src, '/uploads/') ? '/cdn/img/' . substr($src, 9) . '?width=' . $w : $src;
    }

    private static function put(array $s): array
    {
        Orders::set(self::KEY, (string) json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        \App\Core\Cache::flush('pages');
        return self::get();
    }
}
