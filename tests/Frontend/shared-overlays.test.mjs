import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
const dependencyRequire = createRequire(
    process.env.AIBLUE_TEST_DEPENDENCIES ??
        new URL('../../package.json', import.meta.url),
);
const { transform } = dependencyRequire('lightningcss');
const ts = dependencyRequire('typescript');
const rules = new Map();
const stylesheet = readFileSync(
    new URL('../../resources/css/interface.css', import.meta.url),
);
transform({
    filename: 'interface.css',
    code: stylesheet,
    errorRecovery: false,
    visitor: {
        Rule(rule) {
            if (rule.type !== 'style') return;
            for (const selector of rule.value.selectors) {
                const slot = selector.find(
                    (part) =>
                        part.type === 'attribute' &&
                        part.name === 'data-slot' &&
                        part.operation?.operator === 'equal',
                );
                if (!slot) continue;
                const previous = rules.get(slot.operation.value) ?? [];
                rules.set(slot.operation.value, [
                    ...previous,
                    ...rule.value.declarations.declarations,
                ]);
            }
        },
    },
});
function declarations(slot, property) {
    return (
        rules
            .get(slot)
            ?.filter(
                (declaration) =>
                    declaration.property === property ||
                    declaration.value?.propertyId?.property === property ||
                    declaration.value?.name === property,
            ) ?? []
    );
}

void test('both overlay primitives bound and contain their own scrolling using dynamic viewport height', () => {
    for (const slot of ['dialog-content', 'sheet-content']) {
        const bounds = JSON.stringify(declarations(slot, 'max-block-size'));
        assert.match(bounds, /"unit":"dvh","value":100/);
        assert.match(bounds, /"unit":"vh","value":100/);
        const overflow = declarations(slot, 'overflow');
        assert.ok(
            overflow.some(
                (declaration) =>
                    declaration.value.x === 'auto' &&
                    declaration.value.y === 'auto',
            ),
        );
        assert.match(
            JSON.stringify(declarations(slot, 'overscroll-behavior')),
            /contain/,
        );
    }
    assert.match(
        JSON.stringify(declarations('dialog-content', 'max-block-size')),
        /"unit":"rem","value":-2/,
    );
});

void test('overlay dismiss targets and heading clearance reuse the existing control token', () => {
    for (const slot of ['dialog-dismiss', 'sheet-dismiss']) {
        assert.match(
            JSON.stringify(declarations(slot, 'min-inline-size')),
            /--control-height/,
        );
        assert.match(
            JSON.stringify(declarations(slot, 'min-block-size')),
            /--control-height/,
        );
    }
    for (const slot of ['dialog-header', 'sheet-header']) {
        assert.match(
            JSON.stringify(declarations(slot, 'padding-inline-end')),
            /--control-height/,
        );
        assert.ok(declarations(slot, 'overflow-wrap').length > 0);
    }
});

void test('dismiss slot styling is bound to each real Radix close primitive, with consumer props preserved', () => {
    for (const kind of ['dialog', 'sheet']) {
        const source = ts.createSourceFile(
            kind + '.tsx',
            readFileSync(
                new URL(
                    `../../resources/js/components/ui/${kind}.tsx`,
                    import.meta.url,
                ),
                'utf8',
            ),
            ts.ScriptTarget.Latest,
            true,
            ts.ScriptKind.TSX,
        );
        const matches = [];
        let contentPreservesOverrides = false;
        function visit(node) {
            if (
                ts.isJsxOpeningElement(node) ||
                ts.isJsxSelfClosingElement(node)
            ) {
                if (node.tagName.getText(source).endsWith('Primitive.Close')) {
                    const slot = node.attributes.properties.find(
                        (property) =>
                            ts.isJsxAttribute(property) &&
                            property.name.getText(source) === 'data-slot',
                    );
                    if (
                        slot?.initializer &&
                        ts.isStringLiteral(slot.initializer) &&
                        slot.initializer.text === `${kind}-dismiss`
                    )
                        matches.push(node);
                }
                if (
                    node.tagName.getText(source).endsWith('Primitive.Content')
                ) {
                    contentPreservesOverrides = node.attributes.properties.some(
                        (property) =>
                            ts.isJsxSpreadAttribute(property) &&
                            property.expression.getText(source) === 'props',
                    );
                }
            }
            ts.forEachChild(node, visit);
        }
        visit(source);
        assert.equal(matches.length, 1);
        assert.equal(contentPreservesOverrides, true);
    }
});
