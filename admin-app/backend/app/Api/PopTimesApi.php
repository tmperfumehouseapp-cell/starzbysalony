<?php
/** Admin > Online Store > Popup timing (owner). */

declare(strict_types=1);

namespace App\Api;

use App\Services\PopTimes;

final class PopTimesApi
{
    public function get(array $in): array
    {
        $pages = [];
        foreach (PopTimes::PAGES as $k => [$label, $first, $again]) {
            $pages[] = ['key' => $k, 'label' => $label, 'default_first' => $first, 'default_again' => $again];
        }
        return ['pages' => $pages, 'times' => PopTimes::get(), 'staff' => \App\Services\StaffView::links()];
    }

    /** "Make a new link": the old staff link stops working for new phones (phones already marked keep it). */
    public function newlink(array $in): array
    {
        \App\Services\StaffView::newCode();
        return $this->get([]);
    }

    /** Params: times {page: {first, again}} in seconds ('' = theme default) */
    public function save(array $in): array
    {
        PopTimes::save(is_array($in['times'] ?? null) ? $in['times'] : []);
        app_log('popup timing saved by ' . (\App\Core\Auth::user()['email'] ?? '?') . ': ' . json_encode($in['times'] ?? []));
        return $this->get([]);
    }
}
