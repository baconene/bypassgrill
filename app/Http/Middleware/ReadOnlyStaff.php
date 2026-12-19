<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Staff accounts are view-only: they may look at the dashboard, sales, the kitchen monitor and reports,
 * but any request that would change something is refused. The exceptions are their own schedule
 * entries and their own account (profile, password, signing out).
 */
class ReadOnlyStaff
{
    public const MESSAGE = 'Staff accounts are view only. Ask an admin to make this change.';

    /** Paths a staff member may still write to. */
    private const ALLOWED = [
        'api/v1/schedule/entries',
        'api/v1/schedule/entries/*',
        'logout',
        'settings/profile',
        'settings/password',
        'user/*',
    ];

    public static function isReadOnly($user): bool
    {
        // Only when staff is their sole role: someone who is also a cashier keeps the cashier's rights
        return $user !== null && $user->hasRole('staff') && $user->getRoleNames()->diff(['staff'])->isEmpty();
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (! in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)
            && self::isReadOnly($request->user())
            && ! $request->is(...self::ALLOWED)) {
            abort(403, self::MESSAGE);
        }

        return $next($request);
    }
}
