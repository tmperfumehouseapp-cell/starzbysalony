<?php
/**
 * "Break the ice" hero bottle photos (owner, 5 Dec 2026): the owner's own photo for the 20 / 50 / 100 ml card
 * (Admin > Online Store > Hero bottles). The photo is shown inside the ice card (blurred, as a hint) and as the
 * offer picture after the ice breaks. Without a photo the drawn bottle is used.
 * Files: uploads/ice/ (never touched by a deploy). Setting "ice.images" = {"20": {"f": "ice-20-123.png", "v": time}, ...}
 */

declare(strict_types=1);

namespace App\Services;

final class IceImages
{
    public const SIZES = [20, 50, 100];
    private const DIR = '/uploads/ice';
    private const MAX = 900;                                  // longest side in px

    /** @return array<string,array{url:string,v:int}> size => picture (only sizes that have one) */
    public static function all(): array
    {
        $s = json_decode(Orders::get('ice.images', ''), true);
        $out = [];
        $changed = false;
        foreach (self::SIZES as $n) {
            $f = is_array($s) && is_array($s[(string) $n] ?? null) ? (string) ($s[(string) $n]['f'] ?? '') : '';
            if ($f !== '' && preg_match('/^ice-\d+-\d+\.(png|webp)$/', $f) === 1 && is_file(PUBLIC_PATH . self::DIR . '/' . $f)) {
                if (empty($s[(string) $n]['t']) && self::retrim(PUBLIC_PATH . self::DIR . '/' . $f)) {
                    $s[(string) $n]['t'] = 1;                     // photos uploaded before: the empty border is cut once
                    $s[(string) $n]['v'] = time();
                    $changed = true;
                }
                $out[(string) $n] = ['url' => self::DIR . '/' . $f, 'v' => (int) $s[(string) $n]['v']];
            }
        }
        if ($changed) {
            Orders::set('ice.images', (string) json_encode($s));
        }
        return $out;
    }

    /** A new photo for one size: cut to a sensible size, kept with its see-through parts. */
    public static function upload(int $size, string $raw): array
    {
        if (!in_array($size, self::SIZES, true)) {
            throw new \InvalidArgumentException('Choose 20, 50 or 100 ml.');
        }
        $info = @getimagesizefromstring($raw);
        if ($info === false || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP], true)) {
            throw new \InvalidArgumentException('This file is not a usable picture. Use PNG, JPG or WEBP.');
        }
        if ($info[0] < 50 || $info[1] < 50 || $info[0] * $info[1] > 25_000_000) {
            throw new \InvalidArgumentException('The picture must be between 50 px and 5000 x 5000 px.');
        }
        $src = @imagecreatefromstring($raw);
        if (!$src instanceof \GdImage) {
            throw new \InvalidArgumentException('This picture could not be read. Try a PNG.');
        }
        $src = self::trim($src);                              // cut away the empty border, so the bottle fills the card
        $w = imagesx($src);
        $h = imagesy($src);
        $k = min(1.0, self::MAX / max($w, $h));
        $nw = max(1, (int) round($w * $k));
        $nh = max(1, (int) round($h * $k));
        $dst = imagecreatetruecolor($nw, $nh);
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        imagefill($dst, 0, 0, (int) imagecolorallocatealpha($dst, 255, 255, 255, 127));
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        imagedestroy($src);
        $d = PUBLIC_PATH . self::DIR;
        if (!is_dir($d) && !@mkdir($d, 0775, true) && !is_dir($d)) {
            throw new \RuntimeException('The folder for the pictures could not be made on the server.');
        }
        $v = time();
        $name = 'ice-' . $size . '-' . $v . '.png';
        if (!@imagepng($dst, $d . '/' . $name, 7)) {
            throw new \RuntimeException('The picture could not be saved on the server.');
        }
        imagedestroy($dst);
        $s = json_decode(Orders::get('ice.images', ''), true);
        $s = is_array($s) ? $s : [];
        $old = is_array($s[(string) $size] ?? null) ? (string) ($s[(string) $size]['f'] ?? '') : '';
        $s[(string) $size] = ['f' => $name, 'v' => $v, 't' => 1];
        Orders::set('ice.images', (string) json_encode($s));
        if ($old !== $name) {
            self::drop($old);
        }
        return self::all();
    }

    /** Back to the drawn bottle for one size. */
    public static function remove(int $size): array
    {
        $s = json_decode(Orders::get('ice.images', ''), true);
        $s = is_array($s) ? $s : [];
        $old = is_array($s[(string) $size] ?? null) ? (string) ($s[(string) $size]['f'] ?? '') : '';
        unset($s[(string) $size]);
        Orders::set('ice.images', $s === [] ? '' : (string) json_encode($s));
        self::drop($old);
        return self::all();
    }

    /** Cuts the border of a kept photo, in place. */
    private static function retrim(string $file): bool
    {
        $im = @imagecreatefrompng($file);
        if (!$im instanceof \GdImage) {
            return false;
        }
        imagesavealpha($im, true);
        $t = self::trim($im);
        $ok = $t === $im ? true : @imagepng($t, $file, 7);
        return $ok;
    }

    /** Cuts the see-through or one-colour border around the bottle (a little air is kept). */
    private static function trim(\GdImage $im): \GdImage
    {
        $w = imagesx($im);
        $h = imagesy($im);
        $corner = imagecolorsforindex($im, imagecolorat($im, 0, 0));
        $bg = static function (array $c) use ($corner): bool {
            if ($c['alpha'] >= 110) {
                return true;                                   // (nearly) see-through
            }
            return $corner['alpha'] < 110 && abs($c['red'] - $corner['red']) + abs($c['green'] - $corner['green']) + abs($c['blue'] - $corner['blue']) < 40;
        };
        $x0 = $w;
        $y0 = $h;
        $x1 = -1;
        $y1 = -1;
        $step = max(1, (int) floor(max($w, $h) / 800));
        for ($y = 0; $y < $h; $y += $step) {
            for ($x = 0; $x < $w; $x += $step) {
                if (!$bg(imagecolorsforindex($im, imagecolorat($im, $x, $y)))) {
                    $x0 = min($x0, $x);
                    $x1 = max($x1, $x);
                    $y0 = min($y0, $y);
                    $y1 = max($y1, $y);
                }
            }
        }
        if ($x1 < 0 || $x1 - $x0 < 20 || $y1 - $y0 < 20) {
            return $im;
        }
        $pad = (int) round(max($x1 - $x0, $y1 - $y0) * 0.03) + $step;
        $x0 = max(0, $x0 - $pad);
        $y0 = max(0, $y0 - $pad);
        $x1 = min($w - 1, $x1 + $pad);
        $y1 = min($h - 1, $y1 + $pad);
        $o = imagecreatetruecolor($x1 - $x0 + 1, $y1 - $y0 + 1);
        imagealphablending($o, false);
        imagesavealpha($o, true);
        imagefill($o, 0, 0, (int) imagecolorallocatealpha($o, 255, 255, 255, 127));
        imagecopy($o, $im, 0, 0, $x0, $y0, $x1 - $x0 + 1, $y1 - $y0 + 1);
        return $o;
    }

    private static function drop(string $f): void
    {
        if ($f !== '' && preg_match('/^ice-\d+-\d+\.(png|webp)$/', $f) === 1) {
            @unlink(PUBLIC_PATH . self::DIR . '/' . $f);
        }
    }
}
