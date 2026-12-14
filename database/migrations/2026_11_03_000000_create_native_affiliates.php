<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var list<string> */
    private array $tables = ['affiliate_programs', 'affiliate_rules', 'affiliates', 'affiliate_links', 'affiliate_visits', 'affiliate_signups', 'affiliate_conversions', 'affiliate_payment_events', 'affiliate_commissions', 'affiliate_events'];

    private function scoped(string $name, Closure $columns): void
    {
        Schema::create($name, function (Blueprint $t) use ($name, $columns) {
            $t->uuid('id')->primary();
            $t->string('scope_key', 60);
            $t->uuid('tenant_id')->nullable();
            $t->uuid('workspace_id')->nullable();
            $t->timestamps();
            $t->unique(['scope_key', 'id']);
            $t->foreign(['tenant_id', 'workspace_id'])->references(['tenant_id', 'id'])->on('workspaces');
            if ($name !== 'affiliate_programs') {
                $t->uuid('program_id');
                $t->foreign(['scope_key', 'program_id'])->references(['scope_key', 'id'])->on('affiliate_programs');
            }
            $columns($t);
        });
        DB::statement("ALTER TABLE {$name} ADD CONSTRAINT {$name}_scope CHECK ((tenant_id IS NULL AND workspace_id IS NULL AND scope_key='installation') OR (tenant_id IS NOT NULL AND workspace_id IS NOT NULL AND scope_key='workspace:' || workspace_id::text))");
    }

    public function up(): void
    {
        $this->scoped('affiliate_programs', function (Blueprint $t) {
            $t->string('name', 120);
            $t->string('status', 16)->default('draft');
            $t->string('payment_account', 120)->nullable();
            $t->uuid('current_rule_id')->nullable();
            $t->integer('version')->default(1);
        });
        $this->scoped('affiliate_rules', function (Blueprint $t) {
            $t->text('configuration');
            $t->string('digest', 64);
            $t->timestampTz('effective_from');
            $t->timestampTz('effective_until')->nullable();
            $t->unique(['program_id', 'id']);
        });
        $this->scoped('affiliates', function (Blueprint $t) {
            $t->string('name', 120);
            $t->foreignId('user_id')->nullable()->constrained('users');
            $t->string('status', 16)->default('active');
            $t->integer('version')->default(1);
            $t->unique(['program_id', 'id']);
        });
        $this->scoped('affiliate_links', function (Blueprint $t) {
            $t->uuid('affiliate_id');
            $t->string('token_hash', 64)->unique();
            $t->text('token_ciphertext');
            $t->string('status', 16)->default('active');
            $t->integer('version')->default(1);
            $t->foreign(['program_id', 'affiliate_id'])->references(['program_id', 'id'])->on('affiliates');
            $t->unique(['program_id', 'affiliate_id', 'id']);
        });
        $this->scoped('affiliate_visits', function (Blueprint $t) {
            $t->uuid('affiliate_id');
            $t->uuid('link_id');
            $t->string('visit_hash', 64)->unique();
            $t->uuid('rule_id');
            $t->text('rule_snapshot');
            $t->timestampTz('expires_at');
            $t->foreign(['program_id', 'affiliate_id', 'link_id'])->references(['program_id', 'affiliate_id', 'id'])->on('affiliate_links');
            $t->foreign(['program_id', 'rule_id'])->references(['program_id', 'id'])->on('affiliate_rules');
            $t->unique(['program_id', 'affiliate_id', 'id']);
        });
        $this->scoped('affiliate_signups', function (Blueprint $t) {
            $t->uuid('affiliate_id');
            $t->uuid('visit_id')->unique();
            $t->string('visit_hash', 64);
            $t->foreignId('customer_user_id')->constrained('users');
            $t->text('rule_snapshot');
            $t->timestampTz('expires_at');
            $t->foreign(['program_id', 'affiliate_id', 'visit_id'])->references(['program_id', 'affiliate_id', 'id'])->on('affiliate_visits');
            $t->unique(['program_id', 'customer_user_id']);
            $t->unique(['program_id', 'affiliate_id', 'id']);
        });
        $this->scoped('affiliate_conversions', function (Blueprint $t) {
            $t->uuid('affiliate_id');
            $t->uuid('signup_id');
            $t->string('provider', 60);
            $t->string('payment_account', 120);
            $t->string('purchase_id', 120);
            $t->string('customer_reference', 120);
            $t->string('product', 120);
            $t->string('currency', 3);
            $t->string('amount_minor', 31);
            $t->string('basis_minor', 31);
            $t->string('refunded_minor', 31)->default('0');
            $t->string('refunded_basis_minor', 31)->default('0');
            $t->boolean('commission_eligible');
            $t->string('subscription_reference', 120)->nullable();
            $t->string('period_reference', 120)->nullable();
            $t->string('classification', 16);
            $t->text('rule_snapshot');
            $t->foreign(['program_id', 'affiliate_id', 'signup_id'])->references(['program_id', 'affiliate_id', 'id'])->on('affiliate_signups');
            $t->unique(['program_id', 'provider', 'payment_account', 'purchase_id', 'classification'], 'affiliate_purchase_once');
            $t->unique(['program_id', 'affiliate_id', 'id']);
        });
        $this->scoped('affiliate_payment_events', function (Blueprint $t) {
            $t->uuid('affiliate_id');
            $t->uuid('conversion_id');
            $t->string('provider', 60);
            $t->string('payment_account', 120);
            $t->string('external_id', 120);
            $t->string('type', 24);
            $t->string('request_hash', 64);
            $t->string('authority', 120);
            $t->string('classification', 16);
            $t->foreign(['program_id', 'affiliate_id', 'conversion_id'])->references(['program_id', 'affiliate_id', 'id'])->on('affiliate_conversions');
            $t->unique(['program_id', 'provider', 'payment_account', 'external_id', 'classification'], 'affiliate_payment_event_once');
        });
        $this->scoped('affiliate_commissions', function (Blueprint $t) {
            $t->uuid('affiliate_id');
            $t->uuid('conversion_id');
            $t->uuid('cause_id')->unique();
            $t->uuid('original_commission_id')->nullable();
            $t->string('amount_minor', 31);
            $t->string('currency', 3);
            $t->string('classification', 16);
            $t->string('status', 16)->default('pending');
            $t->integer('version')->default(1);
            $t->foreign(['program_id', 'affiliate_id', 'conversion_id'])->references(['program_id', 'affiliate_id', 'id'])->on('affiliate_conversions');
            $t->unique(['program_id', 'id']);
            $t->foreign(['program_id', 'original_commission_id'])->references(['program_id', 'id'])->on('affiliate_commissions');
        });
        $this->scoped('affiliate_events', function (Blueprint $t) {
            $t->uuid('affiliate_id')->nullable();
            $t->foreignId('actor_id')->nullable()->constrained('users');
            $t->string('type', 60);
            $t->text('metadata');
            $t->string('mutation_key', 80)->nullable();
            $t->unique(['scope_key', 'mutation_key']);
        });
        // Anonymous routing index contains no customer identity, credentials or financial outcome.
        // Reads are exclusively by a validated opaque token hash; private records retain RLS.
        Schema::create('affiliate_referral_routes', function (Blueprint $t) {
            $t->string('token_hash', 64)->primary();
            $t->uuid('link_id')->unique();
            $t->foreign('link_id')->references('id')->on('affiliate_links');
            $t->uuid('program_id');
            $t->uuid('affiliate_id');
            $t->string('scope_key', 60);
            $t->uuid('tenant_id')->nullable();
            $t->uuid('workspace_id')->nullable();
            $t->boolean('active')->default(false);
            $t->uuid('rule_id')->nullable();
            $t->text('rule_snapshot')->nullable();
            $t->timestampTz('effective_from')->nullable();
            $t->timestampTz('effective_until')->nullable();
        });
        foreach ($this->tables as $name) {
            DB::statement("ALTER TABLE {$name} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$name} FORCE ROW LEVEL SECURITY");
            $manager = "((tenant_id::text=current_setting('platform.tenant_id',true) AND workspace_id::text=current_setting('platform.affiliate_workspace',true)) OR (tenant_id IS NULL AND current_setting('platform.affiliate_installation',true)='1'))";
            $program = $name === 'affiliate_programs' ? 'id' : 'program_id';
            $self = $name === 'affiliates'
                ? "user_id::text=current_setting('platform.affiliate_self',true)"
                : (in_array($name, ['affiliate_programs', 'affiliate_rules'], true)
                    ? "EXISTS (SELECT 1 FROM affiliates a WHERE a.program_id={$name}.{$program} AND a.user_id::text=current_setting('platform.affiliate_self',true))"
                    : "affiliate_id IN (SELECT a.id FROM affiliates a WHERE a.user_id::text=current_setting('platform.affiliate_self',true))");
            $public = in_array($name, ['affiliate_visits', 'affiliate_signups'], true) ? " OR visit_hash=current_setting('platform.affiliate_visit',true)" : '';
            DB::statement("CREATE POLICY affiliate_read ON {$name} FOR SELECT USING ({$manager} OR {$self}{$public})");
            DB::statement("CREATE POLICY affiliate_write ON {$name} FOR ALL USING ({$manager}) WITH CHECK ({$manager}{$public})");
        }
        foreach (['affiliate_rules', 'affiliate_visits', 'affiliate_signups', 'affiliate_payment_events', 'affiliate_events'] as $name) {
            DB::statement("CREATE TRIGGER immutable_record BEFORE UPDATE OR DELETE ON {$name} FOR EACH ROW EXECUTE FUNCTION ai_immutable()");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('affiliate_referral_routes');
        // Remove cross-table policy dependencies before dropping their referenced tables.
        foreach ($this->tables as $name) {
            if (Schema::hasTable($name)) {
                DB::statement("DROP POLICY IF EXISTS affiliate_read ON {$name}");
                DB::statement("DROP POLICY IF EXISTS affiliate_write ON {$name}");
            }
        }
        foreach (array_reverse($this->tables) as $name) {
            Schema::dropIfExists($name);
        }
    }
};
