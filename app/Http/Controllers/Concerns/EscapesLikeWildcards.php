<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Database\Eloquent\Builder;

trait EscapesLikeWildcards
{
    /**
     * Filter where any of the given columns contains the literal search text.
     *
     * @param  list<string>  $columns  Trusted column identifiers.
     */
    protected function whereAnyLike(Builder $query, array $columns, string $search): void
    {
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search);
        $term = '%'.$escaped.'%';

        $query->where(function (Builder $sub) use ($columns, $term): void {
            foreach ($columns as $index => $column) {
                $method = $index === 0 ? 'whereRaw' : 'orWhereRaw';
                $sub->{$method}("{$column} LIKE ? ESCAPE '!'", [$term]);
            }
        });
    }
}
