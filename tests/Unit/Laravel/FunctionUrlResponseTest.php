<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Unit\Laravel;

use Illuminate\Http\Response;
use Multiapi\Arco\Laravel\Http\FunctionUrlResponse;
use PHPUnit\Framework\TestCase;

final class FunctionUrlResponseTest extends TestCase
{
    public function test_gzips_large_text_when_accepted(): void
    {
        $html = '<html>' . str_repeat('<p>hello world</p>', 120) . '</html>';
        self::assertGreaterThan(1024, strlen($html));
        $answer = FunctionUrlResponse::fromResponse(new Response($html, 200, ['Content-Type' => 'text/html']), 'gzip, br');

        self::assertSame('gzip', $answer['headers']['content-encoding']);
        self::assertStringContainsString('Accept-Encoding', $answer['headers']['vary']);
        self::assertTrue($answer['isBase64Encoded']);
        self::assertSame($html, gzdecode((string) base64_decode($answer['body'], true)));
    }

    public function test_keeps_existing_vary(): void
    {
        $html = str_repeat('a', 2048);
        $answer = FunctionUrlResponse::fromResponse(new Response($html, 200, ['Content-Type' => 'text/plain', 'Vary' => 'Cookie']), 'gzip');

        self::assertSame('Cookie,Accept-Encoding', $answer['headers']['vary']);
    }

    public function test_does_not_gzip_small_or_encoded_or_unaccepted(): void
    {
        $big = str_repeat('a', 2048);

        $small = FunctionUrlResponse::fromResponse(new Response('tiny', 200, ['Content-Type' => 'text/plain']), 'gzip');
        self::assertArrayNotHasKey('content-encoding', $small['headers']);
        self::assertSame('tiny', $small['body']);

        $encoded = FunctionUrlResponse::fromResponse(new Response($big, 200, ['Content-Type' => 'text/plain', 'Content-Encoding' => 'br']), 'gzip');
        self::assertSame('br', $encoded['headers']['content-encoding']);
        self::assertArrayNotHasKey('vary', $encoded['headers']);

        $unaccepted = FunctionUrlResponse::fromResponse(new Response($big, 200, ['Content-Type' => 'text/plain']), 'br');
        self::assertArrayNotHasKey('content-encoding', $unaccepted['headers']);
        self::assertSame($big, $unaccepted['body']);

        $none = FunctionUrlResponse::fromResponse(new Response($big, 200, ['Content-Type' => 'text/plain']));
        self::assertArrayNotHasKey('content-encoding', $none['headers']);
    }

    public function test_does_not_gzip_binary(): void
    {
        $answer = FunctionUrlResponse::fromResponse(new Response(str_repeat("\xff\x00", 2048), 200, ['Content-Type' => 'image/png']), 'gzip');

        self::assertArrayNotHasKey('content-encoding', $answer['headers']);
    }

    public function test_does_not_gzip_partial_content(): void
    {
        $body = str_repeat('a', 2048);
        $range = FunctionUrlResponse::fromResponse(new Response($body, 200, ['Content-Type' => 'text/plain', 'Content-Range' => 'bytes 0-2047/9999']), 'gzip');
        self::assertArrayNotHasKey('content-encoding', $range['headers']);

        $partial = FunctionUrlResponse::fromResponse(new Response($body, 206, ['Content-Type' => 'text/plain']), 'gzip');
        self::assertArrayNotHasKey('content-encoding', $partial['headers']);
        self::assertSame($body, $partial['body']);
    }

    public function test_does_not_gzip_no_transform(): void
    {
        $answer = FunctionUrlResponse::fromResponse(new Response(str_repeat('a', 2048), 200, ['Content-Type' => 'text/plain', 'Cache-Control' => 'public, no-transform']), 'gzip');

        self::assertArrayNotHasKey('content-encoding', $answer['headers']);
    }

    public function test_a_gzipped_strong_etag_becomes_weak(): void
    {
        $body = str_repeat('a', 2048);
        $strong = FunctionUrlResponse::fromResponse(new Response($body, 200, ['Content-Type' => 'text/plain', 'ETag' => '"abc"']), 'gzip');
        self::assertSame('W/"abc"', $strong['headers']['etag']);

        $weak = FunctionUrlResponse::fromResponse(new Response($body, 200, ['Content-Type' => 'text/plain', 'ETag' => 'W/"abc"']), 'gzip');
        self::assertSame('W/"abc"', $weak['headers']['etag']);

        // Not compressed: the validator stays strong.
        $plain = FunctionUrlResponse::fromResponse(new Response($body, 200, ['Content-Type' => 'text/plain', 'ETag' => '"abc"']));
        self::assertSame('"abc"', $plain['headers']['etag']);
    }
}
