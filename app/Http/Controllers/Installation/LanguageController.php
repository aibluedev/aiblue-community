<?php

namespace App\Http\Controllers\Installation;

use App\Http\Controllers\Controller;
use App\Platform\Localization\LanguagePacks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class LanguageController extends Controller
{
    public function index(Request $r, LanguagePacks $packs): Response
    {
        $d = $r->validate(['catalog_locale' => ['nullable', 'string', 'max:20'], 'locale' => ['nullable', 'string', 'max:20'], 'q' => ['nullable', 'string', 'max:120'], 'filter' => ['nullable', 'in:all,missing,review,obsolete,provided'], 'page' => ['nullable', 'integer', 'between:1,100000'], 'history_page' => ['nullable', 'integer', 'between:1,100000']]);

        return Inertia::render('installation/languages', ['catalog' => $packs->manage($d['catalog_locale'] ?? $d['locale'] ?? null, $d['q'] ?? '', $d['filter'] ?? 'all', $d['page'] ?? 1, $d['history_page'] ?? 1)]);
    }

    private function validatePack(\Closure $f): mixed
    {
        try {
            return $f();
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['pack' => $e->getMessage()]);
        } catch (HttpExceptionInterface $e) {
            if (in_array($e->getStatusCode(), [409, 422], true) && str_starts_with($e->getMessage(), 'language_')) {
                throw ValidationException::withMessages([$e->getStatusCode() === 409 ? 'version' : 'pack' => $e->getMessage()]);
            }
            throw $e;
        }
    }

    public function preview(Request $r, LanguagePacks $packs): JsonResponse
    {
        $r->validate(['pack' => ['required', 'file', 'max:2048']]);
        $raw = $r->file('pack')->getContent();

        return response()->json($this->validatePack(fn () => $packs->preview($raw)))->header('Cache-Control', 'private, no-store');
    }

    public function import(Request $r, LanguagePacks $packs): JsonResponse
    {
        $d = $r->validate(['raw' => ['required', 'string', 'max:2097152'], 'expected_version' => ['present', 'nullable', 'uuid']]);
        $id = $this->validatePack(fn () => $packs->importDraft($d['raw'], $d['expected_version']));

        return response()->json(['draft_id' => $id], 201)->header('Cache-Control', 'private, no-store');
    }

    public function edit(Request $r, string $locale, LanguagePacks $packs): RedirectResponse
    {
        $d = $r->validate(['expected_version' => ['present', 'nullable', 'uuid'], 'changes' => ['present', 'array', 'max:50'], 'changes.*.namespace' => ['required', 'string', 'max:60'], 'changes.*.key' => ['required', 'string', 'max:160'], 'changes.*.value' => ['present', 'nullable', 'string', 'max:12000']]);
        $changes = array_values(array_map(fn ($c) => ['namespace' => (string) $c['namespace'], 'key' => (string) $c['key'], 'value' => (string) ($c['value'] ?? '')], $d['changes']));
        $this->validatePack(fn () => $packs->edit($locale, $d['expected_version'], $changes));

        return redirect('/operator/languages?'.http_build_query(['catalog_locale' => $locale]));
    }

    public function publish(Request $r, string $locale, LanguagePacks $packs): RedirectResponse
    {
        $d = $r->validate(['expected_version' => ['required', 'uuid'], 'enabled' => ['required', 'boolean'], 'reviewed' => ['required', 'accepted']]);
        $this->validatePack(fn () => $packs->publish($locale, $d['expected_version'], $d['enabled'], true));

        return redirect('/operator/languages?'.http_build_query(['catalog_locale' => $locale]));
    }

    public function restore(Request $r, string $locale, string $version, LanguagePacks $packs): RedirectResponse
    {
        $d = $r->validate(['expected_version' => ['required', 'uuid']]);
        $this->validatePack(fn () => $packs->restore($locale, $version, $d['expected_version']));

        return redirect('/operator/languages?'.http_build_query(['catalog_locale' => $locale]));
    }

    public function defaults(Request $r, LanguagePacks $packs): RedirectResponse
    {
        $d = $r->validate(['locale' => ['required', 'string', 'max:20'], 'expected_version' => ['required', 'uuid']]);
        $this->validatePack(fn () => $packs->setDefault($d['locale'], $d['expected_version']));

        return redirect('/operator/languages');
    }

    public function export(Request $r, string $locale, LanguagePacks $packs): \Illuminate\Http\Response
    {
        $d = $r->validate(['missing' => ['nullable', 'boolean']]);
        $p = $packs->export($locale, (bool) ($d['missing'] ?? false));

        return response(json_encode($p, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), 200, ['Content-Type' => 'application/json; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="language-'.$locale.'.json"', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
