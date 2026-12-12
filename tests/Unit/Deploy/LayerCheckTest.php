<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Unit\Deploy;

use Aws\Lambda\Exception\LambdaException;
use Aws\Result;
use Multiapi\Arco\Deploy\DeployException;
use Multiapi\Arco\Deploy\LayerCheck;
use PHPUnit\Framework\TestCase;

final class LayerCheckTest extends TestCase
{
    private const DATADOG = 'arn:aws:lambda:us-east-1:464622532012:layer:Datadog-Extension-ARM:65';
    private const FILES = 'arn:aws:lambda:us-east-1:123456789012:layer:fonts:3';
    private const MB = 1048576;

    /** @var list<array{0: string, 1: array<string, string|int>}> */
    private array $steps = [];

    /** @param list<string>|null $architectures */
    private static function version(?array $architectures, int $codeSize = 10 * self::MB): Result
    {
        return new Result([
            'Content' => ['CodeSize' => $codeSize],
            ...($architectures === null ? [] : ['CompatibleArchitectures' => $architectures]),
        ]);
    }

    /** @param list<string> $arns */
    private function check(AwsMocks $mocks, array $arns, int $packageBytes = 100 * self::MB): void
    {
        (new LayerCheck($mocks->clients()->lambda()))->check($arns, $packageBytes, function (string $key, array $params): void {
            $this->steps[] = [$key, $params];
        });
    }

    public function test_arm64_layers_and_layers_for_any_architecture_pass_the_second_with_a_warning(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(self::version(['arm64', 'x86_64']), self::version([]));

        $this->check($mocks, [self::DATADOG, self::FILES]);

        self::assertSame(['GetLayerVersionByArn', 'GetLayerVersionByArn'], $mocks->calls);
        self::assertSame([self::DATADOG, self::FILES], array_column($mocks->params, 'Arn'));
        self::assertSame([['deploy.layer_no_architecture', ['layer' => self::FILES]]], $this->steps);
    }

    public function test_a_layer_without_compatible_architectures_at_all_also_warns(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(self::version(null));

        $this->check($mocks, [self::FILES]);

        self::assertSame([['deploy.layer_no_architecture', ['layer' => self::FILES]]], $this->steps);
    }

    public function test_an_x86_only_layer_is_refused(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(self::version(['x86_64']));

        $e = $this->refusal(fn () => $this->check($mocks, [self::DATADOG]));

        self::assertSame('deploy.layer_architecture', $e->key);
        self::assertSame(['layer' => self::DATADOG, 'architectures' => 'x86_64'], $e->params);
    }

    public function test_a_missing_layer_is_refused(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(AwsMocks::error(LambdaException::class, 'GetLayerVersionByArn', 'ResourceNotFoundException', 404));

        $e = $this->refusal(fn () => $this->check($mocks, [self::DATADOG]));

        self::assertSame(['deploy.layer_not_found', ['layer' => self::DATADOG]], [$e->key, $e->params]);
    }

    public function test_a_layer_the_profile_may_not_read_is_refused(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(AwsMocks::error(LambdaException::class, 'GetLayerVersionByArn', 'AccessDeniedException', 403));

        $e = $this->refusal(fn () => $this->check($mocks, [self::DATADOG]));

        self::assertSame(['deploy.layer_denied', ['layer' => self::DATADOG, 'account' => '464622532012']], [$e->key, $e->params]);
    }

    public function test_the_package_and_the_zipped_layers_over_lambdas_limit_are_refused(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(self::version(['arm64'], 60 * self::MB), self::version(['arm64'], 50 * self::MB));

        $e = $this->refusal(fn () => $this->check($mocks, [self::DATADOG, self::FILES], 150 * self::MB));

        self::assertSame('deploy.layers_too_large', $e->key);
        self::assertSame(['size' => 150, 'layers' => 110, 'max' => 250], $e->params);
    }

    public function test_a_total_at_the_limit_passes(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(self::version(['arm64'], 50 * self::MB));

        $this->check($mocks, [self::DATADOG], 262_144_000 - 50 * self::MB);

        self::assertSame([], $this->steps);
    }

    public function test_the_first_refusal_stops_the_check(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(self::version(['x86_64']), self::version(['arm64']));

        $this->refusal(fn () => $this->check($mocks, [self::DATADOG, self::FILES]));

        self::assertSame(['GetLayerVersionByArn'], $mocks->calls, 'the first refusal stops: nothing has changed yet');
    }

    private function refusal(callable $run): DeployException
    {
        try {
            $run();
        } catch (DeployException $e) {
            return $e;
        }
        self::fail('expected a DeployException');
    }
}
