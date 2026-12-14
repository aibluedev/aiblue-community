<?php

namespace App\Http\Controllers\Installation;

use App\Http\Controllers\Controller;
use App\Platform\Installation\BrowserInstaller;
use App\Platform\Installation\InstallerLanguage;
use App\Platform\Installation\InstallerState;
use App\Platform\Localization\CatalogRegistry;
use DateTimeZone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Throwable;

final class SetupController extends Controller
{
    /** @return array<string,array<string,mixed>> */
    private function locales(CatalogRegistry $registry): array
    {
        return array_filter($registry->shipped(), fn ($pack) => $pack['enabled']);
    }

    /** @param array<string,mixed> $props */
    private function render(Request $r, array $props): View
    {
        $registry = app(CatalogRegistry::class);
        $locales = $this->locales($registry);
        $locale = $r->session()->get('installer.locale', config('app.locale'));
        $locale = isset($locales[$locale]) ? $locale : 'en';
        $t = fn ($text) => app(InstallerLanguage::class)->text($text, $locale);

        return view('installation.setup', [...$props, 'locale' => $locale, 'locales' => $locales, 'direction' => $locales[$locale]['direction'], 't' => $t, 'checkLabels' => ['php' => 'PHP 8.4+', 'dependencies' => 'Application dependencies', 'assets' => 'Compiled interface', 'encryption_key' => 'Application encryption key', 'private_storage' => 'Private storage and sessions', 'database' => 'PostgreSQL connection', 'cache_queue' => 'Redis and queue configuration', 'document_processor' => 'PDF and image processor', 'word_processor' => 'Word processor', 'audio_processor' => 'Audio processor', 'website_processor' => 'Website processor']]);
    }

    public function show(Request $r, InstallerState $state, BrowserInstaller $installer): View
    {
        abort_unless($state->available(), 404);
        $checks = null;
        if ($r->session()->has('installer.proof')) {
            try {
                $proof = Crypt::decryptString($r->session()->get('installer.proof'));
                $state->owned($proof, (string) config('app.key'), function () use (&$checks, $installer) {
                    $checks = $installer->checks();
                });
            } catch (Throwable) {
                $r->session()->forget('installer.proof');
            }
        }

        return $this->render($r, ['completed' => false, 'checks' => $checks, 'error' => $r->session()->get('installer.error')]);
    }

    public function locale(Request $r, InstallerState $state, CatalogRegistry $registry): RedirectResponse
    {
        abort_unless($state->available(), 404);
        $locale = $r->input('locale');
        abort_unless(is_string($locale) && isset($this->locales($registry)[$locale]), 422);
        $r->session()->put('installer.locale', $locale);

        return redirect('/install');
    }

    public function claim(Request $r, InstallerState $state): RedirectResponse
    {
        try {
            $proof = $r->input('ownership_proof');
            abort_unless(is_string($proof), 403);
            $state->owned($proof, (string) config('app.key'), fn () => true);
            $r->session()->regenerate();
            $r->session()->regenerateToken();
            $r->session()->put('installer.proof', Crypt::encryptString($proof));

            return redirect('/install');
        } catch (Throwable) {
            return redirect('/install')->with('installer.error', 'Ownership could not be verified. Use the private proof created on this server.');
        }
    }

    public function initialize(Request $r, BrowserInstaller $installer, CatalogRegistry $registry): RedirectResponse
    {
        $validator = Validator::make($r->only(['public_url', 'timezone', 'name', 'installation_name', 'email', 'password', 'password_confirmation', 'mail_mode', 'mail_host', 'mail_port', 'mail_scheme', 'mail_username', 'mail_password', 'mail_from']), [
            'public_url' => ['required', 'string', 'max:250', function ($attribute, $value, $fail) {
                $url = parse_url($value);
                if (! is_array($url) || ! isset($url['host'], $url['scheme']) || (isset($url['user']) || isset($url['pass'])) || isset($url['query']) || isset($url['fragment']) || ! in_array($url['path'] ?? '', ['', '/'], true) || ! filter_var($value, FILTER_VALIDATE_URL) || ($url['scheme'] !== 'https' && ! ($url['scheme'] === 'http' && in_array($url['host'], ['localhost', '127.0.0.1', '[::1]'], true)))) {
                    $fail('Use HTTPS for a public origin, or HTTP on loopback for a local test.');
                }
            }],
            'timezone' => ['required', Rule::in(DateTimeZone::listIdentifiers())],
            'name' => ['required', 'string', 'max:120', 'not_regex:/[\r\n\x00]/'], 'installation_name' => ['required', 'string', 'max:120', 'not_regex:/[\r\n\x00]/'],
            'email' => ['required', 'email', 'max:254'], 'password' => ['required', 'string', 'min:12', 'max:1024', 'confirmed'],
            'mail_mode' => ['required', Rule::in(['server', 'smtp'])],
            'mail_host' => ['required_if:mail_mode,smtp', 'nullable', 'string', 'max:253', 'regex:/\A[A-Za-z0-9.\-]+\z/'],
            'mail_port' => ['required_if:mail_mode,smtp', 'nullable', 'integer', 'between:1,65535'],
            'mail_scheme' => ['required_if:mail_mode,smtp', 'nullable', Rule::in(['smtp', 'smtps'])],
            'mail_username' => ['nullable', 'string', 'max:1024', 'not_regex:/[\r\n\x00]/'],
            'mail_password' => ['nullable', 'string', 'max:4096', 'not_regex:/[\r\n\x00]/'],
            'mail_from' => ['required_if:mail_mode,smtp', 'nullable', 'email', 'max:254'],
        ]);
        if ($validator->fails()) {
            // No withInput: ownership proofs and credentials must not enter flashed form data.
            return redirect('/install')->with('installer.error', 'Review the required fields, HTTPS origin, timezone and password confirmation. Secrets were not retained in the form.');
        }
        try {
            $proof = Crypt::decryptString($r->session()->get('installer.proof', ''));
            $locale = $r->session()->get('installer.locale', config('app.locale'));
            abort_unless(is_string($locale) && isset($this->locales($registry)[$locale]), 422);
            $installer->initialize($proof, [...$validator->validated(), 'locale' => $locale]);
            $r->session()->forget('installer.proof');
            $r->session()->put('installer.completed', true);

            return redirect('/install/complete');
        } catch (Throwable) {
            return redirect('/install')->with('installer.error', 'Setup could not complete. Check the supplied services and retry with the same private proof. Existing data and keys were preserved.');
        }
    }

    public function complete(Request $r, InstallerState $state): View
    {
        abort_unless(! $state->available() && $r->session()->get('installer.completed') === true, 404);

        return $this->render($r, ['completed' => true, 'checks' => null, 'error' => null]);
    }
}
