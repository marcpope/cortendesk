<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lifts PHP's execution time limit for the installer upload endpoint.
 *
 * Livewire copies the upload from PHP's temporary file into its own folder
 * before it answers. For a multi-gigabyte installer on a slow disk or CPU that
 * copy outlasts max_execution_time (30 s by default), PHP kills the request
 * and the browser only learns that the upload failed (issue #192).
 */
class NoTimeLimit
{
    public function handle(Request $request, Closure $next): Response
    {
        set_time_limit(0);

        return $next($request);
    }
}
