import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { createHash } from 'node:crypto';
import {
    connectorHref,
    choosingConnectorProject,
} from '../../resources/js/connectors/navigation.ts';
import {
    filterCatalog,
    connectionAction,
    browseRequest,
    connectionState,
} from '../../resources/js/connectors/catalog.ts';
const entries = [
    {
        id: 'google_drive',
        name: 'Google Drive',
        category: 'documents',
        description: 'drive',
        license: 'included',
        configured: true,
        planned: false,
    },
    {
        id: 'github',
        name: 'GitHub',
        category: 'development',
        description: 'github',
        license: 'included',
        configured: false,
        planned: false,
    },
    {
        id: 'slack',
        name: 'Slack',
        category: 'collaboration',
        description: 'slack',
        license: 'commercial',
        configured: false,
        planned: true,
    },
];
await test('catalog searches localized descriptions and categories without changing entitlement or connection state', () => {
    const describe = (k) => (k === 'drive' ? 'Documentos escolhidos' : k);
    assert.deepEqual(
        filterCatalog(entries, ' ESCOLHIDOS ', 'all', describe).map(
            (e) => e.id,
        ),
        ['google_drive'],
    );
    assert.deepEqual(
        filterCatalog(entries, '', 'development', describe).map((e) => e.id),
        ['github'],
    );
    assert.equal(connectionState(entries[0]), 'not_connected');
    assert.equal(connectionState(entries[1]), 'setup_required');
    assert.equal(connectionState(entries[2]), 'coming_soon');
    assert.equal(connectionState(entries[0], { status: 'expired' }), 'expired');
    assert.equal(entries[0].license, 'included');
});
await test('all connector labels use JSON packs and English/Portuguese catalog keys resolve', () => {
    const source = JSON.parse(
        readFileSync(
            new URL(
                '../../lang/catalogs/community.source.json',
                import.meta.url,
            ),
        ),
    );
    for (const locale of ['en', 'pt_BR']) {
        const pack = JSON.parse(
            readFileSync(
                new URL(`../../lang/packs/${locale}.json`, import.meta.url),
            ),
        );
        for (const key of Object.keys(source.messages).filter(
            (k) => k.startsWith('connectors.') || k.startsWith('composer.'),
        )) {
            assert.equal(
                pack.source_hashes.community[key],
                createHash('sha256').update(source.messages[key]).digest('hex'),
                `source hash ${locale}:${key}`,
            );
            assert.equal(
                typeof pack.messages.community[key],
                'string',
                `${locale}:${key}`,
            );
        }
    }
});

await test('expiry and revocation actions require reconnection and never imply automatic renewal', () => {
    for (const status of ['expired', 'authorization_required', 'disconnected'])
        assert.equal(
            connectionAction(entries[0], { status }),
            'connectors.reconnect',
        );
    assert.equal(
        connectionAction(entries[0], { status: 'connected' }),
        'connectors.manage',
    );
    assert.equal(connectionAction(entries[1]), 'connectors.setup');
    const pack = JSON.parse(
        readFileSync(new URL('../../lang/packs/en.json', import.meta.url)),
    ).messages.community;
    assert.match(
        pack['connectors.drive_description'],
        /PDF, DOCX and compatible DOC/,
    );
    assert.match(
        pack['connectors.github_description'],
        /Issues, pull requests, workflows and code execution are not supported/,
    );
    assert.match(
        pack['connectors.drive_expiration'],
        /automatic renewal is not available/,
    );
    assert.match(
        pack['connectors.roadmap_notice'],
        /Google Calendar, Notion, then Slack.*Availability and supported actions/,
    );
});

await test('selection steps omit unused empty IDs and retain an explicit supported root path', () => {
    const empty = { installation: '', repository: '', directory: '' };
    assert.deepEqual(browseRequest('installations', empty), {
        kind: 'installations',
    });
    assert.deepEqual(
        browseRequest('repositories', empty, { installation: '7' }),
        { kind: 'repositories', installation: '7' },
    );
    assert.deepEqual(browseRequest('files', { ...empty, repository: '42' }), {
        kind: 'files',
        repository: '42',
        path: '',
    });
    assert.deepEqual(
        browseRequest(
            'files',
            { ...empty, repository: '42' },
            { path: 'docs', page: 2 },
        ),
        { kind: 'files', path: 'docs', page: 2, repository: '42' },
    );
});

await test('connector navigation requires explicit scope before reaching project accounts', () => {
    const a = { tenant_id: 'tenant-a', id: 'workspace-a' };
    const b = { tenant_id: 'tenant-b', id: 'workspace-b' };
    assert.equal(connectorHref(), '/dashboard?entry=connectors');
    assert.equal(
        connectorHref(a),
        '/tenants/tenant-a/workspaces/workspace-a/projects?entry=connectors',
    );
    assert.equal(
        connectorHref(a, { id: 'project-one' }),
        '/tenants/tenant-a/workspaces/workspace-a/projects/project-one/connectors',
    );
    assert.equal(
        connectorHref(b, { id: 'project-two' }),
        '/tenants/tenant-b/workspaces/workspace-b/projects/project-two/connectors',
    );
    assert.equal(choosingConnectorProject('/dashboard?entry=connectors'), true);
    assert.equal(choosingConnectorProject('/dashboard?entry=other'), false);
    assert.equal(choosingConnectorProject('/dashboard'), false);
});

await test('official Calendar is one localized connector with independent entitlement and provider connection states', () => {
    const entry = {
        id: 'google_calendar',
        name: 'Google Calendar',
        nameKey: 'connectors.calendar_name',
        category: 'collaboration',
        description: 'calendar',
        license: 'commercial',
        planned: false,
        configured: true,
        entitlement: 'required',
        connection_status: 'expired',
        href: '/tenants/t/workspaces/w/projects/p/connectors/official/google_calendar',
    };
    assert.equal(connectionState(entry), 'expired');
    assert.equal(connectionAction(entry), 'connectors.open_official');
    assert.equal(
        filterCatalog([entry], 'Agenda', 'all', (key) =>
            key === 'connectors.calendar_name' ? 'Google Agenda' : key,
        ).length,
        1,
    );
    assert.equal(entry.entitlement, 'required');
    assert.equal(connectionState({ ...entry, planned: true }), 'coming_soon');
});
