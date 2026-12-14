<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('privacy_settings', function (Blueprint $t) {
            $t->integer('id')->primary();
            $t->uuid('version');
            $t->boolean('banner_enabled')->default(true);
            $t->text('purposes')->default('[]');
            $t->char('inventory_sha256', 64)->default(hash('sha256', '[]'));
            $t->boolean('require_terms')->default(false);
            $t->boolean('reaccept_existing')->default(false);
            $t->timestampTz('terms_required_since')->nullable();
            $t->unsignedBigInteger('terms_required_after_user_id')->nullable();
            $t->unsignedInteger('retention_days')->default(180);
            $t->foreignId('updated_by')->nullable()->constrained('users');
            $t->timestamps();
        });
        Schema::create('legal_documents', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('kind', 24);
            $t->string('locale', 20);
            $t->uuid('draft_id')->nullable();
            $t->uuid('version');
            $t->timestamps();
            $t->unique(['kind', 'locale']);
        });
        Schema::create('legal_document_versions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('document_id');
            $t->foreign('document_id')->references('id')->on('legal_documents');
            $t->unsignedBigInteger('number');
            $t->string('action', 20);
            $t->string('title', 160);
            $t->text('content');
            $t->char('sha256', 64);
            $t->text('change_summary');
            $t->uuid('source_revision')->nullable();
            $t->uuid('restored_from')->nullable();
            $t->timestampTz('effective_at');
            $t->foreignId('author_id')->constrained('users');
            $t->foreignId('publisher_id')->nullable()->constrained('users');
            $t->timestampTz('created_at');
            $t->timestampTz('published_at')->nullable();
            $t->unique(['document_id', 'number']);
        });
        Schema::create('privacy_config_versions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->text('configuration');
            $t->foreignId('created_by')->nullable()->constrained('users');
            $t->timestampTz('created_at');
        });
        Schema::create('privacy_choices', function (Blueprint $t) {
            $t->bigIncrements('sequence');
            $t->uuid('id')->unique();
            $t->char('visitor_hash', 64)->index();
            $t->uuid('configuration_version');
            $t->text('choices');
            $t->string('locale', 20);
            $t->string('action', 16);
            $t->uuid('previous_id')->nullable();
            $t->timestampTz('expires_at')->index();
            $t->timestampTz('created_at');
        });
        Schema::create('legal_acceptances', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignId('user_id')->constrained('users');
            $t->uuid('revision_id');
            $t->foreign('revision_id')->references('id')->on('legal_document_versions');
            $t->string('locale', 20);
            $t->char('content_sha256', 64);
            $t->timestampTz('created_at');
            $t->unique(['user_id', 'revision_id']);
        });
        DB::unprepared("CREATE OR REPLACE FUNCTION privacy_choice_retention_guard() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN IF TG_OP='UPDATE' OR OLD.expires_at > CURRENT_TIMESTAMP THEN RAISE EXCEPTION 'immutable_privacy_choice'; END IF; RETURN OLD; END \$\$");
        DB::statement('CREATE TRIGGER privacy_choice_retention BEFORE UPDATE OR DELETE ON privacy_choices FOR EACH ROW EXECUTE FUNCTION privacy_choice_retention_guard()');
        foreach (['legal_document_versions', 'privacy_config_versions', 'legal_acceptances'] as $table) {
            DB::statement("CREATE TRIGGER immutable_{$table} BEFORE UPDATE OR DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION ai_immutable()");
        }
        $id = (string) Str::uuid();
        $now = now();
        DB::table('privacy_settings')->insert(['id' => 1, 'version' => $id, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('privacy_config_versions')->insert(['id' => $id, 'configuration' => json_encode(['banner_enabled' => true, 'purposes' => [], 'require_terms' => false, 'reaccept_existing' => false, 'retention_days' => 180], JSON_THROW_ON_ERROR), 'created_at' => $now]);
    }

    public function down(): void
    {
        foreach (['legal_acceptances', 'privacy_choices', 'privacy_config_versions', 'legal_document_versions', 'legal_documents', 'privacy_settings'] as $table) {
            Schema::dropIfExists($table);
        }
        DB::statement('DROP FUNCTION IF EXISTS privacy_choice_retention_guard()');
    }
};
