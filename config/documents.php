<?php

return [
    'disk' => env('DOCUMENTS_DISK', 'local'),
    'max_documents' => (int) env('DOCUMENT_ACTIVE_LIMIT', 100),
    'max_folders' => 100,
    'max_revisions' => (int) env('DOCUMENT_REVISION_LIMIT', 200),
    'max_text_bytes' => 128000,
    'max_project_bytes' => (int) env('DOCUMENT_PROJECT_BYTES', 1024 * 1024 * 1024),
];
