import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createHash } from 'node:crypto';
import test from 'node:test';
import vm from 'node:vm';
import ts from 'typescript';
import { jsx, jsxs } from 'react/jsx-runtime';

const root = new URL('../../', import.meta.url);
const corpus = new URL('tests/Frontend/fixtures/rich-response/', root);
const original = (name, sha) => {
    const bytes = readFileSync(new URL(name, corpus));
    assert.equal(createHash('sha256').update(bytes).digest('hex'), sha);
    return bytes.toString();
};
const projected = original(
    'expected-text/table.md',
    '66b137778b7be1888b458ceef063b7edbedbc848e41a4cf202e70e72f8468bd9',
);
const wire =
    '```aiblue-rich\n' +
    original(
        'valid/table.json',
        'e3f991fb438d5da3415cff17c8993c54c7f541c1f1eece3bdd04c35df9927714',
    ) +
    '\n```';
const source = readFileSync(
    process.env.AIBLUE_COPY_SOURCE ??
        new URL('resources/js/ai/copy-message.tsx', root),
    'utf8',
);
const code = ts.transpileModule(source, {
    compilerOptions: {
        module: ts.ModuleKind.CommonJS,
        target: ts.ScriptTarget.ES2022,
        jsx: ts.JsxEmit.ReactJSX,
    },
}).outputText;
const flush = async () => {
    for (let i = 0; i < 16; i++) await Promise.resolve();
};
const deferred = () => {
    let resolve, reject;
    const promise = new Promise((a, b) => {
        resolve = a;
        reject = b;
    });
    return { promise, resolve, reject };
};
// Execute the actual component's event handlers with deterministic hook storage.
// UI wrappers and clipboard/API interfaces are controlled; no browser or HTTP is started.
function harness({ clipboard, loadContent, content = wire } = {}) {
    const states = [],
        refs = [],
        exports = {},
        writes = [];
    let stateAt,
        refAt,
        props = { content, pt: false, loadContent };
    vm.runInNewContext(code, {
        exports,
        navigator: {
            clipboard:
                clipboard === null
                    ? undefined
                    : {
                          writeText: async (text) => {
                              writes.push(text);
                              return clipboard?.(text);
                          },
                      },
        },
        require(name) {
            if (name === 'react')
                return {
                    useRef(initial) {
                        const i = refAt++;
                        refs[i] ??= { current: initial };
                        return refs[i];
                    },
                    useState(initial) {
                        const i = stateAt++;
                        if (!(i in states)) states[i] = initial;
                        return [
                            states[i],
                            (value) => {
                                states[i] = value;
                            },
                        ];
                    },
                };
            if (name === 'react/jsx-runtime') return { jsx, jsxs };
            if (name === '@/platform/i18n') return { useT: () => (en) => en };
            if (name === 'lucide-react')
                return { Copy: 'copy-icon', Check: 'check-icon' };
            if (name === '@/components/ui/button') return { Button: 'button' };
            if (name === '@/components/ui/tooltip')
                return {
                    Tooltip: 'div',
                    TooltipTrigger: 'div',
                    TooltipContent: 'div',
                };
            throw new Error(`Unexpected component dependency ${name}`);
        },
    });
    const render = (next = {}) => {
        props = { ...props, ...next };
        stateAt = 0;
        refAt = 0;
        return exports.default(props);
    };
    const findAll = (tree, type) => {
        if (Array.isArray(tree))
            return tree.flatMap((node) => findAll(node, type));
        if (!tree || typeof tree !== 'object') return [];
        return [
            ...(tree.type === type ? [tree] : []),
            ...findAll(tree.props?.children, type),
        ];
    };
    return {
        render,
        writes,
        findAll,
        click: () => findAll(render(), 'button')[0].props.onClick(),
    };
}
const rejected = async () => {
    throw new Error('SYNTHETIC_PRIVATE_CLIPBOARD_FAILURE');
};

await test('RRE-D02 exact component exposes authorized original projection as readonly selectable fallback after clipboard denial', async () => {
    let reads = 0;
    const h = harness({
        clipboard: rejected,
        loadContent: async () => {
            reads++;
            return projected;
        },
    });
    h.click();
    await flush();
    const tree = h.render(),
        fields = h.findAll(tree, 'textarea');
    assert.equal(reads, 1);
    assert.deepEqual(h.writes, [projected]);
    assert.equal(fields.length, 1);
    assert.equal(fields[0].props.value, projected);
    assert.equal(fields[0].props.readOnly, true);
    assert.equal(fields[0].props['aria-label'], 'Copy response');
    let selected = 0;
    fields[0].props.onFocus({ currentTarget: { select: () => selected++ } });
    assert.equal(selected, 1);
    assert.equal(h.findAll(tree, 'span')[0].props.role, 'alert');
    assert.equal(h.findAll(tree, 'check-icon').length, 0);
    assert.ok(!fields[0].props.value.includes('```aiblue-rich'));
});

await test('missing clipboard API uses the same one authorized read and never fabricates copied status', async () => {
    let reads = 0;
    const h = harness({
        clipboard: null,
        loadContent: async () => {
            reads++;
            return projected;
        },
    });
    h.click();
    await flush();
    const tree = h.render();
    assert.equal(reads, 1);
    assert.equal(h.writes.length, 0);
    assert.equal(h.findAll(tree, 'textarea')[0].props.value, projected);
    assert.equal(h.findAll(tree, 'span')[0].props.role, 'alert');
});

await test('projection authorization failure never exposes raw wire, stale successful projection or exception detail', async () => {
    let allowed = true,
        reads = 0;
    const h = harness({
        clipboard: rejected,
        loadContent: async () => {
            reads++;
            if (!allowed) throw new Error('SYNTHETIC_PRIVATE_403');
            return projected;
        },
    });
    h.click();
    await flush();
    assert.equal(h.findAll(h.render(), 'textarea').length, 1);
    allowed = false;
    h.click();
    await flush();
    const tree = h.render();
    assert.equal(reads, 2);
    assert.equal(h.writes.length, 1);
    assert.equal(h.findAll(tree, 'textarea').length, 0);
    const alert = h.findAll(tree, 'span')[0];
    assert.equal(alert.props.role, 'alert');
    assert.equal(alert.props.children, 'Copy failed.');
});

await test('pending projection is guarded against repeated clicks; user retry is explicit and bounded', async () => {
    const gate = deferred();
    let reads = 0;
    const h = harness({
        clipboard: rejected,
        loadContent: async () => {
            reads++;
            return gate.promise;
        },
    });
    h.click();
    h.click();
    assert.equal(reads, 1);
    assert.equal(h.findAll(h.render(), 'button')[0].props.disabled, true);
    gate.resolve(projected);
    await flush();
    assert.equal(h.writes.length, 1);
    assert.equal(h.findAll(h.render(), 'button')[0].props.disabled, false);
    await flush();
    assert.equal(reads, 1); // No automatic formatting/provider/retry request.
});

await test('fallback is synchronously hidden when canonical message changes, including late completion', async () => {
    const gate = deferred();
    const h = harness({
        clipboard: rejected,
        loadContent: async () => gate.promise,
    });
    h.click();
    h.render({ content: 'Different canonical message' });
    gate.resolve(projected);
    await flush();
    assert.equal(h.findAll(h.render(), 'textarea').length, 0);
});

await test('ordinary copy and successful rich copy retain their exact original content and have no manual fallback', async () => {
    for (const [content, loadContent, expected] of [
        ['Original ordinary message', undefined, 'Original ordinary message'],
        [wire, async () => projected, projected],
    ]) {
        const h = harness({ content, loadContent });
        h.click();
        await flush();
        const tree = h.render();
        assert.deepEqual(h.writes, [expected]);
        assert.equal(h.findAll(tree, 'textarea').length, 0);
        assert.equal(h.findAll(tree, 'span')[0].props.role, 'status');
        assert.equal(h.findAll(tree, 'span')[0].props.children, 'Copied.');
    }
});
