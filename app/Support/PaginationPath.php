<?php

declare(strict_types=1);

namespace App\Support;

use Livewire\Livewire;

/**
 * Base path for the page links of a Livewire paginator.
 *
 * Livewire resolves the paginator path from request()->path() (first render)
 * or the snapshot's memo.path (updates): both come without the leading slash,
 * so the links would be relative ("categorie/x?page=2") and resolve to
 * "/categorie/categorie/x" from the listing itself. This makes them root-relative.
 */
final class PaginationPath
{
    public static function current(): string
    {
        return '/'.ltrim(Livewire::originalPath(), '/');
    }
}
