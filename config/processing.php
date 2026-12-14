<?php

return [
    'local_embeddings_url' => env('LOCAL_EMBEDDINGS_URL'),
    'max_vectors_per_project' => 20000,
    'voice_bytes' => 24000000,
    'voice_seconds' => 120,
    'temporary_audio_seconds' => 900,
    'recording_bytes' => 200000000,
    'recording_seconds' => 3600,
    'recording_project_bytes' => 512000000,
    'recording_project_count' => 10,
    'recording_retention_days' => 7,
];
