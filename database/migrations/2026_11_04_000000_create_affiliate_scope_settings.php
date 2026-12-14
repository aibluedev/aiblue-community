<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('affiliate_scope_settings', function (Blueprint $table) {
            $table->string('scope_key', 60)->primary();
            $table->uuid('tenant_id')->nullable();
            $table->uuid('workspace_id')->nullable();
            $table->boolean('enabled')->default(false);
            $table->integer('version')->default(0);
            $table->foreignId('changed_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->foreign(['tenant_id', 'workspace_id'])->references(['tenant_id', 'id'])->on('workspaces');
        });
        DB::statement("ALTER TABLE affiliate_scope_settings ADD CONSTRAINT affiliate_scope_settings_scope CHECK ((tenant_id IS NULL AND workspace_id IS NULL AND scope_key='installation') OR (tenant_id IS NOT NULL AND workspace_id IS NOT NULL AND scope_key='workspace:' || workspace_id::text))");
        DB::statement('ALTER TABLE affiliate_scope_settings ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE affiliate_scope_settings FORCE ROW LEVEL SECURITY');
        DB::statement("CREATE POLICY affiliate_scope_access ON affiliate_scope_settings USING ((tenant_id::text=current_setting('platform.tenant_id',true) AND workspace_id::text=current_setting('platform.affiliate_workspace',true)) OR (tenant_id IS NULL AND current_setting('platform.affiliate_installation',true)='1'))");
        // Routing is a derived projection, not historical attribution or financial data.
        // An unconfigured scope starts disabled until its authorized administrator opts in.
        DB::table('affiliate_referral_routes')->update(['active' => false]);
    }

    public function down(): void
    {
        Schema::dropIfExists('affiliate_scope_settings');
    }
};
