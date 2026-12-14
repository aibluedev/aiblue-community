<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_core_entitlements', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('tenant_id');
            $t->unique(['tenant_id', 'id']);
            $t->foreign('tenant_id')->references('id')->on('tenants');
            $t->string('kind');
            $t->string('installation_id');
            $t->string('proof_digest', 64)->nullable();
            $t->unique(['tenant_id', 'proof_digest']);
            $t->text('scope');
            $t->timestamp('expires_at');
            $t->timestamp('revoked_at')->nullable();
            $t->timestamps();
        });
        Schema::create('ai_core_workspace_policies', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('tenant_id');
            $t->uuid('workspace_id');
            $t->uuid('entitlement_id');
            $t->unique(['tenant_id', 'workspace_id', 'id']);
            $t->integer('version');
            $t->boolean('enabled');
            $t->timestamps();
            $t->foreign(['tenant_id', 'entitlement_id'])->references(['tenant_id', 'id'])->on('ai_core_entitlements');
            $t->foreign(['tenant_id', 'workspace_id'])->references(['tenant_id', 'id'])->on('workspaces');
            $t->unique(['tenant_id', 'workspace_id', 'version']);
        });
        foreach (['ai_core_entitlements', 'ai_core_workspace_policies'] as $table) {
            DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
            $condition = "tenant_id::text=current_setting('platform.tenant_id',true) AND EXISTS (SELECT 1 FROM tenant_memberships m WHERE m.tenant_id={$table}.tenant_id AND m.user_id::text=current_setting('platform.user_id',true))";
            if ($table === 'ai_core_workspace_policies') {
                $condition .= " AND EXISTS (SELECT 1 FROM workspace_memberships w WHERE w.tenant_id={$table}.tenant_id AND w.workspace_id={$table}.workspace_id AND w.user_id::text=current_setting('platform.user_id',true))";
            }
            DB::statement("CREATE POLICY scoped_access ON {$table} USING ({$condition}) WITH CHECK ({$condition})");
            if ($table === 'ai_core_entitlements') {
                DB::statement("CREATE TRIGGER immutable_rights BEFORE UPDATE ON {$table} FOR EACH ROW EXECUTE FUNCTION ai_core_binding_immutable()");
            } else {
                DB::statement("CREATE TRIGGER immutable_policy BEFORE UPDATE ON {$table} FOR EACH ROW EXECUTE FUNCTION ai_immutable()");
            }
            DB::statement("CREATE TRIGGER retain_rights BEFORE DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION ai_immutable()");
        }
        Schema::table('ai_core_bindings', function (Blueprint $t) {
            $t->uuid('entitlement_id')->nullable();
            $t->uuid('workspace_policy_id')->nullable();
            $t->foreign(['tenant_id', 'entitlement_id'])->references(['tenant_id', 'id'])->on('ai_core_entitlements');
            $t->foreign(['tenant_id', 'workspace_id', 'workspace_policy_id'])->references(['tenant_id', 'workspace_id', 'id'])->on('ai_core_workspace_policies');
        });
        // Deliberately no backfill: legacy project consent is not a production license.
    }

    public function down(): void
    {
        // Production policy: retain this additive schema; use forward repair, never down-migrate used rights.
        Schema::table('ai_core_bindings', function (Blueprint $t) {
            $t->dropForeign(['tenant_id', 'entitlement_id']);
            $t->dropForeign(['tenant_id', 'workspace_id', 'workspace_policy_id']);
            $t->dropColumn(['entitlement_id', 'workspace_policy_id']);
        });
        Schema::dropIfExists('ai_core_workspace_policies');
        Schema::dropIfExists('ai_core_entitlements');
    }
};
