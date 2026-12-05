<?php
/**
 * ThemeAssets: builds the file Shopify builds for every theme - compiled_assets/styles.css, the CSS of all
 * {% stylesheet %} tags in sections, blocks and snippets (in that order, files sorted by name) - and finds files in assets/.
 */

declare(strict_types=1);

namespace App\Theme;

final class ThemeAssets
{
    public function __construct(private ThemeFiles $files, private string $cacheDir)
    {
    }

    /** Short fingerprint of the theme; changes whenever a theme file changes (used as ?v=). */
    public function version(): string
    {
        $root = $this->files->root();
        $key = '';
        foreach (['sections', 'blocks', 'snippets', 'assets', 'layout', 'templates', 'config'] as $d) {
            foreach (glob($root . '/' . $d . '/*') ?: [] as $f) {
                $key .= $f . filemtime($f) . ';';
            }
        }
        return substr(md5($key), 0, 10);
    }

    public function stylesPath(): string
    {
        return $this->compiled('stylesheet', 'css', "/* SHOPIFY_STYLESHEETS_VERSION: 1.0 */\n\n", 'CSS');
    }

    /** The JavaScript of all {% javascript %} tags (Shopify loads it as compiled_assets/scripts.js). */
    public function scriptsPath(): string
    {
        return $this->compiled('javascript', 'js', "/* SHOPIFY_JAVASCRIPT_VERSION: 1.0 */\n\n", 'JS');
    }

    /**
     * The sections, blocks and snippets the theme really uses: start at the layouts and templates and follow
     * {% render %}, {% section %}, {% sections %}, content_for 'block' and the section / block types in the JSON files.
     * @return array<string,true> keys like "sections/header", "blocks/_card", "snippets/price"
     */
    public function usedFiles(?array $ran = null): array
    {
        $used = [];
        $queue = [];
        $seenJson = [];
        $add = function (string $key) use (&$used, &$queue): void {
            if (!isset($used[$key])) {
                $used[$key] = true;
                $queue[] = $key;
            }
        };
        $json = function (string $rel) use (&$json, &$seenJson, $add): void {
            if (isset($seenJson[$rel])) {
                return;
            }
            $seenJson[$rel] = true;
            $j = $this->files->json($rel);
            if (!is_array($j)) {
                return;
            }
            $blocks = function (array $bs) use (&$blocks, $add): void {
                foreach ($bs as $b) {
                    if (!is_array($b)) {
                        continue;
                    }
                    $t = (string) ($b['type'] ?? '');
                    if ($t !== '' && $t[0] !== '@') {
                        $add('blocks/' . $t);
                    }
                    if (!empty($b['blocks']) && is_array($b['blocks'])) {
                        $blocks($b['blocks']);
                    }
                }
            };
            foreach ($j['sections'] ?? [] as $sec) {
                if (!is_array($sec)) {
                    continue;
                }
                $t = (string) ($sec['type'] ?? '');
                if ($t !== '' && $t[0] !== '@') {
                    $add('sections/' . $t);
                }
                if (!empty($sec['blocks']) && is_array($sec['blocks'])) {
                    $blocks($sec['blocks']);
                }
            }
        };
        $scan = function (string $src) use ($add, $json): void {
            if (preg_match_all('/\b(?:render|include)\s+[\'"]([\w\-.\/]+)[\'"]/', $src, $m)) {
                foreach ($m[1] as $n) {
                    $add('snippets/' . $n);
                }
            }
            if (preg_match_all('/\bsection\s+[\'"]([\w\-.\/]+)[\'"]/', $src, $m)) {
                foreach ($m[1] as $n) {
                    $add('sections/' . $n);
                }
            }
            if (preg_match_all('/\bsections\s+[\'"]([\w\-.\/]+)[\'"]/', $src, $m)) {
                foreach ($m[1] as $n) {
                    $json('sections/' . $n . '.json');
                }
            }
            if (preg_match_all('/content_for\s+[\'"]block[\'"]\s*,[^%]*?type\s*:\s*[\'"]([\w\-.\/]+)[\'"]/s', $src, $m)) {
                foreach ($m[1] as $n) {
                    $add('blocks/' . $n);
                }
            }
        };
        $dirs = ['layout', 'templates', 'templates/customers'];
        if ($ran !== null) {
            // one page: start from the files that were really rendered for it
            $dirs = [];
            foreach ($ran as $key) {
                $add($key);
            }
        }
        foreach ($dirs as $dir) {
            foreach ($this->files->list($dir) as $n) {
                if (str_ends_with($n, '.json')) {
                    $json($dir . '/' . $n);
                } elseif (str_ends_with($n, '.liquid')) {
                    $scan((string) $this->files->read($dir . '/' . $n));
                }
            }
        }
        for ($i = 0; $i < count($queue); $i++) {
            $key = $queue[$i];
            $rel = $key . '.liquid';
            if ($this->files->exists($rel)) {
                $scan((string) $this->files->read($rel));
            }
        }
        return $used;
    }

    /**
     * The CSS and JS of ONE page, like Shopify: only the files that page rendered (and the snippets and blocks they
     * name). Written as real files in cdn/compiled_assets so the web server can serve them without PHP.
     * @param list<string> $ran keys like "sections/header", "snippets/price"
     * @return array{css:string,js:string} public file names
     */
    public function pageAssets(array $ran): array
    {
        sort($ran);
        $ver = $this->version();
        $mapFile = $this->cacheDir . '/pageset.' . md5($ver . '|' . implode(',', $ran)) . '.json';
        $dir = PUBLIC_PATH . '/cdn/compiled_assets';
        if (is_file($mapFile)) {
            $m = json_decode((string) file_get_contents($mapFile), true);
            if (is_array($m) && isset($m['css'], $m['js']) && is_file($dir . '/' . $m['css']) && is_file($dir . '/' . $m['js'])) {
                return $m;
            }
        }
        // pieces that the theme loads on demand (quick view, cart drawer) are always available
        foreach ($this->files->list('snippets') as $n) {
            if (str_ends_with($n, '.liquid') && (str_starts_with($n, 'quick-add') || str_starts_with($n, 'cart-drawer'))) {
                $ran[] = 'snippets/' . substr($n, 0, -7);
            }
        }
        $used = $this->usedFiles($ran);
        $css = $this->minify($this->build('stylesheet', $used, "/* SHOPIFY_STYLESHEETS_VERSION: 1.0 */\n\n", 'CSS'));
        $js = $this->build('javascript', $used, "/* SHOPIFY_JAVASCRIPT_VERSION: 1.0 */\n\n", 'JS');
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return ['css' => '', 'js' => ''];
        }
        $out = ['css' => 'p-' . substr(md5($css), 0, 12) . '.css', 'js' => 'p-' . substr(md5($js), 0, 12) . '.js'];
        foreach (['css' => $css, 'js' => $js] as $k => $body) {
            $to = $dir . '/' . $out[$k];
            if (!is_file($to)) {
                $tmp = $to . '.' . bin2hex(random_bytes(4)) . '.tmp';
                file_put_contents($tmp, $body);
                rename($tmp, $to);
            }
        }
        if (!is_dir($this->cacheDir)) {
            @mkdir($this->cacheDir, 0775, true);
        }
        file_put_contents($mapFile, json_encode($out));
        return $out;
    }

    private function minify(string $css): string
    {
        return preg_replace(['~/\*.*?\*/~s', '~\s*\n\s*~', '~[ \t]{2,}~'], ['', ' ', ' '], $css) ?? $css;
    }

    /** The CSS or JS text of the given files, in Shopify's order (sections, blocks, snippets, each by name). */
    private function build(string $tag, array $used, string $head, string $label): string
    {
        $out = $head;
        foreach (['section' => 'sections', 'block' => 'blocks', 'snippet' => 'snippets'] as $kind => $dir) {
            $out .= "\n/* {$label} from {$kind} {$tag} tags */\n";
            $i = 0;
            foreach ($this->files->list($dir) as $n) {
                if (!str_ends_with($n, '.liquid') || !isset($used[$dir . '/' . substr($n, 0, -7)])) {
                    continue;
                }
                $src = (string) $this->files->read($dir . '/' . $n);
                if (!preg_match_all('/\{%-?\s*' . $tag . '\s*-?%\}(.*?)\{%-?\s*end' . $tag . '\s*-?%\}/s', $src, $m)) {
                    continue;
                }
                $nm = substr($n, 0, -7);
                $out .= "/* START_" . strtoupper($kind) . ":{$nm} (INDEX:" . $i++ . ") */\n" . implode("\n", $m[1]) . "\n/* END_" . strtoupper($kind) . ":{$nm} */\n\n";
            }
        }
        return $out;
    }

    private function compiled(string $tag, string $ext, string $head, string $label): string
    {
        $v = $this->version();
        $name = $tag === 'stylesheet' ? 'compiled_styles' : 'compiled_scripts';
        $p = $this->cacheDir . '/' . $name . '.' . $v . '.' . $ext;
        if (is_file($p)) {
            return $p;
        }
        if (!is_dir($this->cacheDir)) {
            @mkdir($this->cacheDir, 0775, true);
        }
        $out = $head;
        $used = $this->usedFiles();
        foreach (['section' => 'sections', 'block' => 'blocks', 'snippet' => 'snippets'] as $kind => $dir) {
            $out .= "\n/* {$label} from {$kind} {$tag} tags */\n";
            $names = $this->files->list($dir);
            $i = 0;
            foreach ($names as $n) {
                if (!str_ends_with($n, '.liquid')) {
                    continue;
                }
                // like Shopify: only files the theme really uses (a section nobody puts on a page adds no CSS or JS)
                if (!isset($used[$dir . '/' . substr($n, 0, -7)])) {
                    continue;
                }
                $src = (string) $this->files->read($dir . '/' . $n);
                if (!preg_match_all('/\{%-?\s*' . $tag . '\s*-?%\}(.*?)\{%-?\s*end' . $tag . '\s*-?%\}/s', $src, $m)) {
                    continue;
                }
                $nm = substr($n, 0, -7);
                $out .= "/* START_" . strtoupper($kind) . ":{$nm} (INDEX:" . $i++ . ") */\n" . implode("\n", $m[1]) . "\n/* END_" . strtoupper($kind) . ":{$nm} */\n\n";
            }
        }
        if ($tag === 'stylesheet') {
            $out = preg_replace(['~/\*.*?\*/~s', '~\s*\n\s*~', '~[ \t]{2,}~'], ['', ' ', ' '], $out) ?? $out;
        }
        $tmp = $p . '.' . bin2hex(random_bytes(4)) . '.tmp';
        file_put_contents($tmp, $out);
        rename($tmp, $p);
        foreach (glob($this->cacheDir . '/' . $name . '.*.' . $ext) ?: [] as $old) {
            if ($old !== $p) {
                @unlink($old);
            }
        }
        return $p;
    }

    /** @return array{0:string,1:string}|null [file path, mime] for /cdn/assets/NAME or /cdn/compiled_assets/styles.css */
    public function find(string $uri): ?array
    {
        if ($uri === '/cdn/compiled_assets/styles.css') {
            return [$this->stylesPath(), 'text/css; charset=utf-8'];
        }
        if ($uri === '/cdn/compiled_assets/scripts.js') {
            return [$this->scriptsPath(), 'text/javascript; charset=utf-8'];
        }
        if (preg_match('#^/cdn/assets/([A-Za-z0-9_.\-]+)$#', $uri, $m)) {
            $p = $this->files->path('assets/' . $m[1]);
            if ($p === null) {
                return null;
            }
            $ext = strtolower(pathinfo($p, PATHINFO_EXTENSION));
            $mime = [
                'css' => 'text/css; charset=utf-8', 'js' => 'text/javascript; charset=utf-8', 'json' => 'application/json',
                'svg' => 'image/svg+xml', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif',
                'webp' => 'image/webp', 'woff2' => 'font/woff2', 'woff' => 'font/woff', 'mp4' => 'video/mp4', 'ico' => 'image/x-icon',
            ][$ext] ?? 'application/octet-stream';
            return [$p, $mime];
        }
        return null;
    }
}