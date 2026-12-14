<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Unit\Laravel\Fixtures;

use PHPUnit\Framework\Assert;

/** A throwaway RSA 2048 key in ARCO_CDN_KEY's shape, and a check of a CloudFront canned-policy URL against its public half. */
final class CdnTestKey
{
    public const KEY_PAIR_ID = 'K2TESTKEYPAIR';

    /** @var array{private: string, public: string}|null */
    private static ?array $key = null;

    /** @return array{private: string, public: string} PKCS#8 private PEM and public PEM */
    public static function pair(): array
    {
        if (self::$key === null) {
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            Assert::assertNotFalse($key);
            Assert::assertTrue(openssl_pkey_export($key, $private));
            $details = openssl_pkey_get_details($key);
            Assert::assertIsArray($details);
            Assert::assertIsString($private);
            Assert::assertIsString($details['key']);
            self::$key = ['private' => $private, 'public' => $details['key']];
        }
        return self::$key;
    }

    /** The value ARCO_CDN_KEY holds once the runtime resolved its arco-ssm: reference. */
    public static function json(): string
    {
        return json_encode([
            'keyPairId' => self::KEY_PAIR_ID,
            'privateKey' => self::pair()['private'],
            'createdAt' => '2026-12-14T00:00:00Z',
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * Asserts the URL ends in Expires, Signature and Key-Pair-Id (in that order) and that Signature is this key's RSA-SHA1
     * signature of the canned policy for everything before them: what CloudFront checks.
     */
    public static function assertSigned(string $url, int $expires): void
    {
        $matched = preg_match('/^(?<resource>.+)[?&]Expires=(?<expires>\d+)&Signature=(?<signature>[A-Za-z0-9\-_~]+)&Key-Pair-Id=(?<id>[A-Z0-9]+)$/', $url, $m);
        Assert::assertSame(1, $matched, "Not a canned-policy signed URL: $url");
        Assert::assertSame((string) $expires, $m['expires']);
        Assert::assertSame(self::KEY_PAIR_ID, $m['id']);
        $policy = '{"Statement":[{"Resource":"' . $m['resource'] . '","Condition":{"DateLessThan":{"AWS:EpochTime":' . $expires . '}}}]}';
        $signature = base64_decode(strtr($m['signature'], '-_~', '+=/'), true);
        Assert::assertIsString($signature);
        Assert::assertSame(1, openssl_verify($policy, $signature, self::pair()['public'], OPENSSL_ALGO_SHA1), "Signature does not verify for $policy");
    }
}
