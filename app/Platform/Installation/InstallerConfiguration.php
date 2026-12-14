<?php

namespace App\Platform\Installation;

use Illuminate\Support\Facades\Crypt;
use RuntimeException;
use Throwable;

/** Private installed settings layered over trusted server configuration. Never returned as props. */
final class InstallerConfiguration
{
    public const KEYS = ['app.url', 'app.timezone', 'app.locale', 'localization.default_locale', 'mail.default', 'mail.mailers.smtp.host', 'mail.mailers.smtp.port', 'mail.mailers.smtp.scheme', 'mail.mailers.smtp.username', 'mail.mailers.smtp.password', 'mail.mailers.smtp.timeout', 'mail.from.address', 'mail.from.name'];

    public function apply(): void
    {
        $path = config('installer.path').'/configuration.encrypted';
        if (! is_file($path)) {
            return;
        }
        try {
            $values = json_decode(Crypt::decryptString((string) file_get_contents($path)), true, 8, JSON_THROW_ON_ERROR);
            if (! is_array($values) || array_diff(array_keys($values), self::KEYS) !== []) {
                throw new RuntimeException;
            }
            config($values);
            date_default_timezone_set(config('app.timezone'));
            // The URL was established under bootstrap ownership proof, never from Host headers.
            config(['identity.origin' => config('app.url'), 'identity.origins' => array_values(array_unique([...config('identity.origins'), config('app.url')]))]);
        } catch (Throwable) {
            throw new RuntimeException('installation_configuration_unavailable');
        }
    }
}
