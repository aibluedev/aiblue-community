<?php

use App\Platform\AI\RichResponseProjection;

// Test-only exact production-code probe; no framework/runtime state, DB, model or file writes.
require dirname(__DIR__, 2).'/vendor/autoload.php';
require_once dirname(__DIR__, 2).'/app/Platform/AI/RichResponseProjection.php';

$service = new RichResponseProjection;
$input = json_decode(stream_get_contents(STDIN, 2097153), true, 16, JSON_THROW_ON_ERROR);
$result = [];
foreach ($input as $case) {
    if ($case['operation'] === 'validate') {
        $block = $service->validate($case['raw']);
        $result[] = ['valid' => $block !== null, 'markdown' => $block === null ? null : $service->markdown($block, references: $case['references'] ?? 'Unresolved source references')];
    } elseif ($case['operation'] === 'project') {
        $result[] = $service->project($case['raw']);
    } else {
        throw new RuntimeException('test_probe_operation_invalid');
    }
}
echo json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
