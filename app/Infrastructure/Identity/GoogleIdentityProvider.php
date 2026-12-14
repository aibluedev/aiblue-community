<?php

namespace App\Infrastructure\Identity;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Laravel\Socialite\Two\GoogleProvider;

/** Socialite code flow plus mandatory Google OIDC signature/claims/nonce checks. */
final class GoogleIdentityProvider extends GoogleProvider
{
    private ?string $subject = null;

    protected function getAuthUrl($state)
    {
        return $this->buildAuthUrlFromBase('https://accounts.google.com/o/oauth2/v2/auth', $state);
    }

    protected function getTokenUrl()
    {
        return 'https://oauth2.googleapis.com/token';
    }

    public function getAccessTokenResponse($code)
    {
        $response = parent::getAccessTokenResponse($code);
        $nonce = $this->request->session()->pull('identity.nonce');
        $jwks = Cache::remember('identity:google:public-jwks:v1', 600, fn () => $this->getGoogleJwks());
        $claims = JWT::decode($response['id_token'] ?? '', JWK::parseKeySet($jwks, 'RS256'));
        $aud = (array) ($claims->aud ?? []);
        abort_unless(in_array($claims->iss ?? null, ['accounts.google.com', 'https://accounts.google.com'], true)
            && in_array($this->clientId, $aud, true)
            && (count($aud) === 1 || ($claims->azp ?? null) === $this->clientId)
            && (! isset($claims->azp) || $claims->azp === $this->clientId)
            && isset($claims->exp, $claims->iat, $claims->sub)
            && $claims->exp > time() && $claims->iat <= time() + 30
            && is_string($claims->sub) && $claims->sub !== ''
            && is_string($nonce) && is_string($claims->nonce ?? null) && hash_equals($nonce, $claims->nonce), 422);
        $this->subject = $claims->sub;

        return $response;
    }

    protected function getUserByToken($token)
    {
        // Always fetch UserInfo with the access token, never interpret it as an ID token.
        $response = $this->getHttpClient()->get('https://openidconnect.googleapis.com/v1/userinfo', ['headers' => ['Accept' => 'application/json', 'Authorization' => 'Bearer '.$token]]);
        $user = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        abort_unless($this->subject !== null && ($user['sub'] ?? null) === $this->subject, 422);

        return $user;
    }
}
