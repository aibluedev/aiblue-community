<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_dispatch_claims', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('tenant_id');
            $t->uuid('workspace_id');
            $t->uuid('run_id');
            $t->uuid('attempt_id'); // Count IDs belong to this journal, never generation ai_attempts.
            $t->string('purpose', 16);
            $t->unsignedInteger('step');
            $t->string('snapshot_sha256', 64);
            $t->string('state', 24);
            $t->jsonb('evidence')->nullable();
            $t->timestamps();
            $t->unique(['run_id', 'purpose', 'step']);
            $t->unique(['attempt_id', 'purpose']);
            $t->foreign(['tenant_id', 'workspace_id', 'run_id'])->references(['tenant_id', 'workspace_id', 'id'])->on('ai_runs');
        });
        DB::statement('ALTER TABLE ai_dispatch_claims ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE ai_dispatch_claims FORCE ROW LEVEL SECURITY');
        $condition = "tenant_id::text = current_setting('platform.tenant_id', true) AND EXISTS (SELECT 1 FROM workspace_memberships m WHERE m.tenant_id = ai_dispatch_claims.tenant_id AND m.workspace_id = ai_dispatch_claims.workspace_id AND m.user_id::text = current_setting('platform.user_id', true))";
        DB::statement("CREATE POLICY scoped_access ON ai_dispatch_claims USING ({$condition}) WITH CHECK ({$condition})");
        DB::statement("ALTER TABLE ai_dispatch_claims ADD CONSTRAINT dispatch_purpose CHECK (purpose IN ('count', 'generation'))");
        DB::statement("ALTER TABLE ai_dispatch_claims ADD CONSTRAINT dispatch_state CHECK ((state = 'prepared' AND evidence IS NULL) OR (state = 'claimed' AND evidence IS NOT NULL))");
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION ai_dispatch_claim_immutable() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'immutable_dispatch_claim'; END IF;
IF ROW(NEW.id,NEW.tenant_id,NEW.workspace_id,NEW.run_id,NEW.attempt_id,NEW.purpose,NEW.step,NEW.snapshot_sha256,NEW.created_at)
IS DISTINCT FROM ROW(OLD.id,OLD.tenant_id,OLD.workspace_id,OLD.run_id,OLD.attempt_id,OLD.purpose,OLD.step,OLD.snapshot_sha256,OLD.created_at)
OR OLD.state <> 'prepared' OR NEW.state <> 'claimed' OR OLD.evidence IS NOT NULL OR NEW.evidence IS NULL
THEN RAISE EXCEPTION 'immutable_dispatch_claim'; END IF;
RETURN NEW;
END $$
SQL);
        DB::statement('CREATE TRIGGER immutable_dispatch_claim BEFORE UPDATE OR DELETE ON ai_dispatch_claims FOR EACH ROW EXECUTE FUNCTION ai_dispatch_claim_immutable()');
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_dispatch_claims');
        DB::statement('DROP FUNCTION IF EXISTS ai_dispatch_claim_immutable()');
    }
};
