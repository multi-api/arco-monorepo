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

    /** @return array{statusCode: int, headers: array<string, string>, cookies: list<string>, body: string, isBase64Encoded: bool} */
    public static function fromResponse(Response $response): array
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
        $binary = $body !== '' && ! self::isText($headers['content-type'] ?? null, $headers['content-encoding'] ?? null, $body);

        return [
            'statusCode' => $response->getStatusCode(),
            'headers' => $headers,
            'cookies' => $cookies,
            'body' => $binary ? base64_encode($body) : $body,
            'isBase64Encoded' => $binary,
        ];
    }

    /** A streamed or file response is buffered: Lambda answers with one document. */
    private static function body(Response $response): string
    {
        if ($response instanceof StreamedResponse || $response instanceof BinaryFileResponse) {
            ob_start();
            try {
                $response->sendContent();
            } catch (\Throwable $e) {
                ob_end_clean();
                throw $e;
            }
            return (string) ob_get_clean();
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
