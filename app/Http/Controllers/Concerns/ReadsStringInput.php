<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Http\Request;

/**
 * Reads filter/query parameters as text. A client can send `?q[]=x` or
 * `q[a]=b`; casting that to string raises "Array to string conversion" (HTTP
 * 500), so a non-text value is treated as absent.
 */
trait ReadsStringInput
{
    /** The parameter as text, or '' when it is missing or not text. */
    protected function stringInput(Request $request, string $key): string
    {
        $value = $request->input($key);

        return is_string($value) ? $value : '';
    }

    /** The query-string parameter as text, or '' when it is missing or not text. */
    protected function queryString(Request $request, string $key): string
    {
        $value = $request->query($key);

        return is_string($value) ? $value : '';
    }

    /** True when the parameter is text with something other than whitespace. */
    protected function hasStringInput(Request $request, string $key): bool
    {
        return trim($this->stringInput($request, $key)) !== '';
    }

    /**
     * The given parameters that are text, for echoing back into views and redirects.
     *
     * @param  list<string>  $keys
     * @return array<string, string>
     */
    protected function stringOnly(Request $request, array $keys): array
    {
        return array_filter($request->only($keys), 'is_string');
    }
}
