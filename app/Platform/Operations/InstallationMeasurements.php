<?php

namespace App\Platform\Operations;

use Illuminate\Support\Facades\Queue;
use Throwable;

final class InstallationMeasurements
{
    public function queueDepth(): ?int
    {
        $name = config('queue.default');
        $options = config("queue.connections.$name", []);
        if (! in_array($options['driver'] ?? null, ['database', 'redis'], true)) {
            return null;
        }

        $names = array_unique(array_filter(array_map('trim', [
            $options['queue'] ?? 'default', ...explode(',', config('queue.monitored_names')),
        ])));
        try {
            $queue = Queue::connection($name);
            $depth = 0;
            foreach ($names as $queueName) {
                $depth += $queue->size($queueName);
            }

            return $depth;
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array{free:float,total:float}|null */
    public function privateVolume(): ?array
    {
        $path = config('filesystems.disks.local.root');
        if (config('filesystems.disks.local.driver') !== 'local' || ! is_string($path) || ! is_dir($path)) {
            return null;
        }
        $total = @disk_total_space($path);
        $free = @disk_free_space($path);

        return $total > 0 && $free !== false && $free <= $total ? ['free' => $free, 'total' => $total] : null;
    }
}
