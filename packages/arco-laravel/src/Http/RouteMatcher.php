<?php declare(strict_types=1);

namespace Multiapi\Arco\Laravel\Http;

/**
 * The routes an HTTP function serves: an exact absolute path (`/api/usage`) or a prefix ending in `/*`
 * (`/hooks/*` matches `/hooks/x` and `/hooks/x/y`, not `/hooks`). The decoded path, case-sensitive, ignoring one
 * trailing slash. The same rules as multiapi/arco's `HttpRoutes` (a separate package: kept in step by hand).
 */
final class RouteMatcher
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

    private static function withoutTrailingSlash(string $path): string
    {
        return strlen($path) > 1 && str_ends_with($path, '/') ? substr($path, 0, -1) : $path;
    }
}
