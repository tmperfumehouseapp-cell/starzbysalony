<?php
/**
 * Settings > Custom data: metaobject types and entries, files for custom fields, pickers for the product editor,
 * and "Copy custom data from Shopify" (metaobjects + product metafields + their files; products, prices, orders untouched).
 */

declare(strict_types=1);

namespace App\Api;

use App\Services\CustomData;
use App\Services\ShopifyClient;
use App\Services\ShopifyImporter;

final class CustomDataApi
{
    public function overview(array $in): array
    {
        CustomData::ensureSchema();
        $configured = false;
        try {
            $configured = (new ShopifyClient())->isConfigured();
        } catch (\Throwable) {
        }
        $sync = null;
        if ($configured) {
            $st = (new ShopifyImporter())->status();
            $sync = ['mode' => $st['mode'] ?? 'full', 'stage' => $st['stage'], 'label' => $st['label'], 'detail' => $st['detail'], 'finished' => $st['finished'], 'log' => array_slice($st['log'], -12)];
        }
        return ['types' => CustomData::types(), 'fields' => CustomData::productFields(), 'shopify' => $configured, 'sync' => $sync];
    }

    public function entries(array $in): array
    {
        $type = (string) ($in['type'] ?? '');
        return ['type' => $type, 'name' => CustomData::niceName($type), 'fields' => CustomData::fieldsOf($type)]
            + CustomData::entries($type, trim(mb_substr((string) ($in['q'] ?? ''), 0, 80)), (int) ($in['page'] ?? 1));
    }

    public function entry(array $in): array
    {
        $id = (int) ($in['id'] ?? 0);
        return $id > 0 ? CustomData::entry($id) : CustomData::blank((string) ($in['type'] ?? ''));
    }

    public function save(array $in): array
    {
        $values = is_array($in['values'] ?? null) ? $in['values'] : [];
        return CustomData::save((int) ($in['id'] ?? 0), (string) ($in['type'] ?? ''), trim(mb_substr((string) ($in['handle'] ?? ''), 0, 200)), $values);
    }

    public function delete(array $in): array
    {
        CustomData::delete((int) ($in['id'] ?? 0));
        return ['deleted' => true];
    }

    public function upload(array $in): array
    {
        $f = $_FILES['file'] ?? null;
        if (!is_array($f)) {
            throw new ApiException('No file was received.', 422);
        }
        return CustomData::upload($f);
    }

    /** Notes library: one note picture (the file name is the note name). The page sends the files one by one. */
    public function notePhoto(array $in): array
    {
        $f = $_FILES['file'] ?? null;
        if (!is_array($f)) {
            throw new ApiException('No file was received.', 422);
        }
        return \App\Services\NoteLibrary::photo($f) + ['counts' => \App\Services\NoteLibrary::counts()];
    }

    public function noteCounts(array $in): array
    {
        return \App\Services\NoteLibrary::counts();
    }

    public function pick(array $in): array
    {
        $q = trim(mb_substr((string) ($in['q'] ?? ''), 0, 80));
        if (($in['kind'] ?? '') === 'product') {
            return ['items' => CustomData::pickProducts($q)];
        }
        return ['items' => CustomData::pickObjects((string) ($in['type'] ?? ''), $q)];
    }

    /** Start "Copy custom data from Shopify"; the page then calls import.run until it is finished. */
    public function syncStart(array $in): array
    {
        session_write_close();
        $imp = new ShopifyImporter();
        $imp->startCustom();
        return $imp->status();
    }
}
