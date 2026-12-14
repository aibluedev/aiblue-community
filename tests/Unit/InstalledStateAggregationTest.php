<?php

namespace Tests\Unit;

use App\Console\Commands\CommunityInstalledState;
use App\Contracts\InstalledExtensionStateReader;
use App\Contracts\InstalledStateScopeAuthority;
use App\Platform\Modules\InstalledState\InstalledStateAggregator;
use App\Platform\Modules\InstalledState\InstalledStateScope;
use App\Platform\Modules\InstalledState\InstalledStateSnapshot;
use Closure;
use Illuminate\Console\OutputStyle;
use Illuminate\Container\Container;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

// Standalone focused execution also uses these exact production files, not a copied model.
foreach (['Contracts/InstalledExtensionStateReader.php', 'Contracts/InstalledStateScopeAuthority.php', 'Platform/Modules/InstalledState/InstalledStateScope.php', 'Platform/Modules/InstalledState/InstalledStateSnapshot.php', 'Platform/Modules/InstalledState/InstalledStateAggregator.php', 'Console/Commands/CommunityInstalledState.php'] as $file) {
    require_once __DIR__.'/../../app/'.$file;
}

final class InstalledStateAggregationTest extends TestCase
{
    private const INSTALL = '00000000-0000-4000-8000-000000000001';

    private const TENANT = '00000000-0000-4000-8000-000000000002';

    private const WORKSPACE = '00000000-0000-4000-8000-000000000003';

    private const PROJECT = '00000000-0000-4000-8000-000000000004';

    /** @return list<InstalledStateScope> */
    private function scopes(): array
    {
        return [new InstalledStateScope(self::INSTALL), new InstalledStateScope(self::INSTALL, self::TENANT), new InstalledStateScope(self::INSTALL, self::TENANT, self::WORKSPACE), new InstalledStateScope(self::INSTALL, self::TENANT, self::WORKSPACE, self::PROJECT)];
    }

    private function authority(?array $scopes = null, array $modules = ['official.billing']): InstalledStateTestAuthority
    {
        return new InstalledStateTestAuthority(new InstalledStateSnapshot(self::INSTALL, $modules, $scopes ?? $this->scopes()));
    }

    public function test_all_scopes_are_read_only_inside_authority_and_order_is_deterministic(): void
    {
        $first = $this->authority();
        $second = $this->authority(array_reverse($this->scopes()));
        $a = new InstalledStateTestReader($first);
        $b = new InstalledStateTestReader($second);
        $left = (new InstalledStateAggregator([$a]))->observe($first);
        $right = (new InstalledStateAggregator([$b]))->observe($second);
        self::assertSame(json_encode($left), json_encode($right));
        self::assertCount(4, $a->observed);
        self::assertSame(4, $left['scope_count']);
        self::assertArrayNotHasKey('complete', $left);
        self::assertFalse($first->active);
        self::assertCount(2, (array) $left['extensions']->{'official.billing'});
    }

    public function test_rights_change_does_not_change_configuration_and_is_bound_to_scope(): void
    {
        $authority = $this->authority();
        $reader = new InstalledStateTestReader($authority);
        $aggregator = new InstalledStateAggregator([$reader]);
        $before = $aggregator->observe($authority)['extensions']->{'official.billing'};
        $reader->changed = true;
        $after = $aggregator->observe($authority)['extensions']->{'official.billing'};
        self::assertSame($before['configuration_sha256'], $after['configuration_sha256']);
        self::assertNotSame($before['rights_sha256'], $after['rights_sha256']);
    }

    public function test_clean_community_does_not_require_a_commercial_reader(): void
    {
        $result = (new InstalledStateAggregator([]))->observe($this->authority(modules: []));
        self::assertSame([], (array) $result['extensions']);
    }

    public function test_missing_reader_rejects_before_any_module_observation(): void
    {
        $this->expectExceptionMessage('installed_state_reader_missing');
        (new InstalledStateAggregator([]))->observe($this->authority());
    }

    public function test_scope_or_reader_failure_never_becomes_an_empty_rights_hash(): void
    {
        $authority = $this->authority();
        $reader = new InstalledStateTestReader($authority);
        $reader->fail = true;
        $this->expectExceptionMessage('private_failure_not_exportable');
        (new InstalledStateAggregator([$reader]))->observe($authority);
    }

    public function test_duplicate_reader_is_rejected(): void
    {
        $reader = new InstalledStateTestReader($this->authority());
        $this->expectExceptionMessage('installed_state_reader_registry_invalid');
        new InstalledStateAggregator([$reader, $reader]);
    }

    public function test_uninvoked_or_reentered_authority_cannot_return_an_admitted_result(): void
    {
        foreach ([false, true] as $twice) {
            $snapshot = $this->authority(modules: [])->snapshot;
            $authority = new class($snapshot, $twice) implements InstalledStateScopeAuthority
            {
                public function __construct(private InstalledStateSnapshot $snapshot, private bool $twice) {}

                public function readSnapshot(Closure $read): mixed
                {
                    if ($this->twice) {
                        $read($this->snapshot);
                        try {
                            $read($this->snapshot);
                        } catch (RuntimeException) {
                        }
                    }

                    return [];
                }
            };
            try {
                (new InstalledStateAggregator([]))->observe($authority);
                self::fail('unadmitted_snapshot');
            } catch (RuntimeException $exception) {
                // The fixture inventory has no installed modules for this callback-count test.
                self::assertSame('installed_state_snapshot_missing', $exception->getMessage());
            }
        }
    }

    public function test_additional_reader_output_is_rejected_and_never_exported(): void
    {
        $authority = $this->authority();
        $reader = new InstalledStateTestReader($authority);
        $reader->extra = true;
        $this->expectExceptionMessage('installed_state_reader_result_invalid');
        (new InstalledStateAggregator([$reader]))->observe($authority);
    }

    public function test_scope_inventory_rejects_splicing_duplicates_and_missing_parents(): void
    {
        $root = new InstalledStateScope(self::INSTALL);
        $invalid = [[], [$root, $root], [$root, new InstalledStateScope(self::TENANT)], [$root, new InstalledStateScope(self::INSTALL, self::TENANT, self::WORKSPACE)]];
        foreach ($invalid as $scopes) {
            try {
                new InstalledStateSnapshot(self::INSTALL, ['official.billing'], $scopes);
                self::fail('invalid_scope_inventory_accepted');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function test_cli_has_no_scope_arguments_and_fails_closed_without_bound_authority(): void
    {
        $previous = Container::getInstance();
        $container = new Container;
        Container::setInstance($container);
        try {
            $command = new CommunityInstalledState;
            $buffer = new BufferedOutput;
            $command->setOutput(new OutputStyle(new ArrayInput([]), $buffer));
            self::assertSame([], $command->getDefinition()->getArguments());
            self::assertSame(1, $command->handle());
            self::assertSame('{"schema":"aiblue.community-installed-state.v2","error":"installed_state_unavailable"}', trim($buffer->fetch()));
        } finally {
            Container::setInstance($previous);
        }
    }

    public function test_cli_rejects_interface_only_test_authority_without_exporting_partial_state(): void
    {
        $previous = Container::getInstance();
        $container = new Container;
        Container::setInstance($container);
        try {
            $authority = $this->authority();
            $reader = new InstalledStateTestReader($authority);
            $reader->fail = true;
            $container->instance(InstalledStateScopeAuthority::class, $authority);
            $container->instance('test-reader', $reader);
            $container->tag('test-reader', 'installed-extension-state-readers');
            $command = new CommunityInstalledState;
            $buffer = new BufferedOutput;
            $command->setOutput(new OutputStyle(new ArrayInput([]), $buffer));
            self::assertSame(1, $command->handle());
            $output = $buffer->fetch();
            self::assertStringNotContainsString('private_failure', $output);
            self::assertStringNotContainsString('rights_sha256', $output);
            self::assertSame([], $reader->observed);
        } finally {
            Container::setInstance($previous);
        }
    }
}

/** Test-only authority; does not prove PostgreSQL scope authority or runtime authorization. */
final class InstalledStateTestAuthority implements InstalledStateScopeAuthority
{
    public bool $active = false;

    public function __construct(public InstalledStateSnapshot $snapshot) {}

    public function readSnapshot(Closure $read): mixed
    {
        $this->active = true;
        try {
            return $read($this->snapshot);
        } finally {
            $this->active = false;
        }
    }
}

final class InstalledStateTestReader implements InstalledExtensionStateReader
{
    public bool $changed = false;

    public bool $fail = false;

    public bool $extra = false;

    public array $observed = [];

    public function __construct(private InstalledStateTestAuthority $authority) {}

    public function moduleId(): string
    {
        return 'official.billing';
    }

    public function read(InstalledStateScope $scope): array
    {
        if (! $this->authority->active) {
            throw new RuntimeException('snapshot_not_active');
        }
        if ($this->fail) {
            throw new RuntimeException('private_failure_not_exportable');
        }
        $this->observed[] = $scope->key();

        return ['configuration_sha256' => hash('sha256', 'configuration'.$scope->key()), 'rights_sha256' => hash('sha256', 'rights'.$scope->key().($this->changed ? 'changed' : '')), ...($this->extra ? ['private_data' => 'never_export'] : [])];
    }
}
