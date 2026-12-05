<?php
/** Settings > Order notifications (owner only): turn "new order" notifications on / off per phone, send a test. */

declare(strict_types=1);

namespace App\Api;

use App\Core\Auth;
use App\Services\OrderPush;

final class PushApi
{
    private function me(): int
    {
        return (int) (Auth::user()['id'] ?? 0);
    }

    public function get(array $in): array
    {
        return ['key' => OrderPush::publicKey(), 'sound' => \App\Services\Orders::get('push.sound', '')] + OrderPush::devices($this->me());
    }

    /**
     * The owner's own order sound (played while the admin is open). Params: data (base64 of an MP3 / M4A / OGG / WAV, at most 1 MB)
     * The file is checked by its first bytes, not by its name.
     */
    public function soundSave(array $in): array
    {
        $raw = base64_decode(preg_replace('#^data:[^,]*,#', '', (string) ($in['data'] ?? '')) ?? '', true);
        if ($raw === false || $raw === '') {
            throw new ApiException('Choose a sound file.', 422);
        }
        if (strlen($raw) > 1048576) {
            throw new ApiException('The sound is too big. Use a short sound (at most 1 MB, a few seconds).', 422);
        }
        $ext = match (true) {
            str_starts_with($raw, 'ID3') || (strlen($raw) > 1 && ord($raw[0]) === 0xFF && (ord($raw[1]) & 0xE0) === 0xE0) => 'mp3',
            str_starts_with($raw, 'OggS') => 'ogg',
            str_starts_with($raw, 'RIFF') && substr($raw, 8, 4) === 'WAVE' => 'wav',
            substr($raw, 4, 4) === 'ftyp' => 'm4a',
            default => '',
        };
        if ($ext === '') {
            throw new ApiException('This is not a sound file. Use an MP3, M4A, OGG or WAV.', 422);
        }
        $url = (new \App\Services\ImageStore())->saveRaw($raw, 'sounds', 'order-sound-' . sha1($raw), $ext);
        if ($url === null) {
            throw new ApiException('Could not save the sound. Please try again.', 500);
        }
        \App\Services\Orders::set('push.sound', $url);
        return ['sound' => $url];
    }

    public function soundDelete(array $in): array
    {
        \App\Services\Orders::set('push.sound', '');
        return ['sound' => ''];
    }

    /** Params: endpoint, keys{p256dh, auth}, device */
    public function subscribe(array $in): array
    {
        return OrderPush::subscribe($this->me(), $in);
    }

    /** Params: endpoint (this phone) or id (a phone in the list) */
    public function unsubscribe(array $in): array
    {
        return !empty($in['id']) ? OrderPush::removeDevice($this->me(), (int) $in['id']) : OrderPush::unsubscribe($this->me(), (string) ($in['endpoint'] ?? ''));
    }

    public function test(array $in): array
    {
        return OrderPush::test($this->me());
    }
}
