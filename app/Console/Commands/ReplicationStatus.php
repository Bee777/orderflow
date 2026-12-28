<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class ReplicationStatus extends Command
{
    protected $signature = 'orderflow:replication-status';

    protected $description = 'Show the real replication state reported by each server';

    public function handle(): int
    {
        $primary = $this->connect(config('database.connections.primary.host'))
            ->selectOne('SELECT @@hostname AS name, @@read_only AS read_only, @@gtid_binlog_pos AS gtid');

        $rows = [[$primary->name, 'primary', $primary->read_only, '-', '-', '-', $primary->gtid, '-']];
        $healthy = true;

        foreach (config('database.connections.replica.host') as $host) {
            try {
                $replica = $this->connect($host)->selectOne('SELECT @@hostname AS name, @@read_only AS read_only, @@gtid_slave_pos AS gtid');
                $status = $this->connect($host)->selectOne('SHOW REPLICA STATUS');
            } catch (QueryException $e) {
                $rows[] = [$host, 'replica', '-', '-', '-', '-', '-', 'UNREACHABLE'];
                $healthy = false;

                continue;
            }

            $running = $status?->Slave_IO_Running === 'Yes' && $status->Slave_SQL_Running === 'Yes';
            $healthy = $healthy && $running;

            $rows[] = [
                $replica->name, 'replica', $replica->read_only,
                $status->Slave_IO_Running ?? 'not configured', $status->Slave_SQL_Running ?? 'not configured',
                $status->Seconds_Behind_Master ?? 'unknown', $replica->gtid,
                $replica->gtid === $primary->gtid ? 'yes' : 'NO',
            ];
        }

        $this->table(['server', 'role', 'read_only', 'IO thread', 'SQL thread', 'seconds behind', 'GTID position', 'caught up'], $rows);

        return $healthy ? self::SUCCESS : self::FAILURE;
    }

    private function connect(string $host): ConnectionInterface
    {
        return DB::build([...config('database.connections.monitor'), 'host' => $host]);
    }
}
