<?php
/**
 * PagedList: a list of products / results that {% paginate %} can cut into pages.
 * Built from a loader so a collection with thousands of products only reads the page that is shown.
 */

declare(strict_types=1);

namespace App\Theme;

final class PagedList
{
    private ?array $all = null;
    private int $page = 0;
    private int $per = 0;
    private ?array $slice = null;
    private int $total = -1;

    /**
     * @param array|\Closure $source  items array, or fn(int $offset, int $limit): array
     * @param int|\Closure|null $total number of items when $source is a loader
     */
    public function __construct(private array|\Closure $source, private int|\Closure|null $totalSrc = null, private int $defaultLimit = 50)
    {
        if (is_array($source)) {
            $this->all = $source;
        }
    }

    public function total(): int
    {
        if ($this->total >= 0) {
            return $this->total;
        }
        if ($this->all !== null) {
            return $this->total = count($this->all);
        }
        $t = $this->totalSrc instanceof \Closure ? ($this->totalSrc)() : (int) $this->totalSrc;
        return $this->total = (int) $t;
    }

    public function apply(int $page, int $per): void
    {
        // ?page=99999999999999999999 must not overflow into a float (fatal error under strict types)
        $this->page = max(1, min($page, 100_000));
        $this->per = max(1, min($per, 1_000));
        $this->slice = null;
    }

    /** the items the template sees: this page when paginated, otherwise the first 50 */
    public function items(): array
    {
        if ($this->slice !== null) {
            return $this->slice;
        }
        $offset = $this->per > 0 ? ($this->page - 1) * $this->per : 0;
        $limit = $this->per > 0 ? $this->per : $this->defaultLimit;
        if ($this->all !== null) {
            return $this->slice = array_slice($this->all, $offset, $limit);
        }
        return $this->slice = array_values(($this->source)($offset, $limit));
    }

    public function get(mixed $k): mixed
    {
        $items = $this->items();
        switch ($k) {
            case 'size':
                return count($items);
            case 'first':
                return $items[0] ?? null;
            case 'last':
                return $items ? $items[count($items) - 1] : null;
        }
        if (is_int($k) || (is_string($k) && preg_match('/^-?\d+$/', $k))) {
            $i = (int) $k;
            if ($i < 0) {
                $i += count($items);
            }
            return $items[$i] ?? null;
        }
        return null;
    }

    /** the {{ paginate }} object */
    public function paginate(string $path, array $query): array
    {
        $per = $this->per > 0 ? $this->per : $this->defaultLimit;
        $total = $this->total();
        $pages = max(1, (int) ceil($total / $per));
        $cur = min($this->page > 0 ? $this->page : 1, $pages);
        $url = function (int $p) use ($path, $query): string {
            $q = $query;
            unset($q['page']);
            $q['page'] = $p;
            return $path . '?' . http_build_query($q);
        };
        $parts = [];
        $win = 3;
        $prevGap = false;
        for ($p = 1; $p <= $pages; $p++) {
            $show = $p === 1 || $p === $pages || abs($p - $cur) <= $win - 1 || ($p <= 2 && $cur <= $win) || ($p >= $pages - 1 && $cur >= $pages - $win + 1);
            if (!$show) {
                if (!$prevGap) {
                    $parts[] = ['title' => '&hellip;', 'is_link' => false, 'url' => ''];
                    $prevGap = true;
                }
                continue;
            }
            $prevGap = false;
            $parts[] = ['title' => (string) $p, 'is_link' => $p !== $cur, 'url' => $p !== $cur ? $url($p) : ''];
        }
        return [
            'current_page' => $cur,
            'current_offset' => ($cur - 1) * $per,
            'items' => $total,
            'page_size' => $per,
            'pages' => $pages,
            'parts' => $parts,
            'previous' => $cur > 1 ? ['title' => '&laquo; Previous', 'url' => $url($cur - 1), 'is_link' => true] : null,
            'next' => $cur < $pages ? ['title' => 'Next &raquo;', 'url' => $url($cur + 1), 'is_link' => true] : null,
        ];
    }
}
