<?php

return [
    // Trusted operator configuration only; never a customer path or repository asset.
    'private_packages_path' => env('AIBLUE_PRIVATE_PACKAGES_PATH'),
    // Offline native Premium rights; paths must be private and outside this checkout. Disabled by default.
    'owner_evaluation_proof_path' => env('AIBLUE_OWNER_EVALUATION_PROOF_PATH'),
    'owner_evaluation_proof_sha256' => env('AIBLUE_OWNER_EVALUATION_PROOF_SHA256'),
    'core_pilot_package_id' => env('AIBLUE_CORE_PILOT_PACKAGE_ID'),
    'core_pilot_authorization_path' => env('AIBLUE_CORE_PILOT_AUTHORIZATION_PATH'),
    'core_pilot_authorization_sha256' => env('AIBLUE_CORE_PILOT_AUTHORIZATION_SHA256'),
    'core_auto_enabled' => env('AIBLUE_CORE_AUTO_ENABLED', false),
    'installation_id' => env('AIBLUE_INSTALLATION_ID'),
    'core_license_directory' => env('AIBLUE_CORE_LICENSE_DIRECTORY'),
    'core_license_proof_sha256' => env('AIBLUE_CORE_LICENSE_PROOF_SHA256'),
    'core_premium_issuer_key' => env('AIBLUE_CORE_PREMIUM_ISSUER_KEY'),
    'core_premium_issuer_sha256' => env('AIBLUE_CORE_PREMIUM_ISSUER_SHA256'),
    'core_premium_grant_path' => env('AIBLUE_CORE_PREMIUM_GRANT_PATH'),
    'core_auto_policy_path' => env('AIBLUE_CORE_AUTO_POLICY_PATH'),
    'isolated_benchmark_input_ceiling' => env('AI_ISOLATED_BENCHMARK_INPUT_CEILING'),
    'serialized_request_guard' => env('AI_SERIALIZED_REQUEST_GUARD', false),
    'stream_limits' => [
        'raw_bytes' => env('AI_STREAM_RAW_BYTES', 67108864),
        'frame_bytes' => env('AI_STREAM_FRAME_BYTES', 8388608),
        'frames' => env('AI_STREAM_MAX_EVENTS', 200000),
        'output_bytes' => env('AI_STREAM_OUTPUT_BYTES', 4194304),
    ],
    'evidence_integrity_version' => 2,
    // Narrow CC10 source/instruction boundary regression passed; see document-integrity evidence.
    // This is not acceptance of all Core conditions or comprehensive model analysis.
    'document_evidence_integrity_verified' => true,
    // Explicit opt-in for new runs only. No implied permission to send provider requests.
    'native_input_counting' => [
        'anthropic' => env('AI_ANTHROPIC_NATIVE_COUNT_ENABLED', false),
        'gemini' => env('AI_GEMINI_NATIVE_COUNT_ENABLED', false),
    ],
    // Internal Grok 4.7 estimate only, not a provider cap. Existing runs keep frozen plans.
    'xai_reasoning_reserve_tokens' => env('AI_XAI_REASONING_RESERVE_TOKENS', 0),
    // Extended window is restricted to explicit isolated staging/testing CLI execution.
    'xai_evaluation_transport_seconds' => env('AI_XAI_EVALUATION_TRANSPORT_SECONDS', 180),
    'anthropic_version' => '2026-10-21',
];
