<?php
/**
 * Runtime: everything compiled templates call while a page is built - variable lookup, comparisons, loops,
 * {% render %}, sections and theme blocks ({% content_for %}), forms, pagination, translations.
 */

declare(strict_types=1);

namespace App\Theme;

final class Runtime
{
    /** Values every template can read, also inside {% render %} (shop, settings, request, cart ...). Closures are resolved on first use. */
    public array $G = [];
    public ThemeFiles $files;
    /** @var array<string,callable> data providers: product, collection, page, linklist, image, font ... */
    public array $data = [];
    /** output of {% layout %} */
    public ?string $layout = null;
    public array $env = [];

    private array $cycles = [];
    private array $counters = [];
    private array $memo = [];
    private array $frames = [];
    private array $formStack = [];
    private array $locale = [];
    private int $depth = 0;
    private int $renders = 0;
    /** section ids numbers: ['template' => ['index' => 26649895534898], 'group' => ['header-group' => ...]] */
    public array $ids = ['template' => [], 'group' => []];
    public string $templateName = 'index';
    public int $sectionIndex = 0;
    /** collected output for <head> / end of body from sections */
    public array $heads = [];
    /** the theme's color schemes: [['id' => 'scheme-1', 'settings' => [...]], ...] (set once by Site) */
    public array $schemes = [];

    public function __construct(ThemeFiles $files)
    {
        $this->files = $files;
    }

    // ------------------------------------------------------------------ values

    public function glob(string $k): mixed
    {
        if (!array_key_exists($k, $this->G)) {
            return null;
        }
        $v = $this->G[$k];
        if ($v instanceof \Closure) {
            $v = $v();
            $this->G[$k] = $v;
        }
        return $v;
    }

    public function empty(string $kind): Emptiness
    {
        return $kind === 'blank' ? Emptiness::blank() : Emptiness::empty();
    }

    public function range(mixed $a, mixed $b): array
    {
        $a = (int) $a;
        $b = (int) $b;
        return $a <= $b ? range($a, $b) : [];
    }

    public function p(mixed $b, mixed $k): mixed
    {
        if ($b instanceof \Closure) {
            $b = $this->resolve($b);
        }
        if ($k instanceof \Closure) {
            $k = $this->resolve($k);
        }
        // Shopify: collections[section.settings.my_collection] (a collection / product object as the key) finds it by its handle
        if ($b instanceof Keyed && is_array($k) && isset($k['handle']) && is_string($k['handle'])) {
            $k = $k['handle'];
        }
        if (is_array($k) || ($k instanceof Drop && !($k instanceof StringLike))) {
            return null;      // Liquid: an array or object used as a key finds nothing
        }
        if ($k instanceof \Stringable) {
            $k = (string) $k;
        }
        if (is_array($b)) {
            if (is_string($k) || is_int($k)) {
                if (array_key_exists($k, $b)) {
                    $v = $b[$k];
                    return $v instanceof \Closure ? $this->resolve($v) : $v;
                }
            }
            if (is_int($k) || (is_string($k) && preg_match('/^-?\d+$/', $k))) {
                $i = (int) $k;
                $n = count($b);
                if ($i < 0) {
                    $i += $n;
                }
                $vals = array_is_list($b) ? $b : array_values($b);
                if ($i >= 0 && $i < $n) {
                    $v = $vals[$i];
                    return $v instanceof \Closure ? $this->resolve($v) : $v;
                }
                return null;
            }
            switch ($k) {
                case 'size':
                    return count($b);
                case 'first':
                    $v = $b ? reset($b) : null;
                    return $v instanceof \Closure ? $this->resolve($v) : $v;
                case 'last':
                    $v = $b ? end($b) : null;
                    return $v instanceof \Closure ? $this->resolve($v) : $v;
            }
            return null;
        }
        if (is_string($b)) {
            switch ($k) {
                case 'size':
                    return mb_strlen($b);
                case 'first':
                    return $b === '' ? null : mb_substr($b, 0, 1);
                case 'last':
                    return $b === '' ? null : mb_substr($b, -1);
            }
            return null;
        }
        if ($b instanceof Drop) {
            return $b->liquid((string) $k);
        }
        if ($b instanceof PagedList) {
            return $b->get($k);
        }
        if ($b instanceof \ArrayAccess) {
            return $b->offsetExists($k) ? $b[$k] : null;
        }
        return null;
    }

    private function resolve(\Closure $c): mixed
    {
        $id = spl_object_id($c);
        if (!array_key_exists($id, $this->memo)) {
            $this->memo[$id] = $c();
            $this->keep[] = $c;       // keeps the id from being reused
        }
        return $this->memo[$id];
    }

    private array $keep = [];

    public function truthy(mixed $v): bool
    {
        return $v !== null && $v !== false;
    }

    /** value -> text, the way Liquid prints it */
    public function s(mixed $v): string
    {
        if (is_string($v)) {
            return $v;
        }
        if ($v === null || $v === false) {
            return $v === false ? 'false' : '';
        }
        if ($v === true) {
            return 'true';
        }
        if (is_int($v)) {
            return (string) $v;
        }
        if (is_float($v)) {
            if (is_nan($v) || is_infinite($v)) {
                return '';
            }
            return $v == floor($v) && abs($v) < 1e15 ? number_format($v, 1, '.', '') : rtrim(rtrim(var_export($v, true), '0'), '.');
        }
        if ($v instanceof \Closure) {
            return $this->s($this->resolve($v));
        }
        if (is_array($v)) {
            $o = '';
            foreach ($v as $x) {
                $o .= is_array($x) ? $this->s($x) : $this->s($x);
            }
            return $o;
        }
        if ($v instanceof \Stringable) {
            return (string) $v;
        }
        if ($v instanceof PagedList) {
            return '';
        }
        return '';
    }

    public function num(mixed $v): int|float|null
    {
        if (is_int($v) || is_float($v)) {
            return $v;
        }
        if (is_bool($v) || $v === null) {
            return null;
        }
        if (is_string($v) && preg_match('/^\s*-?\d+(\.\d+)?\s*$/', $v)) {
            return str_contains($v, '.') ? (float) $v : (int) $v;
        }
        return null;
    }

    public function eq(mixed $a, mixed $b): bool
    {
        if ($b instanceof Emptiness) {
            return $b->matches($a);
        }
        if ($a instanceof Emptiness) {
            return $a->matches($b);
        }
        if ($a instanceof \Closure) {
            $a = $this->resolve($a);
        }
        if ($b instanceof \Closure) {
            $b = $this->resolve($b);
        }
        if (is_int($a) || is_float($a)) {
            return (is_int($b) || is_float($b)) && $a == $b;
        }
        if (is_string($a)) {
            return is_string($b) ? $a === $b : ($b instanceof StringLike ? (string) $b === $a : false);
        }
        if ($a instanceof StringLike) {
            return is_string($b) ? (string) $a === $b : ($b instanceof StringLike && (string) $a === (string) $b);
        }
        if (is_array($a) && is_array($b)) {
            return $a == $b;
        }
        return $a === $b;
    }

    public function cmp(mixed $a, string $op, mixed $b): bool
    {
        switch ($op) {
            case '==':
                return $this->eq($a, $b);
            case '!=':
                return !$this->eq($a, $b);
            case 'contains':
                if ($a instanceof \Closure) {
                    $a = $this->resolve($a);
                }
                if (is_string($a)) {
                    return $b !== null && $b !== '' && str_contains($a, $this->s($b)) || ($b === '' && $a !== '');
                }
                if (is_array($a)) {
                    foreach ($a as $x) {
                        if ($this->eq($x, $b)) {
                            return true;
                        }
                    }
                }
                return false;
        }
        if ($a instanceof \Closure) {
            $a = $this->resolve($a);
        }
        if ($b instanceof \Closure) {
            $b = $this->resolve($b);
        }
        $na = $this->num($a);
        $nb = $this->num($b);
        if (is_string($a) && is_string($b) && ($na === null || $nb === null)) {
            $c = strcmp($a, $b);
        } elseif ($na !== null && $nb !== null && (is_int($a) || is_float($a) || is_int($b) || is_float($b) || ($na !== null && $nb !== null))) {
            $c = $na <=> $nb;
        } else {
            return false;
        }
        return match ($op) {
            '<' => $c < 0,
            '>' => $c > 0,
            '<=' => $c <= 0,
            '>=' => $c >= 0,
            default => false,
        };
    }

    /** items a {% for %} walks over */
    public function iter(mixed $c, mixed $limit, mixed $offset, bool $reversed): array
    {
        if ($c instanceof \Closure) {
            $c = $this->resolve($c);
        }
        if ($c instanceof PagedList) {
            $c = $c->items();
        }
        if ($c === null || $c === false) {
            $c = [];
        } elseif (is_string($c)) {
            $c = [$c];
        } elseif (!is_array($c)) {
            $c = [];
        } elseif (!array_is_list($c)) {
            $pairs = [];
            foreach ($c as $k => $v) {
                $pairs[] = [$k, $v];
            }
            $c = $pairs;
        }
        $off = $offset === null ? 0 : (int) $offset;
        $lim = $limit === null ? null : (int) $limit;
        if ($off > 0 || $lim !== null) {
            $c = array_slice($c, max(0, $off), $lim !== null ? max(0, $lim) : null);
        }
        if ($reversed) {
            $c = array_reverse($c);
        }
        return $c;
    }

    public function incr(string $name, int $by): string
    {
        $cur = $this->counters[$name] ?? ($by > 0 ? 0 : 0);
        if ($by > 0) {
            $this->counters[$name] = $cur + 1;
            return (string) $cur;
        }
        $this->counters[$name] = $cur - 1;
        return (string) ($cur - 1);
    }

    public function cycle(mixed $group, array $vals): mixed
    {
        $key = ($group === null ? '' : $this->s($group)) . '|' . json_encode($vals);
        $i = $this->cycles[$key] ?? 0;
        $this->cycles[$key] = $i + 1;
        return $vals[$i % max(1, count($vals))] ?? null;
    }

    // ------------------------------------------------------------------ filters

    public function f(string $name, mixed $in, array $args, array $named): mixed
    {
        $m = 'f_' . $name;
        if (method_exists(Filters::class, $m)) {
            return Filters::$m($this, $in, $args, $named);
        }
        if (isset($this->env['filters'][$name])) {
            return ($this->env['filters'][$name])($this, $in, $args, $named);
        }
        return $in;
    }

    // ------------------------------------------------------------------ rendering

    /** Run one compiled template with its own variables. */
    public function run(string $rel, array $vars): string
    {
        $fn = $this->files->template($rel);
        if ($fn === null) {
            return '<!-- missing ' . htmlspecialchars($rel, ENT_QUOTES) . ' -->';
        }
        if (++$this->depth > 40 || ++$this->renders > 20000) {
            $this->depth--;
            return '<!-- too deep -->';
        }
        $this->ran[preg_replace('/\.liquid$/', '', $rel)] = true;
        try {
            return $fn($this, $vars);
        } finally {
            $this->depth--;
        }
    }

    /** @var array<string,true> every theme file run for this request ("sections/header", "snippets/price" ...) */
    public array $ran = [];

    /** {% render 'name', a: b %} - the snippet only sees what it is given (plus the global shop objects). */
    public function render(string $name, array $args, array $V, bool $include = false): string
    {
        $vars = $include ? $args + $V : $args;
        // Shopify exposes the current section, block and closest objects inside rendered snippets
        foreach (['closest', 'section', 'block'] as $g) {
            if (isset($V[$g]) && !array_key_exists($g, $vars)) {
                $vars[$g] = $V[$g];
            }
        }
        return $this->run('snippets/' . $name . '.liquid', $vars);
    }

    public function asset(string $type, string $body): void
    {
    }

    // ------------------------------------------------------------------ shopify tags

    public function tag(string $name, array $pos, array $named, array &$V): string
    {
        switch ($name) {
            case 'content_for':
                return $this->contentFor((string) ($pos[0] ?? ''), $named, $V);
            case 'section':
                return $this->staticSection((string) ($pos[0] ?? ''));
            case 'sections':
                return $this->sectionGroup((string) ($pos[0] ?? ''));
            case 'layout':
                $this->layout = $pos[0] === null ? 'none' : (string) $pos[0];
                return '';
        }
        return '';
    }

    public function open(string $name, array $pos, array $named, array &$V): void
    {
        $this->formStack[] = [$name, $pos, $named];
        if ($name === 'paginate') {
            $list = $pos[0] ?? null;
            $per = max(1, (int) ($pos[1] ?? 24));
            if ($list instanceof \Closure) {
                $list = $this->resolve($list);
            }
            $page = max(1, (int) ($_GET['page'] ?? 1));
            if ($list instanceof PagedList) {
                $list->apply($page, $per);
                $V['paginate'] = $list->paginate($this->env['path'] ?? '/', $_GET);
            } elseif (is_array($list)) {
                $pl = new PagedList($list);
                $pl->apply($page, $per);
                $V['paginate'] = $pl->paginate($this->env['path'] ?? '/', $_GET);
            } else {
                $V['paginate'] = (new PagedList([]))->paginate($this->env['path'] ?? '/', $_GET);
            }
        }
    }

    public function close(string $name, string $body, array &$V): string
    {
        $frame = array_pop($this->formStack);
        [, $pos, $named] = $frame ?? [$name, [], []];
        switch ($name) {
            case 'style':
                return '<style data-shopify>' . $body . '</style>';
            case 'form':
                return $this->formHtml((string) ($pos[0] ?? ''), $pos[1] ?? null, $named, $body);
        }
        return $body;
    }

    private function formHtml(string $type, mixed $obj, array $named, string $body): string
    {
        $attrs = '';
        foreach ($named as $k => $v) {
            if ($k === 'class' || $k === 'id' || $k === 'novalidate' || str_starts_with($k, 'data-') || $k === 'onsubmit') {
                $attrs .= ' ' . $k . '="' . htmlspecialchars($this->s($v), ENT_QUOTES) . '"';
            }
        }
        switch ($type) {
            case 'product':
                $action = '/cart/add';
                $hidden = '<input type="hidden" name="form_type" value="product"><input type="hidden" name="utf8" value="✓">';
                return '<form method="post" action="' . $action . '" id="' . htmlspecialchars($this->s($named['id'] ?? ''), ENT_QUOTES) . '" accept-charset="UTF-8"' . preg_replace('/ id="[^"]*"/', '', $attrs, 1) . ' enctype="multipart/form-data">' . $hidden . $body . '</form>';
            case 'cart':
                return '<form action="/cart" method="post" novalidate' . $attrs . '>' . $body . '</form>';
            case 'contact':
                return '<form method="post" action="/contact#contact_form" id="contact_form" accept-charset="UTF-8"' . $attrs . '><input type="hidden" name="form_type" value="contact"><input type="hidden" name="utf8" value="✓">' . $body . '</form>';
            case 'customer':
                return '<form method="post" action="/contact#contact_form" accept-charset="UTF-8"' . $attrs . '><input type="hidden" name="form_type" value="customer"><input type="hidden" name="utf8" value="✓">' . $body . '</form>';
            case 'localization':
                return '<form method="post" action="/localization" accept-charset="UTF-8"' . $attrs . '><input type="hidden" name="form_type" value="localization"><input type="hidden" name="utf8" value="✓">' . $body . '</form>';
        }
        return '<form method="post" accept-charset="UTF-8"' . $attrs . '>' . $body . '</form>';
    }

    // ------------------------------------------------------------------ sections and theme blocks

    private function staticSection(string $name): string
    {
        $cfg = $this->G['__theme_data']['sections'][$name] ?? null;
        $data = is_array($cfg) ? $cfg : ['type' => $name, 'settings' => []];
        $type = (string) ($data['type'] ?? $name);
        return $this->renderSection($type, $name, $data, ['location' => 'static', 'wrapId' => 'shopify-section-' . $name]);
    }

    private function sectionGroup(string $group): string
    {
        $j = $this->files->json('sections/' . $group . '.json');
        if (!$j) {
            return '';
        }
        $n = $this->idFor('group', $group);
        $out = '';
        $i = 0;
        foreach ($j['order'] ?? array_keys($j['sections'] ?? []) as $key) {
            $d = $j['sections'][$key] ?? null;
            if (!is_array($d) || !empty($d['disabled'])) {
                continue;
            }
            $id = 'sections--' . $n . '__' . $key;
            $out .= $this->renderSection((string) ($d['type'] ?? ''), $id, $d, ['location' => 'section-group', 'group' => $group, 'wrapId' => 'shopify-section-' . $id, 'index' => ++$i]);
        }
        return $out;
    }

    /** The number in section ids (template--NUMBER__key): the real one when known, otherwise a steady made-up one. */
    private function idFor(string $kind, string $name): string
    {
        $v = $this->ids[$kind][$name] ?? null;
        return $v !== null ? (string) $v : (string) (26649895000000 + (crc32($kind . ':' . $name) % 900000));
    }

    /** The sections of templates/<name>.json, in order. */
    public function templateSections(string $template): string
    {
        $j = $this->files->json('templates/' . $template . '.json');
        if (!$j) {
            return '';
        }
        $n = $this->idFor('template', $template);
        $out = '';
        $i = 0;
        foreach ($j['order'] ?? array_keys($j['sections'] ?? []) as $key) {
            $d = $j['sections'][$key] ?? null;
            if (!is_array($d) || !empty($d['disabled'])) {
                continue;
            }
            $id = 'template--' . $n . '__' . $key;
            $out .= $this->renderSection((string) ($d['type'] ?? ''), $id, $d, ['location' => 'template', 'wrapId' => 'shopify-section-' . $id, 'index' => ++$i]);
        }
        return $out;
    }

    public function renderSection(string $type, string $id, array $data, array $meta): string
    {
        $file = 'sections/' . $type . '.liquid';
        if (!$this->files->exists($file)) {
            return '';
        }
        $schema = $this->files->schema($file);
        $settings = $this->settings($schema['settings'] ?? [], $data['settings'] ?? []);
        $drop = $this->sectionDrop($id, $type, $schema, $settings, $data, $meta);
        $closest = [];
        foreach (['product', 'collection', 'page', 'article', 'blog'] as $k) {
            $v = $this->G[$k] ?? null;
            if ($v !== null && $v !== false) {
                $closest[$k] = $v;
            }
        }
        $frame = ['section' => $drop, 'node' => $data, 'sectionSchema' => $schema, 'closest' => $closest];
        $this->frames[] = $frame;
        try {
            $html = $this->run($file, ['section' => $drop, 'closest' => $closest]);
        } finally {
            array_pop($this->frames);
        }
        $tag = (string) ($schema['tag'] ?? 'div');
        $cls = 'shopify-section';
        if (!empty($meta['group'])) {
            $cls .= ' shopify-section-group-' . $meta['group'];
        }
        if (!empty($schema['class'])) {
            $cls .= ' ' . $schema['class'];
        }
        $wrapped = '<' . $tag . ' id="' . $meta['wrapId'] . '" class="' . htmlspecialchars($cls, ENT_QUOTES) . '">' . $html . '</' . $tag . '>';
        $this->sectionsOut[substr($meta['wrapId'], 16)] = $wrapped;
        return $wrapped;
    }

    /** @var array<string,string> every section rendered on this request, by id (Section Rendering API) */
    public array $sectionsOut = [];

    private function sectionDrop(string $id, string $type, array $schema, array $settings, array $data, array $meta): array
    {
        $order = array_values(array_filter($data['block_order'] ?? [], fn($b) => isset($data['blocks'][$b]) && empty($data['blocks'][$b]['disabled'])));
        $self = $this;
        return [
            'id' => $id,
            'type' => $type,
            'index' => $meta['index'] ?? 1,
            'index0' => ($meta['index'] ?? 1) - 1,
            'location' => $meta['location'] ?? 'template',
            'name' => $schema['name'] ?? $type,
            'settings' => $settings,
            'block_order' => $order,
            'blocks' => fn() => array_map(fn($bid) => $self->blockDrop($data['blocks'][$bid], $bid, $schema), $order),
        ];
    }

    public function blockDrop(array $b, string $id, array $ownerSchema): array
    {
        $type = (string) ($b['type'] ?? '');
        $schema = $this->blockSchema($ownerSchema, $type);
        $order = array_values(array_filter($b['block_order'] ?? [], fn($x) => isset($b['blocks'][$x]) && empty($b['blocks'][$x]['disabled'])));
        $self = $this;
        $bs = $this->files->schema('blocks/' . $type . '.liquid');
        return [
            'id' => $id,
            'type' => $type,
            'name' => $schema['name'] ?? $type,
            'settings' => $this->settings($schema['settings'] ?? [], $b['settings'] ?? []),
            'shopify_attributes' => '',
            'static' => !empty($b['static']),
            'block_order' => $order,
            'blocks' => fn() => array_map(fn($x) => $self->blockDrop($b['blocks'][$x], $x, $bs), $order),
        ];
    }

    /** schema of a block: defined inside the section (old style) or in blocks/<type>.liquid */
    private function blockSchema(array $ownerSchema, string $type): array
    {
        foreach ($ownerSchema['blocks'] ?? [] as $bd) {
            if (($bd['type'] ?? '') === $type && (isset($bd['settings']) || !$this->files->exists('blocks/' . $type . '.liquid'))) {
                return $bd;
            }
        }
        return $this->files->schema('blocks/' . $type . '.liquid');
    }

    private function contentFor(string $kind, array $params, array $V): string
    {
        $frame = end($this->frames);
        if (!$frame) {
            return '';
        }
        $closest = $frame['closest'] ?? [];
        $extra = [];
        foreach ($params as $k => $v) {
            if (str_starts_with($k, 'closest.')) {
                if ($v !== null) {
                    $closest[substr($k, 8)] = $v;
                }
            } elseif ($k !== 'type' && $k !== 'id') {
                $extra[$k] = $v;
            }
        }
        foreach (($V['closest'] ?? []) as $k => $v) {
            $closest[$k] ??= $v;
        }
        $node = $frame['node'];
        $ownerSchema = $frame['blockSchema'] ?? $frame['sectionSchema'] ?? [];
        if ($kind === 'blocks') {
            $out = '';
            foreach ($node['block_order'] ?? [] as $bid) {
                $b = $node['blocks'][$bid] ?? null;
                if (!is_array($b) || !empty($b['disabled']) || !empty($b['static'])) {
                    continue;
                }
                $out .= $this->renderBlock($b, (string) $bid, $extra, $closest, $frame);
            }
            return $out;
        }
        if ($kind === 'block') {
            $id = (string) ($params['id'] ?? '');
            $type = (string) ($params['type'] ?? '');
            $b = $node['blocks'][$id] ?? ['type' => $type, 'settings' => [], 'blocks' => [], 'block_order' => [], 'static' => true];
            if (!empty($b['disabled'])) {
                return '';
            }
            $b['type'] = $b['type'] ?? $type;
            return $this->renderBlock($b, $id, $extra, $closest, $frame);
        }
        return '';
    }

    private function renderBlock(array $b, string $id, array $extra, array $closest, array $parent): string
    {
        $type = (string) ($b['type'] ?? '');
        $file = 'blocks/' . $type . '.liquid';
        if ($type === '' || $type === '@app' || !$this->files->exists($file)) {
            return '';
        }
        $ownerSchema = $parent['blockSchema'] ?? $parent['sectionSchema'] ?? [];
        $drop = $this->blockDrop($b, $id, $ownerSchema);
        $bschema = $this->files->schema($file);
        $frame = ['section' => $parent['section'], 'node' => $b, 'sectionSchema' => $parent['sectionSchema'] ?? [], 'blockSchema' => $bschema, 'closest' => $closest];
        $this->frames[] = $frame;
        try {
            return $this->run($file, $extra + ['block' => $drop, 'section' => $parent['section'], 'closest' => $closest]);
        } finally {
            array_pop($this->frames);
        }
    }

    // ------------------------------------------------------------------ settings

    /** Settings as the template sees them: values from the JSON, otherwise the default of the schema. */
    public function settings(array $schemaSettings, array $values): array
    {
        $out = [];
        foreach ($schemaSettings as $st) {
            $id = $st['id'] ?? null;
            if (!is_string($id) || $id === '') {
                continue;
            }
            $type = (string) ($st['type'] ?? 'text');
            $raw = array_key_exists($id, $values) ? $values[$id] : ($st['default'] ?? self::typeDefault($type, $st));
            if ($type === 'color_scheme' && ($raw === '' || $raw === null)) {
                $raw = $st['default'] ?? '';
            }
            // dynamic source: a text setting holding {{ closest.product.title }} is filled from the nearest product / collection ...
            if (is_string($raw) && str_contains($raw, '{{') && in_array($type, ['text', 'textarea', 'inline_richtext', 'richtext', 'html', 'url'], true) && preg_match('/\{\{\s*closest\./', $raw)) {
                $out[$id] = function () use ($raw): string {
                    $fr = end($this->frames) ?: [];
                    return ($this->files->textTemplate($raw))($this, ['closest' => $fr['closest'] ?? []]);
                };
                continue;
            }
            $out[$id] = $this->convert($type, $raw, $st);
        }
        return $out;
    }

    private static function typeDefault(string $type, array $st): mixed
    {
        return match ($type) {
            'checkbox' => false,
            'number' => null,
            'range' => $st['min'] ?? 0,
            'text', 'textarea', 'html', 'liquid', 'inline_richtext', 'richtext' => '',
            'select', 'radio', 'text_alignment' => isset($st['options'][0]['value']) ? $st['options'][0]['value'] : '',
            default => null,
        };
    }

    public function convert(string $type, mixed $raw, array $st = []): mixed
    {
        $d = $this->data;
        switch ($type) {
            case 'image_picker':
                return is_string($raw) && $raw !== '' && isset($d['image']) ? ($d['image'])($raw) : null;
            case 'video':
            case 'file_reference':
                return is_string($raw) && $raw !== '' && isset($d['file']) ? ($d['file'])($raw) : null;
            case 'product':
            case 'collection':
            case 'page':
            case 'blog':
            case 'article':
                if (!is_string($raw) || $raw === '') {
                    return null;
                }
                $h = preg_replace('#^shopify://[a-z_]+/#', '', $raw);
                return isset($d[$type]) ? ($d[$type])($h) : null;
            case 'link_list':
                return is_string($raw) && $raw !== '' && isset($d['linklist']) ? ($d['linklist'])($raw) : null;
            case 'font_picker':
                return is_string($raw) && $raw !== '' ? new FontValue($raw, $this->env['font_base'] ?? '/cdn/fonts/') : null;
            case 'color':
            case 'color_background':
                return is_string($raw) && $raw !== '' ? new ColorValue($raw) : null;
            case 'url':
                return is_string($raw) ? self::url($raw) : $raw;
            case 'product_list':
            case 'collection_list':
                $key = $type === 'product_list' ? 'product' : 'collection';
                $res = [];
                foreach ((array) $raw as $h) {
                    $r = isset($d[$key]) ? ($d[$key])(preg_replace('#^shopify://[a-z_]+/#', '', (string) $h)) : null;
                    if ($r) {
                        $res[] = $r;
                    }
                }
                return $res;
            case 'liquid':
                if (!is_string($raw) || $raw === '') {
                    return $raw;
                }
                $fr = end($this->frames) ?: null;
                $vars = $fr ? ['section' => $fr['section'] ?? null] : [];
                return function () use ($raw, $vars): string {
                    if (++$this->depth > 40) {
                        $this->depth--;
                        return '';
                    }
                    try {
                        return ($this->files->textTemplate($raw))($this, $vars);
                    } finally {
                        $this->depth--;
                    }
                };
            case 'color_scheme':
                if (!is_string($raw) || $raw === '') {
                    return null;
                }
                foreach ($this->schemes as $sch) {
                    if (($sch['id'] ?? null) === $raw) {
                        return new ColorScheme($raw, $sch['settings']);
                    }
                }
                return null;
            case 'color_scheme_group':
                $res = [];
                foreach ((array) $raw as $sid => $sch) {
                    $res[] = ['id' => (string) $sid, 'settings' => $this->settings($st['definition'] ?? [], (array) ($sch['settings'] ?? []))];
                }
                return $res;
            case 'number':
                return is_numeric($raw) ? $raw + 0 : null;
            case 'range':
                return is_numeric($raw) ? $raw + 0 : ($st['min'] ?? 0);
            case 'checkbox':
                return (bool) $raw;
        }
        return $raw;
    }

    /** shopify://pages/about -> /pages/about */
    public static function url(string $u): string
    {
        if (preg_match('#^shopify://(pages|products|collections|blogs|articles)/(.+)$#', $u, $m)) {
            return '/' . $m[1] . '/' . $m[2];
        }
        return $u;
    }

    // ------------------------------------------------------------------ translations

    public function t(string $key, array $vars = []): string
    {
        if (!$this->locale) {
            $this->locale = $this->files->json('locales/en.default.json') ?? [];
        }
        $v = $this->locale;
        foreach (explode('.', $key) as $part) {
            if (!is_array($v) || !array_key_exists($part, $v)) {
                return 'translation missing: en.' . $key;
            }
            $v = $v[$part];
        }
        if (is_array($v)) {
            $count = $vars['count'] ?? null;
            $v = $count === 1 ? ($v['one'] ?? $v['other'] ?? '') : ($v['other'] ?? $v['one'] ?? '');
            if (!is_string($v)) {
                return 'translation missing: en.' . $key;
            }
        }
        if (str_contains($v, '{{')) {
            $v = preg_replace_callback('/\{\{\s*([\w.]+)\s*\}\}/', fn($m) => $this->s($vars[$m[1]] ?? ''), $v) ?? $v;
        }
        return $v;
    }
}