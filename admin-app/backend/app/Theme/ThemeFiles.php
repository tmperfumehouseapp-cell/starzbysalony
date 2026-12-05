<?php
/**
 * ThemeFiles: finds the theme's files (backend/theme/...), compiles templates to PHP once and keeps them in storage/compiled.
 */

declare(strict_types=1);

namespace App\Theme;

final class ThemeFiles
{
    private string $root;
    private string $cache;
    private Compiler $compiler;
    /** @var array<string,\Closure> */
    private array $closures = [];
    /** @var array<string,array> */
    private array $schemas = [];
    /** @var array<string,mixed> */
    private array $jsons = [];

    public function __construct(string $root, string $cacheDir)
    {
        $this->root = rtrim($root, '/');
        $this->cache = rtrim($cacheDir, '/');
        $this->compiler = new Compiler();
    }

    public function root(): string
    {
        return $this->root;
    }

    public function path(string $rel): ?string
    {
        if ($rel === '' || str_contains($rel, '..') || str_contains($rel, "\0") || $rel[0] === '/') {
            return null;
        }
        $p = $this->root . '/' . $rel;
        return is_file($p) ? $p : null;
    }

    public function exists(string $rel): bool
    {
        return $this->path($rel) !== null;
    }

    public function read(string $rel): ?string
    {
        $p = $this->path($rel);
        if ($p === null) {
            return null;
        }
        $s = file_get_contents($p);
        return $s === false ? null : $s;
    }

    /** The compiled template for "snippets/price.liquid" etc. */
    public function template(string $rel): ?\Closure
    {
        if (isset($this->closures[$rel])) {
            return $this->closures[$rel];
        }
        $p = $this->path($rel);
        if ($p === null) {
            return null;
        }
        $mt = (int) filemtime($p);
        $php = $this->cache . '/' . preg_replace('/[^A-Za-z0-9_.-]+/', '_', $rel) . '.' . $mt . '.php';
        if (!is_file($php)) {
            if (!is_dir($this->cache)) {
                @mkdir($this->cache, 0775, true);
            }
            $code = $this->compiler->compile((string) file_get_contents($p), $rel);
            $tmp = $php . '.' . bin2hex(random_bytes(4)) . '.tmp';
            file_put_contents($tmp, $code);
            rename($tmp, $php);
            foreach (glob($this->cache . '/' . preg_replace('/[^A-Za-z0-9_.-]+/', '_', $rel) . '.*.php') ?: [] as $old) {
                if ($old !== $php) {
                    @unlink($old);
                }
            }
        }
        $fn = require $php;
        return $this->closures[$rel] = $fn;
    }

    /** A template given as text (a "liquid" setting), compiled once and cached by its content. */
    public function textTemplate(string $src): \Closure
    {
        $key = 'text_' . md5($src);
        if (isset($this->closures[$key])) {
            return $this->closures[$key];
        }
        $php = $this->cache . '/' . $key . '.php';
        if (!is_file($php)) {
            if (!is_dir($this->cache)) {
                @mkdir($this->cache, 0775, true);
            }
            $tmp = $php . '.' . bin2hex(random_bytes(4)) . '.tmp';
            file_put_contents($tmp, $this->compiler->compile($src, 'setting'));
            rename($tmp, $php);
        }
        return $this->closures[$key] = require $php;
    }

    /** The JSON inside {% schema %} ... {% endschema %} (empty array when there is none). */
    public function schema(string $rel): array
    {
        if (isset($this->schemas[$rel])) {
            return $this->schemas[$rel];
        }
        $src = $this->read($rel);
        $out = [];
        if ($src !== null && preg_match('/\{%-?\s*schema\s*-?%\}(.*?)\{%-?\s*endschema\s*-?%\}/s', $src, $m)) {
            $j = json_decode($m[1], true);
            $out = is_array($j) ? $j : [];
        }
        return $this->schemas[$rel] = $out;
    }

    /** A theme JSON file (templates/index.json ...). The /* comment * / header Shopify adds is removed. */
    public function json(string $rel): ?array
    {
        if (array_key_exists($rel, $this->jsons)) {
            return $this->jsons[$rel];
        }
        $s = $this->read($rel);
        if ($s === null) {
            return $this->jsons[$rel] = null;
        }
        $s = preg_replace('#^\s*/\*.*?\*/#s', '', $s) ?? $s;
        // Shopify allows whole-line // comments in theme JSON
        $s = preg_replace('#^[ \t]*//[^\n]*$#m', '', $s) ?? $s;
        $j = json_decode($s, true);
        return $this->jsons[$rel] = is_array($j) ? $j : null;
    }

    /** All files of one folder, e.g. list('sections') => ['header.liquid', ...] */
    public function list(string $dir): array
    {
        $out = [];
        foreach (glob($this->root . '/' . $dir . '/*') ?: [] as $f) {
            if (is_file($f)) {
                $out[] = basename($f);
            }
        }
        sort($out, SORT_STRING);
        return $out;
    }
}
