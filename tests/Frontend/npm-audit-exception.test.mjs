import assert from 'node:assert/strict';
import { test } from 'node:test';

import { verifyException } from '../../scripts/audit-frontend.mjs';

const advisory = 'GHSA-fc5q-39xc-vjpf';
const packages = {
    'node_modules/picomatch': { version: '4.0.7' },
    'node_modules/vite-plugin-full-reload/node_modules/picomatch': {
        version: '2.3.2',
    },
};
const official = {
    ghsa_id: advisory,
    withdrawn_at: null,
    vulnerabilities: [
        {
            package: { ecosystem: 'npm', name: 'picomatch' },
            first_patched_version: null,
        },
    ],
};
const now = Date.parse('2026-11-18T00:00:00Z');

function audit(others = {}) {
    const vulnerabilities = {
        picomatch: {
            name: 'picomatch',
            via: [
                {
                    dependency: 'picomatch',
                    name: 'picomatch',
                    url: `https://github.com/advisories/${advisory}`,
                    range: '<=4.0.7',
                    severity: 'high',
                },
            ],
            nodes: Object.keys(packages),
        },
        test_tool: { name: 'test_tool', via: ['picomatch', 'test_ui'] },
        test_ui: { name: 'test_ui', via: ['test_tool'] },
        ...others,
    };
    return {
        auditReportVersion: 2,
        vulnerabilities,
        metadata: {
            vulnerabilities: { total: Object.keys(vulnerabilities).length },
        },
    };
}

await test('allows only the exact picomatch finding and its dependent findings', () => {
    assert.doesNotThrow(() =>
        verifyException(audit(), packages, official, '4.0.7', now),
    );
});

await test('a second advisory or unrelated circular chain fails the gate', () => {
    const another = { url: 'https://github.com/advisories/another' };
    const report = audit({ other: { name: 'other', via: [another] } });
    assert.throws(
        () => verifyException(report, packages, official, '4.0.7', now),
        /Additional advisory/,
    );
    assert.throws(
        () =>
            verifyException(
                audit({
                    other: { name: 'other', via: ['other'] },
                }),
                packages,
                official,
                '4.0.7',
                now,
            ),
        /Unexplained/,
    );
});

await test('expiry, lock changes and a patch or newer registry release retire the exception', () => {
    const fixed = structuredClone(official);
    fixed.vulnerabilities[0].first_patched_version = '4.0.8';
    assert.throws(
        () => verifyException(audit(), packages, fixed, '4.0.7', now),
        /upgrade/,
    );
    assert.throws(
        () => verifyException(audit(), packages, official, '4.0.8', now),
        /newer/,
    );
    assert.throws(
        () =>
            verifyException(
                audit(),
                packages,
                official,
                '4.0.7',
                Date.parse('2026-11-25T03:00:00Z'),
            ),
        /expired/,
    );
    assert.throws(() => verifyException(audit(), {}, official, '4.0.7', now));
});
