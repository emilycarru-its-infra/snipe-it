<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Runs the migrations as a container starts, one container at a time.
 *
 * Two starting together would otherwise both see the same migrations as not
 * yet run. migrate --isolated keeps its lock in the cache, which by default
 * is a file each container has its own copy of. This one is in the database
 * they share. The second to get it finds nothing left to run.
 */
class MigrateOneAtATime extends Command
{
    public const LOCK = 'snipeit_migrate';

    protected $signature = 'snipeit:migrate {--wait=600 : Seconds to wait for another container to finish}';

    protected $description = 'Run the migrations, waiting first for any other container that is running them.';

    public function handle(): int
    {
        $connection = DB::connection();
        if (! in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return $this->call('migrate', ['--force' => true]);
        }

        // Belongs to this connection, so it is let go if the process dies.
        // MySQL's own commit after each schema change does not let it go.
        $name = self::LOCK.':'.substr(hash('sha256', $connection->getDatabaseName()), 0, 32);
        if ((int) $connection->scalar('select get_lock(?, ?)', [$name, (int) $this->option('wait')], false) !== 1) {
            $this->error('Another container is still running the migrations. None were run here.');

            return self::FAILURE;
        }

        try {
            return $this->call('migrate', ['--force' => true]);
        } finally {
            $connection->scalar('select release_lock(?)', [$name], false);
        }
    }
}
