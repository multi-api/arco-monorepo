<?php declare(strict_types=1);

// Runs LambdaHttpLoop::run() in a hand-built Laravel app (HttpTestApp), as an HTTP function would, against the
// Runtime API in AWS_LAMBDA_RUNTIME_API. Every telemetry packet is appended to the file in ARCO_TEST_PACKETS.
use Multiapi\Arco\ConsoleRuntime\Telemetry;
use Multiapi\Arco\Laravel\Http\LambdaHttpLoop;
use Multiapi\Arco\Laravel\Queue\RuntimeApiClient;
use Multiapi\Arco\Tests\Unit\Laravel\Fixtures\HttpTestApp;

require __DIR__ . '/../../../../vendor/autoload.php';

$test = new HttpTestApp(sys_get_temp_dir());
$packets = (string) getenv('ARCO_TEST_PACKETS');
$telemetry = Telemetry::fromRuntime(
    ['AWS_REGION' => 'us-east-1'],
    ['arcoVersion' => '1.0.0'],
    'laravel',
    10.0,
    static function (string $packet) use ($packets): void {
        file_put_contents($packets, "$packet\n", FILE_APPEND);
    },
);
(new LambdaHttpLoop($test->app, new RuntimeApiClient((string) getenv('AWS_LAMBDA_RUNTIME_API')), ['/usage'], $telemetry))->run();
