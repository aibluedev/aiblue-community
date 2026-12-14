# Community UI language packs

Language packs are public interface text, never project instructions, user data,
legal documents or Core runtime contents. The installed source catalog and shipped
JSON bases are separate from database-managed overrides. Publishing labels does
not change a project's response language, provider selection, currency or budget.

## Operator workflow

The bottom profile menu contains personal language preferences. Installation
operators manage **Administration → Languages and Translations** at
`/operator/languages`; verified identity, administrator MFA and recent password
confirmation are required. Workspace administrators cannot edit shared labels.

1. Select a catalog and export the complete catalog or only missing entries.
2. Translate plain JSON values; preserve keys, namespace and placeholders exactly.
3. Upload for a validation preview. Saving imports creates an immutable draft,
   merging nonblank entries into the existing draft. Absent/blank import entries
   preserve saved wording. To clear a value, use the explicit text editor.
4. Review source changes, missing/obsolete entries and metadata. Save edited pages
   before leaving; stale writes fail rather than overwriting another session.
5. Explicitly review and publish, optionally enabling the locale. Drafts never
   become user-visible merely because they were imported or saved.
6. Restore any recorded version into a new draft, review and publish separately.
   Both the entry list (50/page) and history (20/page) are paginated.

English recovery and the current installation default cannot be disabled. A
stored personal preference is preserved when its language is disabled; the
installation default is used until that language is enabled again. Published
fallbacks are cycle-checked. Resolution is selected locale → its declared fallback
chain → installation default → English/current source. Empty or obsolete entries
do not overwrite fallback text. Source hashes flag wording for review; incompatible
new placeholders fall back safely while the old custom wording remains editable.

## JSON contract, version 1

```json
{
  "schema_version": 1,
  "catalog_version": 1,
  "locale": "es",
  "native_name": "Español",
  "direction": "ltr",
  "fallback": "en",
  "messages": {"community": {}},
  "source_hashes": {"community": {}}
}
```

Use the exported file as the working template; it supplies actual stable keys,
source references and SHA-256 values. For each message, its `source_hashes` value
is the SHA-256 of the current source text, not the translation. Empty entries
are missing translations. Locale IDs use Laravel-compatible underscores:
`pt_BR`, `zh_CN`, optional script/region such as `zh_Hans_CN`. Native names are
text, direction is `ltr` or `rtl`, fallback is an installed locale or `null`.

Imports are UTF-8, at most 2 MiB, depth16, 40,000 structural/string tokens,
12,000 Unicode characters/message. Decoded duplicate keys, unexpected fields or
namespaces, filesystem paths, wrong types/hashes, active HTML/Markdown destinations,
changed placeholder multiplicity/case and unsupported message expressions fail.
No uploaded PHP, JS, templates or commands execute. Unknown keys in a registered
namespace remain obsolete and retained. Removed extension namespaces can round-trip
only as their exact previously saved data; they are not executable/active catalogs.

`:name` and `{name}` replacements remain literal text. Existing Laravel choice
strings use Laravel's selector; imports cannot add ICU code or silently change
branch grammar. UI code uses the shared `useT` hook, legacy PT/EN aliases or
semantic keys, and native Intl locale formatting. User content is never translated.

## Trusted extensions and contributors

Trusted installed modules register their own unique namespace through
`App\Contracts\LanguageCatalogs::register(namespace, messages, aliases)` during
application setup. They cannot replace `community` or another namespace. JSON
contributors provide values only; they cannot register arbitrary module code.
Deactivating a module preserves its previous translations as obsolete data.

For application maintainers, `scripts/localization-catalog.mjs` harvests original
source labels and preserves compatibility aliases. `scripts/export-framework-language.php`
flattens the installed licensed Laravel sources; see `lang/catalogs/NOTICE.md`.
Run the generator inside the development container with the locked Vite+ formatter available. It formats generated JSON before calculating shipped package checksums, so the full formatting gate and byte hashes agree. Never run a user-imported script
or regenerate operator DB overrides. Review source changes and commit bases with
catalog compatibility metadata. Catalog coverage is a count, not linguistic QA.

The initial identities are en, pt_BR, es, fr, it, de, ru, ar, hi, zh_CN. Only en
and pt_BR ship enabled at this checkpoint. The other eight are partial starter
packs disabled pending explicit operator review/publication; missing entries use
fallback. Their presence does not imply complete/native-speaker translations.

## Before database setup

The existing `python3 scripts/configure-local.py --list-locales` lists enabled
shipped catalogs without creating an environment or reading a database. Use
`--locale en` or `--locale pt_BR` to create a new local environment. It writes
`AIBLUE_INSTALLER_LOCALE`, private fresh secrets and mode0600; an existing `.env`
is never overwritten or printed. The helper checks the same shipped JSON hashes,
not a competing setup-only catalog. It is a local setup helper, not evidence that
an installable distribution has passed clean installation or release gates.

## Acceptance status

Implementation and focused synthetic/browser verification are recorded under contract71.
Focused synthetic tests do not prove ten-language completeness, native linguistic
review, native linguistic quality or clean-package installation. Arabic RTL browser observations are recorded separately. See the contract
and evidence record for executed results. No external translation/model service,
private Core, commercial license, signing or pilot deployment is required here.
