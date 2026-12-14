<?php

namespace App\Platform\Identity;

use App\Infrastructure\Identity\GoogleIdentityProvider;
use Illuminate\Http\Request;
use Laravel\Socialite\Two\AbstractProvider;
use Laravel\Socialite\Two\GithubProvider;

class IdentityProviderFactory
{
    /** @param array{client_id:string,client_secret:string,version:string,callback:string} $configuration */
    public function make(string $provider, Request $request, array $configuration): AbstractProvider
    {
        $class = $provider === 'google' ? GoogleIdentityProvider::class : GithubProvider::class;
        $driver = new $class($request, $configuration['client_id'], $configuration['client_secret'], $configuration['callback'], ['timeout' => 20, 'connect_timeout' => 5, 'allow_redirects' => false]);
        $driver->enablePKCE()->setScopes($provider === 'google' ? ['openid', 'profile', 'email'] : []);

        return $driver;
    }
}
