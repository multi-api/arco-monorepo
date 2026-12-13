<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Unit;

use Multiapi\Arco\Arco;
use PHPUnit\Framework\TestCase;

final class ArcoTest extends TestCase
{
    public function test_constants_match_the_spec(): void
    {
        self::assertSame('nodejs24.x', Arco::LAMBDA_RUNTIME);
        self::assertSame(['us-east-1', 'us-east-2', 'us-west-2', 'ap-northeast-1', 'eu-west-1'], Arco::REGIONS);
        self::assertSame(['sa-west-1'], Arco::EVENT_ONLY_REGIONS);
        self::assertSame(512 * 1024 * 1024, Arco::MAX_PACKAGE_BYTES);
    }

    public function test_regions_lists_web_function_regions_then_event_only_ones(): void
    {
        self::assertSame(['us-east-1', 'us-east-2', 'us-west-2', 'ap-northeast-1', 'eu-west-1', 'sa-west-1'], Arco::regions());
        self::assertTrue(Arco::hasWebFunctions('us-east-1'));
        self::assertFalse(Arco::hasWebFunctions('sa-west-1'));
    }
}
