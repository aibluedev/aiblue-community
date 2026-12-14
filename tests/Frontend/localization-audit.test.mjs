import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import os from 'node:os';
import crypto from 'node:crypto';
import { test } from 'node:test';
import { auditLocalization } from '../../scripts/localization-audit.mjs';
const hash = (value) => crypto.createHash('sha256').update(value).digest('hex');
function fixture(t, ui, alter = () => {}) {
    const root = fs.mkdtempSync(
        path.join(os.tmpdir(), 'aiblue-localization-audit-'),
    );
    t.after(() => fs.rmSync(root, { recursive: true, force: true }));
    const write = (file, data) => {
        fs.mkdirSync(path.dirname(path.join(root, file)), { recursive: true });
        fs.writeFileSync(
            path.join(root, file),
            typeof data === 'string' ? data : JSON.stringify(data),
        );
    };
    write('resources/js/sample.tsx', ui);
    write('lang/catalogs/community.source.json', {
        messages: { known: 'Known' },
        aliases: { Known: 'known' },
    });
    const index = {};
    for (const locale of ['en', 'pt_BR', 'es']) {
        const pack = {
            locale,
            messages: {
                community: { known: locale === 'en' ? 'Known' : 'Translated' },
            },
            source_hashes: { community: { known: hash('Known') } },
        };
        alter(locale, pack);
        const raw = JSON.stringify(pack);
        write(`lang/packs/${locale}.json`, raw);
        index[locale] = {
            enabled: locale !== 'es',
            review_status: 'fixture_only_not_linguistic_acceptance',
            sha256: hash(raw),
        };
    }
    write('lang/catalogs/packs.json', index);
    return { root, write };
}
function digestTree(root) {
    function visit(dir) {
        return fs
            .readdirSync(dir, { withFileTypes: true })
            .sort((a, b) => a.name.localeCompare(b.name, 'en'))
            .flatMap((item) =>
                item.isDirectory()
                    ? visit(path.join(dir, item.name))
                    : [
                          [
                              path.relative(root, path.join(dir, item.name)),
                              hash(fs.readFileSync(path.join(dir, item.name))),
                          ],
                      ],
            );
    }
    return visit(root);
}

await test('audit recognizes actual public translation factories, local aliases and first literal with variables', (t) => {
    const { root, write } = fixture(
        t,
        `import {useT as useText} from '@/platform/i18n';
        import {useUiText} from '@/platform/ui-localization';
        function Page(){const translate=useText();const local=translate;const ui=useUiText();
        local('New label', undefined, {count:1});ui('Known');
        return <div>{translate(true?'Alpha':'Beta',true?'Alfa':'Beta')}</div>;}`,
    );
    write('resources/js/wayfinder/index.ts', `t('Generated helper');`);
    const result = auditLocalization(root);
    assert.equal(result.summary.literal_calls, 4);
    assert.deepEqual(
        result.source_additions.map((row) => row.source),
        ['New label', 'Alpha', 'Beta'],
    );
    assert.equal(
        result.source_additions[0].locations[0].file,
        'resources/js/sample.tsx',
    );
    assert.equal(result.source_additions[1].portuguese_fallback, 'Alfa');
    assert.deepEqual(result.source_additions[0].missing_locales, [
        'en',
        'es',
        'pt_BR',
    ]);
});

await test('same translator variable in different scopes does not conflate extension and Community catalogs', (t) => {
    const { root } = fixture(
        t,
        `import {useT} from '@/platform/i18n';
        function Extension(){const t=useT('billing');return t('Extension label');}
        function Community(){const t=useT();return t('Community label');}
        function Dynamic(){const t=useT(namespace);return t('Unresolved namespace');}`,
    );
    const result = auditLocalization(root);
    assert.equal(result.calls[0].status, 'runtime_namespace_unassessed');
    assert.equal(result.calls[0].namespace, 'billing');
    assert.deepEqual(
        result.source_additions.map((row) => row.source),
        ['Community label'],
    );
    assert.equal(result.dynamic_calls[0].kind, 'dynamic_namespace');
});

await test('accessible/display literals are review candidates without double counting or automatic registration', (t) => {
    const { root } = fixture(
        t,
        `import {useT} from '@/platform/i18n';
        function Page(){const t=useT();return <><input aria-label="Native label" title={'Tooltip'} placeholder={t('Known')}/><p>Review this text</p></>;}`,
    );
    const result = auditLocalization(root);
    assert.equal(result.summary.unregistered_calls, 0);
    assert.equal(result.raw_ui_review.length, 3);
    assert.deepEqual(
        result.raw_ui_review.map((row) => row.literal),
        ['Native label', 'Tooltip', 'Review this text'],
    );
    assert.equal(result.raw_ui_review[0].attribute, 'aria-label');
});

await test('pack missing, stale and obsolete states are distinct; extension namespaces and operator state are not guessed', (t) => {
    const { root } = fixture(t, '<p/>', (locale, pack) => {
        if (locale === 'es') delete pack.messages.community.known;
        if (locale === 'pt_BR') {
            pack.source_hashes.community.known = hash('Old source');
            pack.messages.community.obsolete = 'Historical';
            pack.messages.billing = { preserved: 'Extension-owned' };
        }
    });
    const result = auditLocalization(root);
    assert.equal(result.coverage.es.missing, 1);
    assert.equal(result.coverage.es.enabled, false);
    assert.equal(result.coverage.pt_BR.changed, 1);
    assert.equal(result.coverage.pt_BR.obsolete, 1);
    assert.deepEqual(result.coverage.pt_BR.runtime_extension_namespaces, [
        'billing',
    ]);
    assert.deepEqual(
        result.catalog_entries.map((row) => row.state),
        ['missing', 'changed', 'obsolete'],
    );
    assert.equal(result.integrity_issues.length, 0);
    assert.match(result.operator_state_status, /Not queried/);
});

await test('repeated audit is deterministic and leaves every source/catalog byte intact; index mismatches remain visible', (t) => {
    const { root, write } = fixture(t, '<p>Static</p>');
    const metadata = JSON.parse(
        fs.readFileSync(path.join(root, 'lang/catalogs/packs.json'), 'utf8'),
    );
    metadata.en.sha256 = '0'.repeat(64);
    write('lang/catalogs/packs.json', metadata);
    const before = digestTree(root);
    const first = auditLocalization(root),
        second = auditLocalization(root);
    assert.deepEqual(first, second);
    assert.deepEqual(digestTree(root), before);
    assert.deepEqual(first.integrity_issues, [
        { locale: 'en', issue: 'shipped_digest_mismatch' },
    ]);
});

await test('feedback and framework definitions detect changed sources even when the UI translates a dynamic error code', (t) => {
    const { root, write } = fixture(
        t,
        `import {useT} from '@/platform/i18n';function Page(){const t=useT();return t(error.code);}`,
    );
    write('lang/catalogs/community.source.json', {
        messages: { known: 'Known' },
        aliases: { Known: 'known', failure_code: 'known' },
    });
    write(
        'resources/js/platform/i18n.ts',
        `const sourceMessages = {new_code:'New validation error',failure_code:'Changed validation error'};`,
    );
    write('lang/catalogs/framework-source.json', {
        'validation.fixture': 'Original framework validation fixture',
    });
    const result = auditLocalization(root);
    assert.equal(result.summary.unregistered_calls, 0);
    assert.equal(result.source_definitions.length, 3);
    assert.equal(result.summary.changed_or_missing_source_definitions, 3);
    const changed = result.source_additions.find(
        (row) => row.registration_state === 'source_changed',
    );
    assert.deepEqual(changed.missing_locales, []);
    assert.deepEqual(changed.changed_source_locales, ['en', 'es', 'pt_BR']);
    assert.ok(
        result.source_additions.some(
            (row) =>
                row.proposed_key === 'feedback.new_code' &&
                row.source_alias === 'new_code',
        ),
    );
    assert.ok(
        result.source_additions.some(
            (row) =>
                row.proposed_key === 'known' &&
                row.registration_state === 'source_changed',
        ),
    );
    assert.ok(
        result.source_additions.some(
            (row) => row.proposed_key === 'framework.validation.fixture',
        ),
    );
});
