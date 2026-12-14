<?php

namespace Tests\Feature\Platform;

use App\Models\User;
use App\Platform\Operations\InstallationMeasurements;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class InstallationMeasurementsTest extends TestCase
{
    use DatabaseMigrations;

    public function test_overview_reads_live_counts_only_for_the_installation_operator(): void
    {
        $this->withoutVite();
        config(['queue.default' => 'database']);
        $operator = User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => now()]);
        $member = User::factory()->create();
        Queue::connection()->pushRaw('{}', 'documents');
        $this->actingAs($operator)->get('/operator/overview')->assertOk()
            ->assertInertia(fn ($page) => $page->component('platform/installation-overview')
                ->where('system.queueDepth', 1)->has('system.privateVolume.total')
                ->where('system.releaseIssue', 'not_configured')->where('system.backup', null));
        $this->actingAs($member)->get('/operator/overview')->assertForbidden();
    }

    public function test_counts_only_monitored_queues_including_delayed_jobs(): void
    {
        config(['queue.default' => 'database', 'queue.monitored_names' => 'documents,documents']);
        $metrics = new InstallationMeasurements;
        $this->assertSame(0, $metrics->queueDepth());
        Queue::connection()->pushRaw('{}', 'documents');
        Queue::connection()->later(60, 'example.handler', [], 'default');
        Queue::connection()->pushRaw('{}', 'other');
        $this->assertSame(2, $metrics->queueDepth());
        config(['queue.default' => 'sync']);
        $this->assertNull($metrics->queueDepth());
    }

    public function test_measures_the_configured_private_volume_and_handles_missing_mount(): void
    {
        config(['filesystems.disks.local.root' => sys_get_temp_dir()]);
        $metrics = new InstallationMeasurements;
        $volume = $metrics->privateVolume();
        $this->assertSame(disk_total_space(sys_get_temp_dir()), $volume['total']);
        $this->assertGreaterThan(0, $volume['free']);
        $this->assertLessThanOrEqual($volume['total'], $volume['free']);
        config(['filesystems.disks.local.root' => sys_get_temp_dir().'/nonexistent-'.uniqid()]);
        $this->assertNull($metrics->privateVolume());
    }
}
