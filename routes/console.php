<?php

use App\Jobs\TranscribeRecording;
use App\Jobs\TranscribeVoice;
use App\Jobs\WorkerHeartbeat;
use App\Platform\AI\DrainRuns;
use App\Platform\Identity\UserCsv;
use App\Platform\Processing\DrainVoice;
use App\Platform\Processing\Recordings;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::job(
    new WorkerHeartbeat,
    config('queue.isolated_worker_heartbeat') ? WorkerHeartbeat::QUEUE : null,
)->everyMinute();

Schedule::call(new DrainRuns)->name('ai-durable-dispatch')->everyMinute()->withoutOverlapping();
Schedule::call(fn () => DB::selectOne('SELECT public.expire_scoped_execution_holds()'))->name('ai-scoped-expiry')->everyMinute()->withoutOverlapping();
Schedule::job(new TranscribeVoice(0, '', '', 'heartbeat'))->everyMinute();
Schedule::call(new DrainVoice)->name('voice-private-maintenance')->everyMinute()->withoutOverlapping();

Artisan::command('users:purge-expired-csv', function () {
    DB::select('select public.purge_expired_user_csv()');
    $this->info('Expired CSV private data purged; audit metadata retained.');
})->purpose('Remove expired private CSV contents without deleting operation history');
Schedule::command('users:purge-expired-csv')->hourly()->withoutOverlapping();
Schedule::call(fn () => app(UserCsv::class)->drain())->name('users-csv-durable-dispatch')->everyMinute()->withoutOverlapping();
Schedule::job(new TranscribeRecording(0, '', '', 'heartbeat'))->everyMinute();
Schedule::call(fn () => app(Recordings::class)->drain())->name('recording-private-maintenance')->everyMinute()->withoutOverlapping();

Artisan::command('privacy:prune-expired', function () {
    // Only overdue anonymous browser records; no account/legal acceptance deletion.
    $ids = DB::table('privacy_choices')->whereRaw('expires_at <= CURRENT_TIMESTAMP')->orderBy('sequence')->limit(1000)->pluck('id');
    $count = DB::table('privacy_choices')->whereIn('id', $ids)->whereRaw('expires_at <= CURRENT_TIMESTAMP')->delete();
    $this->info('Expired anonymous preference records removed: '.$count);
})->purpose('Bounded retention of expired anonymous browser choices');
Schedule::command('privacy:prune-expired')->daily()->withoutOverlapping();
