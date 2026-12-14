<?php

// No Python runtime dependency in the application image builder.
$root = dirname(__DIR__);
foreach (['app', 'bootstrap', 'config', 'database', 'lang', 'routes', 'resources', 'public', 'docker'] as $directory) {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$directory, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        $name = substr($file->getPathname(), strlen($root) + 1);
        if ($file->isLink() || in_array($file->getFilename(), ['runtime-candidate.md', 'pilot-authorization.json', 'pilot-evaluation-authorization.json', 'owner-evaluation-authorization.json'], true) || preg_match('~(^|/)(private-packages|core-licenses|license-proofs|core-private)(/|$)~', $name)) {
            fwrite(STDERR, "Private Core data is forbidden in Community build context\n");
            exit(2);
        }
        if ($file->isFile() && strtolower($file->getExtension()) === 'php'
            && (strcasecmp($file->getBasename('.php'), 'CastiaInstitutionalBridge') === 0
                || preg_match('/\b(?:CastiaInstitutionalBridge|Institutional(?:NativePolicy|Runtime|Source)V1)\b/i', file_get_contents($file->getPathname())))) {
            fwrite(STDERR, 'CASTIA institutional runtime is forbidden in Community: '.$name."\n");
            exit(5);
        }
        if ($file->getFilename() === 'manifest.json') {
            $m = json_decode(file_get_contents($file->getPathname()), true);
            if (is_array($m) && in_array($m['activation'] ?? null, ['evaluation', 'licensed'], true) && in_array($m['release_status'] ?? null, ['evaluation_candidate', 'licensed_release'], true)) {
                exit(3);
            }
        }
        if (str_starts_with($name, 'database/seeders/') && preg_match('/CoreRuntime|CoreEntitlements|ai_core_entitlements|ai_core_bindings/', file_get_contents($file->getPathname()))) {
            exit(4);
        }
    }
}
echo "Community product inputs contain no deployable private Core or seeded rights\n";
