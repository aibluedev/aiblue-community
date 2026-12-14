import assert from 'node:assert/strict';
import { readFileSync, existsSync } from 'node:fs';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import vm from 'node:vm';
import test from 'node:test';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const require = createRequire(
    process.env.AIBLUE_TEST_DEPENDENCIES || resolve(root, 'package.json'),
);
const ts = require('typescript');
const { transform } = require('lightningcss');
// Lucide declares type:module but exposes a .js CommonJS main; use its shipped ESM entry.
const icons = await import(
    require
        .resolve('lucide-react')
        .replace('/cjs/lucide-react.js', '/esm/lucide-react.js')
);
const cache = new Map();
function source(path) {
    const local = resolve(root, path);
    return readFileSync(
        existsSync(local)
            ? local
            : resolve(process.env.AIBLUE_TEST_SOURCE_BASE || root, path),
        'utf8',
    );
}
function load(path) {
    if (cache.has(path)) return cache.get(path);
    const module = { exports: {} };
    const code = ts.transpileModule(source(path), {
        compilerOptions: {
            module: ts.ModuleKind.CommonJS,
            target: ts.ScriptTarget.ES2022,
            jsx: ts.JsxEmit.ReactJSX,
        },
        fileName: path,
    }).outputText;
    vm.runInNewContext(
        code,
        {
            module,
            exports: module.exports,
            require: (id) =>
                id === '@/lib/utils'
                    ? load('resources/js/lib/utils.ts')
                    : id === 'lucide-react'
                      ? icons
                      : require(id),
        },
        { filename: path },
    );
    cache.set(path, module.exports);
    return module.exports;
}
const dropdown = load('resources/js/components/ui/dropdown-menu.tsx');
const select = load('resources/js/components/ui/select.tsx');
const css = source('resources/css/interface.css');
const tokens = source('resources/css/theme/tokens.css');
const styles = transform({
    filename: 'interface.css',
    code: Buffer.from(css),
    targets: { chrome: 100 << 16 },
    minify: false,
}).code.toString();
function rulesWith(selector) {
    return [...styles.matchAll(/([^{}]+)\{([^{}]*)\}/g)].filter(
        ([, selectors]) =>
            selectors.includes(`[data-slot="${selector}"]`) ||
            selectors.includes(`[data-slot='${selector}']`),
    );
}
function color(theme, name) {
    const block =
        theme === 'light'
            ? tokens.split('.dark,')[0]
            : tokens.split('.dark,')[1];
    const result = block.match(new RegExp(`--${name}:\\s*(#[a-fA-F0-9]{6});`));
    assert.ok(result, `literal theme token ${theme}/${name}`);
    return result[1];
}
function luminance(hex) {
    const channels = [1, 3, 5]
        .map((i) => parseInt(hex.slice(i, i + 2), 16) / 255)
        .map((v) => (v <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4));
    return channels[0] * 0.2126 + channels[1] * 0.7152 + channels[2] * 0.0722;
}
function contrast(a, b) {
    const x = luminance(a),
        y = luminance(b);
    return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05);
}

await test('real SelectContent enables collision avoidance and preserves explicit consumer override', () => {
    const content = select.SelectContent({ children: 'Long translated option' })
        .props.children;
    assert.equal(content.props.avoidCollisions, true);
    assert.equal(content.props.position, 'popper');
    const overridden = select.SelectContent({
        avoidCollisions: false,
        side: 'top',
        className: 'max-h-48',
    }).props.children;
    assert.equal(overridden.props.avoidCollisions, false);
    assert.equal(overridden.props.side, 'top');
    assert.match(overridden.props.className, /max-h-48/);
});

await test('real popup components bound vertical scrolling and retain consumer handlers', () => {
    const onEscapeKeyDown = () => {};
    const menu = dropdown.DropdownMenuContent({ onEscapeKeyDown }).props
        .children;
    const sub = dropdown.DropdownMenuSubContent({ onEscapeKeyDown });
    const options = select.SelectContent({ onEscapeKeyDown }).props.children;
    for (const content of [menu, sub]) {
        assert.match(
            content.props.className,
            /max-h-\(--radix-dropdown-menu-content-available-height\)/,
        );
        assert.match(content.props.className, /overflow-x-hidden/);
        assert.match(content.props.className, /overflow-y-auto/);
        assert.equal(content.props.onEscapeKeyDown, onEscapeKeyDown);
    }
    assert.match(
        options.props.className,
        /max-h-\(--radix-select-content-available-height\)/,
    );
    assert.equal(options.props.onEscapeKeyDown, onEscapeKeyDown);
});

await test('real destructive menu uses readable themed text while filled destructive buttons remain untouched', () => {
    const onSelect = () => {};
    const item = dropdown.DropdownMenuItem({
        variant: 'destructive',
        disabled: true,
        onSelect,
    });
    assert.equal(item.props['data-variant'], 'destructive');
    assert.equal(item.props.disabled, true);
    assert.equal(item.props.onSelect, onSelect);
    assert.match(
        item.props.className,
        /data-\[variant=destructive\]:text-destructive(?: |$)/,
    );
    assert.match(item.props.className, /focus:bg-danger-subtle/);
    assert.doesNotMatch(
        item.props.className,
        /destructive-foreground|destructive\/40|destructive\/10/,
    );
    assert.match(
        source('resources/js/components/ui/button.tsx'),
        /bg-destructive text-destructive-foreground/,
    );
    for (const theme of ['light', 'dark']) {
        for (const background of ['popover', 'danger-subtle']) {
            assert.ok(
                contrast(
                    color(theme, 'destructive'),
                    color(theme, background),
                ) >= 4.5,
                `${theme}/${background} token contrast must meet 4.5:1`,
            );
        }
    }
});

await test('compiled shared CSS constrains popup widths, contains scroll and wraps long localized rows', () => {
    for (const slot of [
        'dropdown-menu-content',
        'dropdown-menu-sub-content',
        'select-content',
    ]) {
        const rule = rulesWith(slot).find(([, , declarations]) =>
            /max-inline-size:\s*calc\(100vw - 1rem\)/.test(declarations),
        );
        assert.ok(rule, `viewport width bound for ${slot}`);
        assert.match(rule[2], /overscroll-behavior:\s*contain/);
    }
    for (const slot of [
        'dropdown-menu-item',
        'dropdown-menu-checkbox-item',
        'dropdown-menu-radio-item',
        'dropdown-menu-sub-trigger',
        'select-item',
    ]) {
        const rule = rulesWith(slot).find(([, , declarations]) =>
            /overflow-wrap:\s*anywhere/.test(declarations),
        );
        assert.ok(rule, `wrappable ${slot}`);
        assert.match(rule[2], /min-inline-size:\s*0/);
    }
});

await test('44px touch minimum uses the existing token only under coarse-pointer media', () => {
    assert.match(tokens, /--control-height:\s*2\.75rem;/);
    const coarseStart = styles.indexOf('@media (any-pointer: coarse)');
    assert.ok(coarseStart >= 0);
    const coarse = styles.slice(
        coarseStart,
        styles.indexOf('[data-slot="dialog-content"]', coarseStart),
    );
    for (const slot of [
        'button',
        'select-trigger',
        'dropdown-menu-item',
        'dropdown-menu-checkbox-item',
        'dropdown-menu-radio-item',
        'dropdown-menu-sub-trigger',
        'select-item',
        'select-scroll-up-button',
        'select-scroll-down-button',
    ]) {
        assert.ok(
            coarse.includes(`[data-slot="${slot}"]`) ||
                coarse.includes(`[data-slot='${slot}']`),
            `touch rule ${slot}`,
        );
    }
    assert.match(coarse, /min-block-size:\s*var\(--control-height\)/);
    assert.match(coarse, /min-inline-size:\s*var\(--control-height\)/);
    assert.match(coarse, /\.locale-select/);
    assert.doesNotMatch(
        styles.slice(0, coarseStart),
        /min-block-size:\s*var\(--control-height\)/,
    );
});
