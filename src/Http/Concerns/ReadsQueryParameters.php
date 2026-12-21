<?php

namespace DevSarto\TelescopeLens\Http\Concerns;

use Illuminate\Http\Request;

/**
 * Reads query-string parameters that are one value each. A parameter sent as a list
 * (`?sort[]=x`) is none of the values a page knows: it is read as not given, never cast.
 */
trait ReadsQueryParameters
{
    protected function text(Request $request, string $key, string $default = ''): string
    {
        $value = $request->query($key);

        return is_string($value) ? $value : $default;
    }

    /** The parameter, or null when it is not given or empty: "no filter". */
    protected function filter(Request $request, string $key): ?string
    {
        return $this->text($request, $key) ?: null;
    }

    protected function whole(Request $request, string $key, int $default, int $min, int $max): int
    {
        $value = $request->query($key);

        return max($min, min(is_numeric($value) ? (int) $value : $default, $max));
    }
}
