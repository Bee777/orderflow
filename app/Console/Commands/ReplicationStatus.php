<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use PDOException;

class ReplicationStatus extends Command
{
    protected $signature = 'orderflow:replication-status';

    protected $description = 'Show the real replication state reported by each server';

    public function handle(): int
    {
        $replicas = array_map($this->inspect(...), config('database.replicas'));

        // Read the primary last. If a replica already had this position before,
        // it really was caught up. The other way round proves nothing.
        $primary = $this->connect('primary')
            ->selectOne('SELECT @@hostname AS name, @@read_only AS read_only, @@gtid_binlog_pos AS gtid');

        $rows = [[$primary->name, 'primary', $primary->read_only, '-', '-', '-', $primary->gtid, '-']];
        $healthy = true;

        foreach ($replicas as $replica) {
            $healthy = $healthy && $replica['io'] === 'Yes' && $replica['sql'] === 'Yes';
            $rows[] = [
                $replica['name'], 'replica', $replica['read_only'], $replica['io'], $replica['sql'],
                $replica['behind'], $replica['gtid'], $replica['gtid'] === $primary->gtid ? 'yes' : 'NO',
            ];
        }

        $this->table(['server', 'role', 'read_only', 'IO thread', 'SQL thread', 'seconds behind', 'GTID position', 'caught up'], $rows);

        return $healthy ? self::SUCCESS : self::FAILURE;
    }

    /** @return array<string, string> */
    private function inspect(string $connection): array
    {
        try {
            $replica = $this->connect($connection)->selectOne('SELECT @@hostname AS name, @@read_only AS read_only, @@gtid_slave_pos AS gtid');
            $status = $this->connect($connection)->selectOne('SHOW REPLICA STATUS');
        } catch (PDOException) {
            return ['name' => $connection, 'read_only' => '-', 'io' => 'unreachable', 'sql' => 'unreachable', 'behind' => '-', 'gtid' => '-'];
        }

        return [
            'name' => $replica->name,
            'read_only' => $replica->read_only,
            'io' => $status->Slave_IO_Running ?? 'not configured',
            'sql' => $status->Slave_SQL_Running ?? 'not configured',
            'behind' => (string) ($status->Seconds_Behind_Master ?? 'unknown'),
            'gtid' => $replica->gtid,
        ];
    }

    private function connect(string $connection): ConnectionInterface
    {
        return DB::build([...config('database.connections.monitor'), 'host' => config("database.connections.{$connection}.host")]);
    }
}
