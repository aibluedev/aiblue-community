<?php

// Deterministic lockfile inventory; no network or credential reads.
$root = dirname(__DIR__);
$composer = json_decode(file_get_contents($root.'/composer.lock'), true, flags: JSON_THROW_ON_ERROR);
$npm = json_decode(file_get_contents($root.'/package-lock.json'), true, flags: JSON_THROW_ON_ERROR);
$items = [];
foreach (array_merge($composer['packages'], $composer['packages-dev']) as $package) {
    $items[] = ['ecosystem' => 'composer', 'name' => $package['name'], 'version' => $package['version'], 'license' => $package['license'] ?? [], 'source' => $package['source'] ?? null, 'dist' => $package['dist'] ?? null];
}
foreach ($npm['packages'] as $path => $package) {
    if ($path === '') {
        continue;
    }
    $items[] = ['ecosystem' => 'npm', 'name' => $path, 'version' => $package['version'] ?? '', 'license' => $package['license'] ?? 'UNKNOWN', 'source' => $package['resolved'] ?? '', 'integrity' => $package['integrity'] ?? ''];
}
usort($items, fn ($a, $b) => [$a['ecosystem'], $a['name']] <=> [$b['ecosystem'], $b['name']]);
file_put_contents($root.'/docs/provenance/dependencies.json', json_encode($items, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
$allowed = ['MIT', 'ISC', 'BSD-2-Clause', 'BSD-3-Clause', 'Apache-2.0', '0BSD', 'CC0-1.0', 'Unlicense', 'BlueOak-1.0.0', '(MIT OR Apache-2.0)', '(MIT AND CC-BY-3.0)', '(MIT OR CC0-1.0)', 'CC-BY-4.0', 'MPL-2.0', 'OFL-1.1'];
$issues = [];
foreach ($items as $item) {
    // Nette explicitly offers BSD OR GPL; retain notices and select BSD.
    if (in_array($item['name'], ['nette/schema', 'nette/utils'], true) && in_array('BSD-3-Clause', (array) $item['license'], true)) {
        continue;
    }
    foreach ((array) $item['license'] as $license) {
        if (! in_array($license, $allowed, true)) {
            $issues[] = $item['name'].': '.$license;
        }
    }
}
if ($issues) {
    fwrite(STDERR, "Licenses requiring review:\n".implode("\n", $issues)."\n");
    exit(1);
}
echo count($items)." dependency records; licenses match reviewed allowlist.\n";
