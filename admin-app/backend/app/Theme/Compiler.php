<?php
/**
 * Compiler: turns one theme template (the same {{ }} / {% %} syntax your theme files are written in) into plain PHP.
 *
 * The PHP is written to storage/compiled/ once and then runs at full PHP speed. Nothing is parsed at request time.
 * Shopify behaviour that matters for an exact copy is kept: no auto-escaping, only nil/false are false, and/or are
 * evaluated right to left, {%- -%} whitespace control, forloop.*, {% render %} isolation.
 */

declare(strict_types=1);

namespace App\Theme;

final class Compiler
{
    /** block tags that keep their body untouched (not parsed as Liquid) */
    private const RAW_TAGS = ['raw', 'comment', 'schema', 'javascript', 'stylesheet', 'doc'];

    private int $uid = 0;
    private int $loopDepth = 0;

    /** @return string PHP source of a closure: function(Runtime $R, array $V): string */
    public function compile(string $src, string $name = ''): string
    {
        $tokens = $this->tokenize($src);
        $pos = 0;
        $nodes = $this->block($tokens, $pos, []);
        $code = $this->nodes($nodes);
        return "<?php\n// compiled from " . str_replace(["\n", '*/'], ' ', $name) . "\ndeclare(strict_types=1);\nreturn static function (\\App\\Theme\\Runtime \$R, array \$V): string {\n\$o = '';\n" . $code . "return \$o;\n};\n";
    }

    /** Raw bodies of {% schema %}, {% stylesheet %}, {% javascript %} for the theme builder. */
    public function extract(string $src, string $tag): array
    {
        $out = [];
        if (preg_match_all('/\{%-?\s*' . $tag . '\s*-?%\}(.*?)\{%-?\s*end' . $tag . '\s*-?%\}/s', $src, $m)) {
            $out = $m[1];
        }
        return $out;
    }

    // ------------------------------------------------------------------ tokenizer

    /** @return array<int,array{0:string,1:string,2?:bool}> ['t'=>text, 'g'=>tag, 'o'=>output] */
    private function tokenize(string $src): array
    {
        $out = [];
        $pos = 0;
        $len = strlen($src);
        $ltrim = false;
        $push = function (string $kind, string $val) use (&$out, &$ltrim): void {
            if ($kind === 't') {
                if ($ltrim) {
                    $val = ltrim($val);
                    $ltrim = false;
                }
                if ($val === '') {
                    return;
                }
            }
            $out[] = [$kind, $val];
        };
        while ($pos < $len) {
            if (!preg_match('/\{[%{]/', $src, $m, PREG_OFFSET_CAPTURE, $pos)) {
                $push('t', substr($src, $pos));
                break;
            }
            $start = $m[0][1];
            $isTag = $m[0][0] === '{%';
            $end = strpos($src, $isTag ? '%}' : '}}', $start + 2);
            if ($end === false) {
                $push('t', substr($src, $pos));
                break;
            }
            if ($start > $pos) {
                $push('t', substr($src, $pos, $start - $pos));
            }
            $inner = substr($src, $start + 2, $end - $start - 2);
            $pos = $end + 2;
            $trimL = $inner !== '' && $inner[0] === '-';
            $trimR = $inner !== '' && substr($inner, -1) === '-';
            if ($trimL) {
                $inner = substr($inner, 1);
            }
            if ($trimR) {
                $inner = substr($inner, 0, -1);
            }
            if ($trimL && $out && $out[count($out) - 1][0] === 't') {
                $out[count($out) - 1][1] = rtrim($out[count($out) - 1][1]);
                if ($out[count($out) - 1][1] === '') {
                    array_pop($out);
                }
            }
            $inner = trim($inner);
            if ($isTag) {
                $name = preg_match('/^(#|\w+)/', $inner, $nm) ? $nm[1] : '';
                if (in_array($name, self::RAW_TAGS, true)) {
                    // find the end tag; "comment" may nest
                    $re = '/\{%-?\s*(end' . $name . '|' . $name . ')\s*-?%\}/';
                    $depth = 1;
                    $scan = $pos;
                    $bodyEnd = $len;
                    $after = $len;
                    $endTrimR = false;
                    $endTrimL = false;
                    while (preg_match($re, $src, $em, PREG_OFFSET_CAPTURE, $scan)) {
                        $isEnd = str_starts_with($em[1][0], 'end');
                        if ($name === 'comment' && !$isEnd) {
                            $depth++;
                        } elseif ($isEnd) {
                            $depth--;
                        }
                        $scan = $em[0][1] + strlen($em[0][0]);
                        if ($depth === 0) {
                            $bodyEnd = $em[0][1];
                            $after = $scan;
                            $endTrimR = str_contains($em[0][0], '-%}');
                            $endTrimL = str_contains($em[0][0], '{%-');
                            break;
                        }
                    }
                    $body = substr($src, $pos, $bodyEnd - $pos);
                    if ($endTrimL) {
                        $body = rtrim($body);
                    }
                    $out[] = ['r', $name, $body, $trimR ? 'ltrim' : ''];
                    $pos = $after;
                    $ltrim = $endTrimR;
                    continue;
                }
                if ($trimR) {
                    $ltrim = true;
                }
                $out[] = ['g', $inner];
            } else {
                if ($trimR) {
                    $ltrim = true;
                }
                $out[] = ['o', $inner];
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------ parser

    private function tagName(string $v): array
    {
        if (preg_match('/^(#|\w+)\s*(.*)$/s', $v, $m)) {
            return [$m[1], trim($m[2])];
        }
        return ['', $v];
    }

    /** @param array<int,array> $tokens */
    private function block(array $tokens, int &$pos, array $until): array
    {
        $nodes = [];
        $n = count($tokens);
        while ($pos < $n) {
            $t = $tokens[$pos];
            if ($t[0] === 't') {
                $nodes[] = ['text', $t[1]];
                $pos++;
                continue;
            }
            if ($t[0] === 'o') {
                $nodes[] = ['out', $this->output($t[1])];
                $pos++;
                continue;
            }
            if ($t[0] === 'r') {
                $pos++;
                if ($t[1] === 'raw') {
                    $nodes[] = ['text', $t[2]];
                } elseif ($t[1] === 'stylesheet' || $t[1] === 'javascript' || $t[1] === 'schema') {
                    $nodes[] = ['asset', $t[1], $t[2]];
                }
                continue;
            }
            [$name, $args] = $this->tagName($t[1]);
            if (in_array($name, $until, true)) {
                return $nodes;
            }
            $pos++;
            switch ($name) {
                case '#':
                case '':
                    break;
                case 'if':
                case 'unless':
                    $first = $this->cond($args);
                    if ($name === 'unless') {
                        $first = ['not', $first];
                    }
                    $branches = [[$first, $this->block($tokens, $pos, ['elsif', 'else', 'end' . $name])]];
                    $else = null;
                    while ($pos < $n) {
                        [$tn, $ta] = $this->tagName($tokens[$pos][1] ?? '');
                        $pos++;
                        if ($tn === 'elsif') {
                            $branches[] = [$this->cond($ta), $this->block($tokens, $pos, ['elsif', 'else', 'end' . $name])];
                        } elseif ($tn === 'else') {
                            $else = $this->block($tokens, $pos, ['end' . $name]);
                        } else {
                            break;
                        }
                    }
                    $nodes[] = ['if', $branches, $else];
                    break;
                case 'case':
                    $subject = $this->expr($args);
                    $whens = [];
                    $else = null;
                    $this->block($tokens, $pos, ['when', 'else', 'endcase']);
                    while ($pos < $n) {
                        [$tn, $ta] = $this->tagName($tokens[$pos][1] ?? '');
                        $pos++;
                        if ($tn === 'when') {
                            $vals = [];
                            foreach ($this->split($ta, ',') as $part) {
                                foreach ($this->splitWord($part, 'or') as $one) {
                                    if (trim($one) !== '') {
                                        $vals[] = $this->expr($one);
                                    }
                                }
                            }
                            $whens[] = [$vals, $this->block($tokens, $pos, ['when', 'else', 'endcase'])];
                        } elseif ($tn === 'else') {
                            $else = $this->block($tokens, $pos, ['when', 'endcase']);
                        } else {
                            break;
                        }
                    }
                    $nodes[] = ['case', $subject, $whens, $else];
                    break;
                case 'for':
                    $nodes[] = $this->forTag($args, $tokens, $pos);
                    break;
                case 'tablerow':
                    $body = $this->block($tokens, $pos, ['endtablerow']);
                    $pos++;
                    $nodes[] = ['text', '<!-- tablerow not supported -->'];
                    break;
                case 'break':
                case 'continue':
                    $nodes[] = [$name];
                    break;
                case 'assign':
                    if (preg_match('/^([\w\-]+(?:\.[\w\-]+)*)\s*=\s*(.+)$/s', $args, $m)) {
                        $nodes[] = ['assign', $m[1], $this->output($m[2])];
                    }
                    break;
                case 'capture':
                    $body = $this->block($tokens, $pos, ['endcapture']);
                    $pos++;
                    $nodes[] = ['capture', trim($args, " '\""), $body];
                    break;
                case 'echo':
                    $nodes[] = ['out', $this->output($args)];
                    break;
                case 'increment':
                case 'decrement':
                    $nodes[] = [$name, trim($args)];
                    break;
                case 'cycle':
                    $group = null;
                    if (preg_match('/^(.+?)\s*:\s*(.+)$/s', $args, $m) && !str_starts_with(trim($args), "'") && !str_starts_with(trim($args), '"')) {
                        $group = $this->expr($m[1]);
                        $args = $m[2];
                    }
                    $nodes[] = ['cycle', $group, array_map(fn($x) => $this->expr($x), $this->split($args, ','))];
                    break;
                case 'render':
                case 'include':
                    $nodes[] = $this->renderTag($name, $args);
                    break;
                case 'liquid':
                    $lt = [];
                    $skip = 0;
                    foreach (preg_split('/\R/', $args) ?: [] as $line) {
                        $line = trim($line);
                        if ($line === '') {
                            continue;
                        }
                        if (preg_match('/^(end)?comment\b/', $line, $cm)) {
                            // comment ... endcomment (may nest): lines inside are not code
                            if (($cm[1] ?? '') === 'end') {
                                $skip = max(0, $skip - 1);
                            } else {
                                $skip++;
                            }
                            continue;
                        }
                        if ($skip > 0 || $line[0] === '#') {
                            continue;
                        }
                        $lt[] = ['g', $line];
                    }
                    $lp = 0;
                    foreach ($this->block($lt, $lp, []) as $nd) {
                        $nodes[] = $nd;
                    }
                    break;
                case 'form':
                case 'paginate':
                case 'style':
                    $body = $this->block($tokens, $pos, ['end' . $name]);
                    $pos++;
                    $nodes[] = ['shop_block', $name, $args, $body];
                    break;
                case 'content_for':
                case 'section':
                case 'sections':
                case 'layout':
                    $nodes[] = ['shop_tag', $name, $args];
                    break;
                default:
                    $nodes[] = ['text', '<!-- unknown tag ' . htmlspecialchars($name) . ' -->'];
            }
        }
        return $nodes;
    }

    private function forTag(string $args, array $tokens, int &$pos): array
    {
        if (!preg_match('/^([\w\-]+)\s+in\s+(.+)$/s', $args, $m)) {
            $this->block($tokens, $pos, ['endfor']);
            $pos++;
            return ['text', '<!-- bad for -->'];
        }
        $rest = $m[2];
        $opts = ['limit' => null, 'offset' => null, 'reversed' => false];
        if (preg_match('/\s+limit\s*:\s*(\S+)/', $rest, $mm)) {
            $opts['limit'] = $this->expr($mm[1]);
            $rest = str_replace($mm[0], '', $rest);
        }
        if (preg_match('/\s+offset\s*:\s*(\S+)/', $rest, $mm)) {
            $opts['offset'] = $this->expr($mm[1]);
            $rest = str_replace($mm[0], '', $rest);
        }
        if (preg_match('/\s+reversed\b/', $rest)) {
            $opts['reversed'] = true;
            $rest = preg_replace('/\s+reversed\b/', '', $rest);
        }
        $body = $this->block($tokens, $pos, ['else', 'endfor']);
        $else = null;
        if (($tokens[$pos][0] ?? '') === 'g' && $this->tagName($tokens[$pos][1])[0] === 'else') {
            $pos++;
            $else = $this->block($tokens, $pos, ['endfor']);
        }
        $pos++;
        return ['for', $m[1], $this->expr(trim($rest)), $opts, $body, $else];
    }

    private function renderTag(string $name, string $args): array
    {
        if (!preg_match('/^([\'"])(.+?)\1\s*(.*)$/s', $args, $m)) {
            return ['text', '<!-- bad ' . $name . ' -->'];
        }
        $file = $m[2];
        $rest = trim($m[3]);
        $for = null;
        $with = null;
        $as = null;
        if (preg_match('/^(for|with)\s+(.+?)(?:\s+as\s+(\w+))?\s*(?:,\s*(.*))?$/s', $rest, $mm) && !preg_match('/^(for|with)\s*:/', $rest)) {
            if ($mm[1] === 'for') {
                $for = $this->expr($mm[2]);
            } else {
                $with = $this->expr($mm[2]);
            }
            $as = $mm[3] !== '' ? $mm[3] : $file;
            $rest = $mm[4] ?? '';
        } elseif (str_starts_with($rest, ',')) {
            $rest = trim(substr($rest, 1));
        }
        $named = [];
        foreach ($this->split($rest, ',') as $part) {
            if (preg_match('/^\s*([\w.\-]+)\s*:\s*(.+)$/s', $part, $pm)) {
                $named[$pm[1]] = $this->expr(trim($pm[2]));
            }
        }
        return [$name, $file, $named, $for, $with, $as];
    }

    // ------------------------------------------------------------------ expressions

    /** @return array{0:array,1:array} expression + filters */
    public function output(string $s): array
    {
        $parts = $this->split($s, '|');
        $expr = $this->expr((string) array_shift($parts));
        $filters = [];
        foreach ($parts as $f) {
            $f = trim($f);
            if ($f === '') {
                continue;
            }
            $name = $f;
            $args = [];
            $named = [];
            if (preg_match('/^([\w?]+)\s*:\s*(.*)$/s', $f, $m)) {
                $name = $m[1];
                foreach ($this->split($m[2], ',') as $a) {
                    if (preg_match('/^\s*([\w.\-]+)\s*:\s*(.+)$/s', $a, $mm) && !preg_match('/^\s*[\'"]/', $a)) {
                        $named[$mm[1]] = $this->expr(trim($mm[2]));
                    } elseif (trim($a) !== '') {
                        $args[] = $this->expr(trim($a));
                    }
                }
            }
            $filters[] = [$name, $args, $named];
        }
        return [$expr, $filters];
    }

    /** Split on a separator outside quotes, [] and (). */
    public function split(string $s, string $sep): array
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
                if ($sep === '|' && ($s[$i + 1] ?? '') === '|') {
                    $cur .= '||';
                    $i++;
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

    private function splitWord(string $s, string $word): array
    {
        $out = [];
        $cur = '';
        $q = '';
        $depth = 0;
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
            if ($c === '[' || $c === '(') {
                $depth++;
            } elseif ($c === ']' || $c === ')') {
                $depth--;
            }
            if ($depth === 0 && ($i === 0 || ctype_space($s[$i - 1])) && substr($s, $i, $wl) === $word && ($i + $wl < $len && ctype_space($s[$i + $wl]))) {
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

    public function expr(string $s): array
    {
        $s = trim($s);
        if ($s === '') {
            return ['lit', null];
        }
        if (preg_match('/^([\'"])(.*)\1$/s', $s, $m) && !str_contains($m[2], $m[1])) {
            return ['lit', $m[2]];
        }
        if (preg_match('/^-?\d+$/', $s)) {
            return ['lit', (int) $s];
        }
        if (preg_match('/^-?\d*\.\d+$/', $s)) {
            return ['lit', (float) $s];
        }
        $low = strtolower($s);
        if ($low === 'true') {
            return ['lit', true];
        }
        if ($low === 'false') {
            return ['lit', false];
        }
        if ($low === 'nil' || $low === 'null') {
            return ['lit', null];
        }
        if ($low === 'empty' || $low === 'blank') {
            return ['empty', $low];
        }
        if (preg_match('/^\(\s*(.+?)\s*\.\.\s*(.+?)\s*\)$/s', $s, $m)) {
            return ['range', $this->expr($m[1]), $this->expr($m[2])];
        }
        if (!preg_match('/^[A-Za-z_][\w\-]*\??/', $s, $m)) {
            return ['lit', null];
        }
        $name = $m[0];
        $segs = [];
        $i = strlen($name);
        $len = strlen($s);
        while ($i < $len) {
            if ($s[$i] === '.') {
                if (!preg_match('/\G\.([\w\-]+\??)/', $s, $mm, 0, $i)) {
                    break;
                }
                $segs[] = ['k', $mm[1]];
                $i += strlen($mm[0]);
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
                $inner = substr($s, $i + 1, $j - $i - 2);
                $segs[] = ['e', $this->expr($inner)];
                $i = $j;
            } else {
                break;
            }
        }
        return ['var', $name, $segs];
    }

    /** Liquid evaluates and/or right to left with equal weight. */
    public function cond(string $s): array
    {
        $best = null;
        foreach (['and', 'or'] as $w) {
            $parts = $this->splitWord($s, $w);
            if (count($parts) > 1) {
                $firstLen = strlen($parts[0]);
                if ($best === null || $firstLen < $best[0]) {
                    $best = [$firstLen, $w, $parts];
                }
            }
        }
        if ($best !== null) {
            [, $w, $parts] = $best;
            $left = array_shift($parts);
            $right = implode(' ' . $w . ' ', $parts);
            return [$w, $this->cond($left), $this->cond($right)];
        }
        // comparison operators outside quotes
        $len = strlen($s);
        $q = '';
        $depth = 0;
        for ($i = 0; $i < $len; $i++) {
            $c = $s[$i];
            if ($q !== '') {
                if ($c === $q) {
                    $q = '';
                }
                continue;
            }
            if ($c === '"' || $c === "'") {
                $q = $c;
                continue;
            }
            if ($c === '[' || $c === '(') {
                $depth++;
            } elseif ($c === ']' || $c === ')') {
                $depth--;
            }
            if ($depth !== 0) {
                continue;
            }
            foreach (['==', '!=', '<>', '<=', '>='] as $op) {
                if (substr($s, $i, 2) === $op) {
                    return ['cmp', $this->expr(substr($s, 0, $i)), $op === '<>' ? '!=' : $op, $this->expr(substr($s, $i + 2))];
                }
            }
            if ($c === '<' || $c === '>') {
                return ['cmp', $this->expr(substr($s, 0, $i)), $c, $this->expr(substr($s, $i + 1))];
            }
            if (substr($s, $i, 8) === 'contains' && $i > 0 && ctype_space($s[$i - 1]) && ctype_space($s[$i + 8] ?? 'x')) {
                return ['cmp', $this->expr(substr($s, 0, $i)), 'contains', $this->expr(substr($s, $i + 8))];
            }
        }
        return ['val', $this->expr($s)];
    }

    // ------------------------------------------------------------------ code generation

    private function nodes(array $nodes): string
    {
        $c = '';
        foreach ($nodes as $nd) {
            $c .= $this->node($nd);
        }
        return $c;
    }

    private function q(string $s): string
    {
        return var_export($s, true);
    }

    private function node(array $n): string
    {
        switch ($n[0]) {
            case 'text':
                return $n[1] === '' ? '' : '$o .= ' . $this->q($n[1]) . ";\n";
            case 'out':
                return '$o .= ' . $this->outStr($n[1]) . ";\n";
            case 'asset':
                return '';
            case 'assign':
                if (str_contains($n[1], '.')) {
                    return '';
                }
                return '$V[' . $this->q($n[1]) . '] = ' . $this->outVal($n[2]) . ";\n";
            case 'capture':
                $t = '$sv' . (++$this->uid);
                return $t . ' = $o; $o = \'\';' . "\n" . $this->nodes($n[2]) . '$V[' . $this->q($n[1]) . '] = $o; $o = ' . $t . ";\n";
            case 'if':
                $c = '';
                foreach ($n[1] as $i => [$cond, $body]) {
                    $c .= ($i === 0 ? 'if (' : '} elseif (') . $this->cond2($cond) . ") {\n" . $this->nodes($body);
                }
                if ($n[2] !== null) {
                    $c .= "} else {\n" . $this->nodes($n[2]);
                }
                return $c . "}\n";
            case 'case':
                $t = '$cs' . (++$this->uid);
                $c = $t . ' = ' . $this->val($n[1]) . ";\n";
                $first = true;
                foreach ($n[2] as [$vals, $body]) {
                    $tests = array_map(fn($v) => '$R->eq(' . $t . ', ' . $this->val($v) . ')', $vals);
                    $c .= ($first ? 'if (' : '} elseif (') . ($tests ? implode(' || ', $tests) : 'false') . ") {\n" . $this->nodes($body);
                    $first = false;
                }
                if ($n[3] !== null) {
                    $c .= ($first ? "if (true) {\n" : "} else {\n") . $this->nodes($n[3]);
                    $first = false;
                }
                return $c . ($first ? '' : "}\n");
            case 'for':
                return $this->forCode($n);
            case 'break':
                return $this->loopDepth > 0 ? "break;\n" : "return \$o;\n";
            case 'continue':
                return $this->loopDepth > 0 ? "continue;\n" : "return \$o;\n";
            case 'increment':
                return '$o .= $R->incr(' . $this->q($n[1]) . ", 1);\n";
            case 'decrement':
                return '$o .= $R->incr(' . $this->q($n[1]) . ", -1);\n";
            case 'cycle':
                $vals = array_map(fn($v) => $this->val($v), $n[2]);
                return '$o .= $R->s($R->cycle(' . ($n[1] ? $this->val($n[1]) : 'null') . ', [' . implode(', ', $vals) . "]));\n";
            case 'render':
            case 'include':
                return $this->renderCode($n);
            case 'shop_tag':
                return '$o .= $R->tag(' . $this->q($n[1]) . ', ' . $this->tagArgs($n[2]) . ', $V);' . "\n";
            case 'shop_block':
                return $this->shopBlock($n);
        }
        return '';
    }

    private function tagArgs(string $args): string
    {
        // positional + named args: 'x', y: z, closest.product: product
        $pos = [];
        $named = [];
        foreach ($this->split($args, ',') as $part) {
            if (trim($part) === '') {
                continue;
            }
            if (preg_match('/^\s*([\w.\-]+)\s*:\s*(.+)$/s', $part, $m) && !preg_match('/^\s*[\'"]/', $part)) {
                $named[] = $this->q($m[1]) . ' => ' . $this->val($this->expr(trim($m[2])));
            } else {
                $pos[] = $this->val($this->expr($part));
            }
        }
        return '[' . implode(', ', $pos) . '], [' . implode(', ', $named) . ']';
    }

    private function shopBlock(array $n): string
    {
        [, $name, $args, $body] = $n;
        if ($name === 'paginate' && preg_match('/^(.+?)\s+by\s+([^\s,]+)\s*(?:,\s*(.*))?$/s', $args, $pm)) {
            $args = $pm[1] . ', ' . $pm[2] . (($pm[3] ?? '') !== '' ? ', ' . $pm[3] : '');
        }
        $args2 = $this->tagArgs($args);
        $t = '$sv' . (++$this->uid);
        $inner = $this->nodes($body);
        // tag opens, body runs into a buffer, tag closes (adds wrapper / sets variables)
        return $t . ' = $o; $o = \'\';' . "\n" . '$R->open(' . $this->q($name) . ', ' . $args2 . ', $V);' . "\n"
            . $inner
            . $t . ' .= $R->close(' . $this->q($name) . ', $o, $V); $o = ' . $t . ";\n";
    }

    private function forCode(array $n): string
    {
        [, $var, $coll, $opts, $body, $else] = $n;
        $id = ++$this->uid;
        $it = '$it' . $id;
        $c = $it . ' = $R->iter(' . $this->val($coll) . ', ' . ($opts['limit'] ? $this->val($opts['limit']) : 'null') . ', ' . ($opts['offset'] ? $this->val($opts['offset']) : 'null') . ', ' . ($opts['reversed'] ? 'true' : 'false') . ");\n";
        $c .= '$n' . $id . ' = count(' . $it . ");\n";
        $c .= 'if ($n' . $id . " > 0) {\n";
        $c .= '$pl' . $id . ' = $V[\'forloop\'] ?? null; $hv' . $id . ' = array_key_exists(' . $this->q($var) . ', $V); $ov' . $id . ' = $V[' . $this->q($var) . "] ?? null;\n";
        $c .= 'foreach (' . $it . ' as $i' . $id . ' => $x' . $id . ") {\n";
        $c .= '$V[' . $this->q($var) . '] = $x' . $id . ";\n";
        $c .= '$V[\'forloop\'] = [\'index\' => $i' . $id . ' + 1, \'index0\' => $i' . $id . ', \'rindex\' => $n' . $id . ' - $i' . $id . ', \'rindex0\' => $n' . $id . ' - $i' . $id . ' - 1, \'first\' => $i' . $id . ' === 0, \'last\' => $i' . $id . ' === $n' . $id . ' - 1, \'length\' => $n' . $id . ', \'parentloop\' => $pl' . $id . "];\n";
        $this->loopDepth++;
        $c .= $this->nodes($body);
        $this->loopDepth--;
        $c .= "}\n";
        $c .= '$V[\'forloop\'] = $pl' . $id . '; if ($hv' . $id . ') { $V[' . $this->q($var) . '] = $ov' . $id . '; } else { unset($V[' . $this->q($var) . "]); }\n";
        $c .= "}";
        if ($else !== null) {
            $c .= " else {\n" . $this->nodes($else) . "}";
        }
        return $c . "\n";
    }

    private function renderCode(array $n): string
    {
        [, $file, $named, $for, $with, $as] = $n;
        $args = [];
        foreach ($named as $k => $e) {
            $args[] = $this->q($k) . ' => ' . $this->val($e);
        }
        $argc = '[' . implode(', ', $args) . ']';
        $mode = $n[0] === 'include' ? 'true' : 'false';
        if ($for !== null) {
            $id = ++$this->uid;
            return 'foreach ($R->iter(' . $this->val($for) . ', null, null, false) as $fi' . $id . ' => $fx' . $id . ') { $o .= $R->render(' . $this->q($file) . ', ' . $argc . ' + [' . $this->q($as) . ' => $fx' . $id . "], \$V, {$mode}); }\n";
        }
        if ($with !== null) {
            return '$o .= $R->render(' . $this->q($file) . ', ' . $argc . ' + [' . $this->q($as) . ' => ' . $this->val($with) . "], \$V, {$mode});\n";
        }
        return '$o .= $R->render(' . $this->q($file) . ', ' . $argc . ", \$V, {$mode});\n";
    }

    /** PHP for an expression (no filters). */
    private function val(array $e): string
    {
        switch ($e[0]) {
            case 'lit':
                return var_export($e[1], true);
            case 'empty':
                return '$R->empty(' . $this->q($e[1]) . ')';
            case 'range':
                return '$R->range(' . $this->val($e[1]) . ', ' . $this->val($e[2]) . ')';
            case 'var':
                $c = '(' . '$V[' . $this->q($e[1]) . '] ?? $R->glob(' . $this->q($e[1]) . '))';
                foreach ($e[2] as [$kind, $k]) {
                    $c = '$R->p(' . $c . ', ' . ($kind === 'k' ? $this->q($k) : $this->val($k)) . ')';
                }
                return $c;
        }
        return 'null';
    }

    /** value + filters => PHP expression returning a PHP value */
    private function outVal(array $o): string
    {
        [$e, $filters] = $o;
        $c = $this->val($e);
        foreach ($filters as [$name, $args, $named]) {
            $a = array_map(fn($x) => $this->val($x), $args);
            $nm = [];
            foreach ($named as $k => $x) {
                $nm[] = $this->q($k) . ' => ' . $this->val($x);
            }
            $c = '$R->f(' . $this->q($name) . ', ' . $c . ', [' . implode(', ', $a) . '], [' . implode(', ', $nm) . '])';
        }
        return $c;
    }

    private function outStr(array $o): string
    {
        if ($o[0][0] === 'lit' && !$o[1] && is_string($o[0][1])) {
            return $this->q($o[0][1]);
        }
        return '$R->s(' . $this->outVal($o) . ')';
    }

    private function cond2(array $c): string
    {
        switch ($c[0]) {
            case 'and':
                return '(' . $this->cond2($c[1]) . ' && ' . $this->cond2($c[2]) . ')';
            case 'or':
                return '(' . $this->cond2($c[1]) . ' || ' . $this->cond2($c[2]) . ')';
            case 'not':
                return '!(' . $this->cond2($c[1]) . ')';
            case 'cmp':
                return '$R->cmp(' . $this->val($c[1]) . ', ' . $this->q($c[2]) . ', ' . $this->val($c[3]) . ')';
            default:
                return '$R->truthy(' . $this->val($c[1]) . ')';
        }
    }
}
