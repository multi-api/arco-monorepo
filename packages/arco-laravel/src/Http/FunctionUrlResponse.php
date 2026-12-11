<?php declare(strict_types=1);

namespace Multiapi\Arco\Laravel\Http;

use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** A response as a Lambda Function URL answer (payload format 2.0). */
final class FunctionUrlResponse
{
    /** Content types that travel as text; anything else is base64. */
    private const TEXT_TYPES = ['application/json', 'application/xml', 'application/javascript', 'application/x-www-form-urlencoded'];

    /** Smaller bodies are not worth compressing. */
    private const GZIP_MIN_BYTES = 1024;

    /** @return array{statusCode: int, headers: array<string, string>, cookies: list<string>, body: string, isBase64Encoded: bool} */
    public static function fromResponse(Response $response, ?string $acceptEncoding = null): array
    {
        $headers = [];
        $cookies = [];
        foreach ($response->headers->allPreserveCaseWithoutCookies() as $name => $values) {
            $values = array_values(array_filter(is_array($values) ? $values : [$values], is_scalar(...)));
            $lower = strtolower((string) $name);
            // Lambda computes the length (the body may be re-encoded); a Set-Cookie header joined by commas would break.
            if ($lower === 'content-length' || $lower === 'transfer-encoding') {
                continue;
            }
            if ($lower === 'set-cookie') {
                foreach ($values as $value) {
                    $cookies[] = (string) $value;
                }
                continue;
            }
            $headers[$lower] = implode(',', array_map(static fn (bool|float|int|string $value): string => (string) $value, $values));
        }
        foreach ($response->headers->getCookies() as $cookie) {
            $cookies[] = (string) $cookie;
        }

        $body = self::body($response);
        if (strlen($body) > self::GZIP_MIN_BYTES
            && self::acceptsGzip($acceptEncoding)
            && ! isset($headers['content-encoding'])
            && ! isset($headers['content-range'])
            && $response->getStatusCode() !== 206
            && ! preg_match('/(^|[\s,])no-transform\s*(,|$)/i', $headers['cache-control'] ?? '')
            && self::isText($headers['content-type'] ?? null, null, $body)
        ) {
            $compressed = gzencode($body, 6);
            if ($compressed !== false) {
                $body = $compressed;
                $headers['content-encoding'] = 'gzip';
                // A strong validator names exact bytes, which are no longer the ones sent.
                if (isset($headers['etag']) && ! str_starts_with($headers['etag'], 'W/')) {
                    $headers['etag'] = 'W/' . $headers['etag'];
                }
                $vary = $headers['vary'] ?? '';
                if (! preg_match('/(^|,)\s*(accept-encoding|\*)\s*(,|$)/i', $vary)) {
                    $headers['vary'] = $vary === '' ? 'Accept-Encoding' : "$vary,Accept-Encoding";
                }
            }
        }
        $binary = $body !== '' && ! self::isText($headers['content-type'] ?? null, $headers['content-encoding'] ?? null, $body);

        return [
            'statusCode' => $response->getStatusCode(),
            'headers' => $headers,
            'cookies' => $cookies,
            'body' => $binary ? base64_encode($body) : $body,
            'isBase64Encoded' => $binary,
        ];
    }

    private static function acceptsGzip(?string $acceptEncoding): bool
    {
        foreach (explode(',', strtolower((string) $acceptEncoding)) as $item) {
            $parts = explode(';', $item);
            if (trim($parts[0]) !== 'gzip') {
                continue;
            }
            // "gzip;q=0" is a refusal.
            return preg_match('/q\s*=\s*0(\.0*)?\s*$/', $parts[1] ?? '') !== 1;
        }
        return false;
    }

    /**
     * A streamed or file response is buffered: Lambda answers with one document. The buffer's callback keeps every
     * chunk, so a stream that flushes as it writes (response()->stream(), eventStream(), ob_flush() + flush()) cannot
     * push its output past the capture to stdout.
     */
    private static function body(Response $response): string
    {
        if ($response instanceof StreamedResponse || $response instanceof BinaryFileResponse) {
            $body = '';
            $level = ob_get_level();
            ob_start(static function (string $chunk) use (&$body): string {
                $body .= $chunk;

                return '';
            });
            try {
                $response->sendContent();
            } finally {
                while (ob_get_level() > $level) {
                    ob_end_flush();
                }
            }

            return $body;
        }
        $content = $response->getContent();
        return $content === false ? '' : $content;
    }

    private static function isText(?string $contentType, ?string $contentEncoding, string $body): bool
    {
        if ($contentEncoding !== null && strtolower(trim($contentEncoding)) !== 'identity') {
            return false;
        }
        if (! mb_check_encoding($body, 'UTF-8')) {
            return false;
        }
        if ($contentType === null || trim($contentType) === '') {
            return true;
        }
        $type = strtolower(trim(explode(';', $contentType, 2)[0]));
        return str_starts_with($type, 'text/')
            || in_array($type, self::TEXT_TYPES, true)
            || str_ends_with($type, '+json')
            || str_ends_with($type, '+xml');
    }
}
