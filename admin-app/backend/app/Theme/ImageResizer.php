<?php
/**
 * ImageResizer: makes the smaller copy of a picture that a page asks for with ?width=360 / ?height=48 / ?crop=center,
 * keeps it on disk, and serves it. Same idea as Shopify's image CDN, but on your own server.
 */

declare(strict_types=1);

namespace App\Theme;

final class ImageResizer
{
    private const MAX_SIDE = 5760;
    private const MAX_PIXELS = 40_000_000;
    /** At most this many resized copies are kept per original picture (stops anyone filling the disk with ?width=1,2,3...). */
    private const MAX_VARIANTS = 60;

    /**
     * Snap a requested side up to the next step of a fixed ladder (about 10% apart), so ?width=533 and ?width=540
     * share one file and only a small, known set of sizes can ever be made.
     */
    public static function snap(int $px): int
    {
        if ($px <= 0) {
            return 0;
        }
        $step = 16;
        while ($step < $px && $step < self::MAX_SIDE) {
            $step = (int) ceil($step * 1.1 / 8) * 8;
        }
        return min(self::MAX_SIDE, $step);
    }

    /**
     * @param array{width?:int,height?:int,crop?:string,format?:string} $o
     * @return array{0:string,1:string}|null [file, mime] of the ready file
     */
    public static function variant(string $orig, array $o, bool $acceptWebp, string $cacheDir): ?array
    {
        $info = @getimagesize($orig);
        if ($info === false) {
            return null;
        }
        $type = $info[2];
        $mimeOf = [IMAGETYPE_JPEG => 'image/jpeg', IMAGETYPE_PNG => 'image/png', IMAGETYPE_GIF => 'image/gif', IMAGETYPE_WEBP => 'image/webp'];
        if (!isset($mimeOf[$type])) {
            return [$orig, (string) ($info['mime'] ?? 'application/octet-stream')];
        }
        $w = self::snap(isset($o['width']) ? max(0, min(self::MAX_SIDE, (int) $o['width'])) : 0);
        $h = self::snap(isset($o['height']) ? max(0, min(self::MAX_SIDE, (int) $o['height'])) : 0);
        $fmt = strtolower((string) ($o['format'] ?? ''));
        $ow = (int) $info[0];
        $oh = (int) $info[1];
        $same = ($w === 0 || $w >= $ow) && ($h === 0 || $h >= $oh);
        $wantWebp = function_exists('imagewebp') && ($fmt === 'webp' || ($fmt === '' && $acceptWebp && in_array($type, [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)));
        if ($same && !$wantWebp) {
            return [$orig, $mimeOf[$type]];
        }
        if ($type === IMAGETYPE_GIF) {
            return [$orig, 'image/gif'];       // animated pictures are left alone
        }
        $outType = $wantWebp ? IMAGETYPE_WEBP : $type;
        $ext = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'][$outType] ?? 'jpg';
        $crop = in_array($o['crop'] ?? '', ['center', 'top', 'bottom', 'left', 'right'], true) ? $o['crop'] : ($w && $h ? 'center' : '');
        $key = sha1($orig . '|' . filemtime($orig) . "|$w|$h|$crop|$ext|2"); // |2: new name, so broken 1x1 copies made before the fix are not reused
        $own = sha1($orig);                                          // one folder per original picture
        $dir = rtrim($cacheDir, '/') . '/' . substr($own, 0, 2) . '/' . $own;
        $file = $dir . '/' . $key . '.' . $ext;
        $mime = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'][$ext];
        if (is_file($file)) {
            return [$file, $mime];
        }
        if (is_dir($dir) && count(glob($dir . '/*') ?: []) >= self::MAX_VARIANTS) {
            return [$orig, $mimeOf[$type]];                          // enough sizes of this picture already: send the original
        }
        if ($ow * $oh > self::MAX_PIXELS) {
            return [$orig, $mimeOf[$type]];
        }
        @ini_set('memory_limit', '512M');
        $src = match ($type) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($orig),
            IMAGETYPE_PNG => @imagecreatefrompng($orig),
            IMAGETYPE_WEBP => @imagecreatefromwebp($orig),
            default => false,
        };
        if (!$src) {
            return [$orig, $mimeOf[$type]];
        }
        // target size: never bigger than the original
        if ($w && $h) {
            $tw = min($w, $ow);
            $th = min($h, $oh);
            $scale = max($tw / $ow, $th / $oh);
            $cw = (int) round($tw / $scale);
            $ch = (int) round($th / $scale);
            $sx = match ($crop) { 'left' => 0, 'right' => $ow - $cw, default => (int) (($ow - $cw) / 2) };
            $sy = match ($crop) { 'top' => 0, 'bottom' => $oh - $ch, default => (int) (($oh - $ch) / 2) };
        } else {
            // no size asked (only a format change): keep the original size
            $scale = $w ? min(1, $w / $ow) : ($h ? min(1, $h / $oh) : 1);
            $tw = max(1, (int) round($ow * $scale));
            $th = max(1, (int) round($oh * $scale));
            $cw = $ow;
            $ch = $oh;
            $sx = $sy = 0;
        }
        $dst = imagecreatetruecolor($tw, $th);
        if ($outType !== IMAGETYPE_JPEG) {
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
            imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
        }
        imagecopyresampled($dst, $src, 0, 0, max(0, $sx), max(0, $sy), $tw, $th, max(1, $cw), max(1, $ch));
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            imagedestroy($src);
            imagedestroy($dst);
            return [$orig, $mimeOf[$type]];
        }
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $ok = match ($outType) {
            IMAGETYPE_WEBP => imagewebp($dst, $tmp, 82),
            IMAGETYPE_PNG => imagepng($dst, $tmp, 6),
            default => imagejpeg($dst, $tmp, 85),
        };
        imagedestroy($src);
        imagedestroy($dst);
        if (!$ok) {
            @unlink($tmp);
            return [$orig, $mimeOf[$type]];
        }
        rename($tmp, $file);
        return [$file, $mime];
    }
}
