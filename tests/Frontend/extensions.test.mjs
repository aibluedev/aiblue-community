import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createHash } from 'node:crypto';
import {
    selectProducts,
    productAction,
    connectorConnectionLabel,
    canOpenConfiguration,
} from '../../resources/js/extensions/catalog.ts';

const free = {
    id: 'connector.github',
    name: 'GitHub',
    category: 'connector',
    included: true,
    planned: false,
    code_available: true,
    registered: false,
    active: false,
    entitled: null,
};
const paid = {
    ...free,
    id: 'official.billing',
    name: 'Installation Billing',
    category: 'administration',
    included: false,
    code_available: false,
};
void test('discovery and owned filters preserve free use and separate code, rights and activation', () => {
    assert.equal(productAction(free), 'extensions.configure');
    assert.equal(productAction(paid), 'extensions.update_required');
    assert.equal(
        productAction({ ...paid, code_available: true }),
        'extensions.right_required',
    );
    assert.equal(
        productAction({ ...paid, code_available: true, entitled: true }),
        'extensions.register',
    );
    assert.equal(
        productAction({
            ...paid,
            code_available: true,
            entitled: true,
            registered: true,
        }),
        'extensions.activate',
    );
    assert.equal(
        productAction({
            ...paid,
            code_available: true,
            entitled: true,
            registered: true,
            active: true,
        }),
        'extensions.deactivate',
    );
    assert.deepEqual(selectProducts([free, paid], '', '', true), [free]);
    assert.deepEqual(
        selectProducts([free, paid], 'billing', 'administration', false),
        [paid],
    );
    assert.deepEqual(
        selectProducts([free, paid], 'github', 'skill', false),
        [],
    );
});
void test('every center label is in the JSON English and Portuguese catalogs', () => {
    const ui = [
        '../../resources/js/pages/extensions/index.tsx',
        '../../resources/js/extensions/hosted-selection.tsx',
    ]
        .map((path) => readFileSync(new URL(path, import.meta.url), 'utf8'))
        .join('\n');
    for (const locale of ['en', 'pt_BR']) {
        const pack = JSON.parse(
            readFileSync(
                new URL(`../../lang/packs/${locale}.json`, import.meta.url),
                'utf8',
            ),
        ).messages.community;
        for (const [, key] of ui.matchAll(/['"](extensions\.[a-z_]+)['"]/g))
            assert.ok(pack[key], `${locale}:${key}`);
    }
});

void test('shipped language hashes match actual JSON bytes after adding center labels', () => {
    const index = JSON.parse(
        readFileSync(
            new URL('../../lang/catalogs/packs.json', import.meta.url),
            'utf8',
        ),
    );
    for (const [locale, meta] of Object.entries(index)) {
        const bytes = readFileSync(
            new URL(`../../lang/packs/${locale}.json`, import.meta.url),
        );
        assert.equal(
            createHash('sha256').update(bytes).digest('hex'),
            meta.sha256,
            locale,
        );
    }
});

void test('translated connector names are searchable without losing canonical search or scope filters', () => {
    const calendar = {
        ...paid,
        id: 'official.connector.google_calendar',
        name: 'Google Calendar',
        nameKey: 'connectors.calendar_name',
        category: 'connector',
        project_entitlement: 'active',
    };
    const localized = (p) =>
        p.nameKey === 'connectors.calendar_name' ? 'Agenda do Google' : p.name;
    assert.deepEqual(
        selectProducts(
            [free, calendar],
            'agenda',
            'connector',
            false,
            localized,
        ),
        [calendar],
    );
    assert.deepEqual(
        selectProducts(
            [free, calendar],
            'calendar',
            'connector',
            false,
            localized,
        ),
        [calendar],
    );
    assert.deepEqual(
        selectProducts([free, calendar], 'agenda', 'skill', false, localized),
        [],
    );
    assert.deepEqual(selectProducts([calendar], '', '', true, localized), [
        calendar,
    ]);
    assert.equal(
        calendar.entitled,
        null,
        'Project availability must not manufacture privileged right metadata',
    );
});

void test('external connection presentation uses coarse safe states, independently of product rights', () => {
    const delegated = {
        ...paid,
        configuration: '/authorized-project/connector',
        configuration_available: true,
        code_available: true,
        entitled: null,
        active: false,
    };
    assert.equal(
        canOpenConfiguration(delegated),
        true,
        'Delegated management must not require installation administration',
    );
    assert.equal(
        canOpenConfiguration({ ...delegated, configuration_available: false }),
        false,
    );
    assert.equal(
        canOpenConfiguration({ ...delegated, code_available: false }),
        false,
    );
    assert.equal(
        canOpenConfiguration({
            ...delegated,
            configuration_available: false,
            active: true,
            entitled: false,
        }),
        false,
    );
    assert.equal(
        canOpenConfiguration({
            ...delegated,
            configuration_available: false,
            active: true,
            entitled: true,
        }),
        false,
        'Installation-level activation cannot override a restricted project catalog entry',
    );
    assert.equal(
        connectorConnectionLabel('restricted'),
        'extensions.connection_restricted',
    );
    assert.equal(
        connectorConnectionLabel('connected'),
        'extensions.connection_connected',
    );
    assert.equal(
        connectorConnectionLabel('authorization_required'),
        'extensions.connection_review',
    );
    assert.equal(
        connectorConnectionLabel('not_connected'),
        'extensions.connection_not_connected',
    );
    assert.equal(
        connectorConnectionLabel('untrusted private provider error'),
        'extensions.connection_unknown',
    );
    for (const locale of ['en', 'pt_BR']) {
        const pack = JSON.parse(
            readFileSync(
                new URL(`../../lang/packs/${locale}.json`, import.meta.url),
                'utf8',
            ),
        ).messages.community;
        for (const status of [
            'restricted',
            'connected',
            'authorization_required',
            'not_connected',
            undefined,
        ]) {
            assert.ok(
                pack[connectorConnectionLabel(status)],
                `${locale}:${status}`,
            );
        }
    }
});
