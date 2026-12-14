<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Unit\Laravel;

use Illuminate\Routing\UrlGenerator;
use Illuminate\Routing\RouteCollection;
use Multiapi\Arco\Laravel\Http\FunctionUrlEvent;
use Multiapi\Arco\Laravel\Http\RestApiEvent;
use Multiapi\Arco\Laravel\Http\RestApiResponse;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

final class RestApiEventTest extends TestCase
{
    private const HOST = 'abc123.execute-api.sa-west-1.amazonaws.com';

    /**
     * @param array<string, list<string>> $headers multiValueHeaders
     * @param array<string, mixed> $override
     * @return array<string, mixed>
     */
    private static function event(string $method = 'GET', string $path = '/foo', array $headers = [], array $override = []): array
    {
        $single = [];
        foreach ($headers as $name => $values) {
            $single[$name] = $values[count($values) - 1];
        }
        return array_replace([
            'resource' => '/{proxy+}',
            'path' => $path,
            'httpMethod' => $method,
            'headers' => $single === [] ? null : $single,
            'multiValueHeaders' => $headers === [] ? null : $headers,
            'queryStringParameters' => null,
            'multiValueQueryStringParameters' => null,
            'pathParameters' => ['proxy' => ltrim($path, '/')],
            'requestContext' => [
                'resourcePath' => '/{proxy+}',
                'httpMethod' => $method,
                'path' => "/live$path",
                'stage' => 'live',
                'domainName' => self::HOST,
                'identity' => ['sourceIp' => '10.1.2.3'],
            ],
            'body' => null,
            'isBase64Encoded' => false,
        ], $override);
    }

    public function test_detects_payload_1_0(): void
    {
        self::assertTrue(RestApiEvent::matches(self::event()));
        self::assertTrue(RestApiEvent::matches(['version' => '1.0', 'httpMethod' => 'GET']));
        self::assertFalse(RestApiEvent::matches(['version' => '2.0', 'rawPath' => '/', 'requestContext' => ['http' => ['method' => 'GET']]]));
        self::assertFalse(RestApiEvent::matches(['version' => '2.0', 'httpMethod' => 'GET']));
        self::assertFalse(RestApiEvent::matches(['arco' => 'warm']));
    }

    public function test_method_path_host_and_ip(): void
    {
        $request = RestApiEvent::toRequest(self::event('PUT', '/foo/bar'));

        self::assertSame('PUT', $request->getMethod());
        self::assertSame('/foo/bar', $request->getPathInfo());
        self::assertSame(self::HOST, $request->getHost());
        self::assertSame('10.1.2.3', $request->ip());
        self::assertTrue($request->isSecure());
    }

    public function test_the_stage_is_the_base_url_on_the_execute_api_host(): void
    {
        $request = RestApiEvent::toRequest(self::event('GET', '/foo', [], ['multiValueQueryStringParameters' => ['a' => ['1']]]));

        self::assertSame('/foo', $request->getPathInfo());
        self::assertSame('/live', $request->getBaseUrl());
        self::assertSame('/live', $request->getBasePath());
        self::assertSame('/live/foo?a=1', $request->getRequestUri());
        self::assertSame('https://' . self::HOST . '/live', $request->root());
        self::assertSame('https://' . self::HOST . '/live/foo?a=1', $request->fullUrl());
        $url = new UrlGenerator(new RouteCollection(), $request);
        self::assertSame('https://' . self::HOST . '/live/bar', $url->to('/bar'));
    }

    public function test_the_root_path_with_a_stage(): void
    {
        $request = RestApiEvent::toRequest(self::event('GET', '/', [], ['resource' => '/']));

        self::assertSame('/', $request->getPathInfo());
        self::assertSame('/live', $request->getBaseUrl());
    }

    public function test_no_stage_prefix_behind_a_trusted_proxy_or_without_a_stage(): void
    {
        $proxied = RestApiEvent::toRequest(self::event('GET', '/foo', ['X-Forwarded-Host' => ['shop.example.com']]), trustedProxy: true);
        self::assertSame('shop.example.com', $proxied->getHost());
        self::assertSame('', $proxied->getBaseUrl());
        self::assertSame('/foo', $proxied->getPathInfo());

        foreach (['', '$default'] as $stage) {
            $event = self::event();
            $event['requestContext']['stage'] = $stage;
            $request = RestApiEvent::toRequest($event);
            self::assertSame('', $request->getBaseUrl(), $stage);
            self::assertSame('/foo', $request->getPathInfo(), $stage);
        }

        // A custom domain (base path mapping): the path the client called has no stage.
        $custom = self::event();
        $custom['requestContext']['path'] = '/foo';
        $custom['requestContext']['domainName'] = 'api.example.com';
        $request = RestApiEvent::toRequest($custom);
        self::assertSame('', $request->getBaseUrl());
        self::assertSame('https://api.example.com/foo', $request->url());
    }

    public function test_a_trusted_proxy_without_forwarded_host_keeps_the_stage(): void
    {
        $request = RestApiEvent::toRequest(self::event(), trustedProxy: true);

        self::assertSame('/live', $request->getBaseUrl());
    }

    public function test_query_from_multi_value_parameters_with_repeated_and_array_keys(): void
    {
        $request = RestApiEvent::toRequest(self::event('GET', '/foo', [], [
            'queryStringParameters' => ['a[]' => '2', 'q' => 'x y'],
            'multiValueQueryStringParameters' => ['a[]' => ['1', '2'], 'q' => ['x y'], 'e' => ['a&b=c']],
        ]));

        self::assertSame(['1', '2'], $request->query('a'));
        self::assertSame('x y', $request->query('q'));
        self::assertSame('a&b=c', $request->query('e'));
    }

    public function test_query_from_single_value_parameters(): void
    {
        $request = RestApiEvent::toRequest(self::event('GET', '/foo', [], ['queryStringParameters' => ['a' => '1', 'b[c]' => '2']]));

        self::assertSame('1', $request->query('a'));
        self::assertSame(['c' => '2'], $request->query('b'));
    }

    public function test_headers_are_case_insensitive_and_repeated_values_joined(): void
    {
        $request = RestApiEvent::toRequest(self::event('GET', '/foo', [
            'Accept' => ['text/html', 'application/json'],
            'X-Custom' => ['one'],
            'Cookie' => ['a=1', 'b=2'],
        ]));

        self::assertSame('text/html, application/json', $request->headers->get('accept'));
        self::assertSame('one', $request->headers->get('x-custom'));
        self::assertSame('1', $request->cookies->get('a'));
        self::assertSame('2', $request->cookies->get('b'));
        self::assertSame('a=1; b=2', $request->headers->get('cookie'));
    }

    public function test_single_value_headers_when_no_multi_value_headers(): void
    {
        $event = self::event();
        $event['headers'] = ['X-One' => '1', 'Cookie' => 'k=v'];
        $request = RestApiEvent::toRequest($event);

        self::assertSame('1', $request->headers->get('x-one'));
        self::assertSame('v', $request->cookies->get('k'));
    }

    public function test_untrusted_drops_forwarded_and_cloudfront_headers(): void
    {
        $request = RestApiEvent::toRequest(self::event('GET', '/foo', [
            'X-Forwarded-Host' => ['shop.example.com'],
            'X-Forwarded-For' => ['6.6.6.6'],
            'Forwarded' => ['for=9.9.9.9'],
            'CloudFront-Viewer-Address' => ['203.0.113.9:4431'],
            'X-Arco-Origin' => ['s3cr3t'],
        ]));

        self::assertSame(self::HOST, $request->getHost());
        self::assertSame('10.1.2.3', $request->ip());
        self::assertNull($request->headers->get('forwarded'));
        self::assertFalse($request->headers->has('cloudfront-viewer-address'));
        self::assertFalse($request->headers->has('x-arco-origin'));
        self::assertSame('/live', $request->getBaseUrl());
    }

    public function test_trusted_proxy_takes_host_and_viewer_ip(): void
    {
        $request = RestApiEvent::toRequest(self::event('GET', '/foo', [
            'X-Forwarded-Host' => ['shop.example.com'],
            'CloudFront-Viewer-Address' => ['203.0.113.9:4431'],
            'X-Forwarded-For' => ['6.6.6.6'],
        ]), trustedProxy: true);

        self::assertSame('shop.example.com', $request->getHost());
        self::assertSame('203.0.113.9', $request->ip());
        self::assertTrue($request->headers->has('cloudfront-viewer-address'));
    }

    public function test_trusted_proxy_rejects_a_malformed_forwarded_host(): void
    {
        $request = RestApiEvent::toRequest(self::event('GET', '/foo', ['X-Forwarded-Host' => ['evil.test/<x>']]), trustedProxy: true);

        self::assertSame(self::HOST, $request->getHost());
        self::assertSame('/live', $request->getBaseUrl());
    }

    public function test_base64_and_form_bodies(): void
    {
        $json = RestApiEvent::toRequest(self::event('POST', '/foo', ['Content-Type' => ['application/json']], [
            'body' => base64_encode('{"n":2}'),
            'isBase64Encoded' => true,
        ]));
        self::assertSame(['n' => 2], $json->json()->all());

        $form = RestApiEvent::toRequest(self::event('POST', '/foo', ['Content-Type' => ['application/x-www-form-urlencoded']], ['body' => 'a=1&b%5B%5D=2']));
        self::assertSame(['a' => '1', 'b' => ['2']], $form->request->all());
    }

    public function test_multipart_uploads(): void
    {
        $body = "--XyZ\r\nContent-Disposition: form-data; name=\"title\"\r\n\r\nhello\r\n"
            . "--XyZ\r\nContent-Disposition: form-data; name=\"doc\"; filename=\"a.txt\"\r\nContent-Type: text/plain\r\n\r\nfile body\r\n--XyZ--\r\n";
        $request = RestApiEvent::toRequest(self::event('POST', '/foo', ['Content-Type' => ['multipart/form-data; boundary=XyZ']], [
            'body' => base64_encode($body),
            'isBase64Encoded' => true,
        ]));

        self::assertSame('hello', $request->request->get('title'));
        $file = $request->files->get('doc');
        self::assertInstanceOf(\Symfony\Component\HttpFoundation\File\UploadedFile::class, $file);
        self::assertSame('a.txt', $file->getClientOriginalName());
        self::assertSame('file body', file_get_contents($file->getPathname()));
        FunctionUrlEvent::cleanUp($request);
    }

    public function test_a_decoded_path_is_encoded(): void
    {
        self::assertSame('/a%20b/%C3%B1', RestApiEvent::path(['path' => '/a b/ñ']));
        self::assertSame('/a%20b', RestApiEvent::path(['path' => '/a%20b']));
        self::assertSame('/', RestApiEvent::path([]));
    }

    public function test_request_context_attribute_is_the_events(): void
    {
        $context = RestApiEvent::toRequest(self::event())->attributes->get('arco.request_context');

        self::assertIsArray($context);
        self::assertSame('live', $context['stage']);
        self::assertArrayNotHasKey('http', $context);
    }

    public function test_response_in_1_0_shape(): void
    {
        $response = new Response('ok', 201, ['Content-Type' => 'text/plain', 'X-Multi' => ['a', 'b']]);
        $response->headers->setCookie(Cookie::create('a', '1'));
        $response->headers->setCookie(Cookie::create('b', '2'));

        $answer = RestApiResponse::fromResponse($response);

        self::assertSame(201, $answer['statusCode']);
        self::assertArrayNotHasKey('cookies', $answer);
        self::assertSame('text/plain', $answer['headers']['content-type']);
        self::assertSame(['text/plain'], $answer['multiValueHeaders']['content-type']);
        self::assertArrayNotHasKey('set-cookie', $answer['headers']);
        self::assertCount(2, $answer['multiValueHeaders']['set-cookie']);
        self::assertStringStartsWith('a=1', $answer['multiValueHeaders']['set-cookie'][0]);
        self::assertStringStartsWith('b=2', $answer['multiValueHeaders']['set-cookie'][1]);
        self::assertSame('ok', $answer['body']);
        self::assertFalse($answer['isBase64Encoded']);
    }
}
