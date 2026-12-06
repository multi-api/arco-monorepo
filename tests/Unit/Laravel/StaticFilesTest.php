<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Unit\Laravel;

use Multiapi\Arco\Laravel\Http\StaticFiles;
use Multiapi\Arco\Tests\Support\TempPaths;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StaticFilesTest extends TestCase
{
    private string $root;
    private string $public;

    protected function setUp(): void
    {
        $this->root = TempPaths::path('arco-static-');
        $this->public = $this->root . '/public';
        mkdir($this->public . '/build', 0777, true);
        file_put_contents($this->root . '/secret.txt', 'secret');
        file_put_contents($this->public . '/robots.txt', 'User-agent: *');
        file_put_contents($this->public . '/build/app.js', 'console.log(1)');
        file_put_contents($this->public . '/.env', 'KEY=1');
        file_put_contents($this->public . '/index.php', '<?php echo 1;');
        file_put_contents($this->public . '/data.bin', "\x00\x01");
        file_put_contents($this->public . '/data.unknownext', 'x');
        foreach (['page.phtml', 'tool.phar', 'config.inc'] as $name) {
            file_put_contents($this->public . '/' . $name, 'x');
        }
        mkdir($this->public . '/build/.vite');
        file_put_contents($this->public . '/build/.vite/manifest.json', '{}');
        symlink($this->root . '/secret.txt', $this->public . '/link.txt');
    }

    public function test_a_regular_file_is_served_with_its_type_and_short_cache(): void
    {
        $response = StaticFiles::response($this->public, '/robots.txt');

        self::assertNotNull($response);
        self::assertSame('User-agent: *', $this->body($response));
        self::assertStringStartsWith('text/plain', (string) $response->headers->get('Content-Type'));
        self::assertStringContainsString('max-age=300', (string) $response->headers->get('Cache-Control'));
        self::assertStringNotContainsString('immutable', (string) $response->headers->get('Cache-Control'));
    }

    public function test_build_assets_are_immutable(): void
    {
        $response = StaticFiles::response($this->public, '/build/app.js');

        self::assertNotNull($response);
        self::assertStringStartsWith('text/javascript', (string) $response->headers->get('Content-Type'));
        // Symfony orders the directives itself.
        $directives = array_map('trim', explode(',', (string) $response->headers->get('Cache-Control')));
        sort($directives);
        self::assertSame(['immutable', 'max-age=31536000', 'public'], $directives);
    }

    public function test_an_unknown_extension_is_an_octet_stream(): void
    {
        $response = StaticFiles::response($this->public, '/data.unknownext');

        self::assertNotNull($response);
        self::assertSame('application/octet-stream', $response->headers->get('Content-Type'));
    }

    /** @return array<string, array{string}> */
    public static function refused(): array
    {
        return [
            'traversal' => ['/../secret.txt'],
            'encoded traversal after decoding' => ['/build/../../secret.txt'],
            'symlink outside' => ['/link.txt'],
            'dotfile' => ['/.env'],
            'php' => ['/index.php'],
            'php uppercase' => ['/INDEX.PHP'],
            'phtml' => ['/page.phtml'],
            'phar' => ['/tool.phar'],
            'inc' => ['/config.inc'],
            'dotted directory' => ['/build/.vite/manifest.json'],
            'missing' => ['/nope.txt'],
            'directory' => ['/build'],
            'root' => ['/'],
            'nul byte' => ["/robots.txt\0.php"],
        ];
    }

    #[DataProvider('refused')]
    public function test_it_refuses(string $path): void
    {
        self::assertNull(StaticFiles::response($this->public, $path));
    }

    public function test_a_file_over_the_cap_is_a_clear_500(): void
    {
        $handle = fopen($this->public . '/big.bin', 'wb');
        self::assertNotFalse($handle);
        ftruncate($handle, StaticFiles::MAX_BYTES + 1);
        fclose($handle);

        $response = StaticFiles::response($this->public, '/big.bin');

        self::assertNotNull($response);
        self::assertSame(500, $response->getStatusCode());
        self::assertSame('static-file-too-large', $response->headers->get('x-arco-error'));
    }

    public function test_a_missing_public_dir_serves_nothing(): void
    {
        self::assertNull(StaticFiles::response($this->root . '/absent', '/robots.txt'));
    }

    private function body(\Symfony\Component\HttpFoundation\Response $response): string
    {
        ob_start();
        $response->sendContent();
        return (string) ob_get_clean();
    }
}
