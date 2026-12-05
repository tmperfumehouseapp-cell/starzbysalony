<?php
/** Reviews (owner only): connect Judge.me and copy its reviews to this website. */

declare(strict_types=1);

namespace App\Api;

use App\Services\JudgeMe;

final class ReviewsApi
{
    public function jmGet(array $in): array
    {
        return JudgeMe::settings();
    }

    /** Params: token (blank = keep), token_clear, shop */
    public function jmSave(array $in): array
    {
        $s = JudgeMe::save($in);
        app_log('judge.me settings saved by ' . (\App\Core\Auth::user()['email'] ?? '?'));
        return $s;
    }

    public function jmTest(array $in): array
    {
        return JudgeMe::test();
    }

    /** Params: page (1 = start). Call again with "next" until done. */
    public function jmImport(array $in): array
    {
        @set_time_limit(60);
        return JudgeMe::import((int) ($in['page'] ?? 1));
    }
}
