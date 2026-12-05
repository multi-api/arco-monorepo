<?php declare(strict_types=1);

namespace Multiapi\Arco\Laravel\Http;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * A Lambda Function URL event (API Gateway payload format 2.0) as the request the app would have got from
 * public/index.php. The caller's X-Forwarded-* and Forwarded headers are dropped: a Function URL is public, so
 * the client address, scheme, port and host come from what Lambda saw (the event: `requestContext.domainName`, the
 * `host` header only when that is absent), never from what the caller claims.
 *
 * With $trustedProxy (event mode, after the loop proved the request came through CloudFront by its secret header)
 * the host is the first `x-forwarded-host` value and the client address the one in `cloudfront-viewer-address`
 * (`ip:port`, IPv6 included), each only when present and valid; otherwise the event's own values stand.
 */
final class FunctionUrlEvent
{
    /** @param array<array-key, mixed> $event */
    public static function toRequest(array $event, bool $trustedProxy = false): Request
    {
        $context = self::array($event['requestContext'] ?? null);
        $http = self::array($context['http'] ?? null);
        $headers = [];
        foreach (self::array($event['headers'] ?? null) as $name => $value) {
            if (is_string($name) && is_scalar($value)) {
                $headers[strtolower($name)] = (string) $value;
            }
        }
        $method = strtoupper(self::string($http['method'] ?? null, 'GET'));
        $path = self::path($event);
        $query = self::string($event['rawQueryString'] ?? null, '');
        // The domain Lambda received the request on, not the caller's Host header (which it could set to anything).
        $host = self::string($context['domainName'] ?? null, $headers['host'] ?? 'localhost');
        $sourceIp = self::string($http['sourceIp'] ?? null, '127.0.0.1');
        if ($trustedProxy) {
            // Behind CloudFront (the origin check already proved it): the viewer's host and address, not the caller's claims.
            $forwardedHost = trim(explode(',', $headers['x-forwarded-host'] ?? '')[0]);
            $host = $forwardedHost !== '' ? $forwardedHost : $host;
            $viewer = $headers['cloudfront-viewer-address'] ?? '';
            $colon = strrpos($viewer, ':');
            $viewerIp = $colon === false ? '' : trim(substr($viewer, 0, $colon));
            $sourceIp = filter_var($viewerIp, FILTER_VALIDATE_IP) !== false ? $viewerIp : $sourceIp;
        }

        $body = self::string($event['body'] ?? null, '');
        if (($event['isBase64Encoded'] ?? false) === true) {
            $decoded = base64_decode($body, true);
            $body = $decoded === false ? '' : $decoded;
        }

        $server = [
            'HTTPS' => 'on',
            'SERVER_PORT' => 443,
            'SERVER_NAME' => $host,
            'REMOTE_ADDR' => $sourceIp,
            'HTTP_HOST' => $host,
            'HTTP_X_FORWARDED_FOR' => $sourceIp,
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_PORT' => '443',
            'HTTP_X_FORWARDED_HOST' => $host,
        ];
        foreach ($headers as $name => $value) {
            if ($name === 'host' || $name === 'forwarded' || str_starts_with($name, 'x-forwarded-') || $name === 'content-length' || preg_match('/^[a-z0-9-]+$/D', $name) !== 1) {
                continue;
            }
            $key = strtoupper(str_replace('-', '_', $name));
            $server[$name === 'content-type' ? 'CONTENT_TYPE' : "HTTP_$key"] = $value;
        }
        $server['CONTENT_LENGTH'] = (string) strlen($body);

        $cookies = [];
        $cookieLines = [];
        foreach (self::array($event['cookies'] ?? null) as $line) {
            if (! is_string($line)) {
                continue;
            }
            $cookieLines[] = $line;
            foreach (explode(';', $line) as $pair) {
                $parts = explode('=', $pair, 2);
                $name = urldecode(trim($parts[0]));
                if (count($parts) === 2 && $name !== '') {
                    $cookies[$name] = urldecode(trim($parts[1]));
                }
            }
        }
        if ($cookieLines !== []) {
            $server['HTTP_COOKIE'] = implode('; ', $cookieLines);
        }

        // Not Request::create(): it would invent headers (User-Agent, Accept...), decode entities in the query and
        // never parse a form body. This is what PHP's SAPI hands the app: $_GET, $_POST, $_FILES, $_COOKIE.
        parse_str($query, $get);
        $server += [
            'REQUEST_METHOD' => $method,
            'REQUEST_URI' => $path . ($query === '' ? '' : "?$query"),
            'QUERY_STRING' => $query,
            'SERVER_PROTOCOL' => 'HTTP/1.1',
            'SCRIPT_NAME' => '',
            'SCRIPT_FILENAME' => '',
            'PHP_SELF' => '',
        ];
        $post = [];
        $files = [];
        $contentType = strtolower($headers['content-type'] ?? '');
        if (str_starts_with($contentType, 'application/x-www-form-urlencoded')) {
            parse_str($body, $post);
        } elseif (str_starts_with($contentType, 'multipart/form-data')) {
            [$post, $files] = self::multipart($body, $headers['content-type'] ?? '');
        }

        $request = new Request($get, $post, [], $cookies, $files, $server, $body);
        $request->attributes->set('arco.request_context', $context);

        return $request;
    }

    /**
     * The request path (undecoded, with a leading slash): rawPath, or requestContext.http.path when the event has
     * none. The one the route gate and the app's request both use.
     *
     * @param array<array-key, mixed> $event
     */
    public static function path(array $event): string
    {
        $http = self::array(self::array($event['requestContext'] ?? null)['http'] ?? null);
        $path = self::string($event['rawPath'] ?? null, self::string($http['path'] ?? null, '/'));
        return str_starts_with($path, '/') ? $path : "/$path";
    }

    /** Deletes the temporary files of the uploads the request carried. */
    public static function cleanUp(Request $request): void
    {
        $walk = static function (mixed $files) use (&$walk): void {
            if ($files instanceof UploadedFile) {
                @unlink($files->getPathname());
            } elseif (is_array($files)) {
                array_walk($files, $walk);
            }
        };
        $walk($request->files->all());
    }

    /**
     * @return array{0: array<array-key, mixed>, 1: array<array-key, mixed>} the fields and the uploaded files, nested
     *         the way PHP nests `a[b]` names
     */
    private static function multipart(string $body, string $contentType): array
    {
        if (preg_match('/boundary=(?:"([^"]+)"|([^;\s]+))/i', $contentType, $match) !== 1) {
            return [[], []];
        }
        $boundary = $match[1] !== '' ? $match[1] : $match[2];
        $fields = [];
        $uploads = [];
        /** @var list<array{string, string, string}> $paths */
        $paths = [];
        // RFC 2046: a delimiter is CRLF + "--boundary" (the first may start the body), so "--boundary" inside a line is content.
        foreach (explode("\r\n--$boundary", "\r\n$body") as $index => $part) {
            // The preamble and the closing "--".
            if ($index === 0 || str_starts_with($part, '--')) {
                continue;
            }
            $part = ltrim($part, " \t");
            if (! str_starts_with($part, "\r\n")) {
                continue;
            }
            $part = substr($part, 2);
            // A part without headers starts with its own blank line.
            $split = str_starts_with($part, "\r\n") ? 0 : strpos($part, "\r\n\r\n");
            if ($split === false) {
                continue;
            }
            $rawHeaders = substr($part, 0, $split);
            $content = substr($part, $split + ($split === 0 ? 2 : 4));
            $partHeaders = [];
            foreach (explode("\r\n", $rawHeaders) as $line) {
                $pair = explode(':', $line, 2);
                if (count($pair) === 2) {
                    $partHeaders[strtolower(trim($pair[0]))] = trim($pair[1]);
                }
            }
            $disposition = $partHeaders['content-disposition'] ?? '';
            if (preg_match('/\bname="((?:[^"\\\\]|\\\\.)*)"/', $disposition, $name) !== 1) {
                continue;
            }
            $name = stripslashes($name[1]);
            if (preg_match('/\bfilename="((?:[^"\\\\]|\\\\.)*)"/', $disposition, $file) !== 1) {
                $fields[] = urlencode($name) . '=' . urlencode($content);
                continue;
            }
            // An empty file input (PHP: UPLOAD_ERR_NO_FILE) is no upload.
            if ($file[1] === '') {
                continue;
            }
            $path = tempnam(self::tempDir(), 'arco-upload-');
            if ($path === false || file_put_contents($path, $content) === false) {
                continue;
            }
            $uploads[] = urlencode($name) . '=' . count($paths);
            $paths[] = [$path, stripslashes($file[1]), $partHeaders['content-type'] ?? 'application/octet-stream'];
        }
        parse_str(implode('&', $fields), $post);
        parse_str(implode('&', $uploads), $slots);
        $place = static function (mixed $slot) use (&$place, $paths): mixed {
            if (is_array($slot)) {
                return array_map($place, $slot);
            }
            $upload = is_string($slot) ? ($paths[(int) $slot] ?? null) : null;
            return is_array($upload) ? new UploadedFile($upload[0], $upload[1], $upload[2], \UPLOAD_ERR_OK, true) : null;
        };
        $files = [];
        foreach ($slots as $key => $slot) {
            $files[$key] = $place($slot);
        }
        return [$post, $files];
    }

    private static function tempDir(): string
    {
        $dir = getenv('ARCO_TMP');
        return is_string($dir) && is_dir($dir) ? $dir : sys_get_temp_dir();
    }

    /** @return array<array-key, mixed> */
    private static function array(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    private static function string(mixed $value, string $default): string
    {
        return is_string($value) && $value !== '' ? $value : $default;
    }
}
