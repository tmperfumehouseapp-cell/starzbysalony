<?php
/**
 * Html: cleans HTML written in the admin (product descriptions) before it is stored.
 * Only a safe list of tags and attributes survives. Scripts, iframes, forms, event handlers
 * (onclick, onerror ...) and javascript: links are always removed.
 */

declare(strict_types=1);

namespace App\Core;

final class Html
{
    private const TAGS = [
        'p', 'br', 'b', 'strong', 'i', 'em', 'u', 's', 'strike', 'sub', 'sup', 'small', 'mark', 'blockquote', 'pre', 'code', 'hr',
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li', 'dl', 'dt', 'dd', 'a', 'img', 'span', 'div', 'figure', 'figcaption',
        'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td', 'caption', 'colgroup', 'col', 'details', 'summary',
    ];

    /** Removed together with everything inside them. */
    private const DROP = [
        'script', 'style', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'form', 'input', 'button', 'textarea', 'select',
        'option', 'link', 'meta', 'base', 'svg', 'math', 'noscript', 'template', 'audio', 'video', 'source', 'canvas', 'head', 'title',
    ];

    private const ATTRS = ['href', 'src', 'alt', 'title', 'width', 'height', 'class', 'style', 'colspan', 'rowspan', 'target', 'rel', 'loading', 'align'];

    public static function clean(string $html): string
    {
        $html = trim($html);
        if ($html === '') {
            return '';
        }
        $prev = libxml_use_internal_errors(true);
        $dom  = new \DOMDocument('1.0', 'UTF-8');
        $dom->loadHTML('<?xml encoding="utf-8" ?><div id="tm-root">' . $html . '</div>', LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        $root = $dom->getElementById('tm-root') ?? $dom->documentElement;
        if (!$root instanceof \DOMElement) {
            return '';
        }
        self::walk($root);

        $out = '';
        foreach (iterator_to_array($root->childNodes) as $child) {
            $out .= $dom->saveHTML($child);
        }
        return trim($out);
    }

    private static function walk(\DOMNode $node): void
    {
        foreach (iterator_to_array($node->childNodes) as $child) {
            if ($child instanceof \DOMComment || $child instanceof \DOMProcessingInstruction) {
                $node->removeChild($child);
                continue;
            }
            if (!$child instanceof \DOMElement) {
                continue;
            }
            $tag = strtolower($child->tagName);

            if (in_array($tag, self::DROP, true)) {
                $node->removeChild($child);
                continue;
            }
            self::walk($child);                         // clean the inside first

            if (!in_array($tag, self::TAGS, true)) {    // unknown tag: keep its content, drop the tag itself
                while ($child->firstChild) {
                    $node->insertBefore($child->firstChild, $child);
                }
                $node->removeChild($child);
                continue;
            }
            self::attributes($child);
        }
    }

    private static function attributes(\DOMElement $el): void
    {
        foreach (iterator_to_array($el->attributes) as $a) {
            $name  = strtolower($a->nodeName);
            $value = $a->nodeValue ?? '';

            if (!in_array($name, self::ATTRS, true)) {
                $el->removeAttribute($a->nodeName);
                continue;
            }
            if ($name === 'href' || $name === 'src') {
                $v = strtolower(preg_replace('/[\x00-\x20\x7f]+/', '', $value) ?? '');
                $ok = $v === '' || preg_match('#^(https?:|mailto:|tel:|/|\#|\?|\.)#', $v) || !preg_match('#^[a-z][a-z0-9+.\-]*:#', $v);
                if (!$ok || preg_match('#^(javascript|data|vbscript):#', $v)) {
                    $el->removeAttribute($a->nodeName);
                }
                continue;
            }
            if ($name === 'style') {
                $s = strtolower($value);
                if (preg_match('/url\s*\(|expression|javascript|@import|behavior|binding|<|>/', $s)) {
                    $el->removeAttribute('style');
                }
                continue;
            }
            if ($name === 'target' && !in_array($value, ['_blank', '_self'], true)) {
                $el->removeAttribute('target');
            }
        }
        if ($el->tagName === 'a' && $el->getAttribute('target') === '_blank') {
            $el->setAttribute('rel', 'noopener');
        }
        if ($el->tagName === 'img' && !$el->hasAttribute('loading')) {
            $el->setAttribute('loading', 'lazy');
        }
    }
}