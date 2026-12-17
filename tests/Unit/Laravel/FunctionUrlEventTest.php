<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Unit\Laravel;

use Illuminate\Http\Request;
use Multiapi\Arco\Laravel\Http\FunctionUrlEvent;
use PHPUnit\Framework\TestCase;

final class FunctionUrlEventTest extends TestCase
{
    protected function tearDown(): void
    {
        // Laravel's HTTP kernel turns this on for every request; put the static flag back for the other tests.
        (new \ReflectionProperty(Request::class, 'httpMethodParameterOverride'))->setValue(null, false);
        parent::tearDown();
    }

    /** @return array<string, mixed> a POST with this body, as the Function URL delivers it */
    private static function post(string $contentType, string $body, bool $base64 = false): array
    {
        $event = self::event(['content-type' => $contentType]);
        $event['requestContext']['http']['method'] = 'POST';
        $event['body'] = $base64 ? base64_encode($body) : $body;
        $event['isBase64Encoded'] = $base64;
        return $event;
    }

    public function test_a_json_body_is_the_request_input_and_its_method_field_overrides_post(): void
    {
        $request = FunctionUrlEvent::toRequest(self::post('application/json', '{"_method":"PUT","name":"Ana","tags":["a","b"]}'));
        // What Illuminate\Foundation\Http\Kernel::handle() does before routing.
        $request->enableHttpMethodParameterOverride();

        self::assertSame('PUT', $request->getMethod());
        self::assertSame('POST', $request->getRealMethod());
        self::assertSame('Ana', $request->input('name'));
        self::assertSame(['a', 'b'], $request->input('tags'));
        self::assertSame('Ana', $request->json('name'));
        self::assertSame('Ana', $request->request->get('name'));
        self::assertSame(['_method' => 'PUT', 'name' => 'Ana', 'tags' => ['a', 'b']], $request->all());
        self::assertSame('{"_method":"PUT","name":"Ana","tags":["a","b"]}', $request->getContent());
    }

    public function test_a_json_body_with_a_charset_or_a_plus_json_type_is_parsed_too(): void
    {
        foreach (['application/json; charset=utf-8', 'application/vnd.api+json'] as $type) {
            $request = FunctionUrlEvent::toRequest(self::post($type, '{"_method":"PATCH"}', base64: true));
            $request->enableHttpMethodParameterOverride();

            self::assertSame('PATCH', $request->getMethod(), $type);
        }
    }

    public function test_a_json_body_that_is_not_an_object_leaves_the_input_empty(): void
    {
        foreach (['', 'not json', '"text"', '[1,2]'] as $body) {
            $request = FunctionUrlEvent::toRequest(self::post('application/json', $body));
            $request->enableHttpMethodParameterOverride();

            self::assertSame('POST', $request->getMethod(), $body);
        }
    }

    public function test_a_form_body_method_field_overrides_post(): void
    {
        $request = FunctionUrlEvent::toRequest(self::post('application/x-www-form-urlencoded', '_method=DELETE&name=Ana'));
        $request->enableHttpMethodParameterOverride();

        self::assertSame('DELETE', $request->getMethod());
        self::assertSame('Ana', $request->input('name'));
    }

    public function test_a_multipart_body_method_field_overrides_post(): void
    {
        $body = "--XX\r\nContent-Disposition: form-data; name=\"_method\"\r\n\r\nPUT\r\n"
            . "--XX\r\nContent-Disposition: form-data; name=\"name\"\r\n\r\nAna\r\n--XX--\r\n";
        $request = FunctionUrlEvent::toRequest(self::post('multipart/form-data; boundary=XX', $body));
        $request->enableHttpMethodParameterOverride();

        self::assertSame('PUT', $request->getMethod());
        self::assertSame('Ana', $request->input('name'));
    }

    public function test_the_method_override_header_overrides_post(): void
    {
        $event = self::post('application/json', '{}');
        $event['headers']['x-http-method-override'] = 'PATCH';

        self::assertSame('PATCH', FunctionUrlEvent::toRequest($event)->getMethod());
    }

    /**
     * @param array<string, string> $headers
     * @return array<string, mixed>
     */
    private static function event(array $headers = []): array
    {
        return [
            'rawPath' => '/',
            'rawQueryString' => '',
            'headers' => $headers,
            'requestContext' => [
                'domainName' => 'abc.execute-api.us-east-1.amazonaws.com',
                'stage' => '$default',
                'http' => ['method' => 'GET', 'path' => '/', 'sourceIp' => '10.1.2.3'],
            ],
        ];
    }

    public function test_trusted_proxy_takes_host_and_viewer_ip(): void
    {
        $request = FunctionUrlEvent::toRequest(self::event([
            'x-forwarded-host' => 'shop.example.com',
            'cloudfront-viewer-address' => '203.0.113.9:4431',
            'x-forwarded-for' => '6.6.6.6',
        ]), trustedProxy: true);

        self::assertSame('shop.example.com', $request->getHost());
        self::assertSame('shop.example.com', $request->server->get('SERVER_NAME'));
        self::assertSame('shop.example.com', $request->server->get('HTTP_X_FORWARDED_HOST'));
        self::assertSame('203.0.113.9', $request->ip());
        self::assertSame('203.0.113.9', $request->server->get('HTTP_X_FORWARDED_FOR'));
    }

    public function test_trusted_proxy_ipv6_viewer_address(): void
    {
        $request = FunctionUrlEvent::toRequest(self::event([
            'cloudfront-viewer-address' => '2001:db8::1:443',
        ]), trustedProxy: true);

        self::assertSame('2001:db8::1', $request->ip());
    }

    public function test_trusted_proxy_falls_back_to_the_event(): void
    {
        $request = FunctionUrlEvent::toRequest(self::event(['x-forwarded-for' => '6.6.6.6']), trustedProxy: true);

        self::assertSame('abc.execute-api.us-east-1.amazonaws.com', $request->getHost());
        self::assertSame('10.1.2.3', $request->ip());
    }

    public function test_trusted_proxy_ignores_an_invalid_viewer_address(): void
    {
        foreach (['2001:db8::1', 'not-an-ip:443', 'garbage', '<script>:1'] as $viewer) {
            $request = FunctionUrlEvent::toRequest(self::event(['cloudfront-viewer-address' => $viewer]), trustedProxy: true);

            self::assertSame('10.1.2.3', $request->ip(), $viewer);
        }
    }

    public function test_untrusted_drops_forwarded_headers(): void
    {
        $request = FunctionUrlEvent::toRequest(self::event([
            'x-forwarded-host' => 'shop.example.com',
            'cloudfront-viewer-address' => '203.0.113.9:4431',
            'x-forwarded-for' => '6.6.6.6',
        ]), trustedProxy: false);

        self::assertSame('abc.execute-api.us-east-1.amazonaws.com', $request->getHost());
        self::assertSame('10.1.2.3', $request->ip());
        self::assertSame('abc.execute-api.us-east-1.amazonaws.com', $request->headers->get('x-forwarded-host'));
        self::assertNotSame('shop.example.com', $request->headers->get('x-forwarded-host'));
    }

    public function test_the_origin_secret_never_reaches_the_app(): void
    {
        foreach ([false, true] as $trusted) {
            $request = FunctionUrlEvent::toRequest(self::event(['x-arco-origin' => 's3cr3t', 'x-other' => 'kept']), trustedProxy: $trusted);

            self::assertFalse($request->headers->has('x-arco-origin'));
            self::assertSame('kept', $request->headers->get('x-other'));
        }
    }

    public function test_request_context_attribute(): void
    {
        $request = FunctionUrlEvent::toRequest(self::event());

        $context = $request->attributes->get('arco.request_context');
        self::assertIsArray($context);
        self::assertSame('$default', $context['stage']);
    }
}
