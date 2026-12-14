<?php

return [
    'enabled' => (bool) env('SOURCE_CAPACITY_ENABLED', true),
    'pdf_bytes' => (int) env('SOURCE_PDF_BYTES', 50 * 1024 * 1024),
    'word_segments' => (int) env('SOURCE_WORD_SEGMENTS', 2000),
    'word_bytes' => (int) env('SOURCE_WORD_BYTES', 50 * 1024 * 1024),
    'text_bytes' => (int) env('SOURCE_TEXT_BYTES', 5 * 1024 * 1024),
    'pdf_pages' => (int) env('SOURCE_PDF_PAGES', 500),
    'extracted_characters' => (int) env('SOURCE_EXTRACTED_CHARACTERS', 5000000),
    // Host working set for complete-text analysis, independent of upload/context/token limits.
    'analysis_text_bytes' => (int) env('SOURCE_ANALYSIS_TEXT_BYTES', 4 * 1024 * 1024),
    'analysis_manifest_bytes' => (int) env('SOURCE_ANALYSIS_MANIFEST_BYTES', 1024 * 1024),
    'active_sources' => (int) env('SOURCE_ACTIVE_LIMIT', 100),
    'versions_per_document' => (int) env('SOURCE_VERSIONS_PER_DOCUMENT', 20),
    'stored_versions' => (int) env('SOURCE_STORED_VERSION_LIMIT', 2000),
    'project_bytes' => (int) env('SOURCE_PROJECT_BYTES', 1024 * 1024 * 1024),
    'indexed_chunks' => (int) env('SOURCE_INDEXED_CHUNK_LIMIT', 10000),
    'chunk_characters' => 1200,
    'parser_seconds' => 240,
    'context_characters' => (int) env('SOURCE_REQUEST_CONTEXT_CHARACTERS', 100000),
    'retrieval_min_hits' => (int) env('SOURCE_RETRIEVAL_FOCUSED_HITS', 8),
    'retrieval_max_hits' => (int) env('SOURCE_RETRIEVAL_BROAD_HITS', 32),
];
