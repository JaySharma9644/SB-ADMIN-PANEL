<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;

/**
 * What an uploaded file really is, judged from its bytes.
 *
 * The client's file name and extension are never trusted: a page.html or x.php5 renamed
 * to anything is still refused, and the stored extension always comes from the detected
 * type. SVG is an image that can carry script, so it is accepted only when it has none.
 */
final class SafeUpload
{
    public const IMAGES = ['jpg', 'png', 'gif', 'webp'];
    public const IMAGES_AND_ICONS = ['jpg', 'png', 'gif', 'webp', 'ico', 'svg'];
    public const DOCUMENTS = ['jpg', 'png', 'gif', 'webp', 'pdf'];
    /** Everything uploadFile() has ever been used for: images, icons, logos, ID documents. */
    public const GENERAL = ['jpg', 'png', 'gif', 'webp', 'ico', 'svg', 'pdf'];

    private const SVG_ELEMENTS = ['svg', 'g', 'defs', 'title', 'desc', 'metadata', 'symbol', 'use', 'path', 'rect', 'circle', 'ellipse',
        'line', 'polyline', 'polygon', 'text', 'tspan', 'textpath', 'lineargradient', 'radialgradient', 'stop', 'clippath', 'mask',
        'pattern', 'filter', 'fegaussianblur', 'feoffset', 'feblend', 'femerge', 'femergenode', 'feflood', 'fecomposite',
        'fecolormatrix', 'fedropshadow', 'style', 'marker', 'switch'];

    private const ATTACHMENTS = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'csv', 'txt', 'ppt', 'pptx', 'odt', 'ods', 'rtf', 'zip',
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'mp3', 'm4a', 'aac', 'ogg', 'oga', 'opus', 'wav', 'amr', 'caf', 'mpeg', 'mpga', 'webm', 'mp4', 'm4v', 'mov', '3gp', 'mkv', 'avi', 'mpg'];

    private const MIME = [
        'image/jpeg'               => 'jpg',
        'image/pjpeg'              => 'jpg',
        'image/png'                => 'png',
        'image/gif'                => 'gif',
        'image/webp'               => 'webp',
        'image/x-icon'             => 'ico',
        'image/vnd.microsoft.icon' => 'ico',
        'application/pdf'          => 'pdf',
        'image/svg+xml'            => 'svg',
    ];

    /** The safe extension for this file, or null when it is not an allowed type. */
    public static function extension(UploadedFile $file, array $allowed = self::GENERAL): ?string
    {
        $path = $file->getRealPath();
        if (!$path || !is_file($path)) {
            return null;
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path) ?: '';
        $head = (string) @file_get_contents($path, false, null, 0, 4096);

        $ext = self::MIME[$mime] ?? null;
        // libmagic reports an SVG without an XML declaration as text.
        if ($ext === null && in_array($mime, ['text/xml', 'application/xml', 'text/plain', 'text/html'], true)
            && preg_match('/^\s*(<\?xml[^>]*>\s*)?(<!--.*?-->\s*)*<svg[\s>]/is', $head)) {
            $ext = 'svg';
        }
        if ($ext === null || !in_array($ext, $allowed, true)) {
            return null;
        }

        if ($ext === 'svg') {
            return self::svgIsClean((string) @file_get_contents($path)) ? 'svg' : null;
        }
        if (in_array($ext, self::IMAGES, true) && @getimagesize($path) === false) {
            return null; // claims to be an image, is not one
        }
        return $ext;
    }

    /**
     * Parsed, not pattern-matched: a prefix (<s:script>) hid script from a text filter.
     * Only listed SVG elements and attributes pass, compared by local name; no
     * event handlers, no script or HTML, no external or data references, no entities.
     */
    public static function svgIsClean(string $svg): bool
    {
        if ($svg === '' || strlen($svg) > 2 * 1024 * 1024 || preg_match('/<!(DOCTYPE|ENTITY)/i', $svg)) {
            return false;
        }
        $doc = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $ok = $doc->loadXML($svg, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$ok || !$doc->documentElement || strtolower($doc->documentElement->localName) !== 'svg') {
            return false;
        }

        foreach ($doc->getElementsByTagName('*') as $el) {
            if (!in_array(strtolower($el->localName), self::SVG_ELEMENTS, true)) {
                return false;
            }
            foreach ($el->attributes as $attr) {
                $name = strtolower($attr->localName);
                $value = strtolower(preg_replace('/[\x00-\x20]+/', '', (string) $attr->value));
                if (str_starts_with($name, 'on')) {
                    return false;
                }
                if ($name === 'href' && !str_starts_with($value, '#')) {
                    return false;
                }
                if (preg_match('/(javascript|vbscript|data):|@import|expression\(/', $value)
                    || (str_contains($value, 'url(') && !preg_match('/^url\(["\']?#/', $value))) {
                    return false;
                }
            }
            if (strtolower($el->localName) === 'style' && preg_match('/@import|url\(|expression\(|javascript:/i', (string) $el->textContent)) {
                return false;
            }
        }
        return true;
    }

    /**
     * For a chat attachment that is not an image: a name from the allow-list, or plain
     * ".bin" if the bytes claim to be something a browser could run (HTML, SVG, script).
     */
    public static function attachmentExtension(UploadedFile $file): ?string
    {
        $ext = strtolower((string) $file->getClientOriginalExtension());
        if (!in_array($ext, self::ATTACHMENTS, true)) {
            return null;
        }
        $sniffed = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath());
        if (preg_match('#(html|xml|svg|javascript|php|x-sh)#i', $sniffed)) {
            return 'bin';
        }
        return $ext;
    }

    /** A storage name that keeps a readable part but cannot be guessed. */
    public static function fileName(UploadedFile $file, string $ext): string
    {
        $base = preg_replace('/[^A-Za-z0-9_-]+/', '-', pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME));
        $base = substr(trim((string) $base, '-_'), 0, 40) ?: 'file';
        return $base . '-' . bin2hex(random_bytes(6)) . '.' . $ext;
    }
}
