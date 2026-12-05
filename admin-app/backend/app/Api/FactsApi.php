<?php
/** Online Store > Store Controls > Facts & numbers. */

declare(strict_types=1);

namespace App\Api;

use App\Core\Cache;
use App\Core\Database;
use App\Services\StoreFacts;
use App\Services\ThemeStore;

final class FactsApi
{
    public function list(array $in): array
    {
        $rows = StoreFacts::rows();
        $uses = self::usage(array_column($rows, 'key'));
        foreach ($rows as &$r) {
            $r['uses'] = $uses[$r['key']] ?? 0;
        }
        return ['facts' => $rows, 'sources' => StoreFacts::SOURCES, 'wa' => StoreFacts::waRotation()];
    }

    /** Automatic follower numbers (Instagram, Facebook, YouTube): settings + last result. */
    public function socialGet(array $in): array
    {
        return \App\Services\SocialCounts::status();
    }

    /** Params: ig_id, fb_page, yt_handle, meta_token, yt_key (empty = keep), remove_meta, remove_yt; then fetch now */
    public function socialSave(array $in): array
    {
        \App\Services\SocialCounts::save($in);
        return \App\Services\SocialCounts::run();
    }

    /** WhatsApp numbers that switch by the minute. Params: on, replace [numbers], slots [{from, to, number}], other */
    public function waSave(array $in): array
    {
        try {
            return ['wa' => StoreFacts::waSave($in)];
        } catch (\InvalidArgumentException $e) {
            throw new ApiException($e->getMessage(), 422);
        }
    }

    /**
     * Params: set {key: value}, add [{label, kind, value, source?}], remove [key]
     */
    public function save(array $in): array
    {
        StoreFacts::ensureTable();
        $set = is_array($in['set'] ?? null) ? $in['set'] : [];
        $add = is_array($in['add'] ?? null) ? $in['add'] : [];
        $remove = is_array($in['remove'] ?? null) ? $in['remove'] : [];

        try {
            Database::transaction(function () use ($set, $add, $remove): void {
                $cur = [];
                foreach (Database::all('SELECT skey, label, kind, source FROM store_facts') as $r) {
                    $cur[$r['skey']] = $r;
                }
                foreach ($remove as $k) {
                    if (is_string($k) && isset($cur[$k])) {
                        Database::execute('DELETE FROM store_facts WHERE skey = ?', [$k]);
                        unset($cur[$k]);
                    }
                }
                foreach ($set as $k => $v) {
                    $k = (string) $k;
                    if (!isset($cur[$k])) {
                        throw new ApiException('"' . $k . '" no longer exists. Reload the page.', 409);
                    }
                    if ($cur[$k]['source'] !== null) {
                        continue;                       // automatic facts are not typed in
                    }
                    Database::execute('UPDATE store_facts SET value = ? WHERE skey = ?', [StoreFacts::clean($cur[$k]['kind'], $v, $cur[$k]['label']), $k]);
                }
                $pos = (int) Database::value('SELECT COALESCE(MAX(position), 0) FROM store_facts');
                foreach ($add as $n) {
                    $label = trim(preg_replace('/[\x00-\x1f\x7f]+/u', ' ', (string) ($n['label'] ?? '')) ?? '');
                    $kind = (string) ($n['kind'] ?? 'text');
                    if ($label === '' || mb_strlen($label) > 150) {
                        throw new ApiException('Give the new fact a name (up to 150 characters).', 422);
                    }
                    if (!in_array($kind, ['text', 'number', 'money'], true)) {
                        throw new ApiException('Choose Text, Number or Money.', 422);
                    }
                    $source = isset($n['source']) && $n['source'] !== '' ? (string) $n['source'] : null;
                    if ($source !== null && !isset(StoreFacts::SOURCES[$source])) {
                        throw new ApiException('Unknown automatic source.', 422);
                    }
                    $key = StoreFacts::keyFrom($label);
                    if (isset($cur[$key])) {
                        throw new ApiException('A fact called "' . $label . '" already exists.', 422);
                    }
                    Database::execute('INSERT INTO store_facts (skey, label, kind, value, source, position) VALUES (?,?,?,?,?,?)',
                        [$key, $label, $source ? 'number' : $kind, $source ? null : StoreFacts::clean($kind, $n['value'] ?? '', $label), $source, ++$pos]);
                    $cur[$key] = ['skey' => $key, 'label' => $label, 'kind' => $kind, 'source' => $source];
                }
            });
        } catch (\InvalidArgumentException $e) {
            throw new ApiException($e->getMessage(), 422);
        }
        Cache::forget('facts');
        Cache::flush('pages');          // pages that print facts are rebuilt with the new numbers
        return $this->list([]);
    }

    /** How many theme files print each fact (live theme). */
    private static function usage(array $keys): array
    {
        $out = array_fill_keys($keys, 0);
        try {
            ThemeStore::ensureTables();
            $tid = (int) Database::value("SELECT id FROM themes WHERE role = 'live' LIMIT 1");
            foreach ($tid ? Database::all("SELECT content FROM theme_files WHERE theme_id = ? AND kind = 'text' AND content LIKE '%facts%'", [$tid]) : [] as $f) {
                if (preg_match_all('/facts(?:\.([a-z0-9_]+)|\[\s*[\'"]([a-z0-9_]+)[\'"]\s*\])/i', (string) $f['content'], $m)) {
                    foreach (array_merge($m[1], $m[2]) as $k) {
                        if ($k !== '' && isset($out[$k])) {
                            $out[$k]++;
                        }
                    }
                }
            }
        } catch (\Throwable) {
        }
        // the HTML store pages show facts with data-fact="key"
        foreach (glob(PUBLIC_PATH . '/store/*.html') ?: [] as $f) {
            if (preg_match_all('/data-fact="([a-z0-9_]+)"/', (string) file_get_contents($f), $m)) {
                foreach ($m[1] as $k) {
                    if (isset($out[$k])) {
                        $out[$k]++;
                    }
                }
            }
        }
        return $out;
    }
}