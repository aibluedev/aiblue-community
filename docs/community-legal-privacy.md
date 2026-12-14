# Community legal content and browser privacy

Status: local implementation under contract73; combined release and clean-install
acceptance remain separate. No documents or settings are published to the pilot.

## Operator workflow and scope

`/operator/legal` requires an active installation operator, verified account,
confirmed MFA and recent password authentication. Workspace administrators cannot
edit shared installation documents. Four fixed kinds: privacy, terms, cookies,
contact. Each enabled interface locale has separately authored legal content;
labels never translate legal text or make promises on behalf of the operator.

Create a private Markdown draft (200,000 Unicode characters,400,000 UTF-8 bytes),
title, change summary and timezone-qualified effective date. Optionally identify
a published source revision in another language. Preview uses the existing safe
Markdown renderer: no raw HTML, remote images, active protocols or execution.
Saving and explicit publication are separate. Restoration creates another draft;
optimistic version checks and a shared transaction lock prevent silent overwrite.
History is paginated20/page and immutable. Publisher approval is not legal review.
A future effective version does not displace current public wording early.

Public routes: `/legal/privacy`, `/legal/terms`, `/legal/cookies`, `/legal/contact`.
Use `document_locale` for content language and `revision` for an exact published
revision. Drafts and future-effective revisions cannot be read through these
routes. Fallback is requested content locale → installation default → English;
the displayed language/version and fallback are explicit. Translation source
changes are flagged without rewriting or automatically publishing the translation.
Previously published versions remain readable, including when their UI locale is
disabled. Public projections exclude operator identity IDs and private drafts.

Current Community has no active tenant public-domain legal resolver. All tenants
inherit installation-wide documents, resolved from the configured installation,
never a supplied tenant ID or arbitrary hostname. Tenant-specific publication is
not implied. aiBlue's commercial identity is not prefilled in another installation.

## Distinct Terms acceptance

An operator can require Terms for new accounts and independently request explicit
reacceptance by existing users. Enabling requires currently published Terms. The
new-account audience uses a locked user-ID cutoff, not a same-second timestamp
heuristic. No existing user receives an acceptance record automatically.

Registration and invitations validate an unchecked, explicit Terms choice and a
short-lived encrypted presentation proof bound to browser session, initiating
identity, exact published version and actual content language. Version changes,
wrong identity/session and tampering fail. Acceptance is inserted idempotently
with authenticated user, version, locale, content hash and server time. It does
not create a cookie choice, Privacy Notice consent or marketing subscription.

Existing users review at `/settings/privacy`. Read access, login, logout, account
recovery, security/MFA and privacy controls remain available; pending configured
Terms block other authenticated mutations with428 and a specific review URL.
There is no login redirect loop. Google/GitHub currently sign in or link only
existing identities and cannot create accounts; the same post-login mutation gate
applies after the existing MFA boundary. No additional provider scopes are added.

## Browser choices and tracking

`/privacy/preferences` works without an account. The persistent footer links it
from login, invitation, registration, application and public legal views. The
first-layer banner has equally styled Accept optional / Reject optional / Manage
controls. No optional purpose is enabled on a clean installation. With necessary
functions only, the preference view explains that no optional tracking is enabled.

The operator selects actual installed optional purposes; initial native purpose
is affiliate attribution. No fictional analytics/advertising categories, scripts,
pixels or vendors are installed. Optional tracking requires a current affirmative
browser choice, matching configuration version and exact declared inventory
fingerprint. Changed purpose/vendor/storage/duration metadata invalidates old
permissions until operator review and a new choice. Disabling the banner grants
nothing. Unknown/missing/stale choices fail closed. Necessary authentication,
CSRF, OAuth state and user-requested functions remain operational after rejection.

`aiblue_privacy` is an encrypted HttpOnly SameSite=Lax first-party cookie holding
an opaque random64-character identifier. Only its SHA256 is stored with choices,
configuration version, actual locale, action, predecessor and timestamps. No user
ID, full IP, user-agent or fingerprint is collected for this record. Choices apply
only to that browser; signing in does not merge anonymous choices with the account
or other devices. Configuration snapshots and exact Terms acceptances are separate.

Withdrawal immediately prevents subsequent controlled tracking and expires the
native HttpOnly affiliate cookie. It does not erase earlier financial/audit facts
or undo an already executed action. No previously rejected/untracked visit is
retroactively attributed; a visitor who later opts in must explicitly revisit the
referral link. No link, click, signup or browser success page proves a paid sale.
Operators retain their own payment accounts; no payouts are implemented here.

`App\Contracts\TrackingConsent` V1 is the server contract for trusted extensions.
Register actual optional purposes with a unique key, provider, description, storage
identifiers and duration, then require `allows(request(), purpose)` before effects.
`privacy/use-optional-tracking.ts` applies the corresponding browser projection
and cleanup on choice/configuration changes and SPA unmount. No remote script
loader is provided. Trusted PHP extensions are not sandboxed; source review must
reject integrations that bypass this contract. Third-party cookies on other
origins cannot generally be deleted by this application; none are installed here.

## Inventory and retention

`TrackingInventory` describes session/authentication, XSRF, the privacy choice,
language, appearance/sidebar/panel/history preferences and editor/chat/voice draft
recovery. These requested functional/security uses are deliberately distinguished
from optional attribution; they are not relabeled marketing. No cross-site tracking
is introduced by those keys. Operators must review their installed integrations
and relevant jurisdiction before deploying; this inventory is not a compliance
certification. Browser/local/session recovery stores have their existing lifecycle;
no user content is copied into consent records.

Anonymous browser-choice retention is explicitly configurable1–730days, default180
as a product setting, **not a statutory period**. `php artisan privacy:prune-expired`
uses database time and removes at most1000 expired anonymous rows per invocation; daily scheduler repeats
it. A database trigger rejects updates and deletion before expiry. It never deletes users, legal versions, Terms acceptances, provider records,
accounting holds or historical financial data. The operator must define appropriate
legal acceptance/account retention with its counsel; this increment does not
invent a legal retention obligation or silently destroy those records.

## Data and operations

Additive migration: `2026_11_04_040000_create_legal_and_privacy.php` creates
`privacy_settings`, immutable `privacy_config_versions`, `legal_documents`,
immutable `legal_document_versions`, `privacy_choices` and immutable
`legal_acceptances`. Apply through the existing migrator connection, not the
runtime role. No legacy record is rewritten. Back up the new tables with the
existing database backup. Rollback application code leaves additive tables and
records intact; do not destructively roll back migrations after publication.

Admin endpoints: GET `/operator/legal`, POST `/operator/legal/configuration`,
POST `/operator/legal/{kind}/{locale}/draft`, `/publish`, `/restore/{revision}`.
Browser choice: POST `/privacy/preferences` (CSRF, bounded throttling, versioned
choices). Authenticated acceptance: POST `/settings/privacy/terms`. Legal/privacy
responses are private/no-store, including public content combined with personal
browser state. No secrets, document evidence, Core or model reasoning enter these
services, public props or audit events.

## Regulatory grounding and limits

Consulted on4November2026:
- [Current LGPD at Câmara dos Deputados](https://www2.camara.leg.br/legin/fed/lei/2018/lei-13709-14-agosto-2018-787077-normaatualizada-pl.html): processing requires an applicable legal basis; consent has distinct conditions, and transparency remains necessary. Planalto's supplied endpoint refused automated access.
- [ANPD cookie guidance](https://www.gov.br/anpd/pt-br/centrais-de-conteudo/materiais-educativos-e-publicacoes/guia-orientativo-cookies-e-protecao-de-dados-pessoais.pdf/@@display-file/file): cookie purpose, necessity and clear user choices matter; following this guide alone does not establish compliance.
- [GDPR text](https://eur-lex.europa.eu/legal-content/EN/TXT/?uri=CELEX:32016R0679) was located in the official index; full automated retrieval required a browser challenge. [European Commission guidance](https://commission.europa.eu/law/law-topic/data-protection/information-business-and-organisations/legal-grounds-processing-data_en) was consulted for legal-basis/consent principles. This record does not claim full text retrieval from the blocked endpoint.
- [EDPB cookie-banner taskforce report](https://www.edpb.europa.eu/system/files/2023-01/edpb_20230118_report_cookie_banner_taskforce_en.pdf): positive choices, accessible refusal/withdrawal and accurate necessity classifications inform this conservative product design. It is regulator guidance, not a certification or a substitute for applicable national ePrivacy rules.

Equal prominence, optional-off defaults, no automatic translation, no account
merging and the retention bounds are configurable product choices, not universal
claims about legal requirements. Language does not determine jurisdiction. No IP
geolocation, ANPD approval, automatic GDPR certification, universal consent basis,
marketing platform or paid consent service is introduced.
