<?php declare(strict_types=1);

namespace Multiapi\Arco\Laravel\Http;

use Symfony\Component\HttpFoundation\Response;

/** The files of the app's public directory, which an event-mode function serves before the app. */
final class StaticFiles
{
    /** The largest file the function answers with: 4.5 MB become about 6 MB of base64 in the JSON answer. */
    public const MAX_BYTES = 4_500_000;

    private const TYPES = [
        'css' => 'text/css; charset=UTF-8',
        'js' => 'text/javascript; charset=UTF-8',
        'mjs' => 'text/javascript; charset=UTF-8',
        'json' => 'application/json',
        'map' => 'application/json',
        'txt' => 'text/plain; charset=UTF-8',
        'html' => 'text/html; charset=UTF-8',
        'htm' => 'text/html; charset=UTF-8',
        'xml' => 'application/xml',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'avif' => 'image/avif',
        'ico' => 'image/x-icon',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'ttf' => 'font/ttf',
        'otf' => 'font/otf',
        'pdf' => 'application/pdf',
        'webmanifest' => 'application/manifest+json',
        'mp4' => 'video/mp4',
        'webm' => 'video/webm',
        'mp3' => 'audio/mpeg',
        'wasm' => 'application/wasm',
    ];

    /**
     * The file at the decoded request $path, or null when the request is for the app: only a regular file whose real
     * path is inside the public directory (a symlink out of it is not served), never PHP (php, phtml, phar, inc), never a path with a dotted
     * segment. The caller checks the method (GET and HEAD).
     */
    public static function response(string $publicDir, string $path): ?Response
    {
        $root = realpath($publicDir);
        if ($root === false || ! str_starts_with($path, '/') || str_contains($path, "\0") || str_contains($path, '\\')) {
            return null;
        }
        foreach (explode('/', substr($path, 1)) as $segment) {
            if (str_starts_with($segment, '.')) {
                return null;
            }
        }
        $file = realpath($root . $path);
        if ($file === false || ! is_file($file) || ! str_starts_with($file, $root . '/') || preg_match('/^(php\d?|phtml|phar|inc)$/', strtolower(pathinfo($file, PATHINFO_EXTENSION))) === 1) {
            return null;
        }
        if ((int) filesize($file) > self::MAX_BYTES) {
            // Base64 inside the JSON answer would pass Lambda's 6 MB: a clear error instead of an opaque one.
            return new Response('File too large to serve from the function', 500, ['Content-Type' => 'text/plain', 'x-arco-error' => 'static-file-too-large']);
        }
        $content = @file_get_contents($file);
        if ($content === false) {
            return null;
        }
        $type = self::TYPES[strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
        $immutable = str_starts_with($path, '/build/');

        return new Response($content, 200, [
            'Content-Type' => $type,
            'Cache-Control' => $immutable ? 'public, max-age=31536000, immutable' : 'public, max-age=300',
        ]);
    }
}
