<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Unit\Laravel;

use Multiapi\Arco\Laravel\ArcoServiceProvider;
use Multiapi\Arco\Laravel\Storage\CloudFrontUrls;
use Multiapi\Arco\Tests\Unit\Laravel\Fixtures\CdnTestKey;
use PHPUnit\Framework\TestCase;

final class CloudFrontUrlsTest extends TestCase
{
    private const BASE = 'https://shop.example.com/files';

    /** @var list<array<string, mixed>> */
    private array $lines = [];

    protected function setUp(): void
    {
        CloudFrontUrls::flushState();
        ArcoServiceProvider::$log = function (array $line): void { $this->lines[] = $line; };
    }

    protected function tearDown(): void
    {
        CloudFrontUrls::flushState();
        ArcoServiceProvider::$log = null;
        unset($_SERVER['ARCO_CDN_KEY']);
    }

    private static function urls(): CloudFrontUrls
    {
        $_SERVER['ARCO_CDN_KEY'] = CdnTestKey::json();
        $urls = CloudFrontUrls::fromEnvironment();
        self::assertNotNull($urls);
        return $urls;
    }

    public function test_the_test_key_is_pkcs8_like_the_one_arco_stores(): void
    {
        self::assertStringStartsWith('-----BEGIN PRIVATE KEY-----', CdnTestKey::pair()['private']);
    }

    public function test_signs_a_canned_policy_url_under_the_cdn_base(): void
    {
        $expires = time() + 600;

        $url = self::urls()->sign(self::BASE, 'reports/2026/a.pdf', new \DateTimeImmutable("@$expires"));

        self::assertStringStartsWith(self::BASE . '/reports/2026/a.pdf?Expires=' . $expires . '&Signature=', $url);
        CdnTestKey::assertSigned($url, $expires);
    }

    public function test_a_trailing_slash_on_the_base_or_a_leading_one_on_the_path_is_not_doubled(): void
    {
        $expires = time() + 600;

        $url = self::urls()->sign(self::BASE . '/', '/a.pdf', new \DateTimeImmutable("@$expires"));

        self::assertStringStartsWith(self::BASE . '/a.pdf?Expires=', $url);
        CdnTestKey::assertSigned($url, $expires);
    }

    public function test_signs_keys_with_reserved_characters(): void
    {
        $expires = time() + 600;

        $url = self::urls()->sign(self::BASE, 'my dir/a b+c#?é.pdf', new \DateTimeImmutable("@$expires"));

        self::assertStringStartsWith(self::BASE . '/my%20dir/a%20b%2Bc%23%3F%C3%A9.pdf?Expires=', $url);
        CdnTestKey::assertSigned($url, $expires);
    }

    public function test_response_options_become_signed_query_parameters_before_the_signature(): void
    {
        $expires = time() + 600;

        $url = self::urls()->sign(self::BASE, 'a.pdf', new \DateTimeImmutable("@$expires"), [
            'ResponseContentType' => 'application/pdf',
            'ResponseContentDisposition' => "attachment; filename=\"a b+c.pdf\"; filename*=UTF-8''%C3%A9.pdf",
        ]);

        self::assertStringStartsWith(self::BASE . '/a.pdf?'
            . 'response-content-disposition=' . rawurlencode("attachment; filename=\"a b+c.pdf\"; filename*=UTF-8''%C3%A9.pdf")
            . '&response-content-type=application%2Fpdf&Expires=' . $expires . '&Signature=', $url);
        CdnTestKey::assertSigned($url, $expires);
    }

    public function test_unsupported_option_throws(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('ResponseCacheControl');

        self::urls()->sign(self::BASE, 'a.pdf', new \DateTimeImmutable('+10 minutes'), ['ResponseCacheControl' => 'no-cache']);
    }

    public function test_a_non_string_option_value_throws(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('ResponseContentType');

        self::urls()->sign(self::BASE, 'a.pdf', new \DateTimeImmutable('+10 minutes'), ['ResponseContentType' => ['x']]);
    }

    public function test_expiry_over_seven_days_throws(): void
    {
        $urls = self::urls();
        $expires = time() + 604800 - 5;
        CdnTestKey::assertSigned($urls->sign(self::BASE, 'a.pdf', new \DateTimeImmutable("@$expires")), $expires);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('7 days');
        $urls->sign(self::BASE, 'a.pdf', new \DateTimeImmutable('+7 days +1 minute'));
    }

    public function test_the_key_is_parsed_once_per_process(): void
    {
        $first = self::urls();

        self::assertSame($first, CloudFrontUrls::fromEnvironment());
    }

    public function test_no_key_means_no_signer_and_no_log(): void
    {
        self::assertNull(CloudFrontUrls::fromEnvironment());
        self::assertSame([], $this->lines);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidKeys(): iterable
    {
        yield 'not json' => ['{"keyPairId":'];
        yield 'no key pair id' => ['{"privateKey":"-----BEGIN PRIVATE KEY-----"}'];
        yield 'not a pem' => ['{"keyPairId":"K1","privateKey":"-----BEGIN PRIVATE KEY-----\nc2VjcmV0LW1hdGVyaWFs\n-----END PRIVATE KEY-----"}'];
        yield 'an unresolved reference' => ['arco-ssm:/arco/shop/prod/cdn-key'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidKeys')]
    public function test_an_invalid_key_logs_once_without_the_key_and_gives_no_signer(string $value): void
    {
        $_SERVER['ARCO_CDN_KEY'] = $value;

        self::assertNull(CloudFrontUrls::fromEnvironment());
        self::assertNull(CloudFrontUrls::fromEnvironment());

        self::assertSame([['arco' => 'cdn_key_invalid']], $this->lines);
    }
}
