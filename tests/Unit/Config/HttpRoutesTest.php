<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Unit\Config;

use Multiapi\Arco\Config\HttpRoutes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HttpRoutesTest extends TestCase
{
    /** @return iterable<string, array{list<string>, string, bool}> */
    public static function matching(): iterable
    {
        yield 'exact' => [['/a/b'], '/a/b', true];
        yield 'exact with a trailing slash' => [['/a/b'], '/a/b/', true];
        yield 'exact route with a trailing slash matches without' => [['/a/b/'], '/a/b', true];
        yield 'exact route with a trailing slash matches with' => [['/a/b/'], '/a/b/', true];
        yield 'root matches root' => [['/'], '/', true];
        yield 'root does not match below' => [['/'], '/a', false];
        yield 'exact is not a prefix' => [['/a/b'], '/a/b/c', false];
        yield 'prefix matches below' => [['/hooks/*'], '/hooks/x', true];
        yield 'prefix matches deeper' => [['/hooks/*'], '/hooks/x/y', true];
        yield 'prefix does not match the bare prefix' => [['/hooks/*'], '/hooks', false];
        yield 'prefix does not match a sibling' => [['/hooks/*'], '/hooksx', false];
        yield 'case-sensitive' => [['/A'], '/a', false];
        yield 'any route of several' => [['/a', '/b/*'], '/b/c', true];
        yield 'none of several' => [['/a', '/b/*'], '/c', false];
    }

    /** @param list<string> $routes */
    #[DataProvider('matching')]
    public function test_matches(array $routes, string $path, bool $expected): void
    {
        self::assertSame($expected, HttpRoutes::matches($routes, $path));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function validity(): iterable
    {
        yield 'exact' => ['/x', true];
        yield 'prefix' => ['/x/*', true];
        yield 'relative' => ['x', false];
        yield 'star inside a segment' => ['/x*', false];
        yield 'query string' => ['/x?y=1', false];
        yield 'laravel parameter' => ['/{id}', false];
        yield 'percent-encoded' => ['/a%20b', false];
        yield 'decoded space is not a valid route character either' => ['/a b', false];
        yield 'empty' => ['', false];
    }

    #[DataProvider('validity')]
    public function test_valid(string $route, bool $expected): void
    {
        self::assertSame($expected, HttpRoutes::valid($route));
    }

    /** @return iterable<string, array{list<string>, list<string>}> */
    public static function patterns(): iterable
    {
        yield 'exact' => [['/x'], ['/x', '/x/']];
        yield 'exact with trailing slash' => [['/x/'], ['/x', '/x/']];
        yield 'root' => [['/'], ['/']];
        yield 'prefix' => [['/p/*'], ['/p/*']];
        yield 'mixed, deduplicated' => [['/x', '/p/*', '/x/', '/'], ['/x', '/x/', '/p/*', '/']];
    }

    /**
     * @param list<string> $routes
     * @param list<string> $expected
     */
    #[DataProvider('patterns')]
    public function test_path_patterns(array $routes, array $expected): void
    {
        self::assertSame($expected, HttpRoutes::pathPatterns($routes));
    }
}
