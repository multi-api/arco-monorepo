<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Unit\Config;

use Multiapi\Arco\Config\App;
use Multiapi\Arco\Config\ConfigResolver;
use Multiapi\Arco\Config\Environment;
use Multiapi\Arco\Config\VpcConfig;
use PHPUnit\Framework\TestCase;

final class VpcConfigTest extends TestCase
{
    public function test_it_holds_the_subnets_and_security_groups(): void
    {
        $vpc = new VpcConfig(['subnet-a1'], ['sg-b2']);

        self::assertSame(['subnet-a1'], $vpc->subnets);
        self::assertSame(['sg-b2'], $vpc->securityGroups);
    }

    public function test_the_builder_stores_the_setting_and_false_clears_it(): void
    {
        $raw = App::make('shop')->vpc(['subnet-a1'], ['sg-b2'])->environment('local', fn (Environment $e) => $e->vpc(false))->toArray();

        self::assertSame(['subnets' => ['subnet-a1'], 'securityGroups' => ['sg-b2']], $raw['settings']['vpc']);
        self::assertFalse($raw['environments']['local']['settings']['vpc']);
    }

    public function test_the_builder_stores_endpoints(): void
    {
        $raw = App::make('shop')->vpc(['subnet-a1'], ['sg-b2'], endpoints: ['s3', 'dynamodb' => 'vpce-0abc'])->toArray();

        self::assertSame(['s3', 'dynamodb' => 'vpce-0abc'], $raw['settings']['vpc']['endpoints']);
    }

    public function test_it_holds_endpoints_and_maps_them_by_service(): void
    {
        $vpc = new VpcConfig(['subnet-a1'], ['sg-b2'], [['service' => 's3', 'id' => null], ['service' => 'dynamodb', 'id' => 'vpce-0abc']]);

        self::assertSame(['s3' => null, 'dynamodb' => 'vpce-0abc'], $vpc->endpointIds());
        self::assertSame([], (new VpcConfig(['subnet-a1'], ['sg-b2']))->endpoints);
    }

    public function test_ipv6_is_stored_only_when_on_and_resolves(): void
    {
        $on = App::make('shop')->region('us-east-1')->vpc(['subnet-a1'], ['sg-b2'], ipv6: true)->environment('production', fn (Environment $e) => $e)->toArray();
        $off = App::make('shop')->region('us-east-1')->vpc(['subnet-a1'], ['sg-b2'])->environment('production', fn (Environment $e) => $e)->toArray();

        self::assertTrue($on['settings']['vpc']['ipv6']);
        self::assertArrayNotHasKey('ipv6', $off['settings']['vpc']);
        self::assertTrue(ConfigResolver::resolve($on, 'production')->vpc?->ipv6);
        self::assertFalse(ConfigResolver::resolve($off, 'production')->vpc?->ipv6);
    }

    public function test_an_environment_vpc_without_ipv6_replaces_the_apps(): void
    {
        $raw = App::make('shop')->region('us-east-1')->vpc(['subnet-a1'], ['sg-b2'], ipv6: true)
            ->environment('production', fn (Environment $e) => $e->vpc(['subnet-c3'], ['sg-b2']))->toArray();

        self::assertFalse(ConfigResolver::resolve($raw, 'production')->vpc?->ipv6);
    }

    public function test_the_lambda_vpc_config_and_the_connector_protocol(): void
    {
        $off = new VpcConfig(['subnet-a1'], ['sg-b2']);
        $on = new VpcConfig(['subnet-a1'], ['sg-b2'], [], true);

        self::assertSame(['SubnetIds' => ['subnet-a1'], 'SecurityGroupIds' => ['sg-b2'], 'Ipv6AllowedForDualStack' => false], $off->lambda());
        self::assertSame(['SubnetIds' => ['subnet-a1'], 'SecurityGroupIds' => ['sg-b2'], 'Ipv6AllowedForDualStack' => true], $on->lambda());
        self::assertSame('IPv4', $off->networkProtocol());
        self::assertSame('DualStack', $on->networkProtocol());
    }
}
