<?php
/** Settings > API keys: keys the owner gives to other companies, and what each key may do (scopes). Owner only. */

declare(strict_types=1);

namespace App\Api;

use App\Core\Auth;
use App\Services\ApiKeys;

final class ApiKeysApi
{
    /** All keys + the list of scopes to tick + the API address. */
    public function list(array $in): array
    {
        $scopes = [];
        foreach (ApiKeys::SCOPES as $k => [$label, $about]) {
            $scopes[] = ['key' => $k, 'label' => $label, 'about' => $about];
        }
        $base = rtrim((string) config('app.url', ''), '/');
        if ($base === '') {
            $base = 'https://' . preg_replace('/[^A-Za-z0-9.:-]/', '', (string) ($_SERVER['HTTP_HOST'] ?? ''));
        }
        return ['keys' => ApiKeys::list(), 'scopes' => $scopes, 'base' => $base . '/api/v1', 'rate' => ApiKeys::RATE_PER_MIN];
    }

    /** Params: name, note, scopes[], days (0 = never). Returns the full key ONCE. */
    public function create(array $in): array
    {
        $u = Auth::user() ?? [];
        return ApiKeys::create($in, (string) ($u['name'] ?? $u['email'] ?? ''));
    }

    /** Params: id, name, note, scopes[], days ('keep' = do not change the end date) */
    public function update(array $in): array
    {
        return ['item' => ApiKeys::update((int) ($in['id'] ?? 0), $in)];
    }

    /** Params: id, active (true / false) */
    public function setActive(array $in): array
    {
        return ['item' => ApiKeys::setActive((int) ($in['id'] ?? 0), filter_var($in['active'] ?? false, FILTER_VALIDATE_BOOLEAN))];
    }

    /** Params: id */
    public function delete(array $in): array
    {
        ApiKeys::delete((int) ($in['id'] ?? 0));
        return ['deleted' => true];
    }

    /** Params: id. The last 100 calls made with this key. */
    public function log(array $in): array
    {
        return ['rows' => ApiKeys::log((int) ($in['id'] ?? 0))];
    }
}
