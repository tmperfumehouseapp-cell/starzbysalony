<?php
/** Online Store > Menu circles: the round collection pictures in the store menu and on the collection page. */

declare(strict_types=1);

namespace App\Api;

use App\Core\Database;
use App\Services\ImageStore;
use App\Services\MenuCircles;

final class MenuApi
{
    /** The circles + the collections they can open. */
    public function get(array $in): array
    {
        return [
            'circles' => MenuCircles::all(),
            'collections' => array_map(static fn(array $r): array => [
                'handle' => (string) $r['handle'],
                'title' => (string) $r['title'],
                'count' => (int) $r['n'],
            ], Database::all(
                "SELECT c.handle, c.title, (SELECT COUNT(*) FROM collection_products cp JOIN products p ON p.id = cp.product_id WHERE cp.collection_id = c.id AND p.status = 'active') n
                 FROM collections c WHERE c.is_published = 1 ORDER BY c.title"
            )),
        ];
    }

    public function save(array $in): array
    {
        $items = $in['circles'] ?? null;
        if (!is_array($items)) {
            throw new ApiException('Nothing to save.', 422);
        }
        try {
            return ['circles' => MenuCircles::save($items)];
        } catch (\InvalidArgumentException $e) {
            throw new ApiException($e->getMessage(), 422);
        }
    }

    /** One cover picture (form field "file"); returns its address to put in a circle. */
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
        $raw = (string) file_get_contents((string) $f['tmp_name']);
        $path = (new ImageStore())->saveWebp($raw, 'menu', hash('sha256', $raw));
        if ($path === null) {
            throw new ApiException('This file is not a usable picture. Use JPG, PNG, WEBP or GIF.', 422);
        }
        return ['img' => $path, 'preview' => '/cdn/img/' . substr($path, 9) . '?width=160'];
    }
}
