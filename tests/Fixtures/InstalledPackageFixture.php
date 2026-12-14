<?php

namespace Tests\Fixtures;

/** Synthetic provider only. Contains no official extension implementation. */
final class InstalledPackageFixture
{
    public string $directory;

    public string $root;

    public string $registry;

    public string $provider;

    public string $service;

    /** @var array<string,mixed> */
    public array $record;

    public function __construct()
    {
        $suffix = bin2hex(random_bytes(8));
        $this->directory = sys_get_temp_dir().'/aiblue-installed-package-'.$suffix;
        mkdir($this->directory, 0700);
        $this->directory = realpath($this->directory);
        $this->root = $this->directory.'/packages';
        mkdir($this->root, 0700);
        mkdir($this->root.'/official.fixture', 0700);
        $namespace = 'IndependentFixture\\P'.$suffix;
        $this->provider = $namespace.'\\Provider';
        $this->service = $namespace.'\\Service';
        $provider = '<?php namespace '.$namespace.'; final class Provider extends \\Illuminate\\Support\\ServiceProvider { public function register(): void { $modules=$this->app["config"]->get("official_modules.compiled",[]); $modules["official.fixture"]=["id"=>"official.fixture","version"=>"1.0.0","commercial"=>true]; $this->app["config"]->set("official_modules.compiled",$modules); $this->app->bind(Service::class, function () { throw new \\RuntimeException("fixture_execution_requires_authorization"); }); }}';
        $service = '<?php namespace '.$namespace.'; final class Service {}';
        $files = [];
        foreach (['Provider.php' => $provider, 'Service.php' => $service] as $name => $raw) {
            file_put_contents($this->root.'/official.fixture/'.$name, $raw);
            chmod($this->root.'/official.fixture/'.$name, 0444);
            $files['official.fixture/'.$name] = ['bytes' => strlen($raw), 'sha256' => hash('sha256', $raw)];
        }
        $this->registry = $this->directory.'/registry.json';
        $this->record = ['schema' => 'aiblue.community.package-registrations.v2', 'plan_sha256' => str_repeat('f', 64),
            'extensions' => ['official.fixture' => ['version' => '1.0.0', 'active' => false,
                'manifest_sha256' => str_repeat('a', 64), 'payload_sha256' => str_repeat('b', 64),
                'configuration_sha256' => str_repeat('c', 64), 'rights_sha256' => str_repeat('d', 64),
                'revision' => '4969144c-90eb-43d6-bdb9-e7dc5bed8362']],
            'registrations' => [$this->provider => 'official.fixture/Provider.php'],
            'autoload' => [$this->provider => 'official.fixture/Provider.php', $this->service => 'official.fixture/Service.php'],
            'files' => $files];
        $this->save();
    }

    public function save(): string
    {
        if (is_file($this->registry)) {
            chmod($this->registry, 0600);
        }
        $raw = json_encode($this->record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        file_put_contents($this->registry, $raw);
        chmod($this->registry, 0444);

        return hash('sha256', $raw);
    }

    public function remove(): void
    {
        foreach (['Provider.php', 'Service.php'] as $name) {
            unlink($this->root.'/official.fixture/'.$name);
        }
        unlink($this->registry);
        rmdir($this->root.'/official.fixture');
        rmdir($this->root);
        rmdir($this->directory);
    }
}
