<?php

namespace App\Http\Responses;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Contracts\LoginResponse as LoginResponseContract;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse as TwoFactorLoginResponseContract;
use Laravel\Fortify\Fortify;
use Throwable;

/**
 * After signing in, send the user back to the page they were heading for, but only if
 * they are allowed to open it. Otherwise land them on the dashboard instead of a 403
 * (e.g. a staff login whose saved page is the POS, which only cashiers can use).
 */
class LoginResponse implements LoginResponseContract, TwoFactorLoginResponseContract
{
    public function toResponse($request)
    {
        if ($request->wantsJson()) {
            return response()->json(['two_factor' => false]);
        }

        $home = Fortify::redirects('login');
        $intended = $request->session()->pull('url.intended');

        return redirect()->to($intended && self::canOpen($request, $intended) ? $intended : $home);
    }

    /** Checks the role and permission middleware on the route the URL points to. */
    public static function canOpen(Request $request, string $url): bool
    {
        $user = $request->user();

        try {
            $route = Route::getRoutes()->match(Request::create($url, 'GET'));
        } catch (Throwable) {
            return false;
        }

        foreach ($route->gatherMiddleware() as $middleware) {
            if (! is_string($middleware) || ! str_contains($middleware, ':')) {
                continue;
            }

            [$name, $args] = explode(':', $middleware, 2);
            $list = preg_split('/[|,]/', $args);

            $allowed = match ($name) {
                // can:ability,model needs the bound model; leave those to the page itself
                'can' => str_contains($args, ',') || $user->can($args),
                'role' => $user->hasAnyRole($list),
                'permission' => $user->hasAnyPermission($list),
                'role_or_permission' => $user->hasAnyRole($list) || $user->hasAnyPermission($list),
                default => true,
            };

            if (! $allowed) {
                return false;
            }
        }

        return true;
    }
}
