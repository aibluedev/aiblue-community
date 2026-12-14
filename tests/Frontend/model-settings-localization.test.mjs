import assert from 'node:assert/strict';
import fs from 'node:fs';
import crypto from 'node:crypto';
import test from 'node:test';
import ts from 'typescript';
import { catalogText } from '../../resources/js/lib/locale-catalog.ts';
const root = new URL('../../', import.meta.url);
const read = (name) => JSON.parse(fs.readFileSync(new URL(name, root), 'utf8'));
const source = read('lang/catalogs/community.source.json');
const index = read('lang/catalogs/packs.json');
const pairs = [];
for (const name of [
    'resources/js/ai/model-sync-controls.tsx',
    'resources/js/ai/model-approval-form.tsx',
    'resources/js/ai/provider-settings.tsx',
    'resources/js/ai/model-discovery-panel.tsx',
]) {
    const ast = ts.createSourceFile(
        name,
        fs.readFileSync(new URL(name, root), 'utf8'),
        ts.ScriptTarget.Latest,
        true,
        ts.ScriptKind.TSX,
    );
    function visit(node) {
        if (
            ts.isCallExpression(node) &&
            node.expression.getText(ast) === 't' &&
            node.arguments.length >= 2 &&
            node.arguments.slice(0, 2).every(ts.isStringLiteralLike)
        )
            pairs.push(node.arguments.slice(0, 2).map((n) => n.text));
        ts.forEachChild(node, visit);
    }
    visit(ast);
}
for (const locale of ['en', 'pt_BR', 'es'])
    await test(`actual model settings literal pairs have current ${locale} entries and pack integrity`, () => {
        const pack = read(`lang/packs/${locale}.json`);
        assert.equal(
            crypto
                .createHash('sha256')
                .update(
                    fs.readFileSync(new URL(`lang/packs/${locale}.json`, root)),
                )
                .digest('hex'),
            index[locale].sha256,
        );
        const data = {
            messages: pack.messages,
            aliases: { community: source.aliases },
        };
        assert.ok(pairs.length >= 68);
        for (const [en, pt] of pairs) {
            const key =
                source.aliases[`${en}\u0000${pt}`] ?? source.aliases[en];
            assert.ok(key, en);
            assert.ok(pack.messages.community[key]?.trim(), `${locale}: ${en}`);
            assert.equal(
                pack.source_hashes.community[key],
                crypto.createHash('sha256').update(en).digest('hex'),
            );
            assert.equal(
                catalogText(data, 'community', en, pt),
                pack.messages.community[key],
            );
        }
    });
