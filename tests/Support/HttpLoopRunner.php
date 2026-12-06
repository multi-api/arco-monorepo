<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Support;

use Multiapi\Arco\Tests\Unit\Build\FakeRunner;

/** A build runner whose `composer install` leaves the loop that http() entries need (arco-laravel) in the staged copy. */
final class HttpLoopRunner
{
    public static function make(): FakeRunner
    {
        return new FakeRunner(onRun: function (array $command, string $cwd): void {
            if (is_dir($cwd)) {
                @mkdir("$cwd/vendor/multiapi/arco-laravel/src/Http", 0777, true);
                file_put_contents("$cwd/vendor/multiapi/arco-laravel/src/Http/LambdaHttpLoop.php", '<?php // trustedProxy');
                file_put_contents("$cwd/vendor/multiapi/arco-laravel/src/Http/LoopOptions.php", '<?php');
            }
        });
    }
}
