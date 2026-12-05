<?php
/** Marketing > SEO Center (owner, or a team member with SEO access). */

declare(strict_types=1);

namespace App\Api;

use App\Services\Analytics;
use App\Services\Redirects;
use App\Services\SearchConsole;
use App\Services\SeoCenter;

final class SeoApi
{
    /** The numbers of Admin > Analytics, for the SEO Center dashboard. Params: range */
    public function dashboard(array $in): array
    {
        return Analytics::report(['range' => (string) ($in['range'] ?? '30d')]);
    }

    public function tasks(array $in): array
    {
        return SeoCenter::tasks();
    }

    /** Params: id, status (open|done|skipped) */
    public function taskSave(array $in): array
    {
        SeoCenter::setStatus((int) ($in['id'] ?? 0), (string) ($in['status'] ?? ''));
        return SeoCenter::tasks();
    }

    /** Google tab: Search Console numbers. Params: range (7d|28d|90d), fresh = 1 (ask Google again now) */
    public function gsc(array $in): array
    {
        if (!empty($in['fresh'])) {
            SearchConsole::forget();
        }
        try {
            return SearchConsole::report((string) ($in['range'] ?? '28d'));
        } catch (\RuntimeException $e) {
            return ['ready' => false, 'problem' => $e->getMessage()] + SearchConsole::status();
        }
    }

    /** Owner: connect Search Console. Params: key (JSON file text), site, remove = 1 */
    public function gscSave(array $in): array
    {
        $r = SearchConsole::save($in);
        app_log('search console ' . (!empty($in['remove']) ? 'disconnected' : 'saved') . ($r['email'] !== '' ? ' (' . $r['email'] . ')' : ''));
        return $r;
    }

    public function diagnose(array $in): array
    {
        return SeoCenter::diagnose();
    }

    /** Redirects tab: broken addresses with a suggested new page + the saved redirects. Params: q */
    public function redirects(array $in): array
    {
        return ['broken' => Redirects::broken(30), 'list' => Redirects::all((string) ($in['q'] ?? ''))];
    }

    /** Params: from, to, code */
    public function redirectSave(array $in): array
    {
        $r = Redirects::save($in);
        app_log('redirect saved ' . $r['from'] . ' -> ' . $r['to'] . ' (' . $r['code'] . ')');
        return $this->redirects([]);
    }

    /** Params: id */
    public function redirectDelete(array $in): array
    {
        Redirects::delete((int) ($in['id'] ?? 0));
        return $this->redirects([]);
    }

    /** Saves every confident suggestion at once. */
    public function redirectAuto(array $in): array
    {
        $r = Redirects::autoFix(true);
        app_log('redirects auto-fix: ' . count($r['done']) . ' saved, ' . count($r['skipped']) . ' left');
        return $this->redirects([]) + ['saved' => count($r['done'])];
    }
}
