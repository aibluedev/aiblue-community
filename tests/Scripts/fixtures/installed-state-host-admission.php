<?php

namespace App\Platform\Modules\InstalledState {
    // Test-only redirection of the actual fixed endpoint. The production source is
    // required unchanged below; native root/mount qualification is not claimed.
    function lstat(string $path): array|false
    {
        if ($path === '/run/aiblue-updates') {
            return ['uid' => 0, 'mode' => 0040750];
        }
        if ($path === '/run/aiblue-updates/agent.sock') {
            return ['uid' => getenv('FIXTURE_ROOT_SOCKET') === 'no' ? 501 : 0, 'mode' => 0140660];
        }

        return \lstat($path);
    }
    function stream_socket_client(string $address, &$errno, &$message, float $timeout)
    {
        if ($address !== 'unix:///run/aiblue-updates/agent.sock') {
            throw new \RuntimeException('wrong_fixed_endpoint');
        }

        return \stream_socket_client('unix://'.getenv('FIXTURE_SOCKET'), $errno, $message, $timeout);
    }
}

namespace {
    use App\Platform\Modules\InstalledState\HostInstalledStateAdmission;
    use Illuminate\Config\Repository;
    use Illuminate\Foundation\Application;

    $v = dirname(__DIR__, 3);
    require $v.'/vendor/autoload.php';
    $app = new Application($v);
    Application::setInstance($app);
    $id = getenv('FIXTURE_INSTALLATION');
    $app->instance('config', new Repository(['ai' => ['installation_id' => $id], 'platform_updates' => ['socket' => '/run/aiblue-updates/agent.sock', 'key_file' => getenv('FIXTURE_KEY')]]));
    try {
        $admission = new HostInstalledStateAdmission;
        $admission->assertActive($id);
        $admission->assertActive($id);
        if (getenv('FIXTURE_TAKE_CREDENTIAL') === 'yes') {
            if ($admission->takeDatabasePassword() !== str_repeat('b', 64)) {
                throw new RuntimeException('fixture_credential_missing');
            }
            try {
                $admission->takeDatabasePassword();
                throw new LogicException('fixture_credential_reused');
            } catch (RuntimeException $failure) {
                if ($failure->getMessage() !== 'installed_state_host_authorization_unavailable') {
                    throw $failure;
                }
            }
        }
        echo '{"accepted":true}',"\n";
    } catch (Throwable) {
        echo '{"accepted":false}',"\n";
    }
}
