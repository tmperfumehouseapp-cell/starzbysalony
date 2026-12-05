<?php
/** Marketing > Meta Pixel (owner only). */

declare(strict_types=1);

namespace App\Api;

use App\Services\MetaCapi;
use App\Services\Pixel;

final class PixelApi
{
    public function get(array $in): array
    {
        $c = Pixel::get();
        return ['pixel' => $c, 'events' => Pixel::EVENTS, 'capi' => MetaCapi::settings(), 'capi_recent' => MetaCapi::recent(10)];
    }

    /** Conversions API settings. Params: on, token?, token_clear?, test_code */
    public function capiSave(array $in): array
    {
        $s = MetaCapi::save($in);
        app_log('meta conversions api settings saved by ' . (\App\Core\Auth::user()['email'] ?? '?') . ' (on=' . ($s['on'] ? '1' : '0') . ')');
        return ['capi' => $s, 'capi_recent' => MetaCapi::recent(10)];
    }

    /** Sends a sample Purchase that shows only in Events Manager > Test events. Params: test_code */
    public function capiTest(array $in): array
    {
        try {
            return MetaCapi::test((string) ($in['test_code'] ?? ''));
        } catch (ApiException $e) {
            throw new ApiException('Not sent: ' . $e->getMessage(), 422);
        }
    }

    /** Params: id, on, events{...}, idfmt, country */
    public function save(array $in): array
    {
        $c = Pixel::save($in);
        app_log('meta pixel settings saved (' . ($c['on'] ? 'on' : 'off') . ')');
        return ['pixel' => $c, 'events' => Pixel::EVENTS];
    }
}