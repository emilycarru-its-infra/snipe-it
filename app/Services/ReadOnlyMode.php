<?php

namespace App\Services;

use App\Exceptions\ReadOnlyException;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * SNIPE_READ_ONLY: people can sign in and look, and nothing can change a record.
 *
 * The guard sits on the database connection, so it holds for the web, the API,
 * queued work, the scheduler and artisan alike, and for any GET that writes.
 * The only writes let through are the ones signing in cannot do without.
 */
class ReadOnlyMode
{
    /** Sign-in bookkeeping: the SAML replay guard and the attempt log. */
    private const SIGN_IN_TABLES = ['saml_nonces', 'login_attempts'];

    /** The columns of a user that signing in and out touches. */
    private const SIGN_IN_COLUMNS = ['last_login', 'activated', 'remember_token', 'updated_at'];

    private const READS = ['select', 'show', 'set', 'explain', 'describe', 'desc', 'use', 'pragma', 'with'];

    public static function enabled(): bool
    {
        return (bool) config('app.read_only');
    }

    /** Guard every connection, including one made again after a purge. */
    public static function register(): void
    {
        array_map(self::guard(...), DB::getConnections());
        Event::listen(ConnectionEstablished::class, fn ($event) => self::guard($event->connection));
    }

    private static function guard(Connection $connection): void
    {
        $connection->beforeExecuting(function (string $query) {
            if (self::enabled() && ! self::allows($query)) {
                // The statement holds placeholders, not values.
                Log::warning('Read-only mode refused: '.Str::limit($query, 200));
                throw new ReadOnlyException;
            }
        });
    }

    public static function allows(string $query): bool
    {
        $sql = strtolower(ltrim($query, " \t\n\r("));

        if (in_array(strtok($sql, " \t\n\r("), self::READS, true)) {
            return ! preg_match('/^with\b.*\b(insert|update|delete|replace)\b/s', $sql);
        }

        if (preg_match('/^(?:insert into|delete from) [`"]?(\w+)[`"]?/', $sql, $match)) {
            return in_array($match[1], self::SIGN_IN_TABLES, true);
        }

        if (preg_match('/^update [`"]?users[`"]? set (.+?) where /s', $sql, $match)) {
            foreach (explode(',', $match[1]) as $assignment) {
                if (! preg_match('/^\s*(?:[`"]?users[`"]?\.)?[`"]?(\w+)[`"]? = (?:\?|null)\s*$/', $assignment, $column)
                    || ! in_array($column[1], self::SIGN_IN_COLUMNS, true)) {
                    return false;
                }
            }

            return true;
        }

        return false;
    }
}
