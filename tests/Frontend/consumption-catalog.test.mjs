import assert from 'node:assert/strict';
import test from 'node:test';
import fs from 'node:fs';
import crypto from 'node:crypto';
const json = (p) =>
    JSON.parse(fs.readFileSync(new URL('../../' + p, import.meta.url), 'utf8'));
const stable = (x) =>
        Array.isArray(x)
            ? x.map(stable)
            : x && typeof x === 'object'
              ? Object.fromEntries(
                    Object.keys(x)
                        .sort()
                        .map((k) => [k, stable(x[k])]),
                )
              : x,
    hash = (x) =>
        crypto
            .createHash('sha256')
            .update(
                typeof x === 'string' || Buffer.isBuffer(x)
                    ? x
                    : JSON.stringify(stable(x)),
            )
            .digest('hex');
const baseline = json('tests/Fixtures/consumption-catalog-baseline.json'),
    source = json('lang/catalogs/community.source.json'),
    select = (o) =>
        Object.fromEntries(
            Object.entries(o).filter(([k]) => baseline.new_keys.includes(k)),
        );
void test('notice keys preserve their approved source, aliases and PT/EN translations', () => {
    assert.equal(baseline.new_keys.length, 9);
    assert.equal(hash(select(source.messages)), baseline.source_messages);
    assert.equal(
        hash(
            Object.fromEntries(
                Object.entries(source.aliases).filter(([, k]) =>
                    baseline.new_keys.includes(k),
                ),
            ),
        ),
        baseline.source_aliases,
    );
    for (const locale of ['en', 'pt_BR']) {
        const pack = json('lang/packs/' + locale + '.json');
        assert.equal(
            hash(select(pack.messages.community)),
            baseline[locale].messages,
        );
        assert.equal(
            hash(select(pack.source_hashes.community)),
            baseline[locale].source_hashes,
        );
        for (const k of baseline.new_keys) {
            assert.ok(pack.messages.community[k]);
            assert.equal(
                pack.source_hashes.community[k],
                hash(source.messages[k]),
            );
        }
    }
});
void test('all shipped pack byte checksums and source totals match the maintained registry', () => {
    for (const [locale, meta] of Object.entries(
        json('lang/catalogs/packs.json'),
    )) {
        const raw = fs.readFileSync(
            new URL('../../lang/packs/' + locale + '.json', import.meta.url),
        );
        assert.equal(hash(raw), meta.sha256);
        assert.equal(meta.total, Object.keys(source.messages).length);
    }
});
