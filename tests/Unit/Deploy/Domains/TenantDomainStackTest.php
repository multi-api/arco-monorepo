<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Unit\Deploy\Domains;

use Multiapi\Arco\Config\App;
use Multiapi\Arco\Config\ConfigResolver;
use Multiapi\Arco\Deploy\Domains\DomainStack;
use Multiapi\Arco\Deploy\Domains\StackOrigin;
use Multiapi\Arco\Deploy\Domains\StackRoute;
use Multiapi\Arco\Deploy\Domains\TenantDomainStack;
use PHPUnit\Framework\TestCase;

final class TenantDomainStackTest extends TestCase
{
    public function test_template_builds_a_shared_distribution_and_connection_group_without_tenants(): void
    {
        $config = ConfigResolver::resolve(App::make('shop')->region('us-east-1')
            ->tenantDomains('routing.example.com')->environment('production')->toArray(), 'production');

        $template = TenantDomainStack::template($config, 'origin.lambda-web.example.com', ['/build/*']);
        $resources = $template['Resources'];
        $distribution = $resources['Distribution']['Properties']['DistributionConfig'];

        self::assertSame('tenant-only', $distribution['ConnectionMode']);
        self::assertArrayNotHasKey('Aliases', $distribution);
        self::assertArrayNotHasKey('PriceClass', $distribution);
        // Real CloudFront refuses a tenant-only distribution without this block ("configured for SNI and the minimum
        // SSL protocol version is specified as SSLv3"): no certificate, SNI, an explicit security policy.
        self::assertSame(['CloudFrontDefaultCertificate' => true, 'SslSupportMethod' => 'sni-only', 'MinimumProtocolVersion' => 'TLSv1.2_2021'], $distribution['ViewerCertificate']);
        self::assertSame('origin.lambda-web.example.com', $distribution['Origins'][0]['DomainName']);
        self::assertSame(['Fn::GetAtt' => ['OriginAccess', 'Id']], $distribution['Origins'][0]['OriginAccessControlId']);
        self::assertSame('always-amz-auth', $resources['OriginAccess']['Properties']['OriginAccessControlConfig']['SigningBehavior']);
        self::assertSame('AWS::CloudFront::ConnectionGroup', $resources['ConnectionGroup']['Type']);
        self::assertSame(['Value' => ['Fn::GetAtt' => ['ConnectionGroup', 'RoutingEndpoint']]], $template['Outputs']['RoutingEndpoint']);
        self::assertSame(['Value' => ['Fn::GetAtt' => ['ConnectionGroup', 'Id']]], $template['Outputs']['ConnectionGroupId']);
        foreach ($resources as $resource) {
            self::assertNotSame('AWS::CloudFront::DistributionTenant', $resource['Type']);
        }
    }

    public function test_requests_reach_the_origin_as_with_domain_and_assets_are_cached_per_customer_host(): void
    {
        $config = ConfigResolver::resolve(App::make('shop')->region('us-east-1')
            ->tenantDomains('routing.example.com')->environment('production')->toArray(), 'production');
        $template = TenantDomainStack::template($config, 'origin.lambda-web.example.com', ['/build/*']);
        $resources = $template['Resources'];
        $distribution = $resources['Distribution']['Properties']['DistributionConfig'];

        // Real CloudFront: forwarding the viewer's Host breaks the signed origin request, and rewriting the origin
        // from the function is refused ("The CloudFront function returned an invalid value for origin rewrite").
        // So exactly what domain() does: every viewer header, cookie and query string except Host.
        self::assertSame(DomainStack::ALL_VIEWER_EXCEPT_HOST_HEADER, $distribution['DefaultCacheBehavior']['OriginRequestPolicyId']);
        self::assertSame(DomainStack::CACHING_DISABLED, $distribution['DefaultCacheBehavior']['CachePolicyId']);
        self::assertArrayNotHasKey('OriginRequestPolicy', $resources);
        self::assertSame(DomainStack::functionCode(), $resources['ForwardHost']['Properties']['FunctionCode'], 'the same viewer-request function as domain()');
        self::assertStringNotContainsString('updateRequestOrigin', $resources['ForwardHost']['Properties']['FunctionCode']);

        // Assets are cached per customer host through the function's X-Forwarded-Host, never through Host.
        $cache = $resources['AssetCachePolicy']['Properties']['CachePolicyConfig']['ParametersInCacheKeyAndForwardedToOrigin'];
        self::assertSame(['x-forwarded-host'], $cache['HeadersConfig']['Headers']);
        self::assertSame(['Fn::GetAtt' => ['AssetCachePolicy', 'Id']], $distribution['CacheBehaviors'][0]['CachePolicyId']);
        self::assertArrayNotHasKey('OriginRequestPolicyId', $distribution['CacheBehaviors'][0]);
        self::assertStringNotContainsString('"host"', strtolower(json_encode($cache, JSON_THROW_ON_ERROR)));
    }
    public function test_event_mode_sends_tenants_to_the_api_with_the_origin_secret_and_assets_to_the_bucket(): void
    {
        $config = ConfigResolver::resolve(App::make('shop')->region('sa-west-1')->web('event', api: 'rest')
            ->domain('shop.example.com')->tenantDomains('routing.example.com')->environment('production')->toArray(), 'production');
        $api = new StackOrigin('arco-web', 'rest1.execute-api.sa-west-1.amazonaws.com', StackOrigin::NONE, 30, ['x-arco-origin' => 'secret'], '/live');
        $bucket = new StackOrigin('arco-assets', 'assets.s3.sa-west-1.amazonaws.com', StackOrigin::S3, 30);
        $routes = [new StackRoute('/build/*', 'arco-assets', false, true), new StackRoute('/favicon.ico', 'arco-assets', false, true)];

        $template = TenantDomainStack::template($config, 'rest1.execute-api.sa-west-1.amazonaws.com', [], true, [$bucket], $routes, $api);
        $resources = $template['Resources'];
        $distribution = $resources['Distribution']['Properties']['DistributionConfig'];

        self::assertSame('tenant-only', $distribution['ConnectionMode']);
        [$origin, $assets] = $distribution['Origins'];
        self::assertSame('arco-web', $origin['Id']);
        self::assertSame('rest1.execute-api.sa-west-1.amazonaws.com', $origin['DomainName']);
        self::assertSame('/live', $origin['OriginPath']);
        self::assertSame([['HeaderName' => 'x-arco-origin', 'HeaderValue' => 'secret']], $origin['OriginCustomHeaders']);
        self::assertArrayNotHasKey('OriginAccessControlId', $origin, 'API Gateway takes no origin access control');
        self::assertArrayNotHasKey('OriginAccess', $resources, 'no Web Function to sign for');
        self::assertSame(['Fn::GetAtt' => ['OriginAccessS3', 'Id']], $assets['OriginAccessControlId']);
        self::assertSame('arco-web', $distribution['DefaultCacheBehavior']['TargetOriginId']);
        self::assertSame(DomainStack::ALL_VIEWER_EXCEPT_HOST_HEADER, $distribution['DefaultCacheBehavior']['OriginRequestPolicyId']);
        self::assertSame(['Fn::GetAtt' => ['ForwardHost', 'FunctionARN']], $distribution['DefaultCacheBehavior']['FunctionAssociations'][0]['FunctionARN'], 'the app reads the customer host from X-Forwarded-Host');
        self::assertSame(['/build/*', '/favicon.ico'], array_column($distribution['CacheBehaviors'], 'PathPattern'));
        self::assertSame(['arco-assets'], array_values(array_unique(array_column($distribution['CacheBehaviors'], 'TargetOriginId'))));
        // The bucket's files are the same for every customer: cached once, not per host.
        self::assertSame([DomainStack::CACHING_OPTIMIZED], array_values(array_unique(array_column($distribution['CacheBehaviors'], 'CachePolicyId'))));
        self::assertArrayNotHasKey('AssetCachePolicy', $resources, 'no per-host cache policy without cached paths of the app');
        self::assertSame(['Distribution', 'ConnectionGroup'], array_values(array_intersect(array_keys($resources), ['Distribution', 'ConnectionGroup'])));
    }

    public function test_event_mode_behind_an_emulator_signs_nothing(): void
    {
        $config = ConfigResolver::resolve(App::make('shop')->region('us-east-1')->web('event')
            ->domain('shop.example.com')->tenantDomains('routing.example.com')->environment('production')->toArray(), 'production');
        $api = new StackOrigin('arco-web', 'api1.execute-api.us-east-1.amazonaws.com', StackOrigin::NONE, 30, ['x-arco-origin' => 'secret']);
        $bucket = new StackOrigin('arco-assets', 'assets.s3.us-east-1.amazonaws.com', StackOrigin::S3, 30);

        $template = TenantDomainStack::template($config, 'api1.execute-api.us-east-1.amazonaws.com', [], false, [$bucket], [new StackRoute('/build/*', 'arco-assets', false, true)], $api);

        self::assertArrayNotHasKey('OriginAccessS3', $template['Resources']);
        self::assertArrayNotHasKey('OriginAccessControlId', $template['Resources']['Distribution']['Properties']['DistributionConfig']['Origins'][1]);
        self::assertSame([['HeaderName' => 'x-arco-origin', 'HeaderValue' => 'secret']], $template['Resources']['Distribution']['Properties']['DistributionConfig']['Origins'][0]['OriginCustomHeaders']);
    }
}
