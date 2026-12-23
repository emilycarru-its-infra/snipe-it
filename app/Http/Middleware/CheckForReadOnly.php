<?php

namespace App\Http\Middleware;

use App\Exceptions\ReadOnlyException;
use App\Services\ReadOnlyMode;
use Closure;
use Illuminate\Http\Request;

/**
 * Turns a change away before it starts while Snipe-IT is read-only, so no email
 * is sent and no file is stored for a record that cannot be saved. The database
 * guard in ReadOnlyMode is what makes the lock complete.
 */
class CheckForReadOnly
{
    /** Requests that are not GET but only sign someone in, export, or make a backup. */
    protected $except = [
        'login',
        'logout',
        'two-factor',
        'saml/*',
        'reports/activity',
        'reports/custom',
        'api/v1/hardware/labels',
        'api/v1/settings/backups/create',
    ];

    public function handle(Request $request, Closure $next)
    {
        if (ReadOnlyMode::enabled() && ! $request->isMethodSafe() && ! $request->is($this->except)) {
            throw new ReadOnlyException;
        }

        return $next($request);
    }
}
