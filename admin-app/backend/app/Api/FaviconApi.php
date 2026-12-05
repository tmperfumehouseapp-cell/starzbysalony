<?php
/** Admin > Online Store > Favicon: the shop's picture in the browser tab (owner, 1 Dec 2026). */

declare(strict_types=1);

namespace App\Api;

use App\Services\Favicon;

final class FaviconApi
{
    public function get(array $in): array
    {
        return Favicon::current();
    }

    /** Form fields: file (the logo), bg = white|none, fill = big|border */
    public function upload(array $in): array
    {
        $f = $_FILES['file'] ?? null;
        if (!is_array($f) || is_array($f['error'] ?? null)) {
            throw new ApiException('No picture was received.', 422);
        }
        $err = (int) ($f['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            throw new ApiException('This picture is bigger than the server allows (' . ini_get('upload_max_filesize') . ').', 413);
        }
        if ($err !== UPLOAD_ERR_OK || !is_uploaded_file((string) $f['tmp_name'])) {
            throw new ApiException('The picture could not be received. Please try again.', 422);
        }
        if ((int) $f['size'] > 8 * 1024 * 1024) {
            throw new ApiException('A picture can be up to 8 MB.', 422);
        }
        try {
            $out = Favicon::upload((string) file_get_contents((string) $f['tmp_name']), (string) ($in['bg'] ?? 'white'), (string) ($in['fill'] ?? 'big'));
        } catch (\InvalidArgumentException $e) {
            throw new ApiException($e->getMessage(), 422);
        }
        app_log('favicon uploaded by ' . (\App\Core\Auth::user()['email'] ?? '?'));
        return $out;
    }

    /** Same logo, other choices. Params: bg, fill */
    public function style(array $in): array
    {
        try {
            return Favicon::render((string) ($in['bg'] ?? 'white'), (string) ($in['fill'] ?? 'big'));
        } catch (\InvalidArgumentException $e) {
            throw new ApiException($e->getMessage(), 422);
        }
    }

    public function reset(array $in): array
    {
        return Favicon::reset();
    }
}
