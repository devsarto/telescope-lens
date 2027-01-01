<?php

namespace Lens\Laravel\Browser;

use Closure;
use Illuminate\Http\Request;
use Lens\Laravel\Recorder;
use Symfony\Component\HttpFoundation\Response;

/** Outside of every middleware that can answer with a page from a cache. Only there when errors come from browsers. */
final class CorrectPage
{
    public function __construct(private readonly Page $page) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        Recorder::safely(fn () => $this->page->correct($response));

        return $response;
    }
}
