<?php

use App\Jobs\WorkerHeartbeat;
use App\Platform\Operations\Readiness;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Console\Input\ArgvInput;

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->useStoragePath(getenv('HEARTBEAT_TEST_STORAGE'));
$app->useEnvironmentPath(storage_path());

final class SyntheticLongChatJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 960;

    public function handle(): void
    {
        $storage = storage_path();
        file_put_contents($storage.'/started', (string) time());
        sleep(137);
        file_put_contents($storage.'/finished', (string) time());
    }
}

if ($argv[1] === 'work') {
    exit($app->handleCommand(new ArgvInput(array_merge(['artisan', 'queue:work'], array_slice($argv, 2)))));
}

$app->make(Kernel::class)->bootstrap();

switch ($argv[1]) {
    case 'schedule':
        $events = array_filter(app(Schedule::class)->events(), fn ($event) => $event->description === WorkerHeartbeat::class);
        if (count($events) !== 1) {
            throw new RuntimeException('Expected exactly one registered WorkerHeartbeat schedule.');
        }
        reset($events)->run($app);
        break;
    case 'chat':
        Queue::push(new SyntheticLongChatJob);
        break;
    case 'stale':
        Cache::put('operations:worker-heartbeat', time() - 121, 180);
        break;
    case 'status':
        $response = $app->handle(Request::create('/ready', 'GET', server: ['HTTP_ACCEPT' => 'application/json']));
        echo json_encode([$response->getStatusCode(), app(Readiness::class)->workerHeartbeat()], JSON_THROW_ON_ERROR);
        break;
    default:
        throw new InvalidArgumentException('Unknown heartbeat fixture command.');
}
