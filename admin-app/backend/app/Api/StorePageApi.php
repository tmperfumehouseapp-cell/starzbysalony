<?php
/** Admin > Online Store > Store page: the "Visit our store" page (video, map, 5 photos, address, hours). */

declare(strict_types=1);

namespace App\Api;

use App\Services\StorePage;

final class StorePageApi
{
    public function get(array $in): array
    {
        return self::out(StorePage::get());
    }

    /** Params: title, address, map, hours_week, hours_sun, phone, whatsapp, captions [5] */
    public function save(array $in): array
    {
        return self::out(StorePage::save($in));
    }

    /** Form: file + slot (0-4) */
    public function photo(array $in): array
    {
        return self::out(StorePage::photo((int) ($in['slot'] ?? -1), self::file(8)));
    }

    /** Form: file (the top photo) */
    public function hero(array $in): array
    {
        return self::out(StorePage::hero(self::file(8)));
    }

    /** Params: show = photo | video */
    public function show(array $in): array
    {
        return self::out(StorePage::show((string) ($in['show'] ?? 'photo')));
    }

    /** Params: slot (0-4, or -1 = the top photo): turns it a quarter to the right */
    public function rotate(array $in): array
    {
        $slot = (int) ($in['slot'] ?? -2);
        if ($slot < -1 || $slot > 4) {
            throw new ApiException('Unknown photo.', 422);
        }
        return self::out(StorePage::rotate($slot));
    }

    /** Form: file (mp4 / webm / mov) */
    public function video(array $in): array
    {
        $name = (string) ($_FILES['file']['name'] ?? '');
        return self::out(StorePage::video(self::file(50), pathinfo($name, PATHINFO_EXTENSION) ?: 'mp4'));
    }

    /** Params: what (video|photo), slot */
    public function remove(array $in): array
    {
        return self::out(StorePage::remove((string) ($in['what'] ?? ''), (int) ($in['slot'] ?? 0)));
    }

    private static function out(array $s): array
    {
        $s['photos'] = array_map(static fn($p) => $p + ['thumb' => StorePage::img((string) $p['src'], 400)], $s['photos']);
        $s['hero_thumb'] = $s['hero'] !== '' ? StorePage::img((string) $s['hero'], 600) : '';
        $s['page'] = '/pages/store';
        $s['max_upload'] = (string) ini_get('upload_max_filesize');
        return $s;
    }

    /** The uploaded file's bytes (form field "file"), up to $mb MB. */
    private static function file(int $mb): string
    {
        $f = $_FILES['file'] ?? null;
        if (!is_array($f) || is_array($f['error'] ?? null)) {
            throw new ApiException('No file was received.', 422);
        }
        $err = (int) ($f['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            throw new ApiException('This file is bigger than the server allows (' . ini_get('upload_max_filesize') . '). Make the video shorter or smaller.', 413);
        }
        if ($err !== UPLOAD_ERR_OK || !is_uploaded_file((string) $f['tmp_name'])) {
            throw new ApiException('The file could not be received. Please try again.', 422);
        }
        if ((int) $f['size'] > $mb * 1024 * 1024) {
            throw new ApiException('This file can be up to ' . $mb . ' MB.', 422);
        }
        return (string) file_get_contents((string) $f['tmp_name']);
    }
}
