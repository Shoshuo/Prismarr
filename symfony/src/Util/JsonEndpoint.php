<?php

namespace App\Util;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tells whether the matched route answers with JSON, so request/exception
 * guards can reply with a JSON error instead of a redirect or an HTML page.
 *
 * A 302 to an HTML page turns a background fetch (sidebar polls, quick
 * actions) into a full page download the caller cannot parse, re-runs the
 * whole page controller on every poll, and leaves a flash message for the
 * next page the user opens.
 *
 * The source of truth is the controller's declared return type: every JSON
 * action in src/Controller declares `: JsonResponse`. A `/api/` path segment
 * is the fallback for actions typed as plain `Response`.
 */
final class JsonEndpoint
{
    /** @var array<string, bool> */
    private static array $cache = [];

    public static function expected(Request $request): bool
    {
        $controller = $request->attributes->get('_controller');
        if (is_string($controller) && str_contains($controller, '::')) {
            if (!array_key_exists($controller, self::$cache)) {
                self::$cache[$controller] = self::returnsJson($controller);
            }
            if (self::$cache[$controller]) {
                return true;
            }
        }

        return str_contains($request->getPathInfo(), '/api/');
    }

    private static function returnsJson(string $controller): bool
    {
        try {
            $type = \ReflectionMethod::createFromMethodName($controller)->getReturnType();
        } catch (\ReflectionException) {
            return false;
        }

        return $type instanceof \ReflectionNamedType
            && !$type->isBuiltin()
            && is_a($type->getName(), JsonResponse::class, true);
    }
}
