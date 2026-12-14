<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_core_entitlements', function (Blueprint $table) {
            $table->timestamp('expires_at')->nullable()->change();
            $table->foreignId('registered_by')->nullable()->constrained('users');
        });
        DB::statement("ALTER TABLE ai_core_entitlements ADD CONSTRAINT core_right_validity_required CHECK (kind = 'owner_internal_evaluation' OR expires_at IS NOT NULL)");
        Schema::create('ai_core_right_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('workspace_id');
            $table->uuid('entitlement_id');
            $table->foreignId('actor_id')->constrained('users');
            $table->string('action', 60);
            $table->uuid('object_id');
            $table->timestamps();
            $table->foreign(['tenant_id', 'workspace_id'])->references(['tenant_id', 'id'])->on('workspaces');
            $table->foreign(['tenant_id', 'entitlement_id'])->references(['tenant_id', 'id'])->on('ai_core_entitlements');
            $table->unique(['tenant_id', 'workspace_id', 'entitlement_id', 'action', 'object_id'], 'core_right_event_once');
        });
        DB::statement('ALTER TABLE ai_core_right_events ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE ai_core_right_events FORCE ROW LEVEL SECURITY');
        DB::statement("CREATE POLICY scoped_access ON ai_core_right_events USING (tenant_id::text=current_setting('platform.tenant_id',true) AND EXISTS (SELECT 1 FROM workspace_memberships m WHERE m.tenant_id=ai_core_right_events.tenant_id AND m.workspace_id=ai_core_right_events.workspace_id AND m.user_id::text=current_setting('platform.user_id',true))) WITH CHECK (tenant_id::text=current_setting('platform.tenant_id',true) AND EXISTS (SELECT 1 FROM workspace_memberships m WHERE m.tenant_id=ai_core_right_events.tenant_id AND m.workspace_id=ai_core_right_events.workspace_id AND m.user_id::text=current_setting('platform.user_id',true)))");
        DB::statement('CREATE TRIGGER immutable_core_right_event BEFORE UPDATE OR DELETE ON ai_core_right_events FOR EACH ROW EXECUTE FUNCTION ai_immutable()');
        // No rights or bindings are created, converted or backfilled.
    }

    public function down(): void
    {
        // Removing an active owner right/expiry policy requires forward review, never silent conversion.
        if (app()->isProduction()) {
            throw new RuntimeException('Owner evaluation rights are retained; use a reviewed forward migration.');
        }
        Schema::dropIfExists('ai_core_right_events');
        DB::statement('ALTER TABLE ai_core_entitlements DROP CONSTRAINT core_right_validity_required');
        Schema::table('ai_core_entitlements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('registered_by');
        });
        // Nullable expiry is retained rather than rewriting an existing owner right.
    }
};
