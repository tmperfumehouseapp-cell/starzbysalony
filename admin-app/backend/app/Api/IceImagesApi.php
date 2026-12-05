<?php
/** Admin > Online Store > Hero bottles: the owner's own bottle photos for the "Break the ice" hero (owner, 5 Dec 2026). */

declare(strict_types=1);

namespace App\Api;

use App\Services\IceImages;

final class IceImagesApi
{
    public function get(array $in): array
    {
        return ['images' => (object) IceImages::all()];
    }

    /** Form fields: size = 20|50|100, file */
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
            $out = IceImages::upload((int) ($in['size'] ?? 0), (string) file_get_contents((string) $f['tmp_name']));
        } catch (\InvalidArgumentException $e) {
            throw new ApiException($e->getMessage(), 422);
        }
        app_log('ice hero picture ' . (int) ($in['size'] ?? 0) . ' ml uploaded by ' . (\App\Core\Auth::user()['email'] ?? '?'));
        return ['images' => (object) $out];
    }

    public function remove(array $in): array
    {
        return ['images' => (object) IceImages::remove((int) ($in['size'] ?? 0))];
    }
}
