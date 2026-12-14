<?php

namespace App\Platform\Modules;

use Composer\Autoload\ClassLoader;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use RuntimeException;
use stdClass;

/** Host-verified installed code. Registration never issues or activates rights. */
final class InstalledPackages
{
    /** @var array<string,array{path:string,sha256:string,bytes:int,version:string,manifest_sha256:string}> */
    private array $frontendFiles = [];

    /**
     * @return array{extensions:array<string,mixed>,registrations:array<string,string>,autoload:array<string,string>} */
    public function inspect(string $registry, string $digest, string $root, ?string $plan = null): array
    {
        $state = $this->inspectRegistry($registry, $digest, $root, $plan);
        unset($state['frontend']);

        return $state;
    }

    /** @return array{extensions:array<string,mixed>,registrations:array<string,string>,autoload:array<string,string>,frontend:array<string,array{path:string,sha256:string,bytes:int,version:string,manifest_sha256:string}>} */
    private function inspectRegistry(string $registry, string $digest, string $root, ?string $plan = null): array
    {
        $this->check(preg_match('/\A[a-f0-9]{64}\z/', $digest) === 1, 'package_registry_identity_required');
        $this->check(realpath($root) === $root && is_dir($root) && ! is_link($root), 'package_root_invalid');
        $this->check(realpath($registry) === $registry && is_file($registry) && ! is_link($registry)
            && filesize($registry) <= 1048576 && (fileperms($registry) & 0222) === 0, 'package_registry_unavailable');
        $raw = file_get_contents($registry, false, null, 0, 1048577);
        $this->check(is_string($raw) && strlen($raw) <= 1048576 && hash_equals($digest, hash('sha256', $raw)), 'package_registry_changed');
        try {
            $data = json_decode($raw, false, 64, JSON_THROW_ON_ERROR);
            // Exact host encoding also rejects duplicate JSON keys and ambiguous representations.
            $this->check(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) === $raw, 'package_registry_encoding_invalid');
        } catch (\JsonException) {
            throw new RuntimeException('package_registry_invalid');
        }
        $this->fields($data, ['schema', 'plan_sha256', 'extensions', 'registrations', 'autoload', 'files']);
        $this->check($data->schema === 'aiblue.community.package-registrations.v2'
            && is_string($data->plan_sha256) && preg_match('/\A[a-f0-9]{64}\z/', $data->plan_sha256) === 1,
            'package_registry_schema_invalid');
        $this->check($plan === null || hash_equals($plan, $data->plan_sha256), 'package_registry_plan_differs');
        $this->check($data->extensions instanceof stdClass && $data->registrations instanceof stdClass
            && $data->autoload instanceof stdClass && $data->files instanceof stdClass, 'package_registry_maps_invalid');
        $extensions = (array) $data->extensions;
        foreach ($extensions as $sku => $entry) {
            $this->check(preg_match('/\A[a-z][a-z0-9_-]*(?:\.[a-z][a-z0-9_-]*)+\z/', $sku) === 1, 'package_identity_invalid');
            $this->fields($entry, ['version', 'manifest_sha256', 'payload_sha256', 'active', 'revision', 'configuration_sha256', 'rights_sha256']);
            $this->check(is_string($entry->version) && preg_match('/\A(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\z/', $entry->version) === 1
                && is_bool($entry->active) && is_string($entry->revision)
                && preg_match('/\A[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}\z/', $entry->revision) === 1,
                'package_installed_state_invalid');
            foreach (['manifest_sha256', 'payload_sha256', 'configuration_sha256', 'rights_sha256'] as $field) {
                $this->check(is_string($entry->$field) && preg_match('/\A[a-f0-9]{64}\z/', $entry->$field) === 1, 'package_subject_invalid');
            }
        }
        $files = [];
        $frontend = [];
        foreach ((array) $data->files as $name => $pin) {
            $this->fields($pin, ['bytes', 'sha256']);
            $this->check(is_int($pin->bytes) && $pin->bytes >= 0 && is_string($pin->sha256)
                && preg_match('/\A[a-f0-9]{64}\z/', $pin->sha256) === 1, 'package_file_subject_invalid');
            $parts = explode('/', $name);
            $this->check(count($parts) >= 2 && isset($extensions[$parts[0]]), 'package_file_scope_invalid');
            foreach ($parts as $part) {
                $this->check(preg_match('/\A[A-Za-z0-9_][A-Za-z0-9_.-]*\z/', $part) === 1, 'package_file_path_invalid');
            }
            $path = $root.'/'.$name;
            $this->check(realpath($path) === $path && is_file($path) && ! is_link($path)
                && (fileperms($path) & 0222) === 0 && filesize($path) === $pin->bytes
                && is_string($actualHash = hash_file('sha256', $path)) && hash_equals($pin->sha256, $actualHash), 'package_file_changed');
            $files[$name] = $path;
            if (count($parts) === 3 && $parts[1] === 'frontend'
                && preg_match('/\A[a-z][a-z0-9-]{0,31}\.(?:mjs|css)\z/', $parts[2]) === 1) {
                $extension = $extensions[$parts[0]];
                $frontend[$name] = [
                    'path' => $path,
                    'sha256' => $pin->sha256,
                    'bytes' => $pin->bytes,
                    'version' => $extension->version,
                    'manifest_sha256' => $extension->manifest_sha256,
                ];
            }
        }
        $autoload = [];
        $seen = [];
        foreach ((array) $data->autoload as $class => $name) {
            $this->check(preg_match('/\A[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)+\z/', $class) === 1
                && is_string($name) && isset($files[$name]) && str_ends_with($name, '.php'), 'package_autoload_invalid');
            $namespace = strtolower(explode('\\', $class)[0]);
            $this->check(! in_array($namespace, ['app', 'database', 'tests', 'illuminate', 'composer', 'symfony', 'laravel', 'psr', 'carbon'], true)
                && ! isset($seen[strtolower($class)]), 'package_autoload_collision');
            $seen[strtolower($class)] = true;
            $autoload[$class] = $files[$name];
        }
        $providers = [];
        foreach ((array) $data->registrations as $class => $name) {
            $this->check(is_string($name) && isset($autoload[$class]) && ($data->autoload->$class ?? null) === $name,
                'package_provider_not_autoloaded');
            $providers[$class] = $autoload[$class];
        }

        return ['extensions' => $extensions, 'registrations' => $providers, 'autoload' => $autoload, 'frontend' => $frontend];
    }

    public function register(Application $app, ClassLoader $loader, string $registry, string $digest, string $root): void
    {
        $state = $this->inspectRegistry($registry, $digest, $root);
        $protected = $this->protectedNamespaces($loader, $state['autoload'], $root);
        foreach ($state['autoload'] as $class => $path) {
            foreach ($protected as [$prefix, $legacy]) {
                $candidate = $legacy ? str_replace('_', '\\', $class) : $class;
                $this->check(! str_starts_with(strtolower($candidate).'\\', $prefix.'\\'),
                    'package_runtime_namespace_collision');
            }
            $existing = $loader->findFile($class);
            $this->check($existing === false || $existing === $path, 'package_runtime_class_collision');
            $loaded = class_exists($class, false) || interface_exists($class, false)
                || trait_exists($class, false) || enum_exists($class, false);
            $this->check(! $loaded || (new \ReflectionClass($class))->getFileName() === $path,
                'package_runtime_class_collision');
        }
        $loader->addClassMap($state['autoload']);
        foreach ($state['registrations'] as $provider => $path) {
            $this->check(is_subclass_of($provider, ServiceProvider::class), 'package_provider_type_invalid');
            // Installed trusted providers register metadata and lazy bindings for
            // inactive packages too. Use/activation remain domain-authorized.
            $app->register($provider);
        }
        foreach ($state['extensions'] as $sku => $entry) {
            // SKU contains dots, so select it as a map key rather than dot notation.
            $metadata = $app->make('config')->get('official_modules.compiled', [])[$sku] ?? null;
            $this->check(is_array($metadata) && ($metadata['id'] ?? null) === $sku
                && ($metadata['version'] ?? null) === $entry->version, 'package_runtime_metadata_mismatch');
        }
        $this->frontendFiles = $state['frontend'];
    }

    /**
     * Call only after the entry route authorizes the actor and resolves scope.
     *
     * @return array{path:string,sha256:string,bytes:int,version:string,manifest_sha256:string}|null
     */
    public function frontendAsset(string $sku, string $version, string $name, ?string $workspace = null, ?string $project = null): ?array
    {
        $asset = $this->frontendFiles[$sku.'/frontend/'.$name] ?? null;
        if ($asset === null || $asset['version'] !== $version) {
            return null;
        }

        app(OfficialModules::class)->assertActive($sku, $workspace, $project);

        return $asset;
    }

    /**
     * @param  array<string, string>  $authenticated
     * @return list<array{string,bool}>
     */
    private function protectedNamespaces(ClassLoader $loader, array $authenticated, string $root): array
    {
        $protected = [];
        $authenticated = array_change_key_case($authenticated, CASE_LOWER);
        // Include other registered Composer loaders so load order cannot permit
        // an extension to shadow a dependency owned by a second vendor tree.
        $loaders = [$loader, ...array_values(ClassLoader::getRegisteredLoaders())];
        $seen = [];
        foreach ($loaders as $installed) {
            if (isset($seen[spl_object_id($installed)])) {
                continue;
            }
            $seen[spl_object_id($installed)] = true;
            foreach ([$installed->getPrefixesPsr4(), $installed->getPrefixes()] as $index => $prefixes) {
                foreach ($prefixes as $prefix => $directories) {
                    $foreign = $directories === [];
                    foreach ($directories as $directory) {
                        $canonical = realpath($directory);
                        if ($canonical === false || ! str_starts_with($canonical.'/', $root.'/')) {
                            $foreign = true;
                        }
                    }
                    if ($foreign) {
                        $prefix = $index === 1 ? str_replace('_', '\\', $prefix) : $prefix;
                        $prefix = strtolower(rtrim($prefix, '\\'));
                        if ($prefix !== '') {
                            $key = ($index === 1 ? 'legacy:' : 'namespace:').$prefix;
                            $protected[$key] = [$prefix, $index === 1];
                        }
                    }
                }
            }
            foreach ($installed->getClassMap() as $class => $file) {
                // Only exact members of this inspected, authenticated composition
                // can retain their own existing maps. A path prefix alone confers
                // no exemption for an unverified class or an earlier package.
                if (($authenticated[strtolower($class)] ?? null) === $file) {
                    continue;
                }
                $legacy = ! str_contains($class, '\\');
                $name = $legacy ? str_replace('_', '\\', $class) : $class;
                $namespace = strtolower(explode('\\', $name)[0]);
                if ($namespace !== '') {
                    $key = ($legacy ? 'legacy:' : 'namespace:').$namespace;
                    $protected[$key] = [$namespace, $legacy];
                }
            }
        }

        return array_values($protected);
    }

    /**
     * @param  list<string>  $fields
     */
    private function fields(mixed $value, array $fields): void
    {
        $this->check($value instanceof stdClass, 'package_registry_object_required');
        $keys = array_keys((array) $value);
        sort($keys);
        sort($fields);
        $this->check($keys === $fields, 'package_registry_fields_invalid');
    }

    /**
     * @phpstan-assert true $condition
     */
    private function check(bool $condition, string $code): void
    {
        if (! $condition) {
            throw new RuntimeException($code);
        }
    }
}
