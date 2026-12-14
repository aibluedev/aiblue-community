<?php

namespace Tests\Unit;

use App\Platform\Updates\UpdateCenterState;
use PHPUnit\Framework\TestCase;
use stdClass;
use UnexpectedValueException;

final class UpdateCenterStateTest extends TestCase
{
    private function state(): array
    {
        $extension = ['version' => '1.0.0', 'manifest_sha256' => str_repeat('d', 64), 'payload_sha256' => str_repeat('e', 64),
            'active' => false, 'revision' => '10000000-0000-4000-8000-000000000002',
            'configuration_sha256' => str_repeat('f', 64), 'rights_sha256' => str_repeat('0', 64)];
        $platform = ['source_sha' => str_repeat('a', 40), 'package_sha256' => str_repeat('b', 64), 'platform' => 'linux/amd64', 'platform_contract' => 'platform.1'];
        $cores = ['core@test' => str_repeat('c', 64)];
        $before = ['schema' => 'aiblue.community.inventory.v1', 'installation_id' => '10000000-0000-4000-8000-000000000001',
            ...$platform, 'core_packages' => $cores, 'extensions' => ['official.example' => $extension]];
        $after = $before;
        $after['extensions']['official.example'] = [...$extension, 'version' => '1.0.1', 'manifest_sha256' => str_repeat('5', 64),
            'payload_sha256' => str_repeat('6', 64), 'revision' => '10000000-0000-4000-8000-000000000003'];

        return ['schema' => 'aiblue.updates.public.v1', 'state' => 'available', 'reason' => null,
            'observation' => ['sha256' => str_repeat('3', 64), 'observed_at' => 1, 'installation_id' => $before['installation_id'],
                'platform' => [...$platform, 'version' => null], 'core_packages' => $cores,
                'extensions' => [['sku' => 'official.example', ...$extension,
                    'registration' => ['state' => 'unavailable', 'reason' => 'runtime_registration_attestation_unavailable'],
                    'entitlement' => ['state' => 'unavailable', 'reason' => 'entitlement_authority_unavailable']]]],
            'releases' => [['id' => str_repeat('4', 64), 'kind' => 'extension', 'sku' => 'official.example', 'version' => '1.0.1',
                'source_sha' => null, 'manifest_sha256' => str_repeat('5', 64), 'published_at' => 1, 'notes' => null]],
            'preview' => ['sha256' => str_repeat('1', 64), 'plan_sha256' => str_repeat('2', 64), 'observation_sha256' => str_repeat('3', 64),
                'selection' => [str_repeat('4', 64)], 'operation' => 'extension-update', 'before' => $before, 'after' => $after,
                'state' => 'preview', 'execution' => 'not_started'],
            'history' => [], 'capabilities' => ['preview' => true, 'freeze' => true, 'apply' => false, 'bulk_apply' => false]];
    }

    private function denied(array $value, string $suffix): void
    {
        try {
            UpdateCenterState::fromHost($value);
            $this->fail('Invalid public update state accepted');
        } catch (UnexpectedValueException $failure) {
            $this->assertSame('update_center_protocol_'.$suffix, $failure->getMessage());
        }
    }

    public function test_current_plan_accepts_reordered_maps_and_retains_separate_observation(): void
    {
        $state = $this->state();
        $state['preview']['before'] = array_reverse($state['preview']['before'], true);
        $result = UpdateCenterState::fromHost($state);
        $this->assertSame($state['observation']['sha256'], $result['preview']['observation_sha256']);
        $this->assertSame('1.0.0', $result['observation']['extensions'][0]['version']);
        $this->assertSame('1.0.1', $result['preview']['after']['extensions']->{'official.example'}['version']);
        $this->assertSame('unavailable', $result['observation']['extensions'][0]['entitlement']['state']);
        $this->assertFalse($result['capabilities']['apply']);
    }

    public function test_preview_rejects_cross_installation_and_epoch_mismatch(): void
    {
        $state = $this->state();
        $state['preview']['before']['installation_id'] = '20000000-0000-4000-8000-000000000001';
        $this->denied($state, 'plan_installation');
        $state = $this->state();
        $state['preview']['observation_sha256'] = str_repeat('9', 64);
        $this->denied($state, 'plan_epoch');
        $state = $this->state();
        $state['observation'] = null;
        $state['state'] = 'unavailable';
        $state['capabilities']['preview'] = $state['capabilities']['freeze'] = false;
        $this->denied($state, 'plan_epoch');
    }

    public function test_before_must_match_measured_platform_core_and_extension_state(): void
    {
        $mutations = [
            static function (array &$value): void {
                $value['preview']['before']['source_sha'] = str_repeat('9', 40);
            },
            static function (array &$value): void {
                $value['preview']['before']['core_packages']['core@test'] = str_repeat('9', 64);
            },
            static function (array &$value): void {
                $value['preview']['before']['extensions']['official.example']['active'] = true;
            },
            static function (array &$value): void {
                $value['preview']['before']['extensions']['official.example']['rights_sha256'] = str_repeat('9', 64);
            },
        ];
        foreach ($mutations as $mutate) {
            $state = $this->state();
            $mutate($state);
            $this->denied($state, 'plan_before');
        }
    }

    public function test_extra_secret_fields_and_extension_install_are_rejected(): void
    {
        $state = $this->state();
        $state['observation']['private_path'] = '/private/not-public';
        $this->denied($state, 'fields');
        $state = $this->state();
        $state['preview']['before']['extensions']['official.example']['proof'] = 'not-public';
        $this->denied($state, 'fields');
        $state = $this->state();
        $state['preview']['operation'] = 'extension-install';
        $this->denied($state, 'preview');
    }

    public function test_capabilities_and_journal_phase_cannot_grant_arbitrary_operations(): void
    {
        $state = $this->state();
        $state['capabilities']['apply'] = true;
        $this->denied($state, 'platform_apply_capability');
        $state = $this->state();
        $state['history'][] = ['operation_id' => null, 'plan_sha256' => null, 'state' => 'interrupted',
            'phase' => '/private/arbitrary', 'kind' => 'forward', 'occurred_at' => null];
        $this->denied($state, 'history');
    }

    public function test_collection_limits_accept_boundaries_and_reject_excess(): void
    {
        $state = $this->state();
        $cores = $extensions = $observed = [];
        $extension = $state['preview']['before']['extensions']['official.example'];
        for ($i = 0; $i < 256; $i++) {
            $cores['core'.$i] = str_repeat('c', 64);
            $extensions['official.item'.$i] = $extension;
            $observed[] = [...$state['observation']['extensions'][0], 'sku' => 'official.item'.$i];
        }
        $state['observation']['core_packages'] = $cores;
        $state['observation']['extensions'] = $observed;
        foreach (['before', 'after'] as $key) {
            $state['preview'][$key]['core_packages'] = $cores;
            $state['preview'][$key]['extensions'] = $extensions;
        }
        $state['preview']['selection'] = array_map(static fn (int $i): string => sprintf('%064x', $i), range(1, 32));
        $state['history'] = array_fill(0, 20, ['operation_id' => null, 'plan_sha256' => null, 'state' => 'completed', 'phase' => null, 'kind' => 'forward', 'occurred_at' => null]);
        $this->assertCount(20, UpdateCenterState::fromHost($state)['history']);
        $excess = $state;
        $excess['preview']['selection'][] = sprintf('%064x', 33);
        $this->denied($excess, 'list');
        $excess = $state;
        $excess['history'][] = $state['history'][0];
        $this->denied($excess, 'list');
        $excess = $state;
        $excess['observation']['core_packages']['extra'] = str_repeat('c', 64);
        $this->denied($excess, 'cores');
        $excess = $state;
        $excess['observation']['extensions'][] = [...$observed[0], 'sku' => 'official.extra'];
        $this->denied($excess, 'list');
    }

    public function test_empty_and_numeric_core_maps_keep_canonical_object_serialization(): void
    {
        $state = $this->state();
        $state['observation']['core_packages'] = $state['observation']['extensions'] = [];
        foreach (['before', 'after'] as $key) {
            $state['preview'][$key]['core_packages'] = $state['preview'][$key]['extensions'] = [];
        }
        $decoded = json_decode(json_encode(UpdateCenterState::fromHost($state), JSON_THROW_ON_ERROR), false, 24, JSON_THROW_ON_ERROR);
        $this->assertInstanceOf(stdClass::class, $decoded->observation->core_packages);
        $this->assertInstanceOf(stdClass::class, $decoded->preview->before->extensions);
        $this->assertSame([], $decoded->observation->extensions);
        $state['observation']['core_packages'] = [0 => str_repeat('c', 64)];
        $state['preview']['before']['core_packages'] = $state['preview']['after']['core_packages'] = $state['observation']['core_packages'];
        $decoded = json_decode(json_encode(UpdateCenterState::fromHost($state), JSON_THROW_ON_ERROR), false, 24, JSON_THROW_ON_ERROR);
        $this->assertSame(str_repeat('c', 64), $decoded->preview->before->core_packages->{'0'});
    }
}
