<?php
/**
 * NoteLibrary (owner, 2 Dec 2026): the "godown" of perfume notes: each note has a name and a picture
 * (metaobjects of type perfume_note: note_name + note_image). Products link to them (custom.top_notes,
 * middle_notes, base_notes, perfume_note).
 *  - Many note pictures at once: the file name is the note name (lavender.jpg -> Lavender): the note gets that
 *    picture, or is made when it is not in the library yet.
 *  - Product import: "Top Notes" = "Lavender, Mint" -> the library notes with those names (picture comes along).
 * Names match without caring about capitals, spaces, - or _ ("pink pepper" = "Pink-Pepper").
 */

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

final class NoteLibrary
{
    public const TYPE = 'perfume_note';

    /** The product fields that hold notes: CSV column => metafield key. */
    public const COLUMNS = ['Top Notes' => 'top_notes', 'Middle Notes' => 'middle_notes', 'Base Notes' => 'base_notes'];

    /** @var array<string, array{gid:string,name:string,photo:bool,id:int}>|null */
    private static ?array $map = null;

    /** "Pink-Pepper " -> "pink pepper" */
    public static function key(string $name): string
    {
        $k = mb_strtolower(trim($name));
        $k = preg_replace('/[\s_\-]+/u', ' ', $k) ?? '';
        return trim(preg_replace('/[^\p{L}\p{N} &]+/u', '', $k) ?? '');
    }

    /** "pink_pepper" -> "Pink Pepper" (a picture file name made into a note name) */
    public static function nameFromFile(string $file): string
    {
        $n = pathinfo($file, PATHINFO_FILENAME);
        $n = preg_replace('/[\s_\-]+/u', ' ', $n) ?? '';
        $n = trim(preg_replace('/\s*\(\d+\)$/', '', $n) ?? '');      // "lavender (1)" from a download folder
        return mb_convert_case(mb_substr($n, 0, 120), MB_CASE_TITLE, 'UTF-8');
    }

    /** @return array<string, array{gid:string,name:string,photo:bool,id:int}> */
    private static function map(): array
    {
        if (self::$map !== null) {
            return self::$map;
        }
        $m = [];
        foreach (Database::all('SELECT id, shopify_gid, handle, display, fields_json FROM metaobjects WHERE type = ? ORDER BY id', [self::TYPE]) as $r) {
            $f = json_decode((string) $r['fields_json'], true) ?: [];
            $name = (string) (is_array($f['note_name'] ?? null) ? ($f['note_name']['value'] ?? '') : '');
            $name = $name !== '' ? $name : (string) ($r['display'] ?? $r['handle']);
            $img = is_array($f['note_image'] ?? null) ? (string) ($f['note_image']['value'] ?? '') : '';
            $e = ['gid' => (string) $r['shopify_gid'], 'name' => $name, 'photo' => $img !== '', 'id' => (int) $r['id']];
            foreach ([self::key($name), self::key((string) $r['handle'])] as $k) {
                if ($k !== '' && (!isset($m[$k]) || (!$m[$k]['photo'] && $e['photo']))) {
                    $m[$k] = $e;          // same name twice: the one with a picture wins
                }
            }
        }
        return self::$map = $m;
    }

    /** Read the library again (a product import step that was undone may have made notes that are gone now). */
    public static function forget(): void
    {
        self::$map = null;
    }

    /** @return array{gid:string,name:string,photo:bool,id:int}|null */
    public static function find(string $name): ?array
    {
        $k = self::key($name);
        return $k === '' ? null : (self::map()[$k] ?? null);
    }

    /** The library note with this name; made (without a picture) when it is not there yet. */
    public static function ensure(string $name): array
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if (($e = self::find($name)) !== null) {
            return $e;
        }
        // inserted here, not with CustomData::save (that opens its own transaction; the product import already runs in one)
        $name = mb_substr($name, 0, 120);
        $base = trim(strtolower(preg_replace('/[^a-z0-9]+/i', '-', $name) ?? ''), '-') ?: 'note';
        $h = $base;
        for ($i = 2; Database::value('SELECT id FROM metaobjects WHERE type = ? AND handle = ?', [self::TYPE, $h]); $i++) {
            $h = $base . '-' . $i;
        }
        $id = (int) Database::insert('metaobjects', ['type' => self::TYPE, 'handle' => $h, 'display' => $name,
            'fields_json' => json_encode(['note_name' => ['type' => 'single_line_text_field', 'value' => $name]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        Database::execute('UPDATE metaobjects SET shopify_gid = ? WHERE id = ?', ['gid://tmph/Metaobject/' . $id, $id]);
        self::$map = null;
        return self::find($name) ?? ['gid' => (string) Database::value('SELECT shopify_gid FROM metaobjects WHERE id = ?', [$id]), 'name' => $name, 'photo' => false, 'id' => $id];
    }

    /**
     * One uploaded note picture: the file name is the note name.
     * @return array{name:string, action:string, thumb:?string}
     */
    public static function photo(array $file): array
    {
        $name = self::nameFromFile((string) ($file['name'] ?? ''));
        if (self::key($name) === '') {
            throw new \App\Api\ApiException('The file name must be the note name, like lavender.jpg.', 422);
        }
        $up = CustomData::upload($file);
        if (($up['mime'] ?? '') !== 'image/webp') {
            throw new \App\Api\ApiException('Use a picture (JPG, PNG, WEBP).', 422);
        }
        $e = self::find($name);
        if ($e) {
            CustomData::save($e['id'], self::TYPE, '', ['note_image' => $up['gid']]);
            $action = $e['photo'] ? 'replaced' : 'added';
            $name = $e['name'];
        } else {
            CustomData::save(0, self::TYPE, '', ['note_name' => $name, 'note_image' => $up['gid']]);
            $action = 'new';
        }
        self::$map = null;
        \App\Core\Cache::flush('pages');
        \App\Core\Cache::flush('data');
        return ['name' => $name, 'action' => $action, 'thumb' => $up['thumb'] ?? null];
    }

    /** "Lavender, Mint" -> names (empty ones dropped, at most 30, same name once). */
    public static function split(string $cell): array
    {
        $out = [];
        foreach (preg_split('/[,;\n|]+/u', $cell) ?: [] as $n) {
            $n = trim(preg_replace('/\s+/u', ' ', $n) ?? '');
            if ($n !== '' && !isset($out[self::key($n)])) {
                $out[self::key($n)] = mb_substr($n, 0, 120);
            }
        }
        return array_slice(array_values($out), 0, 30);
    }

    /** The note names a product has in one field (for the export). */
    public static function namesOf(string $json): string
    {
        $gids = json_decode($json, true);
        if (!is_array($gids) || !$gids) {
            return '';
        }
        $byGid = [];
        foreach (self::map() as $e) {
            $byGid[$e['gid']] = $e['name'];
        }
        return implode(', ', array_values(array_filter(array_map(static fn($g) => is_string($g) ? ($byGid[$g] ?? '') : '', $gids))));
    }

    /** How many notes, and how many still without a picture. */
    public static function counts(): array
    {
        $all = $no = 0;
        $seen = [];
        foreach (self::map() as $e) {
            if (isset($seen[$e['id']])) {
                continue;
            }
            $seen[$e['id']] = true;
            $all++;
            $no += $e['photo'] ? 0 : 1;
        }
        return ['all' => $all, 'no_photo' => $no];
    }
}
