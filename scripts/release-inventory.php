<?php

$root = dirname(__DIR__);
$lock = json_decode(file_get_contents($root.'/composer.lock'), true, flags: JSON_THROW_ON_ERROR);
$checksums = [];
foreach (array_merge($lock['packages'], $lock['packages-dev']) as $package) {
    $base = $root.'/vendor/'.$package['name'];
    if (! is_dir($base)) {
        continue;
    }
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->isFile() && ! $file->isLink()) {
            $files[substr($file->getPathname(), strlen($base) + 1)] = hash_file('sha256', $file->getPathname());
        }
    }
    ksort($files);
    $checksums[$package['name']] = ['version' => $package['version'], 'installed_tree_sha256' => hash('sha256', json_encode($files, JSON_UNESCAPED_SLASHES))];
}
ksort($checksums);
file_put_contents($root.'/docs/provenance/installed-checksums.json', json_encode($checksums, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
$notices = [];
foreach (['vendor', 'node_modules', 'public/brand'] as $directory) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$directory, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->isFile() && ! $file->isLink() && preg_match('/^(licen[cs]e|copying|notice)([.-].*)?$/i', $file->getFilename())) {
            $path = substr($file->getPathname(), strlen($root) + 1);
            $notices[$path] = file_get_contents($file->getPathname());
        }
    }
}
ksort($notices);
$text = "aiBlue Platform — third-party notices\n\n";
foreach ($notices as $path => $body) {
    $text .= "\n===== ".$path." =====\n".$body."\n";
}
file_put_contents($root.'/public/third-party-notices.txt', $text);
echo count($checksums).' installed package checksums and '.count($notices)." license/notice files recorded.\n";
