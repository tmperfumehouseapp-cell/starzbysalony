<?php
/**
 * Favicon: the shop's little picture in the browser tab and on the phone home screen (owner, 1 Dec 2026:
 * Admin > Online Store > Favicon). The owner uploads any logo; the empty or one-colour border around it is cut away
 * (so a small logo still fills the tab), it is put in a square (white or see-through), and every size is made:
 * favicon-32 / -48 / -192 / -512 PNG, apple-touch-icon (always on white) and favicon.ico (16, 32, 48).
 * Files: uploads/brand/ (never touched by a deploy). Setting "brand.favicon" = {"v": time, "bg": "white|none", "fill": "big|border"}.
 * Without an upload the TM PH mark in store/img/ is used (Front::icons()).
 */

declare(strict_types=1);

namespace App\Services;

final class Favicon
{
    private const DIR = '/uploads/brand';
    private const SIZES = [32, 48, 192, 512];

    /** @return array{custom:bool,v:int,bg:string,fill:string,files:array<string,string>} */
    public static function current(): array
    {
        $s = json_decode(Orders::get('brand.favicon', ''), true);
        $ok = is_array($s) && (int) ($s['v'] ?? 0) > 0 && is_file(PUBLIC_PATH . self::DIR . '/favicon-32.png');
        if (!$ok) {
            return ['custom' => false, 'v' => 2, 'bg' => 'white', 'fill' => 'big', 'files' => [
                '32' => '/store/img/favicon-32.png', '48' => '/store/img/favicon-48.png', '192' => '/store/img/icon-192.png',
                'apple' => '/store/img/apple-touch-icon.png', 'ico' => '/favicon.ico']];
        }
        $v = (int) $s['v'];
        $files = [];
        foreach (self::SIZES as $n) {
            $files[(string) $n] = self::DIR . '/favicon-' . $n . '.png';
        }
        $files['apple'] = self::DIR . '/apple-touch-icon.png';
        $files['ico'] = self::DIR . '/favicon.ico';
        return ['custom' => true, 'v' => $v, 'bg' => (string) ($s['bg'] ?? 'white'), 'fill' => (string) ($s['fill'] ?? 'big'), 'files' => $files];
    }

    /** The <link> tags for a page head. */
    public static function tags(): string
    {
        $c = self::current();
        $q = '?v=' . $c['v'];
        $f = $c['files'];
        return '<link rel="icon" href="' . $f['32'] . $q . '" type="image/png" sizes="32x32">'
            . '<link rel="icon" href="' . $f['48'] . $q . '" type="image/png" sizes="48x48">'
            . '<link rel="icon" href="' . $f['192'] . $q . '" type="image/png" sizes="192x192">'
            . '<link rel="icon" href="' . $f['ico'] . $q . '" sizes="any">'
            . '<link rel="apple-touch-icon" href="' . $f['apple'] . $q . '">';
    }

    /** A new logo: keeps the original (to redo it with other choices) and makes every size. */
    public static function upload(string $raw, string $bg, string $fill): array
    {
        $info = @getimagesizefromstring($raw);
        if ($info === false || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP], true)) {
            throw new \InvalidArgumentException('This file is not a usable picture. Use PNG, JPG, WEBP or GIF.');
        }
        if ($info[0] < 16 || $info[1] < 16 || $info[0] * $info[1] > 25_000_000) {
            throw new \InvalidArgumentException('The picture must be between 16 px and 5000 x 5000 px.');
        }
        self::dir();
        $src = @imagecreatefromstring($raw);
        if (!$src instanceof \GdImage) {
            throw new \InvalidArgumentException('This picture could not be read. Try a PNG.');
        }
        imagesavealpha($src, true);
        imagepng($src, PUBLIC_PATH . self::DIR . '/source.png');
        imagedestroy($src);
        return self::render($bg, $fill);
    }

    /** Makes all sizes again from the kept original with these choices. */
    public static function render(string $bg, string $fill): array
    {
        $bg = $bg === 'none' ? 'none' : 'white';
        $fill = $fill === 'border' ? 'border' : 'big';
        $file = PUBLIC_PATH . self::DIR . '/source.png';
        $src = is_file($file) ? @imagecreatefrompng($file) : false;
        if (!$src instanceof \GdImage) {
            throw new \InvalidArgumentException('Upload a logo first.');
        }
        $big = self::square(self::trim($src), 512, $bg, $fill === 'big' ? 0.04 : 0.12);
        foreach (self::SIZES as $n) {
            self::save(self::scaled($big, $n), PUBLIC_PATH . self::DIR . '/favicon-' . $n . '.png');
        }
        self::save(self::scaled(self::square(self::trim($src), 512, 'white', $fill === 'big' ? 0.08 : 0.14), 180), PUBLIC_PATH . self::DIR . '/apple-touch-icon.png');
        $ico = [];
        foreach ([16, 32, 48] as $n) {
            ob_start();
            imagepng(self::scaled($big, $n));
            $ico[$n] = (string) ob_get_clean();
        }
        file_put_contents(PUBLIC_PATH . self::DIR . '/favicon.ico', self::ico($ico));
        imagedestroy($src);
        Orders::set('brand.favicon', (string) json_encode(['v' => time(), 'bg' => $bg, 'fill' => $fill]));
        return self::current();
    }

    /** Back to the TM PH mark of the logo. */
    public static function reset(): array
    {
        Orders::set('brand.favicon', '');
        return self::current();
    }

    /** Cuts away the see-through or one-colour border, so the logo fills the square. */
    private static function trim(\GdImage $im): \GdImage
    {
        $w = imagesx($im);
        $h = imagesy($im);
        $corner = imagecolorsforindex($im, imagecolorat($im, 0, 0));
        $same = static function (array $c) use ($corner): bool {
            if ($c['alpha'] >= 110) {
                return true;                                   // (nearly) see-through
            }
            return $corner['alpha'] < 110 && abs($c['red'] - $corner['red']) + abs($c['green'] - $corner['green']) + abs($c['blue'] - $corner['blue']) < 40;
        };
        $x0 = $w;
        $y0 = $h;
        $x1 = -1;
        $y1 = -1;
        $step = max(1, (int) floor(max($w, $h) / 800));        // big pictures: look at every n-th pixel (fast enough)
        for ($y = 0; $y < $h; $y += $step) {
            for ($x = 0; $x < $w; $x += $step) {
                if (!$same(imagecolorsforindex($im, imagecolorat($im, $x, $y)))) {
                    $x0 = min($x0, $x);
                    $x1 = max($x1, $x);
                    $y0 = min($y0, $y);
                    $y1 = max($y1, $y);
                }
            }
        }
        if ($x1 < 0) {
            return $im;                                        // all one colour: keep it as it is
        }
        $x0 = max(0, $x0 - $step);
        $y0 = max(0, $y0 - $step);
        $x1 = min($w - 1, $x1 + $step);
        $y1 = min($h - 1, $y1 + $step);
        $out = imagecreatetruecolor($x1 - $x0 + 1, $y1 - $y0 + 1);
        self::clear($out);
        imagecopy($out, $im, 0, 0, $x0, $y0, $x1 - $x0 + 1, $y1 - $y0 + 1);
        return $out;
    }

    /** The logo in the middle of a square, $pad (share of the side) of space around it. */
    private static function square(\GdImage $im, int $side, string $bg, float $pad): \GdImage
    {
        $out = imagecreatetruecolor($side, $side);
        self::clear($out);
        if ($bg === 'white') {
            imagefill($out, 0, 0, imagecolorallocatealpha($out, 255, 255, 255, 0));
        }
        imagealphablending($out, true);
        $room = (int) round($side * (1 - 2 * $pad));
        $w = imagesx($im);
        $h = imagesy($im);
        $k = min($room / $w, $room / $h);
        $nw = max(1, (int) round($w * $k));
        $nh = max(1, (int) round($h * $k));
        imagecopyresampled($out, $im, (int) (($side - $nw) / 2), (int) (($side - $nh) / 2), 0, 0, $nw, $nh, $w, $h);
        imagesavealpha($out, true);
        return $out;
    }

    private static function scaled(\GdImage $im, int $n): \GdImage
    {
        $out = imagecreatetruecolor($n, $n);
        self::clear($out);
        imagecopyresampled($out, $im, 0, 0, 0, 0, $n, $n, imagesx($im), imagesy($im));
        imagesavealpha($out, true);
        return $out;
    }

    private static function clear(\GdImage $im): void
    {
        imagealphablending($im, false);
        imagesavealpha($im, true);
        imagefill($im, 0, 0, imagecolorallocatealpha($im, 255, 255, 255, 127));
    }

    private static function save(\GdImage $im, string $file): void
    {
        imagepng($im, $file, 9);
    }

    /** A .ico file holding PNG pictures (understood by every browser of the last 15 years). */
    private static function ico(array $pngs): string
    {
        $head = pack('vvv', 0, 1, count($pngs));
        $dir = '';
        $data = '';
        $offset = 6 + 16 * count($pngs);
        foreach ($pngs as $n => $png) {
            $dir .= pack('CCCCvvVV', $n >= 256 ? 0 : $n, $n >= 256 ? 0 : $n, 0, 0, 1, 32, strlen($png), $offset);
            $data .= $png;
            $offset += strlen($png);
        }
        return $head . $dir . $data;
    }

    private static function dir(): void
    {
        $d = PUBLIC_PATH . self::DIR;
        if (!is_dir($d) && !@mkdir($d, 0775, true) && !is_dir($d)) {
            throw new \RuntimeException('The folder for the logo could not be made on the server.');
        }
    }
}
