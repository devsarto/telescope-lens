<?php

namespace Lens\Laravel;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The outermost middleware: it knows when a request begins, and what was answered. */
final class RecordRequest
{
    public function __construct(private readonly Requests $requests) {}

    public function handle(Request $request, Closure $next): Response
    {
        $isOwn = false;
        Recorder::safely(function () use ($request, &$isOwn): void {
            $isOwn = $this->requests->start($request);
        });
        $response = null;
        try {
            return $response = $next($request);
        } finally {
            if ($isOwn) {
                Recorder::safely(fn () => $this->requests->finish($response));
            }
        }
    }
}
