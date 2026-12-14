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
        Schema::create('language_preferences', function (Blueprint $t) {
            $t->integer('id')->primary();
            $t->string('default_locale', 20);
            $t->uuid('version');
            $t->foreignId('updated_by')->nullable()->constrained('users');
            $t->timestamps();
        });
        Schema::create('language_packs', function (Blueprint $t) {
            $t->string('locale', 20)->primary();
            $t->string('native_name', 80);
            $t->string('direction', 3);
            $t->string('fallback', 20)->nullable();
            $t->boolean('enabled')->default(false);
            $t->uuid('version');
            $t->uuid('draft_id')->nullable();
            $t->uuid('published_id')->nullable();
            $t->foreignId('updated_by')->constrained('users');
            $t->timestamps();
        });
        Schema::create('language_pack_versions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('locale', 20);
            $t->unsignedBigInteger('number');
            $t->foreign('locale')->references('locale')->on('language_packs');
            $t->text('pack');
            $t->char('sha256', 64);
            $t->string('action', 24);
            $t->uuid('restored_from')->nullable();
            $t->boolean('operator_reviewed')->default(false);
            $t->foreignId('created_by')->constrained('users');
            $t->timestampTz('created_at');
            $t->index(['locale', 'created_at']);
            $t->unique(['locale', 'number']);
        });
        DB::statement('CREATE TRIGGER immutable_language_version BEFORE UPDATE OR DELETE ON language_pack_versions FOR EACH ROW EXECUTE FUNCTION ai_immutable()');
        $raw = file_get_contents(lang_path('catalogs/packs.json'));
        if ($raw === false) {
            throw new RuntimeException('language_catalog_unavailable');
        }
        $base = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        $chosen = config('localization.default_locale', 'pt_BR');
        $locale = ($base[$chosen]['enabled'] ?? false) ? $chosen : 'pt_BR';
        DB::table('language_preferences')->insert(['id' => 1, 'default_locale' => $locale, 'version' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        Schema::dropIfExists('language_pack_versions');
        Schema::dropIfExists('language_packs');
        Schema::dropIfExists('language_preferences');
    }
};
