<?php
/**
 * Liquid: a small, safe template engine that reads the same {{ }} / {% %} syntax as Shopify Liquid.
 *
 * Safe on purpose:
 *   - Templates can only read the data given to them and call the filters listed below. They cannot run PHP,
 *     read files or reach the database by themselves.
 *   - Everything printed with {{ }} is HTML-escaped unless it is marked safe (|raw, |json, descriptions) -
 *     so a product name with <script> in it can never run.
 *   - Loops, output size, include depth and run time are limited, so a mistake cannot hang the server.
 *   - A broken tag prints a small HTML comment instead of stopping the whole page.
 *
 * Supported tags: if/elsif/else/unless, for (limit, offset, reversed, else, forloop.*), break, continue, assign, capture,
 *   case/when, include, render, comment, raw, schema (ignored), cycle, increment-free.
 * Plus 'custom tags' registered by the shop (for example "section").
 */

declare(strict_types=1);

namespace App\Liquid;

final class Liquid
{
    private const MAX_LOOPS   = 200000;
    private const MAX_OUTPUT  = 8_000_000;
    private const MAX_DEPTH   = 12;
    private const MAX_SECONDS = 6.0;

    /** @var callable(string):?string loads the source of a snippet / section by path, e.g. "snippets/price.liquid" */
    private $loader;
    /** @var array<string,callable> */
    private array $tags = [];
    /** @var array<string,callable> */
    private array $filters = [];
    /** @var array<string,array> parsed templates by hash */
    private static array $ast = [];

    private int $loops = 0;
    private float $started = 0.0;
    public array $errors = [];

    /** extra values filters may need (theme id for asset_url, money format ...) */
    public array $env = [];

    /** Values every template can read, even inside {% render %} (shop, facts, collections, settings ...). Set by the website before rendering. */
    public array $globals = [];

    public function __construct(callable $loader)
    {
        $this->loader = $loader;
        $this->filters = Filters::all($this);
    }

    /** Register a custom tag: fn(Liquid $l, string $args, array &$scopes): string */
    public function registerTag(string $name, callable $fn): void
    {
        $this->tags[$name] = $fn;
    }

    public function registerFilter(string $name, callable $fn): void
    {
        $this->filters[$name] = $fn;
    }

    public function render(string $source, array $vars = []): string
    {
        $this->loops = 0;
        $this->errors = [];
        $this->started = microtime(true);
        $scopes = [$vars];
        return $this->run($this->parse($source), $scopes, 0);
    }

    /** Render a snippet/section file by path with extra variables, in a fresh scope. */
    public function renderFile(string $path, array $vars, int $depth): string
    {
        $src = ($this->loader)($path);
        if ($src === null) {
            return $this->err('Could not find ' . $path);
        }
        $scopes = [$vars];
        return $this->run($this->parse($src), $scopes, $depth + 1);
    }

    // ------------------------------------------------------------------
    // Parsing
    // ------------------------------------------------------------------

    /** @return array<int,array> */
    public function parse(string $src): array
    {
        $key = sha1($src);
        if (isset(self::$ast[$key])) {
            return self::$ast[$key];
        }
        $tokens = $this->tokenize($src);
        $pos = 0;
        $tree = $this->parseBlock($tokens, $pos, []);
        if (count(self::$ast) > 400) {
            self::$ast = [];
        }
        return self::$ast[$key] = $tree;
    }

    /** @return array<int,array{0:string,1:string}> */
    private function tokenize(string $src): array
    {
        $out = [];
        $parts = preg_split('/(\{%-?[\s\S]*?-?%\}|\{\{-?[\s\S]*?-?\}\})/', $src, -1, PREG_SPLIT_DELIM_CAPTURE);
        $inRaw = false;
        $n = count($parts);
        for ($i = 0; $i < $n; $i++) {
            $p = $parts[$i];
            if ($p === '') {
                continue;
            }
            $isTag = str_starts_with($p, '{%');
            $isOut = str_starts_with($p, '{{');
            if ($inRaw) {
                if ($isTag && preg_match('/^\{%-?\s*endraw\s*-?%\}$/', $p)) {
                    $inRaw = false;
                } else {
                    $out[] = ['t', $p];
                }
                continue;
            }
            if (!$isTag && !$isOut) {
                $out[] = ['t', $p];
                continue;
            }
            $trimL = $p[2] === '-';
            $trimR = $p[strlen($p) - 3] === '-';
            $inner = trim(substr($p, $trimL ? 3 : 2, strlen($p) - ($trimL ? 3 : 2) - ($trimR ? 3 : 2)));
            if ($trimL && $out && $out[count($out) - 1][0] === 't') {
                $out[count($out) - 1][1] = rtrim($out[count($out) - 1][1]);
            }
            if ($isTag && preg_match('/^raw$/', $inner)) {
                $inRaw = true;
            } else {
                $out[] = [$isTag ? 'g' : 'o', $inner];
            }
            if ($trimR && isset($parts[$i + 1])) {
                $parts[$i + 1] = ltrim($parts[$i + 1]);
            }
        }
        return $out;
    }

    private function parseBlock(array $tokens, int &$pos, array $until): array
    {
        $nodes = [];
        $n = count($tokens);
        while ($pos < $n) {
            [$kind, $val] = $tokens[$pos];
            if ($kind === 't') {
                $nodes[] = ['t', $val];
                $pos++;
                continue;
            }
            if ($kind === 'o') {
                $nodes[] = ['o', $this->parseOutput($val)];
                $pos++;
                continue;
            }
            // tag
            [$name, $args] = $this->splitTag($val);
            if (in_array($name, $until, true)) {
                return $nodes;               // caller handles this tag
            }
            $pos++;
            switch ($name) {
                case 'comment':
                    $depth = 1;
                    while ($pos < $n && $depth > 0) {
                        if ($tokens[$pos][0] === 'g') {
                            [$nm] = $this->splitTag($tokens[$pos][1]);
                            $depth += $nm === 'comment' ? 1 : ($nm === 'endcomment' ? -1 : 0);
                        }
                        $pos++;
                    }
                    break;
                case 'schema':
                    while ($pos < $n && !($tokens[$pos][0] === 'g' && $this->splitTag($tokens[$pos][1])[0] === 'endschema')) {
                        $pos++;
                    }
                    $pos++;
                    break;
                case 'if':
                case 'unless':
                    $branches = [[$this->parseCond($args), $this->parseBlock($tokens, $pos, ['elsif', 'else', 'end' . $name])]];
                    $else = null;
                    while ($pos < $n) {
                        [$t, $a] = $this->splitTag($tokens[$pos][1]);
                        $pos++;
                        if ($t === 'elsif') {
                            $branches[] = [$this->parseCond($a), $this->parseBlock($tokens, $pos, ['elsif', 'else', 'end' . $name])];
                        } elseif ($t === 'else') {
                            $else = $this->parseBlock($tokens, $pos, ['end' . $name]);
                        } else {
                            break;
                        }
                    }
                    $nodes[] = [$name, $branches, $else];
                    break;
                case 'for':
                    if (!preg_match('/^(\w+)\s+in\s+(.+)$/s', $args, $m)) {
                        $nodes[] = ['err', 'Bad for tag: ' . $args];
                        $this->skipTo($tokens, $pos, 'endfor');
                        break;
                    }
                    $rest = $m[2];
                    $opts = ['limit' => null, 'offset' => null, 'reversed' => false];
                    if (preg_match('/\blimit\s*:\s*([^\s]+)/', $rest, $mm)) {
                        $opts['limit'] = $this->parseExpr($mm[1]);
                        $rest = str_replace($mm[0], '', $rest);
                    }
                    if (preg_match('/\boffset\s*:\s*([^\s]+)/', $rest, $mm)) {
                        $opts['offset'] = $this->parseExpr($mm[1]);
                        $rest = str_replace($mm[0], '', $rest);
                    }
                    if (preg_match('/\breversed\b/', $rest)) {
                        $opts['reversed'] = true;
                        $rest = preg_replace('/\breversed\b/', '', $rest);
                    }
                    $body = $this->parseBlock($tokens, $pos, ['else', 'endfor']);
                    $else = null;
                    if ($pos < $n && $this->splitTag($tokens[$pos][1])[0] === 'else') {
                        $pos++;
                        $else = $this->parseBlock($tokens, $pos, ['endfor']);
                    }
                    $pos++;
                    $nodes[] = ['for', $m[1], $this->parseExpr(trim($rest)), $opts, $body, $else];
                    break;
                case 'case':
                    $subject = $this->parseExpr($args);
                    $whens = [];
                    $else = null;
                    $this->parseBlock($tokens, $pos, ['when', 'else', 'endcase']);    // text before first when is ignored
                    while ($pos < $n) {
                        [$t, $a] = $this->splitTag($tokens[$pos][1]);
                        $pos++;
                        if ($t === 'when') {
                            $vals = array_map(fn($x) => $this->parseExpr(trim($x)), preg_split('/\s*(?:,|\bor\b)\s*/', $a) ?: []);
                            $whens[] = [$vals, $this->parseBlock($tokens, $pos, ['when', 'else', 'endcase'])];
                        } elseif ($t === 'else') {
                            $else = $this->parseBlock($tokens, $pos, ['when', 'endcase']);
                        } else {
                            break;
                        }
                    }
                    $nodes[] = ['case', $subject, $whens, $else];
                    break;
                case 'assign':
                    if (preg_match('/^([\w\-]+)\s*=\s*(.+)$/s', $args, $m)) {
                        $nodes[] = ['assign', $m[1], $this->parseOutput($m[2])];
                    } else {
                        $nodes[] = ['err', 'Bad assign: ' . $args];
                    }
                    break;
                case 'capture':
                    $body = $this->parseBlock($tokens, $pos, ['endcapture']);
                    $pos++;
                    $nodes[] = ['capture', trim($args), $body];
                    break;
                case 'include':
                case 'render':
                    if (preg_match('/^([\'"])(.+?)\1\s*(?:,\s*(.*))?$/s', $args, $m)) {
                        $nodes[] = [$name, $m[2], $this->parseNamedArgs($m[3] ?? '')];
                    } else {
                        $nodes[] = ['err', 'Bad ' . $name . ': ' . $args];
                    }
                    break;
                case 'echo':
                    $nodes[] = ['o', $this->parseOutput($args)];
                    break;
                case 'liquid':
                    // {% liquid ... %}: every line is a tag (comments start with #)
                    $lt = [];
                    foreach (preg_split('/\R/', $args) ?: [] as $line) {
                        $line = trim($line);
                        if ($line !== '' && $line[0] !== '#') {
                            $lt[] = ['g', $line];
                        }
                    }
                    $lp = 0;
                    foreach ($this->parseBlock($lt, $lp, []) as $nd) {
                        $nodes[] = $nd;
                    }
                    break;
                case 'stylesheet':
                case 'javascript':
                    $txt = '';
                    while ($pos < $n && !($tokens[$pos][0] === 'g' && $this->splitTag($tokens[$pos][1])[0] === 'end' . $name)) {
                        $txt .= $tokens[$pos][0] === 'g' ? '{% ' . $tokens[$pos][1] . ' %}' : ($tokens[$pos][0] === 'o' ? '{{ ' . $tokens[$pos][1] . ' }}' : $tokens[$pos][1]);
                        $pos++;
                    }
                    $pos++;
                    $el = $name === 'stylesheet' ? 'style' : 'script';
                    $nodes[] = ['t', '<' . $el . '>' . $txt . '</' . $el . '>'];
                    break;
                case 'paginate':
                    $body = $this->parseBlock($tokens, $pos, ['endpaginate']);
                    $pos++;
                    foreach ($body as $nd) {
                        $nodes[] = $nd;
                    }
                    break;
                case 'break':
                case 'continue':
                    $nodes[] = [$name];
                    break;
                case 'cycle':
                    $nodes[] = ['cycle', array_map(fn($x) => $this->parseExpr(trim($x)), explode(',', $args))];
                    break;
                default:
                    if (isset($this->tags[$name])) {
                        $nodes[] = ['tag', $name, $args];
                    } else {
                        $nodes[] = ['err', 'Unknown tag: ' . $name];
                    }
            }
        }
        return $nodes;
    }

    private function skipTo(array $tokens, int &$pos, string $endTag): void
    {
        $n = count($tokens);
        while ($pos < $n) {
            if ($tokens[$pos][0] === 'g' && $this->splitTag($tokens[$pos][1])[0] === $endTag) {
                $pos++;
                return;
            }
            $pos++;
        }
    }

    /** @return array{0:string,1:string} */
    private function splitTag(string $v): array
    {
        if (preg_match('/^(\w+)\s*(.*)$/s', $v, $m)) {
            return [$m[1], trim($m[2])];
        }
        return ['', $v];
    }

    private function parseNamedArgs(string $s): array
    {
        $out = [];
        foreach ($this->splitTop($s, ',') as $part) {
            if (preg_match('/^\s*(\w+)\s*:\s*(.+)$/s', $part, $m)) {
                $out[$m[1]] = $this->parseExpr(trim($m[2]));
            }
        }
        return $out;
    }

    /** Output expression: value then | filters. */
    private function parseOutput(string $s): array
    {
        $parts = $this->splitTop($s, '|');
        $expr = $this->parseExpr(trim((string) array_shift($parts)));
        $filters = [];
        foreach ($parts as $f) {
            $f = trim($f);
            if ($f === '') {
                continue;
            }
            $name = $f;
            $args = [];
            $named = [];
            if (preg_match('/^(\w+)\s*:\s*(.*)$/s', $f, $m)) {
                $name = $m[1];
                foreach ($this->splitTop($m[2], ',') as $a) {
                    if (preg_match('/^\s*(\w+)\s*:\s*(.+)$/s', $a, $mm)) {
                        $named[$mm[1]] = $this->parseExpr(trim($mm[2]));
                    } else {
                        $args[] = $this->parseExpr(trim($a));
                    }
                }
            }
            $filters[] = [$name, $args, $named];
        }
        return [$expr, $filters];
    }

    /** Split on a separator that is not inside quotes, brackets or parentheses. */
    private function splitTop(string $s, string $sep): array
    {
        $out = [];
        $cur = '';
        $q = '';
        $depth = 0;
        $len = strlen($s);
        for ($i = 0; $i < $len; $i++) {
            $c = $s[$i];
            if ($q !== '') {
                $cur .= $c;
                if ($c === $q) {
                    $q = '';
                }
                continue;
            }
            if ($c === '"' || $c === "'") {
                $q = $c;
                $cur .= $c;
            } elseif ($c === '[' || $c === '(') {
                $depth++;
                $cur .= $c;
            } elseif ($c === ']' || $c === ')') {
                $depth--;
                $cur .= $c;
            } elseif ($c === $sep && $depth === 0) {
                if ($sep === '|' && ($s[$i + 1] ?? '') === '|') {     // "||" is not a filter bar
                    $cur .= $c;
                    continue;
                }
                $out[] = $cur;
                $cur = '';
            } else {
                $cur .= $c;
            }
        }
        $out[] = $cur;
        return $out;
    }

    /** Expression -> ['l', value] | ['v', [segments]] | ['r', a, b] */
    private function parseExpr(string $s): array
    {
        $s = trim($s);
        if ($s === '') {
            return ['l', null];
        }
        if (preg_match('/^([\'"])(.*)\1$/s', $s, $m)) {
            return ['l', $m[2]];
        }
        if (preg_match('/^-?\d+$/', $s)) {
            return ['l', (int) $s];
        }
        if (preg_match('/^-?\d*\.\d+$/', $s)) {
            return ['l', (float) $s];
        }
        $low = strtolower($s);
        if ($low === 'true') {
            return ['l', true];
        }
        if ($low === 'false') {
            return ['l', false];
        }
        if ($low === 'nil' || $low === 'null') {
            return ['l', null];
        }
        if ($low === 'empty' || $low === 'blank') {
            return ['e'];
        }
        if (preg_match('/^\(\s*(.+?)\s*\.\.\s*(.+?)\s*\)$/s', $s, $m)) {
            return ['r', $this->parseExpr($m[1]), $this->parseExpr($m[2])];
        }
        // variable path: a.b[0]["c"].d
        $segs = [];
        $i = 0;
        $len = strlen($s);
        if (!preg_match('/^[A-Za-z_][\w\-]*/', $s, $m)) {
            return ['l', null];
        }
        $segs[] = ['l', $m[0]];
        $i = strlen($m[0]);
        while ($i < $len) {
            if ($s[$i] === '.') {
                if (!preg_match('/\G\.([\w\-]+\??)/', $s, $m, 0, $i)) {
                    break;
                }
                $segs[] = ['l', $m[1]];
                $i += strlen($m[0]);
            } elseif ($s[$i] === '[') {
                $depth = 1;
                $j = $i + 1;
                $q = '';
                while ($j < $len && $depth > 0) {
                    $c = $s[$j];
                    if ($q !== '') {
                        if ($c === $q) {
                            $q = '';
                        }
                    } elseif ($c === '"' || $c === "'") {
                        $q = $c;
                    } elseif ($c === '[') {
                        $depth++;
                    } elseif ($c === ']') {
                        $depth--;
                    }
                    $j++;
                }
                $segs[] = $this->parseExpr(substr($s, $i + 1, $j - $i - 2));
                $i = $j;
            } else {
                break;
            }
        }
        return ['v', $segs];
    }

    /** Condition -> ['or'|'and', [parts]] | ['cmp', a, op, b] | ['x', expr] */
    private function parseCond(string $s): array
    {
        foreach (['or', 'and'] as $word) {
            $parts = $this->splitWord($s, $word);
            if (count($parts) > 1) {
                return [$word, array_map(fn($p) => $this->parseCond($p), $parts)];
            }
        }
        if (preg_match('/^(.+?)\s*(==|!=|<>|<=|>=|<|>|\bcontains\b)\s*(.+)$/s', $s, $m)) {
            return ['cmp', $this->parseExpr($m[1]), $m[2] === '<>' ? '!=' : $m[2], $this->parseExpr($m[3])];
        }
        return ['x', $this->parseExpr($s)];
    }

    /** Split on a whole word (and/or) outside quotes. */
    private function splitWord(string $s, string $word): array
    {
        $out = [];
        $cur = '';
        $q = '';
        $len = strlen($s);
        $wl = strlen($word);
        for ($i = 0; $i < $len; $i++) {
            $c = $s[$i];
            if ($q !== '') {
                $cur .= $c;
                if ($c === $q) {
                    $q = '';
                }
                continue;
            }
            if ($c === '"' || $c === "'") {
                $q = $c;
                $cur .= $c;
                continue;
            }
            if (($i === 0 || ctype_space($s[$i - 1])) && substr($s, $i, $wl) === $word && ($i + $wl < $len && ctype_space($s[$i + $wl]))) {
                $out[] = $cur;
                $cur = '';
                $i += $wl;
                continue;
            }
            $cur .= $c;
        }
        $out[] = $cur;
        return $out;
    }

    // ------------------------------------------------------------------
    // Running
    // ------------------------------------------------------------------

    private function run(array $nodes, array &$scopes, int $depth): string
    {
        $out = '';
        foreach ($nodes as $node) {
            if (microtime(true) - $this->started > self::MAX_SECONDS) {
                return $out . $this->err('The page took too long to build and was stopped.');
            }
            switch ($node[0]) {
                case 't':
                    $out .= $node[1];
                    break;
                case 'o':
                    $v = $this->evalOutput($node[1], $scopes);
                    $out .= $this->toHtml($v);
                    break;
                case 'if':
                case 'unless':
                    $done = false;
                    foreach ($node[1] as [$cond, $body]) {
                        $t = $this->truthy($this->evalCond($cond, $scopes));
                        if ($node[0] === 'unless') {
                            $t = !$t;
                        }
                        if ($t) {
                            $out .= $this->run($body, $scopes, $depth);
                            $done = true;
                            break;
                        }
                    }
                    if (!$done && $node[2] !== null) {
                        $out .= $this->run($node[2], $scopes, $depth);
                    }
                    break;
                case 'for':
                    $out .= $this->runFor($node, $scopes, $depth);
                    break;
                case 'break':
                    throw new LoopSignal('break');
                case 'continue':
                    throw new LoopSignal('continue');
                case 'assign':
                    $scopes[0][$node[1]] = $this->evalOutput($node[2], $scopes);
                    break;
                case 'capture':
                    $scopes[0][$node[1]] = new SafeString($this->run($node[2], $scopes, $depth));
                    break;
                case 'case':
                    $subject = $this->eval($node[1], $scopes);
                    $hit = false;
                    foreach ($node[2] as [$vals, $body]) {
                        foreach ($vals as $v) {
                            if ($this->equals($subject, $this->eval($v, $scopes))) {
                                $out .= $this->run($body, $scopes, $depth);
                                $hit = true;
                                break 2;
                            }
                        }
                    }
                    if (!$hit && $node[3] !== null) {
                        $out .= $this->run($node[3], $scopes, $depth);
                    }
                    break;
                case 'include':
                case 'render':
                    if ($depth >= self::MAX_DEPTH) {
                        $out .= $this->err('Too many nested includes in ' . $node[1]);
                        break;
                    }
                    $args = [];
                    foreach ($node[2] as $k => $e) {
                        $args[$k] = $this->eval($e, $scopes);
                    }
                    $name = $node[1];
                    $path = str_contains($name, '/') ? $name : 'snippets/' . $name;
                    if (!str_ends_with($path, '.liquid')) {
                        $path .= '.liquid';
                    }
                    if ($node[0] === 'include') {
                        $merged = $scopes;
                        array_unshift($merged, $args);
                        $src = ($this->loader)($path);
                        $out .= $src === null ? $this->err('Could not find ' . $path) : $this->run($this->parse($src), $merged, $depth + 1);
                        // keep variables the snippet assigned
                        foreach ($merged[0] as $k => $v) {
                            if (!array_key_exists($k, $args)) {
                                $scopes[0][$k] = $v;
                            }
                        }
                    } else {
                        $out .= $this->renderFile($path, $args + ['__root' => $scopes[count($scopes) - 1]['__root'] ?? null], $depth);
                    }
                    break;
                case 'cycle':
                    $i = $scopes[0]['__cycle'][count($node[1])] ?? 0;
                    $out .= $this->toHtml($this->eval($node[1][$i % count($node[1])], $scopes));
                    $scopes[0]['__cycle'][count($node[1])] = $i + 1;
                    break;
                case 'tag':
                    $out .= (string) ($this->tags[$node[1]])($this, $node[2], $scopes, $depth);
                    break;
                case 'err':
                    $out .= $this->err($node[1]);
                    break;
            }
            if (strlen($out) > self::MAX_OUTPUT) {
                return substr($out, 0, self::MAX_OUTPUT) . $this->err('The page is too big and was cut.');
            }
        }
        return $out;
    }

    private function runFor(array $node, array &$scopes, int $depth): string
    {
        [, $var, $collExpr, $opts, $body, $else] = $node;
        $items = $this->eval($collExpr, $scopes);
        if ($items instanceof \Traversable) {
            $items = iterator_to_array($items, false);
        }
        if (is_string($items) || !is_array($items)) {
            $items = [];
        } elseif (!array_is_list($items)) {
            $items = array_map(null, array_keys($items), array_values($items));     // hash -> [key, value] pairs
        }
        $offset = $opts['offset'] ? max(0, (int) $this->eval($opts['offset'], $scopes)) : 0;
        $limit  = $opts['limit'] ? max(0, (int) $this->eval($opts['limit'], $scopes)) : null;
        $items = array_slice($items, $offset, $limit);
        if ($opts['reversed']) {
            $items = array_reverse($items);
        }
        if (!$items) {
            return $else !== null ? $this->run($else, $scopes, $depth) : '';
        }
        $out = '';
        $len = count($items);
        array_unshift($scopes, []);
        foreach ($items as $i => $item) {
            if (++$this->loops > self::MAX_LOOPS) {
                $out .= $this->err('Too many loop steps; the loop was stopped.');
                break;
            }
            $scopes[0][$var] = $item;
            $scopes[0]['forloop'] = [
                'index' => $i + 1, 'index0' => $i, 'first' => $i === 0, 'last' => $i === $len - 1,
                'length' => $len, 'rindex' => $len - $i, 'rindex0' => $len - $i - 1,
            ];
            try {
                $out .= $this->run($body, $scopes, $depth);
            } catch (LoopSignal $s) {
                if ($s->getMessage() === 'break') {
                    break;
                }
            }
            if (strlen($out) > self::MAX_OUTPUT) {
                break;
            }
        }
        // assigns made inside the loop stay visible after it (like Shopify)
        $inner = array_shift($scopes);
        foreach ($inner as $k => $v) {
            if ($k !== $var && $k !== 'forloop') {
                $scopes[0][$k] = $v;
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // Values
    // ------------------------------------------------------------------

    public function eval(array $e, array &$scopes): mixed
    {
        switch ($e[0]) {
            case 'l':
                return $e[1];
            case 'e':
                return new EmptyValue();
            case 'r':
                $a = (int) $this->eval($e[1], $scopes);
                $b = (int) $this->eval($e[2], $scopes);
                if ($b - $a > 10000) {
                    $b = $a + 10000;
                }
                return $a <= $b ? range($a, $b) : [];
            case 'v':
                $first = $this->eval($e[1][0], $scopes);
                $val = null;
                $found = false;
                foreach ($scopes as $sc) {
                    if (array_key_exists($first, $sc)) {
                        $val = $sc[$first];
                        $found = true;
                        break;
                    }
                }
                if (!$found && array_key_exists($first, $this->globals)) {
                    $val = $this->globals[$first];
                    $found = true;
                }
                if (!$found) {
                    return null;
                }
                if ($val instanceof \Closure) {
                    $val = $val();
                }
                for ($i = 1, $n = count($e[1]); $i < $n; $i++) {
                    $val = $this->index($val, $this->eval($e[1][$i], $scopes));
                    if ($val === null) {
                        return null;
                    }
                }
                return $val;
        }
        return null;
    }

    /** Read one step: value.key (arrays, drops, and size/first/last). */
    public function index(mixed $val, mixed $key): mixed
    {
        if ($val instanceof \Closure) {
            $val = $val();
        }
        if ($val instanceof SafeString) {
            $val = $val->value;
        }
        if ($val instanceof Drop) {
            $r = $val->liquidGet((string) $key);
            return $r instanceof \Closure ? $r() : $r;
        }
        if (is_array($val)) {
            if (array_key_exists($key, $val)) {
                $r = $val[$key];
                return $r instanceof \Closure ? $r() : $r;
            }
            if ($key === 'size') {
                return count($val);
            }
            if ($key === 'first' && array_is_list($val)) {
                return $val[0] ?? null;
            }
            if ($key === 'last' && array_is_list($val)) {
                return $val ? $val[count($val) - 1] : null;
            }
            return null;
        }
        if (is_string($val) && $key === 'size') {
            return mb_strlen($val);
        }
        return null;
    }

    private function evalOutput(array $o, array &$scopes): mixed
    {
        [$expr, $filters] = $o;
        $v = $this->eval($expr, $scopes);
        foreach ($filters as [$name, $args, $named]) {
            if (!isset($this->filters[$name])) {
                $this->err('Unknown filter: ' . $name);
                continue;
            }
            $a = [];
            foreach ($args as $x) {
                $a[] = $this->eval($x, $scopes);
            }
            if ($named) {
                $nm = [];
                foreach ($named as $k => $x) {
                    $nm[$k] = $this->eval($x, $scopes);
                }
                $a[] = $nm;
            }
            try {
                $v = ($this->filters[$name])($v, ...$a);
            } catch (\Throwable $e) {
                $this->err('Filter ' . $name . ': ' . $e->getMessage());
            }
        }
        return $v;
    }

    private function evalCond(array $c, array &$scopes): mixed
    {
        switch ($c[0]) {
            case 'or':
                foreach ($c[1] as $p) {
                    if ($this->truthy($this->evalCond($p, $scopes))) {
                        return true;
                    }
                }
                return false;
            case 'and':
                foreach ($c[1] as $p) {
                    if (!$this->truthy($this->evalCond($p, $scopes))) {
                        return false;
                    }
                }
                return true;
            case 'cmp':
                $a = $this->eval($c[1], $scopes);
                $b = $this->eval($c[3], $scopes);
                return match ($c[2]) {
                    '==' => $this->equals($a, $b),
                    '!=' => !$this->equals($a, $b),
                    '<'  => $this->num($a) !== null && $this->num($b) !== null && $this->num($a) < $this->num($b),
                    '>'  => $this->num($a) !== null && $this->num($b) !== null && $this->num($a) > $this->num($b),
                    '<=' => $this->num($a) !== null && $this->num($b) !== null && $this->num($a) <= $this->num($b),
                    '>=' => $this->num($a) !== null && $this->num($b) !== null && $this->num($a) >= $this->num($b),
                    'contains' => $this->contains($a, $b),
                    default => false,
                };
            default:
                return $this->eval($c[1], $scopes);
        }
    }

    public function truthy(mixed $v): bool
    {
        if ($v instanceof SafeString) {
            return true;
        }
        return $v !== null && $v !== false;
    }

    private function num(mixed $v): int|float|null
    {
        if ($v instanceof SafeString) {
            $v = $v->value;
        }
        return is_int($v) || is_float($v) ? $v : (is_string($v) && is_numeric($v) ? $v + 0 : null);
    }

    private function equals(mixed $a, mixed $b): bool
    {
        if ($a instanceof EmptyValue && $b instanceof EmptyValue) {
            return true;
        }
        if ($b instanceof EmptyValue) {
            return $a === '' || $a === [] || $a === null || ($a instanceof SafeString && $a->value === '');
        }
        if ($a instanceof EmptyValue) {
            return $this->equals($b, $a);
        }
        if ($a instanceof SafeString) {
            $a = $a->value;
        }
        if ($b instanceof SafeString) {
            $b = $b->value;
        }
        if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b))) {
            return $a == $b;
        }
        return $a === $b;
    }

    private function contains(mixed $a, mixed $b): bool
    {
        if ($a instanceof SafeString) {
            $a = $a->value;
        }
        if ($b instanceof SafeString) {
            $b = $b->value;
        }
        if (is_string($a)) {
            return $b !== null && $b !== '' && str_contains($a, (string) $b);
        }
        if (is_array($a)) {
            foreach ($a as $x) {
                if ($this->equals($x, $b)) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Value -> text for the page (escaped unless marked safe). */
    public function toHtml(mixed $v): string
    {
        if ($v instanceof SafeString) {
            return $v->value;
        }
        return htmlspecialchars($this->toText($v), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public function toText(mixed $v): string
    {
        if ($v === null || $v === false) {
            return '';
        }
        if ($v === true) {
            return 'true';
        }
        if ($v instanceof SafeString) {
            return $v->value;
        }
        if ($v instanceof EmptyValue) {
            return '';
        }
        if (is_array($v)) {
            return implode('', array_map(fn($x) => is_array($x) ? '' : $this->toText($x), $v));
        }
        if (is_float($v)) {
            return rtrim(rtrim(number_format($v, 10, '.', ''), '0'), '.');
        }
        return is_scalar($v) ? (string) $v : '';
    }

    public function err(string $msg): string
    {
        $this->errors[] = $msg;
        if (count($this->errors) > 50) {
            array_shift($this->errors);
        }
        return '<!-- Liquid error: ' . str_replace('--', '- -', htmlspecialchars($msg, ENT_QUOTES, 'UTF-8')) . ' -->';
    }
}