<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AdminMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        //if the user is not authenticated, redirect to the admin login page
        if (!auth()->check()){
            return redirect()->route('admin.login');

        }

        //if the user is authenticated but not an admin, abort with a 403 error
        if (auth()->user()->role !== 'admin') {
            abort(403);
        }

        return $next($request);
    }
}
