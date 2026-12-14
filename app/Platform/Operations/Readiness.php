<?php

namespace App\Platform\Operations;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Throwable;

final class Readiness
{
    public function workerHeartbeat(): ?int
    {
        try {
            $value = Cache::get('operations:worker-heartbeat');

            return is_int($value) || (is_string($value) && ctype_digit($value)) ? (int) $value : null;
        } catch (Throwable) {
            return null;
        }
    }

    public function ready(): bool
    {
        try {
            DB::select('select 1');
            Redis::ping();
            $heartbeat = $this->workerHeartbeat();
            if ($heartbeat === null || time() - $heartbeat > 120 || ! Storage::disk('local')->exists('.readiness')) {
                return false;
            }

            Storage::disk('local')->get('.readiness');

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
