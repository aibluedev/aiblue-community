<?php

// Maintainer build tool. These are licensed Laravel source catalogs, not imported PHP.
$root = dirname(__DIR__);
$messages = [];
$flatten = function (array $values, string $prefix) use (&$flatten, &$messages): void {
    foreach ($values as $key => $value) {
        if (is_array($value)) {
            $flatten($value, $prefix.'.'.$key);
        } elseif (is_string($value)) {
            $messages[$prefix.'.'.$key] = $value;
        }
    }
};
$locale = $argv[1] ?? 'en';
if (! in_array($locale, ['en', 'pt_BR'], true)) {
    throw new InvalidArgumentException('Unsupported maintainer export locale');
}
foreach (['auth', 'passwords', 'pagination', 'validation'] as $group) {
    $path = $locale === 'en' ? $root.'/vendor/laravel/framework/src/Illuminate/Translation/lang/en/'.$group.'.php' : $root.'/lang/pt_BR/'.$group.'.php';
    if (is_file($path)) {
        $flatten(require $path, $group);
    }
}
ksort($messages);
echo json_encode($messages, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL;
