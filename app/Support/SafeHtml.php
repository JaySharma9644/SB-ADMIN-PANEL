<?php

namespace App\Support;

/**
 * Allow-list HTML cleaner for text an admin writes and other people's browsers render:
 * the copyright line on the login page and footer, and the
 * policy and about pages served from the app's own origin.
 *
 * Only listed tags and attributes survive. Links and images may point to http(s),
 * mailto, tel, relative paths and anchors (images also to data:image). Event handlers,
 * script, style blocks, frames, forms and embedded objects are removed with their
 * content. Inline style survives only without url(), expression() or imports.
 */
final class SafeHtml
{
    /** A line of text with emphasis and links (copyright, captions). */
    public const INLINE = ['a', 'b', 'strong', 'i', 'em', 'u', 'span', 'small', 'br', 'sup', 'sub'];

    /** Rich text from the editor (policies, about us, descriptions, email bodies). */
    public const RICH = ['a', 'b', 'strong', 'i', 'em', 'u', 's', 'span', 'small', 'br', 'sup', 'sub', 'p', 'div',
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li', 'blockquote', 'pre', 'code', 'hr',
        'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td', 'caption', 'colgroup', 'col', 'img', 'figure', 'figcaption'];

    private const ATTRS = ['href', 'title', 'target', 'rel', 'src', 'alt', 'width', 'height', 'style', 'class',
        'colspan', 'rowspan', 'align', 'dir', 'lang'];

    /** Removed together with everything inside them. */
    private const DROP_WITH_CONTENT = ['script', 'style', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet',
        'form', 'input', 'button', 'textarea', 'select', 'option', 'svg', 'math', 'link', 'meta', 'base', 'template', 'noscript'];

    public static function clean(?string $html, array $allowed = self::RICH): string
    {
        $html = (string) $html;
        if (trim($html) === '') {
            return '';
        }
        if (!str_contains($html, '<') && !str_contains($html, '&')) {
            return $html; // plain text, nothing to clean
        }

        $doc = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?><div id="__safe_root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        $root = $doc->getElementById('__safe_root');
        if (!$root) {
            return htmlspecialchars(strip_tags($html), ENT_QUOTES, 'UTF-8');
        }
        self::walk($root, array_map('strtolower', $allowed));

        $out = '';
        foreach (iterator_to_array($root->childNodes) as $child) {
            $out .= $doc->saveHTML($child);
        }
        return $out;
    }

    /**
     * An admin-written page served from the app's own origin (policies, about us): the
     * HTML is cleaned and the browser is told to run no script on it at all.
     */
    public static function page(?string $html): \Illuminate\Http\Response
    {
        return response(self::clean($html), 200, [
            'Content-Type'            => 'text/html; charset=UTF-8',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self' https: data:; style-src 'self' 'unsafe-inline' https:; font-src 'self' https: data:; script-src 'none'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'",
            'X-Content-Type-Options'  => 'nosniff',
        ]);
    }

    private static function walk(\DOMNode $node, array $allowed): void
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
            if (in_array($tag, self::DROP_WITH_CONTENT, true)) {
                $node->removeChild($child);
                continue;
            }
            self::walk($child, $allowed);
            if (!in_array($tag, $allowed, true)) {
                // Keep the text, lose the tag.
                while ($child->firstChild) {
                    $node->insertBefore($child->firstChild, $child);
                }
                $node->removeChild($child);
                continue;
            }
            foreach (iterator_to_array($child->attributes) as $attr) {
                $name = strtolower($attr->name);
                $value = trim($attr->value);
                $keep = in_array($name, self::ATTRS, true);
                if ($keep && in_array($name, ['href', 'src'], true)) {
                    $keep = self::safeUrl($value, $name === 'src');
                }
                if ($keep && $name === 'style') {
                    $keep = !preg_match('/url\s*\(|expression\s*\(|@import|javascript:|behavior\s*:/i', $value);
                }
                if (!$keep) {
                    $child->removeAttribute($attr->name);
                }
            }
            if ($tag === 'a' && strtolower($child->getAttribute('target')) === '_blank') {
                $child->setAttribute('rel', 'noopener noreferrer');
            }
        }
    }

    private static function safeUrl(string $url, bool $image): bool
    {
        $u = strtolower(preg_replace('/[\x00-\x20]+/', '', html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        if ($u === '' || $u[0] === '#' || $u[0] === '/' || str_starts_with($u, './') || str_starts_with($u, '../')) {
            return true;
        }
        if (preg_match('#^(https?:|mailto:|tel:)#', $u)) {
            return true;
        }
        if ($image && preg_match('#^data:image/(png|jpe?g|gif|webp);base64,#', $u)) {
            return true;
        }
        return !preg_match('#^[a-z][a-z0-9+.-]*:#', $u); // relative path without a scheme
    }
}
