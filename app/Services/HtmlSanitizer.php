<?php

namespace App\Services;

use DOMComment;
use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * Cleans untrusted email HTML using a strict tag and attribute allowlist.
 * Used together with a sandboxed iframe (<iframe sandbox="">) for defense-in-depth.
 */
class HtmlSanitizer
{
    /**
     * Safe HTML tags allowed inside email bodies.
     *
     * @var array<int, string>
     */
    private const ALLOWED_TAGS = [
        'p', 'br', 'div', 'span', 'a', 'b', 'strong', 'i', 'em', 'u', 's',
        'ul', 'ol', 'li', 'blockquote', 'pre', 'code',
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
        'table', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th', 'hr', 'img',
    ];

    /**
     * Dangerous tags whose content must be removed completely.
     *
     * @var array<int, string>
     */
    private const DROP_TAGS = [
        'script', 'style', 'iframe', 'frame', 'frameset', 'object', 'embed',
        'applet', 'form', 'input', 'button', 'textarea', 'select', 'option',
        'meta', 'link', 'base', 'svg', 'math', 'noscript', 'template', 'head', 'title',
    ];

    /**
     * Safe attributes allowed per tag (everything else, including all on* handlers, is removed).
     *
     * @var array<string, array<int, string>>
     */
    private const ALLOWED_ATTRIBUTES = [
        'a' => ['href', 'title'],
        'img' => ['src', 'alt', 'width', 'height'],
        'td' => ['colspan', 'rowspan', 'align'],
        'th' => ['colspan', 'rowspan', 'align'],
        'table' => ['align', 'width'],
    ];

    /**
     * Sanitize untrusted HTML and return clean inner HTML.
     */
    public function sanitize(?string $html): string
    {
        if ($html === null || trim($html) === '') {
            return '';
        }

        $previousErrors = libxml_use_internal_errors(true);

        $dom = new DOMDocument('1.0', 'UTF-8');
        // Wrapping in a div with UTF-8 XML declaration keeps non-ASCII text intact on PHP 8.5.
        $wrapped = '<?xml encoding="UTF-8" ?><div id="mailmind-root">'.$html.'</div>';
        $dom->loadHTML($wrapped, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);

        libxml_clear_errors();
        libxml_use_internal_errors($previousErrors);

        $root = $dom->getElementById('mailmind-root');

        if (! $root) {
            return nl2br(e(strip_tags($html)));
        }

        $this->cleanNode($root);

        $output = '';
        foreach ($root->childNodes as $child) {
            $output .= $dom->saveHTML($child);
        }

        return trim($output);
    }

    /**
     * Wrap sanitized email HTML in a self-contained document for <iframe sandbox="" srcdoc="...">.
     */
    public function wrapForIframe(?string $html): string
    {
        $cleanHtml = $this->sanitize($html);

        if ($cleanHtml === '') {
            return '';
        }

        return '<!DOCTYPE html>'
            .'<html lang="en"><head>'
            .'<meta charset="utf-8">'
            .'<meta http-equiv="Content-Security-Policy" content="default-src \'none\'; img-src https: http:; style-src \'unsafe-inline\';">'
            .'<style>'
            .'body{margin:0;padding:16px;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;font-size:14px;line-height:1.6;color:#1f2937;background:#ffffff;word-wrap:break-word;}'
            .'a{color:#1d4ed8;}'
            .'img{max-width:100%;height:auto;}'
            .'blockquote{margin:8px 0;padding-left:12px;border-left:3px solid #d1d5db;color:#4b5563;}'
            .'pre,code{background:#f3f4f6;padding:2px 4px;border-radius:3px;font-family:monospace;font-size:13px;}'
            .'table{border-collapse:collapse;max-width:100%;}'
            .'td,th{border:1px solid #e5e7eb;padding:6px 8px;vertical-align:top;}'
            .'</style>'
            .'</head><body>'.$cleanHtml.'</body></html>';
    }

    /**
     * Recursively sanitize every child node of the given DOM node.
     */
    private function cleanNode(DOMNode $parent): void
    {
        // Iterate backwards so removing or replacing nodes never skips siblings.
        for ($i = $parent->childNodes->length - 1; $i >= 0; $i--) {
            $child = $parent->childNodes->item($i);

            if (! $child) {
                continue;
            }

            if ($child instanceof DOMComment) {
                $parent->removeChild($child);

                continue;
            }

            if (! $child instanceof DOMElement) {
                continue;
            }

            $tag = strtolower($child->nodeName);

            // Drop dangerous tags along with everything inside them.
            if (in_array($tag, self::DROP_TAGS, true)) {
                $parent->removeChild($child);

                continue;
            }

            // Clean children first before possibly unwrapping this element.
            $this->cleanNode($child);

            // Unknown harmless tags (like <font> or <section>) are unwrapped, keeping text inside.
            if (! in_array($tag, self::ALLOWED_TAGS, true)) {
                while ($child->firstChild) {
                    $parent->insertBefore($child->firstChild, $child);
                }
                $parent->removeChild($child);

                continue;
            }

            $this->cleanAttributes($child, $tag);
        }
    }

    /**
     * Remove unsafe attributes and validate URLs on links and images.
     */
    private function cleanAttributes(DOMElement $element, string $tag): void
    {
        $allowed = self::ALLOWED_ATTRIBUTES[$tag] ?? [];
        $toRemove = [];

        foreach ($element->attributes as $attribute) {
            $name = strtolower($attribute->nodeName);

            if (! in_array($name, $allowed, true)) {
                $toRemove[] = $attribute->nodeName;
            }
        }

        foreach ($toRemove as $attrName) {
            $element->removeAttribute($attrName);
        }

        if ($tag === 'a' && $element->hasAttribute('href')) {
            $href = trim($element->getAttribute('href'));

            if (! $this->isSafeUrl($href, allowMailto: true)) {
                $element->removeAttribute('href');
            } else {
                $element->setAttribute('target', '_blank');
                $element->setAttribute('rel', 'noopener noreferrer nofollow');
            }
        }

        if ($tag === 'img' && $element->hasAttribute('src')) {
            $src = trim($element->getAttribute('src'));

            if (! $this->isSafeUrl($src, allowMailto: false)) {
                $element->removeAttribute('src');
            }
        }
    }

    /**
     * Allow only http://, https:// (and optionally mailto:) URLs.
     * Blocks javascript:, data:, vbscript:, and other dangerous schemes.
     */
    private function isSafeUrl(string $url, bool $allowMailto): bool
    {
        // Remove control characters and whitespace tricks before checking the scheme.
        $normalized = strtolower((string) preg_replace('/[\x00-\x20\x7f]+/', '', $url));

        if (str_starts_with($normalized, 'https://') || str_starts_with($normalized, 'http://')) {
            return true;
        }

        if ($allowMailto && str_starts_with($normalized, 'mailto:')) {
            return true;
        }

        return false;
    }
}
