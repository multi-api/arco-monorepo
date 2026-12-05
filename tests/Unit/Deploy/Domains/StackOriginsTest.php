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

    private function domainConfig(bool $http = false): AppConfig
    {
        $app = App::make('shop')->region('us-east-2');
        if ($http) {
            $app->http('status', routes: ['/_status', '/api/*'], timeout: 20, via: 'domain');
            $app->http('reports', routes: ['/r'], timeout: 59, via: 'domain');
            $app->http('public', routes: ['/pub'], via: 'url');
        }
        return ConfigResolver::resolve($app->environment('production', fn (Environment $e) => $e->timeout(30)->domain(['arco.acmeapp.io', 'api-arco.acmeapp.io']))->toArray(), 'production');
    }

    private function tenantConfig(bool $http = false): AppConfig
    {
        $app = App::make('shop')->region('us-east-1')->tenantDomains('routing.example.com');
        if ($http) {
            $app->http('status', routes: ['/_status', '/api/*'], timeout: 20, via: 'domain');
            $app->http('reports', routes: ['/r'], timeout: 59, via: 'domain');
        }
        return ConfigResolver::resolve($app->environment('production')->toArray(), 'production');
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

        self::assertSame(['ForwardHost', 'ForwardHostHttp', 'OriginAccess', 'OriginAccessHttp', 'Distribution'], array_keys($resources));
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
            'FunctionAssociations' => [['EventType' => 'viewer-request', 'FunctionARN' => ['Fn::GetAtt' => ['ForwardHostHttp', 'FunctionARN']]]],
        ], $behaviors[0]);
        self::assertSame('http-reports', $behaviors[3]['TargetOriginId']);
        self::assertSame('arco-endpoint', $behaviors[5]['TargetOriginId']);
        self::assertSame(DomainStack::CACHING_OPTIMIZED, $behaviors[5]['CachePolicyId']);
        self::assertSame(['Fn::GetAtt' => ['ForwardHost', 'FunctionARN']], $behaviors[5]['FunctionAssociations'][0]['FunctionARN']);
        self::assertSame('arco-endpoint', $distribution['DefaultCacheBehavior']['TargetOriginId']);
    }

    public function test_the_http_viewer_function_sets_the_viewer_address_and_leaves_the_web_function_alone(): void
    {
        $config = $this->domainConfig(true);
        [$origins, $routes] = $this->http($config);
        $template = DomainStack::template($config, 'abc.xpt.lambda-web.us-east-2.on.aws', self::CERT, [], true, $origins, $routes);
        $http = $template['Resources']['ForwardHostHttp']['Properties'];
        self::assertSame('arco-shop-production-host-http', $http['Name']);
        self::assertSame(DomainStack::functionCodeHttp(), $http['FunctionCode']);
        self::assertStringContainsString("'x-arco-viewer-address'", $http['FunctionCode']);
        self::assertStringContainsString('event.viewer.ip', $http['FunctionCode']);
        self::assertStringContainsString("request.headers['x-forwarded-host']", $http['FunctionCode']);
        self::assertLessThan(10240, strlen($http['FunctionCode']));
        self::assertLessThanOrEqual(128, strlen($http['FunctionConfig']['Comment']));
        self::assertSame(DomainStack::functionCode(), $template['Resources']['ForwardHost']['Properties']['FunctionCode']);
        self::assertStringNotContainsString('x-arco-viewer-address', DomainStack::functionCode());
    }

    public function test_without_origin_access_http_origins_are_not_signed(): void
    {
        $config = $this->domainConfig(true);
        [$origins, $routes] = $this->http($config);
        $template = DomainStack::template($config, 'abc.xpt.lambda-web.us-east-2.on.aws', self::CERT, [], false, $origins, $routes);
        self::assertSame(['ForwardHost', 'ForwardHostHttp', 'Distribution'], array_keys($template['Resources']));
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

        self::assertSame(['ForwardHost', 'ForwardHostHttp', 'OriginAccess', 'OriginAccessHttp', 'AssetCachePolicy', 'Distribution', 'ConnectionGroup'], array_keys($resources));
        self::assertSame('arco-shop-production-tenant-oac-http', $resources['OriginAccessHttp']['Properties']['OriginAccessControlConfig']['Name']);
        self::assertSame('always', $resources['OriginAccessHttp']['Properties']['OriginAccessControlConfig']['SigningBehavior']);
        self::assertSame('arco-shop-production-tenant-host-http', $resources['ForwardHostHttp']['Properties']['Name']);
        self::assertSame(DomainStack::functionCodeHttp(), $resources['ForwardHostHttp']['Properties']['FunctionCode']);
        self::assertSame(['arco-endpoint', 'http-status', 'http-reports'], array_column($distribution['Origins'], 'Id'));
        self::assertSame(['Fn::GetAtt' => ['OriginAccessHttp', 'Id']], $distribution['Origins'][1]['OriginAccessControlId']);
        self::assertSame(['Id', 'DomainName', 'OriginAccessControlId', 'CustomOriginConfig'], array_keys($distribution['Origins'][1]), 'the tenant stack keeps its key order');
        $behaviors = $distribution['CacheBehaviors'];
        self::assertSame(['/_status', '/_status/', '/api/?*', '/r', '/r/', '/build/*', '/img/*'], array_column($behaviors, 'PathPattern'));
        self::assertSame(DomainStack::CACHING_DISABLED, $behaviors[0]['CachePolicyId']);
        self::assertSame(DomainStack::ALL_VIEWER_EXCEPT_HOST_HEADER, $behaviors[0]['OriginRequestPolicyId']);
        self::assertSame(['Fn::GetAtt' => ['ForwardHostHttp', 'FunctionARN']], $behaviors[0]['FunctionAssociations'][0]['FunctionARN']);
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

        self::assertSame(['ForwardHost', 'OriginAccess', 'OriginAccessS3', 'Distribution'], array_keys($resources), 'no HTTP function route: no HTTP viewer function');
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
}
