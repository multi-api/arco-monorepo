<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Unit\Config;

use Multiapi\Arco\Config\WebConfig;
use PHPUnit\Framework\TestCase;

final class WebConfigTest extends TestCase
{
    public function test_defaults(): void
    {
        $web = new WebConfig();

        self::assertSame('function', $web->mode);
        self::assertSame(1024, $web->memory);
        self::assertSame(5, $web->warm);
        self::assertNull($web->requestsPerProcess);
        self::assertFalse($web->isEvent());
    }

    public function test_event_mode(): void
    {
        self::assertTrue((new WebConfig(WebConfig::EVENT))->isEvent());
    }
}
