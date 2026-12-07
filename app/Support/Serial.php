<?php

namespace App\Support;

use Illuminate\Contracts\Pagination\Paginator;

/**
 * The S/N (serial number) shown in the first column of every list. On a
 * paginated list it continues across pages (page 2 of 15-per-page starts at
 * 16); otherwise it is the row's position in the loop.
 */
class Serial
{
    public static function no(object $loop, mixed $items = null): int
    {
        if ($items instanceof Paginator) {
            $offset = method_exists($items, 'firstItem') && $items->firstItem() !== null
                ? $items->firstItem() - 1
                : ($items->currentPage() - 1) * $items->perPage();

            return $offset + $loop->iteration;
        }

        return $loop->iteration;
    }
}
