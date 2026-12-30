<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\LegacyRedirect;
use App\Support\RetiredProductRedirect;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The trailing-slash policy in one place (docs/ARCHITECTURE.md SEO rules):
 * `/path/` is redirected once to `/path`, query string kept. When the path is
 * a legacy one with a stored redirect, the visitor goes straight to the final
 * target instead of through the slash-less URL first (no chains). Replaces
 * the Apache rule that used to do the redirect before the application ran.
 * `/index.php` (the front controller, never a page URL) goes to `/` the same way.
 */
class NormalizeTrailingSlash
{
    public function handle(Request $request, Closure $next): Response
    {
        $requestPath = (string) parse_url($request->getRequestUri(), PHP_URL_PATH);
        if (($requestPath === '/index.php' || str_starts_with($requestPath, '/index.php/')) && in_array($request->method(), ['GET', 'HEAD'], true)) {
            // The front controller is not a URL: /index.php and /index.php/x answer once with a 301 to / and /x.
            $query = $request->getQueryString();
            $target = '/'.ltrim(substr($requestPath, strlen('/index.php')), '/');

            return redirect()->away($request->getSchemeAndHttpHost().$target.($query !== null && $query !== '' ? '?'.$query : ''), 301);
        }
        $path = $request->getPathInfo();
        if ($path === '/' || ! str_ends_with($path, '/') || ! in_array($request->method(), ['GET', 'HEAD'], true)) {
            return $next($request);
        }
        $trimmed = rtrim($path, '/');
        try {
            $legacy = LegacyRedirect::for($trimmed);
        } catch (\Throwable) {
            $legacy = null;
        }
        if ($legacy !== null) {
            $legacy->registerHit();
            $target = $legacy->targetFor($request->query->all());
            if ($legacy->status_code === 410 || $target === null) {
                return response()->view('frontend.pages.not_found', [], 410);
            }

            return redirect($target, $legacy->status_code === 302 ? 302 : 301);
        }
        if (($retired = RetiredProductRedirect::forPath($trimmed)) !== null) {
            return RetiredProductRedirect::to($request, $retired);
        }
        $query = $request->getQueryString();

        return redirect($trimmed.($query !== null && $query !== '' ? '?'.$query : ''), 301);
    }
}
