<?php declare(strict_types=1);

namespace Multiapi\Arco\Deploy;

use Multiapi\Arco\Arco;
use Multiapi\Arco\Aws\Endpoint;
use Multiapi\Arco\Binary\RuntimeManifest;
use Multiapi\Arco\Config\AppConfig;

/**
 * Arco's managed PHP runtime, a Lambda customer-managed runtime (arco.php managed()): the classic functions
 * run on it instead of provided.al2023. It runs the zip's own bootstrap with ARCO_PHP_BINARY set to its PHP, so
 * the console zip carries no PHP.
 */
final class ManagedRuntime
{
    /** The AWS account that publishes the runtime. */
    public const ACCOUNT = '742779410713';
    /** The runtime alias: its contract with runtime/bootstrap. */
    public const ALIAS = 'c1';
    public const PHP_MINORS = ['8.5'];
    /** The regions the runtime is published in: the Web Functions regions. */
    public const REGIONS = Arco::REGIONS;
    public const DEFAULT_MINOR = '8.5';

    public static function name(string $minor): string
    {
        return 'arco-php-' . str_replace('.', '', $minor);
    }

    public static function arn(string $region, string $minor): string
    {
        return "arn:aws:lambda:$region:" . self::ACCOUNT . ':runtime/' . self::name($minor);
    }

    /** The PHP minor of a build id such as php8.5.11-fp1.13.0-r2, or null (no build, or an old id without PHP in it). */
    public static function buildMinor(?string $build): ?string
    {
        if ($build === null || ! preg_match(RuntimeManifest::ID_PATTERN, $build, $m)) {
            return null;
        }
        return implode('.', array_slice(explode('.', $m[1]), 0, 2));
    }

    /** The PHP minor the config asks for: php(), else the build() id's, else the default. */
    public static function minor(AppConfig $config): string
    {
        return $config->runtime->php ?? self::buildMinor($config->runtime->build) ?? self::DEFAULT_MINOR;
    }

    /** Whether this deploy puts the classic functions on the runtime. */
    public static function applies(AppConfig $config): bool
    {
        return $config->managed && ! $config->isProcess() && self::servesCustomRuntimes();
    }

    /** An emulator (AWS_ENDPOINT_URL, such as Floci) has no customer-managed runtimes. */
    public static function servesCustomRuntimes(): bool
    {
        return ! Endpoint::servesAll(['lambda']);
    }

    /**
     * What a classic function's settings add: nothing unless applies().
     *
     * @return array{Runtime?: string, RuntimeConfig?: array{RuntimeArn: string, RuntimeAlias: string}}
     */
    public static function settings(AppConfig $config): array
    {
        if (! self::applies($config)) {
            return [];
        }
        return [
            'Runtime' => 'custom',
            'RuntimeConfig' => ['RuntimeArn' => self::arn((string) $config->region, self::minor($config)), 'RuntimeAlias' => self::ALIAS],
        ];
    }
}
