<?php

namespace App\Platform\Participation;

use Illuminate\Database\Query\Builder;

/** One SQL predicate shared by application queries and restrictive PostgreSQL policies. */
final class ProjectQueries
{
    public const WORKSPACE_PRIVATE = ['workspace_records', 'ai_workspace_contexts', 'ai_workspace_context_versions', 'ai_workspace_context_drafts', 'ai_workspace_context_events', 'ai_workspace_context_mutations'];

    public const DIRECT = ['connector_accounts', 'connector_items', 'connector_oauth_states', 'ai_admission_rejections', 'ai_chunks', 'ai_configuration_events', 'ai_conversation_preferences', 'ai_conversation_shares', 'ai_conversations', 'ai_core_bindings', 'ai_embeddings', 'ai_holds', 'ai_instruction_drafts', 'ai_memories', 'ai_memory_preferences', 'ai_processing_operations', 'ai_processing_usage', 'ai_profiles', 'ai_project_context_versions', 'ai_project_contexts', 'ai_project_managers', 'ai_reasoning_preferences', 'ai_retrievals', 'ai_runs', 'ai_source_indexes', 'ai_sources', 'ai_stop_intents', 'ai_usage', 'ai_website_versions', 'ai_websites', 'audio_recording_segments', 'audio_recordings', 'credit_executions', 'document_folders', 'document_revisions', 'document_storage_accounts', 'project_documents'];

    public const INDIRECT = [
        'ai_messages' => ['conversation_id', 'ai_conversations'],
        'ai_attempts' => ['run_id', 'ai_runs'],
        'ai_events' => ['run_id', 'ai_runs'],
        'ai_dispatch_claims' => ['run_id', 'ai_runs'],
        'ai_memory_events' => ['memory_id', 'ai_memories'],
        'ai_memory_versions' => ['memory_id', 'ai_memories'],
        'ai_memory_index_exclusions' => ['memory_id', 'ai_memories'],
        'credit_reservations' => ['execution_id', 'credit_executions'],
        'credit_settlements' => ['execution_id', 'credit_executions'],
        'credit_usage_receipts' => ['execution_id', 'credit_executions'],
    ];

    /** @param literal-string $table
     * @param literal-string|null $alias
     * @return literal-string|null */
    public static function predicate(string $table, ?string $alias = null): ?string
    {
        $a = $alias ?? $table;
        if (in_array($table, self::WORKSPACE_PRIVATE, true)) {
            return "public.platform_workspace_browse({$a}.tenant_id,{$a}.workspace_id)";
        }
        if ($table === 'ai_projects' || in_array($table, self::DIRECT, true)) {
            $p = $table === 'ai_projects' ? 'id' : 'project_id';
            $sql = "public.platform_project_role({$a}.tenant_id,{$a}.workspace_id,{$a}.{$p}) IS NOT NULL";
            // Settlement is a separate worker capability, never a general project grant.
            $run = match ($table) {
                'ai_projects', 'ai_conversations' => 'NULL',
                'ai_runs' => "{$a}.id",
                'ai_holds', 'ai_usage', 'credit_executions' => "{$a}.run_id",
                default => null,
            };
            if ($run !== null) {
                $conversation = $table === 'ai_conversations' ? "{$a}.id" : 'NULL';
                $present = $table === 'credit_executions' ? "{$a}.run_id IS NOT NULL AND " : '';
                $sql = "({$sql} OR ({$present}public.platform_run_account_access({$a}.tenant_id,{$a}.workspace_id,{$a}.{$p},{$run},{$conversation})))";
            }
            $operation = match ($table) {
                'ai_projects', 'audio_recordings', 'audio_recording_segments' => 'NULL',
                'ai_processing_operations' => "{$a}.id",
                'ai_processing_usage', 'credit_executions' => "{$a}.operation_id",
                default => null,
            };
            if ($operation !== null) {
                $present = $table === 'credit_executions' ? "{$a}.operation_id IS NOT NULL AND " : '';
                $sql = "({$sql} OR ({$present}public.platform_processing_account_access({$a}.tenant_id,{$a}.workspace_id,{$a}.{$p},{$operation})))";
            }
            if ($table === 'ai_conversations') {
                $sql .= " AND ({$a}.created_by::text=current_setting('platform.user_id',true) OR EXISTS(SELECT 1 FROM public.tenant_memberships administrator WHERE administrator.tenant_id={$a}.tenant_id AND administrator.user_id::text=current_setting('platform.user_id',true) AND administrator.role='admin'))";
            }
            if (in_array($table, ['ai_memories', 'ai_memory_preferences'], true)) {
                $sql = "(({$a}.project_id IS NULL AND public.platform_workspace_browse({$a}.tenant_id,{$a}.workspace_id)) OR ({$a}.project_id IS NOT NULL AND {$sql}))";
            }

            return $sql;
        }
        if (isset(self::INDIRECT[$table])) {
            [$key, $parent] = self::INDIRECT[$table];
            $parentAlias = 'participation_'.$table;
            $condition = self::predicate($parent, $parentAlias);

            return "EXISTS(SELECT 1 FROM {$parent} {$parentAlias} WHERE {$parentAlias}.id={$a}.{$key} AND {$parentAlias}.tenant_id={$a}.tenant_id AND {$parentAlias}.workspace_id={$a}.workspace_id AND {$condition})";
        }

        return null;
    }

    public static function filter(Builder $q, string $table): Builder
    {
        // SQL identifiers come exclusively from this closed, code-owned mapping.
        if (! in_array($table, ['ai_projects', ...self::DIRECT, ...self::WORKSPACE_PRIVATE, ...array_keys(self::INDIRECT)], true)) {
            return $q;
        }
        $predicate = self::predicate($table);

        return $predicate ? $q->whereRaw($predicate) : $q;
    }
}
