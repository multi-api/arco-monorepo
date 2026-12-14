<?php declare(strict_types=1);

namespace Multiapi\Arco\Laravel\Storage;

use Aws\CloudFront\UrlSigner;
use Multiapi\Arco\Laravel\ArcoServiceProvider;
use Multiapi\Arco\Laravel\Env;

/**
 * CloudFront canned-policy signed URLs for a storage served through the environment's domain (`storage(..., cdn: ...)`).
 * The key is ARCO_CDN_KEY, which the runtime resolved from its `arco-ssm:` reference before PHP started:
 * `{"keyPairId": "K…", "privateKey": "-----BEGIN PRIVATE KEY-----…", "createdAt": "…"}`. Signing is local (no AWS call).
 */
final class CloudFrontUrls
{
    public const KEY_ENV = 'ARCO_CDN_KEY';

    /** CloudFront has no limit of its own; Arco keeps S3's presigned-URL limit, so moving a storage behind the CDN changes nothing. */
    public const MAX_EXPIRY_SECONDS = 604800;

    /**
     * temporaryUrl() options the CDN forwards to S3 (its origin request policy passes only these query strings).
     * The order here is the order in the URL.
     */
    private const OPTIONS = [
        'ResponseContentDisposition' => 'response-content-disposition',
        'ResponseContentType' => 'response-content-type',
    ];

    /** The ARCO_CDN_KEY value already parsed in this process (Octane workers keep it between requests). */
    private static ?string $parsedValue = null;
    private static ?self $parsed = null;

    private function __construct(private readonly UrlSigner $signer)
    {
    }

    /**
     * The signer for this process's ARCO_CDN_KEY, parsed once. Null without the variable, or when its value is not a key
     * (then one `{"arco":"cdn_key_invalid"}` log line, and disks keep S3 presigned URLs).
     */
    public static function fromEnvironment(): ?self
    {
        $value = Env::get(self::KEY_ENV);
        if ($value === null) {
            return null;
        }
        if ($value !== self::$parsedValue) {
            self::$parsedValue = $value;
            self::$parsed = self::fromJson($value);
            if (self::$parsed === null) {
                ArcoServiceProvider::log(['arco' => 'cdn_key_invalid']);
            }
        }
        return self::$parsed;
    }

    /** @internal For tests: forget the parsed key. */
    public static function flushState(): void
    {
        self::$parsedValue = null;
        self::$parsed = null;
    }

    private static function fromJson(#[\SensitiveParameter] string $json): ?self
    {
        $key = json_decode($json, true);
        if (! is_array($key) || ! is_string($key['keyPairId'] ?? null) || $key['keyPairId'] === '' || ! is_string($key['privateKey'] ?? null)) {
            return null;
        }
        // Checked here first: UrlSigner treats a value openssl cannot read as a file path, and its exception quotes it.
        if (openssl_pkey_get_private($key['privateKey']) === false) {
            while (openssl_error_string() !== false) {
                // Drain OpenSSL's error queue so a later openssl call does not report this one.
            }
            return null;
        }
        try {
            return new self(new UrlSigner($key['keyPairId'], $key['privateKey']));
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * `<base>/<key, each segment percent-encoded>?<response-* options>&Expires=…&Signature=…&Key-Pair-Id=…`. The options
     * are part of what is signed: CloudFront refuses a URL with a parameter added afterwards.
     *
     * @param array<array-key, mixed> $options ResponseContentDisposition and ResponseContentType only
     * @throws \InvalidArgumentException for another option, or an expiry more than 7 days away
     */
    public function sign(string $baseUrl, string $path, \DateTimeInterface $expiration, array $options = []): string
    {
        $expires = $expiration->getTimestamp();
        if ($expires - time() > self::MAX_EXPIRY_SECONDS) {
            throw new \InvalidArgumentException('Temporary URLs of a storage served through the CDN expire within 7 days ('
                . self::MAX_EXPIRY_SECONDS . ' seconds), like S3 presigned URLs.');
        }
        $query = [];
        foreach ($options as $name => $value) {
            if (! isset(self::OPTIONS[$name])) {
                throw new \InvalidArgumentException("The temporaryUrl() option [$name] is not supported for a storage served through the CDN: "
                    . 'use ' . implode(' or ', array_keys(self::OPTIONS)) . '.');
            }
            if (! is_string($value)) {
                throw new \InvalidArgumentException("The temporaryUrl() option [$name] must be a string.");
            }
        }
        foreach (self::OPTIONS as $option => $parameter) {
            if (isset($options[$option])) {
                $query[$parameter] = $options[$option];
            }
        }
        $url = rtrim($baseUrl, '/') . '/' . implode('/', array_map(rawurlencode(...), explode('/', ltrim($path, '/'))));
        if ($query !== []) {
            $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        return $this->signer->getSignedUrl($url, $expires);
    }
}
