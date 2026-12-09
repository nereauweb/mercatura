<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** 301 to the canonical path of the entity a request found under a different spelling, query string kept. */
final class CanonicalRedirect
{
    public static function to(Request $request, string $path): RedirectResponse
    {
        $query = $request->getQueryString();

        return redirect($path.($query !== null && $query !== '' ? '?'.$query : ''), 301);
    }
}
