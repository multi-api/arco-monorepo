<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Unit\Package;

use Multiapi\Arco\Build\BuildException;
use Multiapi\Arco\Package\ConsolePackager;
use Multiapi\Arco\Package\Package;
use Multiapi\Arco\Package\PackageManifest;
use Multiapi\Arco\Tests\Support\TempPaths;
use PHPUnit\Framework\TestCase;
use ZipArchive;

final class ConsolePackagerTest extends TestCase
{
    private const ENTRIES = [
        'app/public/index.php' => '<?php echo 1;',
        'arco-package.json' => '{}',
        'arco-runtime.json' => '{"console":{"entry":"artisan"}}',
        'bin/frankenphp' => 'ELF-the-runtime-binary',
        'bootstrap' => "#!/bin/sh\n",
        'index.js' => '// node web runtime',
        'lib/caddyfile.js' => '// lib',
        'runtime/console.php' => '<?php // console',
        'runtime/console/Handler.php' => '<?php // handler',
    ];

    private function web(bool $withBinary = true, ?string $runtimeBuild = '1.13.0-r1'): Package
    {
        $path = TempPaths::path('arco-web-', '.zip');
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE);
        $bytes = 0;
        foreach (self::ENTRIES as $name => $content) {
            if ($name === 'bin/frankenphp' && ! $withBinary) {
                continue;
            }
            $zip->addFromString($name, $content);
            $zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, (0100000 | ($name === 'bootstrap' || $name === 'bin/frankenphp' ? 0755 : 0644)) << 16);
            $bytes += strlen($content);
        }
        $zip->close();
        $hash = str_repeat('a', 64);
        return new Package($path, $hash, $bytes, new PackageManifest('shop', 'production', 'laravel', $runtimeBuild, $hash, $bytes, 'dev', '2026-10-15T00:00:00Z'));
    }

    private function dir(): string
    {
        return TempPaths::path('arco-consolepkg-');
    }

    public function test_the_console_zip_is_the_web_zip_without_binary_and_node_runtime(): void
    {
        $web = $this->web();

        $console = ConsolePackager::fromWeb($web, $this->dir());

        $zip = new ZipArchive();
        self::assertTrue($zip->open($console->package->path));
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = (string) $zip->getNameIndex($i);
        }
        sort($names);
        self::assertSame(['app/public/index.php', 'arco-package.json', 'arco-runtime.json', 'bootstrap', 'runtime/console.php', 'runtime/console/Handler.php'], $names);
        $zip->getExternalAttributesName('bootstrap', $opsys, $attr);
        self::assertSame(0755, ($attr >> 16) & 0777, 'Lambda runs bootstrap directly');
        $zip->close();

        $removed = strlen(self::ENTRIES['bin/frankenphp']) + strlen(self::ENTRIES['index.js']) + strlen(self::ENTRIES['lib/caddyfile.js']);
        self::assertSame($web->bytes - $removed, $console->package->bytes);
        self::assertSame(hash('sha256', "console\0" . $web->hash), $console->package->hash);
        self::assertFileExists($web->path, 'the web zip is untouched');
    }

    public function test_without_a_php_cli_the_console_downloads_the_web_binary(): void
    {
        $console = ConsolePackager::fromWeb($this->web(), $this->dir());

        self::assertNotNull($console->download);
        self::assertSame(self::ENTRIES['bin/frankenphp'], file_get_contents($console->download->path));
        self::assertSame(hash('sha256', self::ENTRIES['bin/frankenphp']), $console->download->sha256);
        self::assertSame(strlen(self::ENTRIES['bin/frankenphp']), $console->download->bytes);
        self::assertSame('runtime/1.13.0-r1/frankenphp', $console->download->key);
    }

    public function test_with_a_php_cli_the_console_zip_carries_bin_php_and_no_frankenphp(): void
    {
        $web = $this->web();
        $cli = TempPaths::path('arco-php-cli-');
        file_put_contents($cli, 'ELF-the-static-php-cli');

        $console = ConsolePackager::fromWeb($web, $this->dir(), $cli);

        $zip = new ZipArchive();
        self::assertTrue($zip->open($console->package->path));
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = (string) $zip->getNameIndex($i);
        }
        sort($names);
        self::assertSame(['app/public/index.php', 'arco-package.json', 'arco-runtime.json', 'bin/php', 'bootstrap', 'runtime/console.php', 'runtime/console/Handler.php'], $names);
        self::assertSame('ELF-the-static-php-cli', $zip->getFromName('bin/php'));
        $zip->getExternalAttributesName('bin/php', $opsys, $attr);
        self::assertSame(ZipArchive::OPSYS_UNIX, $opsys);
        self::assertSame(0755, ($attr >> 16) & 0777, 'the bootstrap executes bin/php');
        $zip->close();

        self::assertNull($console->download);
        $removed = strlen(self::ENTRIES['bin/frankenphp']) + strlen(self::ENTRIES['index.js']) + strlen(self::ENTRIES['lib/caddyfile.js']);
        self::assertSame($web->bytes - $removed + strlen('ELF-the-static-php-cli'), $console->package->bytes);
        self::assertFileExists($web->path, 'the web zip is untouched');
    }

    public function test_the_php_cli_is_deflated_by_default(): void
    {
        $content = str_repeat('ELF-the-static-php-cli-compressible-', 500);
        $console = ConsolePackager::fromWeb($this->web(), $this->dir(), $this->cli($content));

        $zip = new ZipArchive();
        self::assertTrue($zip->open($console->package->path));
        self::assertSame(ZipArchive::CM_DEFLATE, $zip->statName('bin/php')['comp_method'], 'plain CLI deploys upload the smaller zip');
        self::assertLessThan(strlen($content), $zip->statName('bin/php')['comp_size']);
        self::assertSame($content, $zip->getFromName('bin/php'));
        $zip->getExternalAttributesName('bin/php', $opsys, $attr);
        self::assertSame(0755, ($attr >> 16) & 0777);
        $zip->close();
    }

    public function test_the_php_cli_is_stored_uncompressed_when_asked(): void
    {
        $content = str_repeat('ELF-the-static-php-cli-compressible-', 500);
        $webPackage = $this->web();
        $console = ConsolePackager::fromWeb($webPackage, $this->dir(), $this->cli($content), storePhpCli: true);

        $zip = new ZipArchive();
        self::assertTrue($zip->open($console->package->path));
        self::assertSame(ZipArchive::CM_STORE, $zip->statName('bin/php')['comp_method'], 'deflating the 91 MB CLI at close() dominates the deploy');
        self::assertSame(strlen($content), $zip->statName('bin/php')['comp_size']);
        $web = new ZipArchive();
        self::assertTrue($web->open($webPackage->path));
        foreach (['app/public/index.php', 'runtime/console.php', 'bootstrap'] as $name) {
            self::assertSame($web->statName($name)['comp_method'], $zip->statName($name)['comp_method'], "$name keeps its compression");
        }
        $web->close();
        self::assertSame($content, $zip->getFromName('bin/php'));
        $zip->getExternalAttributesName('bin/php', $opsys, $attr);
        self::assertSame(0755, ($attr >> 16) & 0777);
        $zip->close();
    }

    public function test_the_console_hash_depends_on_the_php_cli(): void
    {
        $web = $this->web();
        $cliA = $this->cli('ELF-php-cli-a');
        $cliB = $this->cli('ELF-php-cli-b');

        $without = ConsolePackager::fromWeb($web, $this->dir())->package->hash;
        $withA = ConsolePackager::fromWeb($web, $this->dir(), $cliA)->package->hash;
        $withB = ConsolePackager::fromWeb($web, $this->dir(), $cliB)->package->hash;

        self::assertSame(hash('sha256', "console\0" . $web->hash), $without, 'the fallback hash is unchanged');
        self::assertNotSame($without, $withA, 'the S3 key of a zip with bin/php differs from the fallback zip');
        self::assertNotSame($withA, $withB, 'a different PHP CLI gives a different zip');
    }

    public function test_a_missing_php_cli_is_refused(): void
    {
        try {
            ConsolePackager::fromWeb($this->web(), $this->dir(), TempPaths::path('arco-no-such-cli-'));
            self::fail('A PHP CLI that does not exist must be refused.');
        } catch (BuildException $e) {
            self::assertSame('package.write_failed', $e->key);
        }
    }

    private function cli(string $content): string
    {
        $path = TempPaths::path('arco-php-cli-');
        file_put_contents($path, $content);
        return $path;
    }

    public function test_a_custom_binary_is_keyed_by_its_checksum(): void
    {
        $console = ConsolePackager::fromWeb($this->web(runtimeBuild: null), $this->dir());

        self::assertSame('runtime/custom/' . hash('sha256', self::ENTRIES['bin/frankenphp']) . '/frankenphp', $console->download?->key);
    }

    public function test_a_web_zip_without_binary_is_refused(): void
    {
        try {
            ConsolePackager::fromWeb($this->web(withBinary: false), $this->dir());
            self::fail('A web zip without bin/frankenphp must be refused.');
        } catch (BuildException $e) {
            self::assertSame('package.no_binary', $e->key);
        }
    }

    public function test_for_the_managed_runtime_the_console_zip_has_no_php_and_nothing_to_download(): void
    {
        $web = $this->web();
        $dir = $this->dir();

        $console = ConsolePackager::fromWeb($web, $dir, managed: true);

        self::assertNull($console->download);
        self::assertSame(hash('sha256', "console\0managed\0" . $web->hash), $console->package->hash);
        $zip = new ZipArchive();
        self::assertTrue($zip->open($console->package->path));
        self::assertFalse($zip->locateName('bin/frankenphp'));
        self::assertFalse($zip->locateName('bin/php'));
        self::assertNotFalse($zip->locateName('bootstrap'));
        $zip->close();
        self::assertSame([basename($console->package->path)], array_values(array_diff((array) scandir($dir), ['.', '..'])), 'no binary is extracted');
    }
}
