<?php
/**
 * Perfume training (admin): the memory match game for the team. Each pair = our perfume (picture + name) and the
 * original it is inspired by, so salespeople learn the range while playing. Open to every logged-in person.
 *   training.cards : perfumes that have an "original" name + the best times board
 *   training.score : saves one finished game (seconds, moves) for the person playing
 */

declare(strict_types=1);

namespace App\Api;

use App\Core\Auth;
use App\Services\Orders;

final class TrainingApi
{
    private const KEY = 'training.scores';

    public function cards(array $in): array
    {
        require_once PUBLIC_PATH . '/store/lib.php';
        $pool = array_values(array_filter(store_game_pool(120), static fn(array $p): bool => $p['original'] !== ''));
        return ['items' => $pool, 'board' => self::board()];
    }

    public function score(array $in): array
    {
        $u = Auth::user() ?? [];
        $id = (string) (int) ($u['id'] ?? 0);
        $sec = (int) ($in['seconds'] ?? 0);
        $moves = (int) ($in['moves'] ?? 0);
        if ($id === '0' || $sec < 5 || $sec > 3600 || $moves < 6 || $moves > 500) {
            throw new ApiException('This game could not be saved.', 422);
        }
        $all = self::all();
        $me = $all[$id] ?? ['name' => '', 'best' => 0, 'moves' => 0, 'plays' => 0, 'last' => ''];
        $me['name'] = mb_substr((string) ($u['name'] ?? $u['email'] ?? 'Team'), 0, 60);
        $me['plays']++;
        $me['last'] = date('Y-m-d H:i:s');
        $new = !$me['best'] || $sec < $me['best'];
        if ($new) {
            $me['best'] = $sec;
            $me['moves'] = $moves;
        }
        $all[$id] = $me;
        Orders::set(self::KEY, (string) json_encode($all, JSON_UNESCAPED_UNICODE));
        return ['newBest' => $new, 'board' => self::board()];
    }

    private static function all(): array
    {
        $d = json_decode(Orders::get(self::KEY, ''), true);
        return is_array($d) ? $d : [];
    }

    private static function board(): array
    {
        $rows = array_values(array_filter(self::all(), static fn($r) => is_array($r) && (int) ($r['best'] ?? 0) > 0));
        usort($rows, static fn($a, $b) => [(int) $a['best'], (int) $a['moves']] <=> [(int) $b['best'], (int) $b['moves']]);
        return array_map(static fn($r) => ['name' => (string) $r['name'], 'best' => (int) $r['best'], 'moves' => (int) $r['moves'], 'plays' => (int) $r['plays']], array_slice($rows, 0, 10));
    }
}
