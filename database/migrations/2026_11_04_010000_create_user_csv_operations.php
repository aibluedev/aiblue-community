<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_csv_operations', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('tenant_id')->nullable();
            $t->uuid('workspace_id')->nullable();
            $t->foreignId('actor_id')->constrained('users');
            $t->string('kind', 12);
            $t->string('state', 24);
            $t->char('request_hash', 64);
            $t->integer('actor_version');
            $t->timestampTz('authorized_until')->nullable();
            $t->timestampTz('expires_at');
            $t->text('private_content')->nullable();
            $t->timestamps();
            $t->foreign(['tenant_id', 'workspace_id'])->references(['tenant_id', 'id'])->on('workspaces');
            $t->index(['actor_id', 'request_hash']);
        });
        Schema::create('user_csv_rows', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('operation_id')->constrained('user_csv_operations');
            $t->integer('number');
            $t->string('state', 32);
            $t->string('error', 64)->nullable();
            $t->text('private_content')->nullable();
            $t->uuid('invitation_id')->nullable();
            $t->timestampTz('claimed_at')->nullable();
            $t->timestamps();
            $t->unique(['operation_id', 'number']);
        });
        DB::statement("ALTER TABLE user_csv_operations ADD CONSTRAINT user_csv_scope CHECK ((tenant_id IS NULL AND workspace_id IS NULL AND kind='export') OR (tenant_id IS NOT NULL AND workspace_id IS NOT NULL))");
        foreach (['user_csv_operations', 'user_csv_rows'] as $table) {
            DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
        }
        DB::statement("CREATE POLICY user_csv_access ON user_csv_operations USING (actor_id::text=current_setting('platform.csv_actor',true) AND ((tenant_id IS NULL AND current_setting('platform.csv_installation',true)='1') OR (tenant_id::text=current_setting('platform.tenant_id',true) AND workspace_id::text=current_setting('platform.csv_workspace',true))))");
        DB::statement('CREATE POLICY user_csv_access ON user_csv_rows USING (EXISTS (SELECT 1 FROM user_csv_operations o WHERE o.id=operation_id))');
        // Narrow maintenance capability: no reads or arbitrary writes, only expired PII.
        DB::unprepared('CREATE OR REPLACE FUNCTION public.purge_expired_user_csv() RETURNS integer LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,public AS $$ DECLARE affected integer; BEGIN UPDATE public.user_csv_rows r SET private_content=NULL FROM public.user_csv_operations o WHERE r.operation_id=o.id AND o.expires_at <= CURRENT_TIMESTAMP AND r.private_content IS NOT NULL; GET DIAGNOSTICS affected = ROW_COUNT; UPDATE public.user_csv_operations SET private_content=NULL WHERE expires_at <= CURRENT_TIMESTAMP AND private_content IS NOT NULL; RETURN affected; END $$');
    }

    public function down(): void
    {
        DB::statement('DROP FUNCTION IF EXISTS public.purge_expired_user_csv()');
        Schema::dropIfExists('user_csv_rows');
        Schema::dropIfExists('user_csv_operations');
    }
};
