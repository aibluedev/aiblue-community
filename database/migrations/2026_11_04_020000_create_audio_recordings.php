<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audio_recordings', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('tenant_id');
            $t->uuid('workspace_id');
            $t->uuid('project_id');
            $t->foreignId('principal_id')->constrained('users');
            $t->string('mutation_key', 80);
            $t->char('request_hash', 64);
            $t->bigInteger('bytes');
            $t->bigInteger('prepared_bytes')->default(0);
            $t->text('private_source');
            $t->text('private_prepared')->nullable();
            $t->string('language', 12)->default('auto');
            $t->string('state', 24)->default('queued');
            $t->string('error_code', 80)->nullable();
            $t->uuid('document_id')->nullable();
            $t->timestampTz('expires_at');
            $t->timestampTz('lease_until')->nullable();
            $t->timestampTz('purged_at')->nullable();
            $t->timestamps();
            $t->unique(['tenant_id', 'workspace_id', 'id']);
            $t->unique(['project_id', 'principal_id', 'mutation_key']);
            $t->foreign(['tenant_id', 'workspace_id', 'project_id'])->references(['tenant_id', 'workspace_id', 'id'])->on('ai_projects');
        });
        Schema::create('audio_recording_segments', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('tenant_id');
            $t->uuid('workspace_id');
            $t->uuid('project_id');
            $t->uuid('recording_id');
            $t->integer('ordinal');
            $t->text('private_prepared');
            $t->uuid('operation_id')->nullable();
            $t->timestampTz('dispatch_claimed_at')->nullable();
            $t->timestamps();
            $t->unique(['recording_id', 'ordinal']);
            $t->foreign(['tenant_id', 'workspace_id', 'recording_id'])->references(['tenant_id', 'workspace_id', 'id'])->on('audio_recordings');
            $t->foreign(['tenant_id', 'workspace_id', 'operation_id'])->references(['tenant_id', 'workspace_id', 'id'])->on('ai_processing_operations');
        });
        DB::statement('ALTER TABLE audio_recording_segments ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE audio_recording_segments FORCE ROW LEVEL SECURITY');
        DB::statement('CREATE POLICY audio_segment_access ON audio_recording_segments USING (EXISTS (SELECT 1 FROM audio_recordings r WHERE r.id=recording_id))');
        DB::statement('ALTER TABLE audio_recordings ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE audio_recordings FORCE ROW LEVEL SECURITY');
        DB::statement("CREATE POLICY audio_recording_access ON audio_recordings USING (tenant_id::text=current_setting('platform.tenant_id',true) AND principal_id::text=current_setting('platform.user_id',true) AND EXISTS(SELECT 1 FROM workspace_memberships m WHERE m.workspace_id=audio_recordings.workspace_id AND m.tenant_id=audio_recordings.tenant_id AND m.user_id=audio_recordings.principal_id AND m.access_status='active'))");
        // Expired-content cleanup only, under a live authorized tenant/workspace admin.
        // No HTTP reader enables this transaction-local maintenance capability.
        DB::statement("CREATE POLICY audio_expiry_maintenance ON audio_recordings USING (expires_at <= CURRENT_TIMESTAMP AND tenant_id::text=current_setting('platform.tenant_id',true) AND current_setting('platform.audio_expiry_maintenance',true)='1' AND EXISTS(SELECT 1 FROM tenant_memberships t JOIN workspace_memberships w ON w.tenant_id=t.tenant_id AND w.user_id=t.user_id WHERE t.tenant_id=audio_recordings.tenant_id AND t.role='admin' AND w.workspace_id=audio_recordings.workspace_id AND w.access_status='active' AND t.user_id::text=current_setting('platform.user_id',true)))");
        DB::unprepared("CREATE OR REPLACE FUNCTION audio_recording_source_immutable() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN IF (NEW.tenant_id,NEW.workspace_id,NEW.project_id,NEW.principal_id,NEW.private_source,NEW.bytes,NEW.request_hash,NEW.mutation_key,NEW.language) IS DISTINCT FROM (OLD.tenant_id,OLD.workspace_id,OLD.project_id,OLD.principal_id,OLD.private_source,OLD.bytes,OLD.request_hash,OLD.mutation_key,OLD.language) THEN RAISE EXCEPTION 'immutable_audio_source'; END IF; RETURN NEW; END \$\$");
        DB::statement('CREATE TRIGGER audio_source_immutable BEFORE UPDATE ON audio_recordings FOR EACH ROW EXECUTE FUNCTION audio_recording_source_immutable()');
    }

    public function down(): void
    {
        Schema::dropIfExists('audio_recording_segments');
        Schema::dropIfExists('audio_recordings');
        DB::statement('DROP FUNCTION IF EXISTS audio_recording_source_immutable()');
    }
};
