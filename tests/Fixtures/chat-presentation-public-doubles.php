<?php

// Isolated unit collaborators only: no DB, session, Core package, license, payment or provider exists here.

namespace Illuminate\Support\Facades {
    final class Crypt
    {
        public static function encryptString($s)
        {
            return base64_encode($s);
        }

        public static function decryptString($s)
        {
            $v = base64_decode($s, true);
            if ($v === false) {
                throw new \RuntimeException('fixture_cipher_invalid');
            }

            return $v;
        }
    }
    final class DB
    {
        public static function transaction($fn)
        {
            return $fn();
        }
    }
}

namespace App\Platform\Tenancy { final class TenantContext
{
    public function userId()
    {
        return 42;
    }
} }

namespace App\Platform\Identity { final class PlanFoundation
{
    public function assertAllowed(...$args) {}
} }

namespace App\Platform\Credits {
    final class UsageNormalizer
    {
        public static function api($p)
        {
            return 'synthetic-api';
        }
    }
    final class CreditEngine
    {
        public function previewFunding(...$a)
        {
            return ['pricing_sha256' => 'synthetic-pricing'];
        }

        public function freeze(...$a)
        {
            return ['debit_enabled' => false];
        }

        public function record(...$a)
        {
            return 'synthetic-credit-record';
        }

        public function reserve(...$a)
        {
            throw new \RuntimeException('No credit reservation permitted in this unit fixture');
        }
    }
}

namespace App\Platform\AI {
    use Illuminate\Support\Collection;

    final class Fixture
    {
        public static ?object $existing = null;

        public static array $captured = [];

        public static array $order = [];

        public static array $rows = [];

        public static $gateway;

        public static bool $authoring = false;

        public static function reset()
        {
            self::$existing = null;
            self::$captured = [];
            self::$order = [];
            self::$rows = [];
            self::$authoring = false;
        }

        public static function project()
        {
            return (object) ['id' => 'project', 'archived_at' => null, 'is_default' => false, 'published_profile' => 'profile', 'budget_limit' => 1000000, 'budget_used' => 0, 'budget_reserved' => 0];
        }

        public static function conversation()
        {
            return (object) ['id' => 'conversation', 'project_id' => 'project', 'created_by' => 42, 'title_customized' => true, 'run_epoch' => 1];
        }
    }
    final class Query
    {
        public function __construct(private string $table) {}

        public function __call($name, $args)
        {
            return $this;
        }

        public function exists()
        {
            return false;
        }

        public function first()
        {
            return $this->table === 'ai_runs' ? Fixture::$existing : null;
        }

        public function firstOrFail()
        {
            return $this->table === 'ai_projects' ? Fixture::project() : Fixture::conversation();
        }

        public function get()
        {
            return new Collection;
        }

        public function value($key)
        {
            return 0;
        }

        public function increment(...$a) {}

        public function update(...$a) {}
    }
    final class Scope
    {
        public static function json($v)
        {
            return json_encode($v, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        public static function decode($v)
        {
            return json_decode($v, true, 512, JSON_THROW_ON_ERROR);
        }

        public function table($table, $w)
        {
            return new Query($table);
        }

        public function get($table, $w, $id)
        {
            return match ($table) {
                'ai_projects' => Fixture::project(),
                'ai_conversations' => Fixture::conversation(),
                'ai_profiles' => (object) ['id' => 'profile', 'project_id' => 'project', 'requires_operator' => false, 'version' => 1, 'digest' => 'synthetic-profile'],
                'ai_runs' => (object) ['id' => $id, ...(Fixture::$rows[$table][$id] ?? [])],
                default => throw new \RuntimeException('Unexpected public fixture table'),
            };
        }

        public function insert($table, $w, $values)
        {
            $id = $table.'-'.(count(Fixture::$rows[$table] ?? []) + 1);
            Fixture::$rows[$table][$id] = $values;

            return $id;
        }
    }
    final class Profiles
    {
        public function configuration($p)
        {
            return ['goal' => 'Public original goal', 'models' => [], 'web_search' => false, 'tools' => [], 'knowledge' => false];
        }

        public function packages(...$a)
        {
            return [];
        }

        public function instructions(...$a)
        {
            return 'Original public instructions — café';
        }
    }
    final class Credentials
    {
        public function model($w, $model, $provider, $managed = false)
        {
            return ['id' => $model, 'max_output_tokens' => 256, 'context_tokens' => 100000, 'web_search' => false, 'tools' => false];
        }

        public function metadata(...$a)
        {
            return ['token_limit' => 1000000, 'budget_used' => 0, 'budget_reserved' => 0, 'configuration_version' => 1];
        }

        public function reserve(...$a)
        {
            Fixture::$order[] = 'reserve';
        }
    }
    final class Knowledge
    {
        public function conversation(...$a) {}

        public function attachments(...$a)
        {
            return new Collection;
        }

        public function analysis(...$a)
        {
            return ['evidence' => [], 'coverage' => []];
        }

        public function providerContext(...$a)
        {
            return '';
        }

        public function authorizeEvidence(...$a) {}
    }
    final class ScopedDrafts
    {
        public const KEY_PREFIX = 'scoped-';

        public function runs($w)
        {
            return new Query('scoped');
        }
    }
    final class ProviderCatalog
    {
        public const PROVIDERS = ['openai'];

        public static function reviewed($provider)
        {
            return [];
        }

        public static function validate($p) {}
    }
    final class Reasoning
    {
        public static function resolve(...$a)
        {
            return ['selection' => 'default'];
        }

        public static function assertOutput(...$a) {}
    }
    final class OutputLimits
    {
        public static function effective(...$a)
        {
            return 256;
        }
    }
    final class ChatSkillRuntime
    {
        public function resolve(...$a)
        {
            return Fixture::$authoring ? ['mode' => 'author', 'instructions' => 'Original public authoring guidance'] : null;
        }

        public function freeze($v)
        {
            return $v;
        }
    }
    final class SkillContext
    {
        public function resolve(...$a)
        {
            return ['manifest' => null, 'factual' => ''];
        }
    }
    final class WorkspaceContext
    {
        public function select(...$a)
        {
            return ['manifest' => null, 'instructions' => "Original workspace\n", 'factual' => ''];
        }
    }
    final class ProjectContext
    {
        public function select(...$a)
        {
            return ['manifest' => null, 'factual' => ''];
        }
    }
    final class Memories
    {
        public function select(...$a)
        {
            return ['manifest' => ['factual_bytes' => 0], 'factual' => ''];
        }
    }
    final class ConfigurationHistory
    {
        public function apply($w, $p, $c, $profile, $instructions)
        {
            return ['instructions' => $instructions, 'prior_profiles' => []];
        }
    }
    final class DocumentIntent
    {
        public static function resolve($input, $format)
        {
            return $format === 'document' ? ['title' => 'Original document request'] : null;
        }
    }
    final class ConversationContinuity
    {
        public function select(...$a)
        {
            return ['manifest' => null, 'factual' => '', 'messages' => []];
        }
    }
    final class ContextEngine
    {
        public function messages($history, $facts, $input)
        {
            return ['manifest' => null, 'messages' => [['role' => 'user', 'content' => $input]]];
        }
    }
    // Explicit NO-CORE unit interface: no protected code, instruction or commercial right is substituted.
    final class CoreRuntime
    {
        public function assertCanExecute(...$a) {}

        public function metadata(...$a)
        {
            return null;
        }

        public function instructions($w, $p, $none, $instructions)
        {
            if ($none !== null) {
                throw new \RuntimeException('Private Core forbidden in fixture');
            }

            return $instructions;
        }

        public function assemblyMetrics(...$a)
        {
            return ['core_occurrences' => 0];
        }
    }
    final class EvidenceIntegrity
    {
        public function manifest(...$a)
        {
            return ['version' => 4, 'sources' => []];
        }

        public function apply($text, $manifest)
        {
            return $text;
        }
    }
    final class ContextBudgetSpy
    {
        public function measure($request, ...$args)
        {
            Fixture::$captured[] = $request;
            Fixture::$order[] = 'measure';

            return (new ContextBudget)->measure($request, ...$args);
        }

        public function assertFits(...$args)
        {
            return (new ContextBudget)->assertFits(...$args);
        }
    }
    final class NativeSearchLimit
    {
        public static function freeze(...$a)
        {
            return 0;
        }
    }
    final class InputAdmission
    {
        public static function eligible(...$a)
        {
            return false;
        }
    }
    final class Reservations
    {
        public const COUNTED = 'fixture-counted';

        public static function plan(...$a)
        {
            return ['policy' => self::COUNTED, 'per_attempt_units' => 0, 'basis' => 'synthetic-unit-only'];
        }

        public static function assertAvailable(...$a) {}
    }
    final class ExecutionManifest
    {
        public function compile($core, $instructions, $effective, ...$a)
        {
            return ['effective_sha256' => hash('sha256', $effective)];
        }
    }
    final class DocumentGovernance
    {
        public function contract(...$a)
        {
            return null;
        }
    }
    final class EvaluationWindow
    {
        public static function freeze(...$a)
        {
            return ['fixture_only' => true];
        }

        public static function usesQueue(...$a)
        {
            return false;
        }
    }
    final class Cancellation
    {
        public function apply(...$a) {}
    }
    final class Operator
    {
        public static function authorize() {}
    }
    final class CoreAutoAccess
    {
        public function load(...$a)
        {
            return ['grant_sha256' => 'synthetic-public-interface', 'policy_sha256' => 'synthetic-policy', 'core_binding_id' => 'no-private-Core-or-license', 'policy' => ['version' => 1, 'allowed_models' => [['provider' => 'openai', 'model' => 'fixture-model', 'priority' => 1, 'quality_priority' => 1]]]];
        }
    }
}

namespace {
    use App\Platform\AI\ContextBudget;
    use App\Platform\AI\ContextBudgetSpy;
    use App\Platform\AI\Fixture;
    use App\Platform\AI\Gateway;
    use Symfony\Component\HttpKernel\Exception\HttpException;

    function app($name = null)
    {
        if ($name === null) {
            return new class
            {
                public function bound($name)
                {
                    return false;
                }
            };
        }
        if ($name === ContextBudget::class) {
            return new ContextBudgetSpy;
        }
        if ($name === Gateway::class) {
            return Fixture::$gateway;
        }

        return new $name;
    }
    function abort_unless($value, $status, $message = '')
    {
        if (! $value) {
            throw new HttpException($status, $message);
        }
    }
    function abort_if($value, $status, $message = '')
    {
        abort_unless(! $value, $status, $message);
    }
    function abort($status, $message = '')
    {
        abort_unless(false, $status, $message);
    }
}
