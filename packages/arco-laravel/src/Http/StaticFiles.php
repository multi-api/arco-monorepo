<?php declare(strict_types=1);

namespace Multiapi\Arco\Laravel\Http;

use Symfony\Component\HttpFoundation\Response;

/** The files of the app's public directory, which an event-mode function serves before the app. */
final class StaticFiles
{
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
     * path is inside the public directory (a symlink out of it is not served), never PHP, never a path with a dotted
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
        if ($file === false || ! is_file($file) || ! str_starts_with($file, $root . '/') || strtolower(pathinfo($file, PATHINFO_EXTENSION)) === 'php') {
            return null;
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
