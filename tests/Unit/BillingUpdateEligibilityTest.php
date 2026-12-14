<?php

namespace Tests\Unit;

use App\Console\Commands\VerifyBillingUpdate;
use App\Platform\Modules\BillingPurchase;
use App\Platform\Modules\BillingUpdateEligibility;
use App\Platform\Modules\ModuleRights;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

/** Synthetic signed fixtures, offline and read-only; not a signed-image Apply. */
final class BillingUpdateEligibilityTest extends TestCase
{
    private string $root;

    private string $key;

    private array $base;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->root = sys_get_temp_dir().'/billing-update-SYNTHETIC-'.bin2hex(random_bytes(8));
        mkdir($this->root, 0700);
        $pair = sodium_crypto_sign_keypair();
        $this->key = sodium_crypto_sign_secretkey($pair);
        $public = sodium_crypto_sign_publickey($pair);
        $issued = time() - 800 * 86400;
        $this->base = ['schema_version' => 3, 'product' => 'official-module', 'module_id' => BillingPurchase::PRODUCT,
            'installation_id' => (string) Str::uuid(), 'versions' => ['0.1.0'], 'grant_id' => (string) Str::uuid(),
            'not_before' => $issued, 'expires_at' => null, 'revoked' => false, 'updates_until' => BillingPurchase::updatesUntil($issued)];
        $this->saveBase();
        config(['ai.installation_id' => $this->base['installation_id'], 'official_modules.rights' => [],
            'official_modules.rights_directory' => $this->root, 'official_modules.issuer_key' => base64_encode($public),
            'official_modules.issuer_sha256' => hash('sha256', $public), 'official_modules.compiled' => []]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    private function signed(array $claims): string
    {
        $raw = json_encode($claims, JSON_THROW_ON_ERROR);

        return json_encode(['payload' => base64_encode($raw), 'signature' => base64_encode(sodium_crypto_sign_detached($raw, $this->key))], JSON_THROW_ON_ERROR);
    }

    private function saveBase(): void
    {
        file_put_contents($this->root.'/'.hash('sha256', BillingPurchase::PRODUCT).'.json', $this->signed($this->base));
    }

    private function renewal(int $paid, int $previous): array
    {
        return ['schema_version' => 1, 'product' => 'official-billing-maintenance',
            'installation_id' => $this->base['installation_id'], 'grant_id' => $this->base['grant_id'],
            'renewal_id' => (string) Str::uuid(), 'paid_at' => $paid, 'previous_until' => $previous,
            ...BillingPurchase::maintenancePeriod($paid, $previous)];
    }

    private function renewalFile(array $renewal): string
    {
        return hash('sha256', 'billing-maintenance:'.$renewal['grant_id'].':'.$renewal['renewal_id']).'.json';
    }

    private function descriptor(int $published, string $version = '0.2.0'): array
    {
        return ['sku' => BillingPurchase::PRODUCT, 'version' => $version,
            'published_at' => $published, 'payload_sha256' => str_repeat('a', 64)];
    }

    private function allowed(array $descriptor): void
    {
        app(BillingUpdateEligibility::class)->assertAllowed($descriptor);
        $this->addToAssertionCount(1);
    }

    private function refused(array $descriptor): void
    {
        try {
            app(BillingUpdateEligibility::class)->assertAllowed($descriptor);
            $this->fail('Unlicensed Billing package accepted');
        } catch (HttpExceptionInterface $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
    }

    public function test_original_licensed_version_survives_expired_updates_without_rewriting_the_proof(): void
    {
        $path = $this->root.'/'.hash('sha256', BillingPurchase::PRODUCT).'.json';
        $original = file_get_contents($path);
        chmod($path, 0400);
        app(ModuleRights::class)->assertAllowed(BillingPurchase::PRODUCT, '0.1.0');
        $this->refused($this->descriptor($this->base['not_before'] - 86400, '0.1.0'));
        $this->refused($this->descriptor(time() - 1, '0.1.0'));
        $this->allowed($this->descriptor($this->base['not_before'], '0.1.0'));
        $this->assertSame($original, file_get_contents($path));
        $this->assertCount(1, glob($this->root.'/*'));
        Http::assertNothingSent();
    }

    public function test_initial_paid_window_has_explicit_inclusive_start_and_exclusive_end(): void
    {
        $this->allowed($this->descriptor($this->base['not_before']));
        $this->allowed($this->descriptor($this->base['updates_until'] - 1));
        $this->refused($this->descriptor($this->base['updates_until']));
        $this->refused($this->descriptor($this->base['not_before'] - 1));
        try {
            app(ModuleRights::class)->assertAllowed(BillingPurchase::PRODUCT, '0.2.0');
            $this->fail('Update preflight expanded ordinary runtime rights');
        } catch (HttpExceptionInterface $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
    }

    public function test_maintenance_alone_cannot_replace_a_missing_original_purchase(): void
    {
        $renewal = $this->renewal(time() - 86400, $this->base['updates_until']);
        file_put_contents($this->root.'/'.$this->renewalFile($renewal), $this->signed($renewal));
        unlink($this->root.'/'.hash('sha256', BillingPurchase::PRODUCT).'.json');
        $this->refused($this->descriptor($renewal['starts_at']));
    }

    public function test_renewals_cover_their_own_signed_intervals_without_filling_a_late_payment_gap(): void
    {
        $first = $this->renewal($this->base['updates_until'] - 10, $this->base['updates_until']);
        $late = $this->renewal(time() - 86400, $first['expires_at']);
        foreach ([$late, $first] as $renewal) {
            file_put_contents($this->root.'/'.$this->renewalFile($renewal), $this->signed($renewal));
        }
        $before = hash('sha256', json_encode(app(ModuleRights::class)->billingUpdateEvidence()));
        $this->allowed($this->descriptor($first['starts_at']));
        $this->allowed($this->descriptor($first['expires_at'] - 1));
        $this->refused($this->descriptor($first['expires_at']));
        $this->refused($this->descriptor($late['starts_at'] - 1));
        $this->allowed($this->descriptor($late['starts_at']));
        $this->assertSame($before, hash('sha256', json_encode(app(ModuleRights::class)->billingUpdateEvidence())));
    }

    public function test_history_alias_symlink_oversized_and_invalid_counterproofs_cannot_grant_an_update(): void
    {
        $renewal = $this->renewal(time() - 86400, $this->base['updates_until']);
        $signed = $this->signed($renewal);
        mkdir($this->root.'/history', 0700);
        file_put_contents($this->root.'/history/'.$this->renewalFile($renewal), $signed);
        file_put_contents($this->root.'/'.str_repeat('b', 64).'.json', $signed);
        $actual = $this->root.'/'.$this->renewalFile($renewal);
        symlink($this->root.'/history/'.$this->renewalFile($renewal), $actual);
        $this->refused($this->descriptor($renewal['starts_at']));
        unlink($actual);
        file_put_contents($actual, $signed.str_repeat(' ', 65537));
        $this->refused($this->descriptor($renewal['starts_at']));
        file_put_contents($actual, $this->signed([...$renewal, 'expires_at' => $renewal['expires_at'] + 1]));
        $this->refused($this->descriptor($renewal['starts_at']));
        file_put_contents($actual, $this->signed([...$renewal, 'revoked' => true]));
        $this->refused($this->descriptor($renewal['starts_at']));
        file_put_contents($actual, $signed);
        $this->allowed($this->descriptor($renewal['starts_at']));
    }

    public function test_foreign_installation_foreign_grant_and_forged_renewal_are_rejected(): void
    {
        $renewal = $this->renewal(time() - 86400, $this->base['updates_until']);
        $path = $this->root.'/'.$this->renewalFile($renewal);
        foreach ([['installation_id' => (string) Str::uuid()], ['grant_id' => (string) Str::uuid()]] as $wrong) {
            file_put_contents($path, $this->signed([...$renewal, ...$wrong]));
            $this->refused($this->descriptor($renewal['starts_at']));
        }
        $forged = json_decode($this->signed($renewal), true);
        $forged['signature'] = base64_encode(str_repeat('x', SODIUM_CRYPTO_SIGN_BYTES));
        file_put_contents($path, json_encode($forged));
        $this->refused($this->descriptor($renewal['starts_at']));
        config(['ai.installation_id' => (string) Str::uuid()]);
        $this->refused($this->descriptor(time() - 1, '0.1.0'));
    }

    public function test_revocation_refuses_the_original_version_and_every_paid_update_window(): void
    {
        $renewal = $this->renewal(time() - 86400, $this->base['updates_until']);
        file_put_contents($this->root.'/'.$this->renewalFile($renewal), $this->signed($renewal));
        mkdir($this->root.'/revocations', 0700);
        file_put_contents($this->root.'/revocations/'.$this->base['grant_id'].'.json', 'SYNTHETIC immutable revocation marker');
        $this->refused($this->descriptor(time() - 1, '0.1.0'));
        $this->refused($this->descriptor($this->base['not_before']));
        $this->refused($this->descriptor($renewal['starts_at']));
    }

    public function test_historical_finite_v1_and_v2_rights_remain_finite_and_explicitly_version_bound(): void
    {
        unset($this->base['updates_until']);
        $this->base['not_before'] = time() - 60;
        $this->base['expires_at'] = time() + 3600;
        foreach ([1, 2] as $schema) {
            $this->base['schema_version'] = $schema;
            if ($schema === 2) {
                $this->base['scope'] = ['tenant_ids' => [], 'workspace_ids' => [], 'project_ids' => []];
            } else {
                unset($this->base['grant_id']);
            }
            if ($schema === 2) {
                $this->base['grant_id'] = (string) Str::uuid();
            }
            $this->saveBase();
            app(ModuleRights::class)->assertAllowed(BillingPurchase::PRODUCT, '0.1.0');
            $this->addToAssertionCount(1);
            $this->refused($this->descriptor(time() - 1, '0.1.0'));
            $this->refused($this->descriptor(time() - 1));
        }
        $this->base['expires_at'] = time() - 1;
        $this->saveBase();
        $this->refused($this->descriptor(time() - 1, '0.1.0'));
    }

    public function test_descriptor_is_bounded_typed_and_rejects_unrecognized_or_future_claims(): void
    {
        $valid = $this->descriptor($this->base['not_before']);
        foreach ([['sku' => 'core.basic'], ['version' => '00.2.0'], ['version' => '0.2.0-beta'],
            ['published_at' => (string) $valid['published_at']], ['published_at' => true], ['published_at' => time() + 86400],
            ['published_at' => 0], ['payload_sha256' => strtoupper(str_repeat('a', 64))], ['payload_sha256' => 'bad'],
            ['extra' => 'unknown']] as $invalid) {
            $this->refused([...$valid, ...$invalid]);
        }
        unset($valid['payload_sha256']);
        $this->refused($valid);
    }

    public function test_local_command_reads_stdin_and_prints_only_a_fixed_result_without_writes(): void
    {
        $initial = json_encode($this->descriptor($this->base['not_before'], '0.1.0'));
        $successor = json_encode($this->descriptor($this->base['not_before'], '0.2.0'));
        $outOfWindow = json_encode($this->descriptor($this->base['not_before'] - 1, '0.2.0'));
        foreach ([
            ['', [], 1], ['{}', [], 1], ['[]', [], 1], [str_repeat('x', 8193), [], 1],
            [$initial, [], 0], [$successor, [], 1],
            [$successor, ['--independent-publication' => true], 0],
            [$outOfWindow, ['--independent-publication' => true], 1],
        ] as [$raw, $options, $expected]) {
            $input = new ArrayInput($options);
            $stream = fopen('php://memory', 'w+');
            fwrite($stream, $raw);
            rewind($stream);
            $input->setStream($stream);
            $output = new BufferedOutput;
            $command = new VerifyBillingUpdate;
            $command->setLaravel(app());
            try {
                $this->assertSame($expected, $command->run($input, $output));
                $this->assertSame($expected === 0 ? "billing_update_allowed\n" : "billing_update_rejected\n", $output->fetch());
            } finally {
                fclose($stream);
            }
        }
        Http::assertNothingSent();
        $this->assertCount(1, glob($this->root.'/*'));
    }
}
