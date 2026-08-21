<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AdminMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        //if the admin guard is not authenticated, redirect to the admin login page
        if (!auth('admin')->check()){
            return redirect()->route('admin.login');

        }

        //if the admin guard is authenticated but not an admin, abort with a 403 error
        if (auth('admin')->user()->role !== 'admin') {
            abort(403);
        }

        return $next($request);
    }
}
