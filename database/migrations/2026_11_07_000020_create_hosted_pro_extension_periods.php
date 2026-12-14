<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hosted_pro_extension_periods', function (Blueprint $table) {
            $table->foreignUuid('tenant_id')->constrained('tenants');
            $table->string('installation_id', 200);
            $table->unsignedBigInteger('starts_at');
            $table->unsignedBigInteger('ends_at');
            $table->string('slot_one', 100)->nullable();
            $table->string('slot_two', 100)->nullable();
            $table->string('next_one', 100)->nullable();
            $table->string('next_two', 100)->nullable();
            $table->foreignId('updated_by')->constrained('users');
            $table->timestampsTz();
            $table->primary(['tenant_id', 'installation_id', 'starts_at']);
        });

        DB::unprepared(<<<'SQL'
ALTER TABLE hosted_pro_extension_periods
 ADD CONSTRAINT hosted_pro_period_bounds CHECK (starts_at > 0 AND ends_at > starts_at),
 ADD CONSTRAINT hosted_pro_distinct_slots CHECK (
    slot_one IS DISTINCT FROM slot_two OR slot_one IS NULL
 ),
 ADD CONSTRAINT hosted_pro_valid_replacements CHECK (
    (next_one IS NULL OR (slot_one IS NOT NULL AND next_one IS DISTINCT FROM slot_one AND next_one IS DISTINCT FROM slot_two))
    AND (next_two IS NULL OR (slot_two IS NOT NULL AND next_two IS DISTINCT FROM slot_one AND next_two IS DISTINCT FROM slot_two))
    AND (next_one IS DISTINCT FROM next_two OR next_one IS NULL)
 );
ALTER TABLE hosted_pro_extension_periods ENABLE ROW LEVEL SECURITY;
ALTER TABLE hosted_pro_extension_periods FORCE ROW LEVEL SECURITY;
CREATE POLICY hosted_pro_read ON hosted_pro_extension_periods FOR SELECT USING (
    tenant_id::text = current_setting('platform.tenant_id', true)
    AND EXISTS (SELECT 1 FROM tenant_memberships m
        WHERE m.tenant_id = hosted_pro_extension_periods.tenant_id
        AND m.user_id::text = current_setting('platform.user_id', true))
);
CREATE POLICY hosted_pro_insert ON hosted_pro_extension_periods FOR INSERT WITH CHECK (
    tenant_id::text = current_setting('platform.tenant_id', true)
    AND updated_by::text = current_setting('platform.user_id', true)
    AND EXISTS (SELECT 1 FROM tenant_memberships m
        WHERE m.tenant_id = hosted_pro_extension_periods.tenant_id
        AND m.user_id = hosted_pro_extension_periods.updated_by AND m.role = 'admin')
);
CREATE POLICY hosted_pro_update ON hosted_pro_extension_periods FOR UPDATE USING (
    tenant_id::text = current_setting('platform.tenant_id', true)
    AND EXISTS (SELECT 1 FROM tenant_memberships m
        WHERE m.tenant_id = hosted_pro_extension_periods.tenant_id
        AND m.user_id::text = current_setting('platform.user_id', true) AND m.role = 'admin')
) WITH CHECK (
    tenant_id::text = current_setting('platform.tenant_id', true)
    AND updated_by::text = current_setting('platform.user_id', true)
    AND EXISTS (SELECT 1 FROM tenant_memberships m
        WHERE m.tenant_id = hosted_pro_extension_periods.tenant_id
        AND m.user_id = hosted_pro_extension_periods.updated_by AND m.role = 'admin')
);
SQL);
    }

    public function down(): void
    {
        if (! app()->environment('testing') || config('database.connections.migrator.database') !== 'aiblue_platform_test') {
            throw new RuntimeException('Hosted selection history requires forward repair.');
        }
        Schema::dropIfExists('hosted_pro_extension_periods');
    }
};
