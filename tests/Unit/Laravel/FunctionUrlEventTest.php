<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Unit\Laravel;

use Multiapi\Arco\Laravel\Http\FunctionUrlEvent;
use PHPUnit\Framework\TestCase;

final class FunctionUrlEventTest extends TestCase
{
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
