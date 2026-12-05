<?php
/** product.metafields.custom.longevity -> prints its value; .value and .type are also available. */

declare(strict_types=1);

namespace App\Theme;

final class Metafield implements Drop, \Stringable
{
    public mixed $value;

    public function __construct(public string $type, string $raw)
    {
        $v = $raw;
        if (str_starts_with($type, 'list.') || in_array($type, ['json', 'rating', 'dimension', 'volume', 'weight', 'money'], true)) {
            $j = json_decode($raw, true);
            if ($j !== null) {
                $v = $j;
            }
        } elseif ($type === 'number_integer') {
            $v = (int) $raw;
        } elseif ($type === 'number_decimal') {
            $v = (float) $raw;
        } elseif ($type === 'boolean') {
            $v = $raw === 'true' || $raw === '1';
        }
        // a file field: give the picture itself (src, width, alt ...), so  | image_url  works; nothing if we do not have it
        if ($type === 'file_reference') {
            $v = Data::fileByGid($raw);
        } elseif ($type === 'metaobject_reference') {
            $v = Data::metaobject($raw);
        } elseif ($type === 'list.metaobject_reference') {
            $v = array_values(array_filter(array_map(static fn($g) => is_string($g) ? Data::metaobject($g) : null, is_array($v) ? $v : [])));
        } elseif ($type === 'list.file_reference') {
            $v = array_values(array_filter(array_map(static fn($g) => is_string($g) ? Data::fileByGid($g) : null, is_array($v) ? $v : [])));
        }
        $this->value = $v;
    }

    public function liquid(string $key): mixed
    {
        switch ($key) {
            case 'value':
                return $this->value;
            case 'type':
                return $this->type;
            case 'list?':
                return str_starts_with($this->type, 'list.');
        }
        return null;
    }

    public function __toString(): string
    {
        if (is_array($this->value) && isset($this->value['src'])) {
            return (string) $this->value['src'];
        }
        return is_scalar($this->value) ? (string) $this->value : (is_array($this->value) ? implode(', ', array_map(fn($x) => is_scalar($x) || $x instanceof \Stringable ? (string) $x : '', $this->value)) : '');
    }
}