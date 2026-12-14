<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Unit\Deploy\Domains;

use Multiapi\Arco\Config\App;
use Multiapi\Arco\Config\AppConfig;
use Multiapi\Arco\Config\ConfigResolver;
use Multiapi\Arco\Config\Environment;
use Multiapi\Arco\Deploy\Domains\DomainStack;
use Multiapi\Arco\Deploy\Domains\StackOrigin;
use Multiapi\Arco\Deploy\Domains\StackRoute;
use Multiapi\Arco\Deploy\Domains\TenantDomainStack;
use PHPUnit\Framework\TestCase;

/** Origins and routes as data: byte-identical templates without extras, HTTP function origins, s3 and none origins. */
final class StackOriginsTest extends TestCase
{
    private const CERT = 'arn:aws:acm:us-east-1:111111111111:certificate/abc';
    private const PATHS = ['/build/*', '/img/*'];

    private function domainConfig(bool $http = false, string $name = 'shop', string $env = 'production'): AppConfig
    {
        $app = App::make($name)->region('us-east-2');
        if ($http) {
            $app->http('status', routes: ['/_status', '/api/*'], timeout: 20, via: 'domain');
            $app->http('reports', routes: ['/r'], timeout: 59, via: 'domain');
            $app->http('public', routes: ['/pub'], via: 'url');
        }
        return ConfigResolver::resolve($app->environment($env, fn (Environment $e) => $e->timeout(30)->domain($name === 'shop' ? ['arco.acmeapp.io', 'api-arco.acmeapp.io'] : ['arco.acmeapp.io']))->toArray(), $env);
    }

    private function tenantConfig(bool $http = false, string $name = 'shop', string $env = 'production'): AppConfig
    {
        $app = App::make($name)->region('us-east-1')->tenantDomains('routing.example.com');
        if ($http) {
            $app->http('status', routes: ['/_status', '/api/*'], timeout: 20, via: 'domain');
            $app->http('reports', routes: ['/r'], timeout: 59, via: 'domain');
        }
        return ConfigResolver::resolve($app->environment($env)->toArray(), $env);
    }

    public function test_names_truncated_with_a_hash_stay_byte_identical_to_0_28(): void
    {
        $a = str_repeat('a', 40);
        $e = str_repeat('b', 23);
        self::assertSame(
            file_get_contents(__DIR__ . '/fixtures/domain-longnames.json'),
            DomainStack::body(DomainStack::template($this->domainConfig(false, $a, $e), 'abc.xpt.lambda-web.us-east-2.on.aws', self::CERT, ['/build/*'], true, [], [])),
        );
        self::assertSame(
            file_get_contents(__DIR__ . '/fixtures/tenant-longnames.json'),
            DomainStack::body(TenantDomainStack::template($this->tenantConfig(false, $a, $e), 'origin.lambda-web.example.com', ['/build/*'], true, [], [])),
        );
    }

    /** @return iterable<string, array{string, list<string>, bool}> */
    public static function variants(): iterable
    {
        yield 'nopaths-oac' => ['nopaths-oac', [], true];
        yield 'paths-oac' => ['paths-oac', self::PATHS, true];
        yield 'nopaths-nooac' => ['nopaths-nooac', [], false];
        yield 'paths-nooac' => ['paths-nooac', self::PATHS, false];
    }

    /** @param list<string> $paths */
    #[\PHPUnit\Framework\Attributes\DataProvider('variants')]
    public function test_domain_template_without_http_functions_is_byte_identical_to_0_28(string $name, array $paths, bool $oac): void
    {
        $body = DomainStack::body(DomainStack::template($this->domainConfig(), 'abc.xpt.lambda-web.us-east-2.on.aws', self::CERT, $paths, $oac));
        self::assertSame(file_get_contents(__DIR__ . "/fixtures/domain-$name.json"), $body);
        [$origins, $routes] = DomainStack::httpOrigins($this->domainConfig(), []);
        self::assertSame([[], []], [$origins, $routes]);
        $same = DomainStack::body(DomainStack::template($this->domainConfig(), 'abc.xpt.lambda-web.us-east-2.on.aws', self::CERT, $paths, $oac, $origins, $routes));
        self::assertSame($body, $same);
    }

    /** @param list<string> $paths */
    #[\PHPUnit\Framework\Attributes\DataProvider('variants')]
    public function test_tenant_template_without_http_functions_is_byte_identical_to_0_28(string $name, array $paths, bool $oac): void
    {
        $body = DomainStack::body(TenantDomainStack::template($this->tenantConfig(), 'origin.lambda-web.example.com', $paths, $oac));
        self::assertSame(file_get_contents(__DIR__ . "/fixtures/tenant-$name.json"), $body);
        $same = DomainStack::body(TenantDomainStack::template($this->tenantConfig(), 'origin.lambda-web.example.com', $paths, $oac, [], []));
        self::assertSame($body, $same);
    }

    public function test_http_origins_come_from_via_domain_functions_only(): void
    {
        $config = $this->domainConfig(true);
        [$origins, $routes] = DomainStack::httpOrigins($config, ['status' => 'aaa.lambda-url.us-east-2.on.aws', 'reports' => 'bbb.lambda-url.us-east-2.on.aws', 'public' => 'ccc.lambda-url.us-east-2.on.aws']);
        self::assertEquals([
            new StackOrigin('http-status', 'aaa.lambda-url.us-east-2.on.aws', 'lambda-url', 22),
            new StackOrigin('http-reports', 'bbb.lambda-url.us-east-2.on.aws', 'lambda-url', 60),
        ], $origins);
        self::assertEquals([
            new StackRoute('/_status', 'http-status', true, false),
            new StackRoute('/_status/', 'http-status', true, false),
            new StackRoute('/api/?*', 'http-status', true, false),
            new StackRoute('/r', 'http-reports', true, false),
            new StackRoute('/r/', 'http-reports', true, false),
        ], $routes);
    }

    /** @return array{list<StackOrigin>, list<StackRoute>} */
    private function http(AppConfig $config): array
    {
        return DomainStack::httpOrigins($config, ['status' => 'aaa.lambda-url.us-east-2.on.aws', 'reports' => 'bbb.lambda-url.us-east-2.on.aws']);
    }

    public function test_domain_template_with_http_functions(): void
    {
        $config = $this->domainConfig(true);
        [$origins, $routes] = $this->http($config);
        $template = DomainStack::template($config, 'abc.xpt.lambda-web.us-east-2.on.aws', self::CERT, self::PATHS, true, $origins, $routes);
        $resources = $template['Resources'];
        $distribution = $resources['Distribution']['Properties']['DistributionConfig'];

        self::assertSame(['ForwardHost', 'OriginAccess', 'OriginAccessHttp', 'Distribution'], array_keys($resources));
        self::assertSame(['Type' => 'AWS::CloudFront::OriginAccessControl', 'Properties' => ['OriginAccessControlConfig' => [
            'Name' => 'arco-shop-production-oac-http',
            'Description' => 'Arco: signs requests to the HTTP functions of shop/production',
            'OriginAccessControlOriginType' => 'lambda',
            'SigningBehavior' => 'always',
            'SigningProtocol' => 'sigv4',
        ]]], $resources['OriginAccessHttp']);
        self::assertSame('always-amz-auth', $resources['OriginAccess']['Properties']['OriginAccessControlConfig']['SigningBehavior']);

        self::assertSame(['arco-endpoint', 'http-status', 'http-reports'], array_column($distribution['Origins'], 'Id'));
        self::assertSame([
            'Id' => 'http-status',
            'DomainName' => 'aaa.lambda-url.us-east-2.on.aws',
            'CustomOriginConfig' => ['OriginProtocolPolicy' => 'https-only', 'HTTPSPort' => 443, 'OriginSSLProtocols' => ['TLSv1.2'], 'OriginReadTimeout' => 22, 'OriginKeepaliveTimeout' => 5],
            'OriginAccessControlId' => ['Fn::GetAtt' => ['OriginAccessHttp', 'Id']],
        ], $distribution['Origins'][1]);
        self::assertSame(60, $distribution['Origins'][2]['CustomOriginConfig']['OriginReadTimeout'], 'function timeout + 2, at most 60');
        self::assertSame(['Fn::GetAtt' => ['OriginAccess', 'Id']], $distribution['Origins'][0]['OriginAccessControlId']);

        $behaviors = $distribution['CacheBehaviors'];
        self::assertSame(['/_status', '/_status/', '/api/?*', '/r', '/r/', '/build/*', '/img/*'], array_column($behaviors, 'PathPattern'), 'function routes, then cached paths, then the default');
        self::assertSame([
            'PathPattern' => '/_status',
            'TargetOriginId' => 'http-status',
            'ViewerProtocolPolicy' => 'redirect-to-https',
            'AllowedMethods' => ['GET', 'HEAD', 'OPTIONS', 'PUT', 'PATCH', 'POST', 'DELETE'],
            'CachedMethods' => ['GET', 'HEAD'],
            'CachePolicyId' => DomainStack::CACHING_DISABLED,
            'OriginRequestPolicyId' => DomainStack::ALL_VIEWER_EXCEPT_HOST_HEADER,
            'Compress' => true,
            'FunctionAssociations' => [['EventType' => 'viewer-request', 'FunctionARN' => ['Fn::GetAtt' => ['ForwardHost', 'FunctionARN']]]],
        ], $behaviors[0]);
        self::assertSame('http-reports', $behaviors[3]['TargetOriginId']);
        self::assertSame('arco-endpoint', $behaviors[5]['TargetOriginId']);
        self::assertSame(DomainStack::CACHING_OPTIMIZED, $behaviors[5]['CachePolicyId']);
        self::assertSame(['Fn::GetAtt' => ['ForwardHost', 'FunctionARN']], $behaviors[5]['FunctionAssociations'][0]['FunctionARN']);
        self::assertSame('arco-endpoint', $distribution['DefaultCacheBehavior']['TargetOriginId']);
    }

    public function test_without_origin_access_http_origins_are_not_signed(): void
    {
        $config = $this->domainConfig(true);
        [$origins, $routes] = $this->http($config);
        $template = DomainStack::template($config, 'abc.xpt.lambda-web.us-east-2.on.aws', self::CERT, [], false, $origins, $routes);
        self::assertSame(['ForwardHost', 'Distribution'], array_keys($template['Resources']));
        foreach ($template['Resources']['Distribution']['Properties']['DistributionConfig']['Origins'] as $origin) {
            self::assertArrayNotHasKey('OriginAccessControlId', $origin);
        }
    }

    public function test_tenant_template_with_http_functions(): void
    {
        $config = $this->tenantConfig(true);
        [$origins, $routes] = $this->http($config);
        $template = TenantDomainStack::template($config, 'origin.lambda-web.example.com', self::PATHS, true, $origins, $routes);
        $resources = $template['Resources'];
        $distribution = $resources['Distribution']['Properties']['DistributionConfig'];

        self::assertSame(['ForwardHost', 'OriginAccess', 'OriginAccessHttp', 'AssetCachePolicy', 'Distribution', 'ConnectionGroup'], array_keys($resources));
        self::assertSame('arco-shop-production-tenant-oac-http', $resources['OriginAccessHttp']['Properties']['OriginAccessControlConfig']['Name']);
        self::assertSame('always', $resources['OriginAccessHttp']['Properties']['OriginAccessControlConfig']['SigningBehavior']);
        self::assertSame(['arco-endpoint', 'http-status', 'http-reports'], array_column($distribution['Origins'], 'Id'));
        self::assertSame(['Fn::GetAtt' => ['OriginAccessHttp', 'Id']], $distribution['Origins'][1]['OriginAccessControlId']);
        self::assertSame(['Id', 'DomainName', 'OriginAccessControlId', 'CustomOriginConfig'], array_keys($distribution['Origins'][1]), 'the tenant stack keeps its key order');
        $behaviors = $distribution['CacheBehaviors'];
        self::assertSame(['/_status', '/_status/', '/api/?*', '/r', '/r/', '/build/*', '/img/*'], array_column($behaviors, 'PathPattern'));
        self::assertSame(DomainStack::CACHING_DISABLED, $behaviors[0]['CachePolicyId']);
        self::assertSame(DomainStack::ALL_VIEWER_EXCEPT_HOST_HEADER, $behaviors[0]['OriginRequestPolicyId']);
        self::assertSame(['Fn::GetAtt' => ['ForwardHost', 'FunctionARN']], $behaviors[0]['FunctionAssociations'][0]['FunctionARN']);
        self::assertSame(['Fn::GetAtt' => ['AssetCachePolicy', 'Id']], $behaviors[5]['CachePolicyId']);
    }

    public function test_s3_and_none_origins_render_for_the_event_functions_work(): void
    {
        $config = $this->domainConfig();
        $origins = [
            new StackOrigin('assets', 'bucket.s3.us-east-2.amazonaws.com', 's3', 30),
            new StackOrigin('gateway', 'abc.execute-api.us-east-2.amazonaws.com', 'none', 31, ['x-arco-origin' => 'secret']),
        ];
        $routes = [new StackRoute('/assets/*', 'assets', false, true), new StackRoute('/gw/*', 'gateway', true, false)];
        $template = DomainStack::template($config, 'abc.xpt.lambda-web.us-east-2.on.aws', self::CERT, [], true, $origins, $routes);
        $resources = $template['Resources'];
        $distribution = $resources['Distribution']['Properties']['DistributionConfig'];

        self::assertSame(['ForwardHost', 'OriginAccess', 'OriginAccessS3', 'Distribution'], array_keys($resources), 'one CloudFront function');
        self::assertSame('s3', $resources['OriginAccessS3']['Properties']['OriginAccessControlConfig']['OriginAccessControlOriginType']);
        self::assertSame('always', $resources['OriginAccessS3']['Properties']['OriginAccessControlConfig']['SigningBehavior']);
        self::assertSame([
            'Id' => 'assets',
            'DomainName' => 'bucket.s3.us-east-2.amazonaws.com',
            'S3OriginConfig' => ['OriginAccessIdentity' => ''],
            'OriginAccessControlId' => ['Fn::GetAtt' => ['OriginAccessS3', 'Id']],
        ], $distribution['Origins'][1]);
        self::assertSame([
            'Id' => 'gateway',
            'DomainName' => 'abc.execute-api.us-east-2.amazonaws.com',
            'CustomOriginConfig' => ['OriginProtocolPolicy' => 'https-only', 'HTTPSPort' => 443, 'OriginSSLProtocols' => ['TLSv1.2'], 'OriginReadTimeout' => 31, 'OriginKeepaliveTimeout' => 5],
            'OriginCustomHeaders' => [['HeaderName' => 'x-arco-origin', 'HeaderValue' => 'secret']],
        ], $distribution['Origins'][2]);

        [$assets, $gateway] = $distribution['CacheBehaviors'];
        self::assertSame(['GET', 'HEAD'], $assets['AllowedMethods']);
        self::assertSame(DomainStack::CACHING_OPTIMIZED, $assets['CachePolicyId']);
        self::assertArrayNotHasKey('OriginRequestPolicyId', $assets);
        self::assertSame('assets', $assets['TargetOriginId']);
        self::assertSame(['Fn::GetAtt' => ['ForwardHost', 'FunctionARN']], $assets['FunctionAssociations'][0]['FunctionARN']);
        self::assertSame(['GET', 'HEAD', 'OPTIONS', 'PUT', 'PATCH', 'POST', 'DELETE'], $gateway['AllowedMethods']);
        self::assertSame(DomainStack::CACHING_DISABLED, $gateway['CachePolicyId']);
        self::assertSame(DomainStack::ALL_VIEWER_EXCEPT_HOST_HEADER, $gateway['OriginRequestPolicyId']);
    }

    private function storageConfig(bool $cdn = true): AppConfig
    {
        $app = App::make('shop')->region('us-east-2')
            ->storage('files', public: ['avatars/'], cdn: $cdn)
            ->storage('backups');
        return ConfigResolver::resolve($app->environment('production', fn (Environment $e) => $e->account('123456789012')->timeout(30)->domain(['arco.acmeapp.io']))->toArray(), 'production');
    }

    public function test_storage_origins_need_a_key_group(): void
    {
        self::assertSame([[], []], DomainStack::storageOrigins($this->storageConfig(), null));
        self::assertSame([[], []], DomainStack::storageOrigins($this->storageConfig(false), 'KG123'));
    }

    public function test_storage_origins_put_public_prefixes_before_the_signed_path(): void
    {
        [$origins, $routes] = DomainStack::storageOrigins($this->storageConfig(), 'KG123');
        self::assertEquals([new StackOrigin('storage-files', 'shop-production-files-123456789012.s3.us-east-2.amazonaws.com', StackOrigin::S3, 30)], $origins);
        self::assertEquals([
            new StackRoute('/files/avatars/*', 'storage-files', false, true, null, true),
            new StackRoute('/files/*', 'storage-files', false, false, 'KG123', true),
        ], $routes);
    }

    public function test_domain_template_with_cdn_storage(): void
    {
        $config = $this->storageConfig();
        [$origins, $routes] = DomainStack::storageOrigins($config, 'KG123');
        $template = DomainStack::template($config, 'abc.xpt.lambda-web.us-east-2.on.aws', self::CERT, self::PATHS, true, $origins, $routes);
        $resources = $template['Resources'];
        $distribution = $resources['Distribution']['Properties']['DistributionConfig'];

        self::assertSame(['ForwardHost', 'StorageRequest', 'OriginAccess', 'OriginAccessS3', 'StorageCachePolicy', 'StorageOriginRequest', 'Distribution'], array_keys($resources));
        self::assertSame([
            'Id' => 'storage-files',
            'DomainName' => 'shop-production-files-123456789012.s3.us-east-2.amazonaws.com',
            'S3OriginConfig' => ['OriginAccessIdentity' => ''],
            'OriginAccessControlId' => ['Fn::GetAtt' => ['OriginAccessS3', 'Id']],
        ], $distribution['Origins'][1]);

        $function = [['EventType' => 'viewer-request', 'FunctionARN' => ['Fn::GetAtt' => ['StorageRequest', 'FunctionARN']]]];
        $behaviors = $distribution['CacheBehaviors'];
        self::assertSame(['/files/avatars/*', '/files/*', '/build/*', '/img/*'], array_column($behaviors, 'PathPattern'));
        self::assertSame([
            'PathPattern' => '/files/avatars/*',
            'TargetOriginId' => 'storage-files',
            'ViewerProtocolPolicy' => 'redirect-to-https',
            'AllowedMethods' => ['GET', 'HEAD'],
            'CachedMethods' => ['GET', 'HEAD'],
            'CachePolicyId' => ['Ref' => 'StorageCachePolicy'],
            'Compress' => true,
            'FunctionAssociations' => $function,
        ], $behaviors[0]);
        self::assertSame([
            'PathPattern' => '/files/*',
            'TargetOriginId' => 'storage-files',
            'ViewerProtocolPolicy' => 'redirect-to-https',
            'TrustedKeyGroups' => ['KG123'],
            'AllowedMethods' => ['GET', 'HEAD'],
            'CachedMethods' => ['GET', 'HEAD'],
            'CachePolicyId' => DomainStack::CACHING_DISABLED,
            'OriginRequestPolicyId' => ['Ref' => 'StorageOriginRequest'],
            'Compress' => true,
            'FunctionAssociations' => $function,
        ], $behaviors[1]);
        self::assertSame(['Fn::GetAtt' => ['ForwardHost', 'FunctionARN']], $behaviors[2]['FunctionAssociations'][0]['FunctionARN']);

        self::assertSame([
            'Type' => 'AWS::CloudFront::Function',
            'Properties' => [
                'Name' => 'arco-shop-production-files',
                'AutoPublish' => true,
                'FunctionCode' => file_get_contents(dirname(__DIR__, 4) . '/packages/arco/' . DomainStack::STORAGE_FUNCTION_SOURCE),
                'FunctionConfig' => [
                    'Comment' => 'Arco: serve storage paths from their bucket, drop the signed-URL query strings',
                    'Runtime' => 'cloudfront-js-2.0',
                ],
            ],
        ], $resources['StorageRequest']);
        self::assertSame(DomainStack::storageFunctionCode(), $resources['StorageRequest']['Properties']['FunctionCode']);
        self::assertSame([
            'Type' => 'AWS::CloudFront::CachePolicy',
            'Properties' => ['CachePolicyConfig' => [
                'Name' => 'arco-shop-production-files-cache',
                'Comment' => 'Arco: public storage prefixes, cached only as the object\'s Cache-Control says',
                'DefaultTTL' => 0,
                'MinTTL' => 0,
                'MaxTTL' => 31536000,
                'ParametersInCacheKeyAndForwardedToOrigin' => [
                    'EnableAcceptEncodingGzip' => true,
                    'EnableAcceptEncodingBrotli' => true,
                    'HeadersConfig' => ['HeaderBehavior' => 'none'],
                    'CookiesConfig' => ['CookieBehavior' => 'none'],
                    'QueryStringsConfig' => ['QueryStringBehavior' => 'none'],
                ],
            ]],
        ], $resources['StorageCachePolicy']);
        self::assertSame([
            'Type' => 'AWS::CloudFront::OriginRequestPolicy',
            'Properties' => ['OriginRequestPolicyConfig' => [
                'Name' => 'arco-shop-production-files-orp',
                'Comment' => 'Arco: signed storage URLs, response overrides only',
                'HeadersConfig' => ['HeaderBehavior' => 'none'],
                'CookiesConfig' => ['CookieBehavior' => 'none'],
                'QueryStringsConfig' => ['QueryStringBehavior' => 'whitelist', 'QueryStrings' => ['response-content-disposition', 'response-content-type']],
            ]],
        ], $resources['StorageOriginRequest']);
        self::assertLessThanOrEqual(128, strlen($resources['StorageRequest']['Properties']['FunctionConfig']['Comment']));
    }

    public function test_storage_resource_names_fit_64_characters(): void
    {
        $long = ConfigResolver::resolve(App::make(str_repeat('a', 40))->region('us-east-2')->storage('files', public: ['pub/'], cdn: true)->environment(str_repeat('b', 23), fn (Environment $e) => $e->account('123456789012')->domain(['arco.acmeapp.io']))->toArray(), str_repeat('b', 23));
        [$origins, $routes] = DomainStack::storageOrigins($long, 'KG123');
        $resources = DomainStack::template($long, 'abc.xpt.lambda-web.us-east-2.on.aws', self::CERT, [], true, $origins, $routes)['Resources'];
        $names = [
            $resources['StorageRequest']['Properties']['Name'],
            $resources['StorageCachePolicy']['Properties']['CachePolicyConfig']['Name'],
            $resources['StorageOriginRequest']['Properties']['OriginRequestPolicyConfig']['Name'],
        ];
        foreach ($names as $name) {
            self::assertLessThanOrEqual(64, strlen($name));
        }
        self::assertCount(3, array_unique($names));
        self::assertSame(DomainStack::accountName($long, 'files'), $names[0]);
    }

    public function test_a_cdn_storage_without_public_prefixes_uses_no_custom_cache_policy(): void
    {
        $config = ConfigResolver::resolve(App::make('shop')->region('us-east-2')->storage('files', cdn: true)->environment('production', fn (Environment $e) => $e->account('123456789012')->domain(['arco.acmeapp.io']))->toArray(), 'production');
        [$origins, $routes] = DomainStack::storageOrigins($config, 'KG123');
        $resources = DomainStack::template($config, 'abc.xpt.lambda-web.us-east-2.on.aws', self::CERT, [], true, $origins, $routes)['Resources'];

        self::assertArrayNotHasKey('StorageCachePolicy', $resources, 'a custom cache policy slot is only spent for public prefixes');
        self::assertArrayHasKey('StorageOriginRequest', $resources);
        self::assertStringNotContainsString('StorageCachePolicy', DomainStack::body(['Resources' => $resources]));
    }

    public function test_storage_without_cdn_leaves_the_template_unchanged(): void
    {
        $config = $this->storageConfig(false);
        [$origins, $routes] = DomainStack::storageOrigins($config, 'KG123');
        $template = DomainStack::template($config, 'abc.xpt.lambda-web.us-east-2.on.aws', self::CERT, self::PATHS, true, $origins, $routes);
        self::assertSame(['ForwardHost', 'OriginAccess', 'Distribution'], array_keys($template['Resources']));
        self::assertSame(
            file_get_contents(__DIR__ . '/fixtures/domain-paths-oac.json'),
            DomainStack::body(DomainStack::template($this->domainConfig(), 'abc.xpt.lambda-web.us-east-2.on.aws', self::CERT, self::PATHS, true, $origins, $routes)),
        );
    }
}
