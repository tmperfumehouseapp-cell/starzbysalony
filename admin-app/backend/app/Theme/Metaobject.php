<?php
/**
 * A Shopify "metaobject" entry (a perfume note, a fragrance ...): {{ note.note_name }} and {{ note.note_image | image_url }}.
 * Every field is a Metafield, so it prints its value and has .value / .type; a picture field gives the picture itself.
 */

declare(strict_types=1);

namespace App\Theme;

final class Metaobject implements Drop, \Stringable
{
    /** @param array<string,array{type?:string,value?:mixed}> $fields */
    public function __construct(
        public readonly string $gid,
        public readonly string $type,
        public readonly string $handle,
        public readonly string $display,
        private array $fields
    ) {
    }

    public function liquid(string $key): mixed
    {
        switch ($key) {
            case 'id':
                return $this->gid;
            case 'type':
                return $this->type;
            case 'handle':
                return $this->handle;
            case 'display_name':
                return $this->display;
            case 'system':
                return ['id' => $this->gid, 'type' => $this->type, 'handle' => $this->handle, 'display_name' => $this->display];
        }
        $f = $this->fields[$key] ?? null;
        if (!is_array($f) || ($f['value'] ?? null) === null) {
            return null;
        }
        $m = new Metafield((string) ($f['type'] ?? 'single_line_text_field'), (string) $f['value']);
        // a picture we do not have: behave as if the field were empty, so {% if note.note_image %} stays false
        if (str_contains($m->type, 'file_reference') && ($m->value === null || $m->value === [])) {
            return null;
        }
        return $m;
    }

    public function __toString(): string
    {
        return $this->display;
    }
}