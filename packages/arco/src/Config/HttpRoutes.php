<?php declare(strict_types=1);

namespace Multiapi\Arco\Config;

/**
 * The routes an HTTP function serves. A route is an exact absolute path (`/api/usage`) or a prefix ending in
 * `/*` (`/hooks/*` matches `/hooks/x` and `/hooks/x/y`, not `/hooks`). Matching is on the decoded path,
 * case-sensitive, ignoring one trailing slash. Routes are written decoded (`/a b`, not `/a%20b`), so `%` is not
 * accepted. No query strings, no `{param}` syntax.
 */
final class HttpRoutes
{
    /** @param list<string> $routes */
    public static function matches(array $routes, string $path): bool
    {
        $path = self::withoutTrailingSlash($path);
        foreach ($routes as $route) {
            if (str_ends_with($route, '/*')) {
                if (str_starts_with($path, substr($route, 0, -1)) && strlen($path) > strlen($route) - 1) {
                    return true;
                }
            } elseif ($path === self::withoutTrailingSlash($route)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The CloudFront path patterns of routes: an exact route `/x` takes `/x` and `/x/`, a prefix `/p/*` takes
     * `/p/*`, the root `/` takes `/`. Deduplicated, in order.
     *
     * @param list<string> $routes
     * @return list<string>
     */
    public static function pathPatterns(array $routes): array
    {
        $patterns = [];
        foreach ($routes as $route) {
            if (str_ends_with($route, '/*') || $route === '/') {
                $patterns[] = $route;
                continue;
            }
            $bare = self::withoutTrailingSlash($route);
            array_push($patterns, $bare, $bare . '/');
        }
        return array_values(array_unique($patterns));
    }

    private static function withoutTrailingSlash(string $path): string
    {
        return strlen($path) > 1 && str_ends_with($path, '/') ? substr($path, 0, -1) : $path;
    }

    public static function valid(string $route): bool
    {
        $path = str_ends_with($route, '/*') ? substr($route, 0, -2) . '/' : $route;
        return preg_match('#^/[A-Za-z0-9._~!$&\'()+,;=:@/-]*$#', $path) === 1;
    }
}
