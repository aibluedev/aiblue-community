<?php

namespace App\Http\Controllers\Installation;

use App\Http\Controllers\Controller;
use App\Platform\Privacy\LegalDocuments;
use App\Platform\Privacy\PrivacyPreferences;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class LegalController extends Controller
{
    private function checked(\Closure $action): mixed
    {
        try {
            return $action();
        } catch (HttpExceptionInterface $e) {
            if (! request()->expectsJson() && in_array($e->getStatusCode(), [409, 422], true)) {
                throw ValidationException::withMessages(['legal' => match ($e->getMessage()) {
                    'legal_document_changed' => __('This document changed in another session. Reload before saving; your edits were not published.'),
                    'legal_content_unsafe' => __('Use plain Markdown without active HTML; check the legal text size limit.'),
                    'legal_translation_source_invalid' => __('Select a published source revision of this document in another language.'),
                    'publish_terms_before_requiring_acceptance' => __('Publish current Terms before requiring acceptance.'),
                    default => __('Configuration changed. Reload and review before saving.'),
                }]);
            }
            throw $e;
        }
    }

    public function index(Request $r, LegalDocuments $documents, PrivacyPreferences $privacy): Response
    {
        $d = $r->validate(['kind' => ['sometimes', Rule::in(LegalDocuments::KINDS)], 'document_locale' => ['sometimes', 'string', 'max:20'], 'page' => ['sometimes', 'integer', 'between:1,100000']]);

        return Inertia::render('installation/legal', ['legal' => $documents->manage($d['kind'] ?? 'privacy', $d['document_locale'] ?? app()->getLocale(), $d['page'] ?? 1), 'privacyConfiguration' => $privacy->manage()]);
    }

    public function save(Request $r, string $kind, string $locale, LegalDocuments $documents): RedirectResponse
    {
        $this->checked(fn () => $documents->save($kind, $locale, $r->all()));

        return redirect('/operator/legal?'.http_build_query(['kind' => $kind, 'document_locale' => $locale]))->with('status', 'Legal draft saved. Publication is a separate action.');
    }

    public function publish(Request $r, string $kind, string $locale, LegalDocuments $documents): RedirectResponse
    {
        $d = $r->validate(['version' => ['required', 'uuid'], 'publication_confirmed' => ['required', 'accepted']]);
        $this->checked(fn () => $documents->publish($kind, $locale, $d['version']));

        return back()->with('status', 'Legal document published. Publication is not a legal-review certification.');
    }

    public function restore(Request $r, string $kind, string $locale, string $revision, LegalDocuments $documents): RedirectResponse
    {
        $d = $r->validate(['version' => ['required', 'uuid']]);
        $this->checked(fn () => $documents->restore($kind, $locale, $d['version'], $revision));

        return back()->with('status', 'Legal version restored as a new draft.');
    }

    public function configure(Request $r, PrivacyPreferences $privacy): RedirectResponse
    {
        $this->checked(fn () => $privacy->configure($r->all()));

        return back()->with('status', 'Privacy configuration saved. New choices are required for optional tracking.');
    }

    public function show(Request $r, string $kind, LegalDocuments $documents): Response
    {
        $d = $r->validate(['document_locale' => ['sometimes', 'string', 'max:20'], 'revision' => ['sometimes', 'uuid']]);
        $document = $documents->published($kind, $d['document_locale'] ?? app()->getLocale(), $d['revision'] ?? null);
        abort_unless($document !== null, 404);

        return Inertia::render('privacy/document', ['document' => $document])->withViewData('robots', 'noindex');
    }
}
