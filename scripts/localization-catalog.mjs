// Maintainer tool: reads original UI source only; imported packs never execute code.
import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';
import ts from 'typescript';
import { execFileSync } from 'node:child_process';
const root = path.resolve(import.meta.dirname, '..');
const hash = (text) => crypto.createHash('sha256').update(text).digest('hex');
const literal = (node) =>
    node && ts.isStringLiteralLike(node) ? node.text : null;
const read = (file) =>
    ts.createSourceFile(
        file,
        fs.readFileSync(path.join(root, file), 'utf8'),
        ts.ScriptTarget.Latest,
        true,
        file.endsWith('tsx') ? ts.ScriptKind.TSX : ts.ScriptKind.TS,
    );
const object = (node) =>
    Object.fromEntries(
        node.properties.filter(ts.isPropertyAssignment).flatMap((p) => {
            const key = ts.isIdentifier(p.name) ? p.name.text : literal(p.name);
            const value = literal(p.initializer);
            return key && value !== null ? [[key, value]] : [];
        }),
    );
const sources = {},
    translations = {},
    aliases = {},
    collisions = [];
const byText = new Map();
const previous = path.join(root, 'lang/catalogs/community.source.json');
if (fs.existsSync(previous)) {
    const old = JSON.parse(fs.readFileSync(previous, 'utf8'));
    for (const [alias, key] of Object.entries(old.aliases))
        if (old.messages[key] === alias) byText.set(alias, key);
}
/** @param {string} en @param {string|null} pt @param {string|null} preferred @param {string|null} alias */
function add(en, pt = null, preferred = null, alias = null) {
    if (!en || en.trim() === '' || en.length > 12000) return;
    let key =
        byText.get(en) ??
        preferred ??
        `text.${
            en
                .toLowerCase()
                .replace(/[^a-z0-9]+/g, '.')
                .slice(0, 65)
                .replace(/\.$/, '') || 'message'
        }.${hash(en).slice(0, 12)}`;
    if (sources[key] && sources[key] !== en)
        key = `${key}.${hash(en).slice(0, 12)}`;
    sources[key] = en;
    byText.set(en, key);
    aliases[en] = key;
    if (alias) aliases[alias] = key;
    if (pt !== null) {
        if (translations[key] && translations[key] !== pt) {
            collisions.push({
                key,
                source: en,
                resolution:
                    'Separate compatibility variant; original paired wording preserved',
            });
            const variant = `${key}.variant.${hash(pt).slice(0, 8)}`;
            sources[variant] = en;
            translations[variant] = pt;
            aliases[`${en}\u0000${pt}`] = variant;
        } else {
            translations[key] = pt;
            aliases[`${en}\u0000${pt}`] = key;
        }
    }
}
// Semantic compatibility for the existing navigation dictionary.
const words = read('resources/js/platform/words.ts');
let wordLocales = {};
function wordsVisit(n) {
    if (
        ts.isVariableDeclaration(n) &&
        n.name.getText(words) === 'words' &&
        ts.isObjectLiteralExpression(n.initializer)
    ) {
        for (const p of n.initializer.properties) {
            if (
                ts.isPropertyAssignment(p) &&
                ts.isObjectLiteralExpression(p.initializer)
            )
                wordLocales[p.name.getText(words)] = object(p.initializer);
        }
    }
    ts.forEachChild(n, wordsVisit);
}
wordsVisit(words);
for (const [key, en] of Object.entries(wordLocales.en ?? {}))
    add(
        en,
        wordLocales.pt_BR?.[key] ?? null,
        `navigation.${key}`,
        `words.${key}`,
    );
const i18n = read('resources/js/platform/i18n.ts');
let pt = {},
    codes = {};
function visitBase(n) {
    if (
        ts.isVariableDeclaration(n) &&
        ts.isObjectLiteralExpression(n.initializer)
    ) {
        if (n.name.getText(i18n) === 'pt') pt = object(n.initializer);
        if (n.name.getText(i18n) === 'sourceMessages')
            codes = object(n.initializer);
    }
    ts.forEachChild(n, visitBase);
}
visitBase(i18n);
for (const [code, en] of Object.entries(codes))
    add(en, pt[en] ?? null, `feedback.${code}`, code);
for (const [en, br] of Object.entries(pt)) add(en, br);
function pairs(en, br) {
    const a = literal(en),
        b = literal(br);
    if (a !== null && b !== null) {
        add(a, b);
        return;
    }
    if (
        ts.isConditionalExpression(en) &&
        ts.isConditionalExpression(br) &&
        en.condition.getText() === br.condition.getText()
    ) {
        pairs(en.whenTrue, br.whenTrue);
        pairs(en.whenFalse, br.whenFalse);
    }
}
function walkDir(dir) {
    return fs
        .readdirSync(path.join(root, dir), { withFileTypes: true })
        .flatMap((e) =>
            e.isDirectory()
                ? walkDir(`${dir}/${e.name}`)
                : /\.(tsx?|jsx?)$/.test(e.name)
                  ? [`${dir}/${e.name}`]
                  : [],
        );
}
const audit = [];
for (const file of walkDir('resources/js').filter(
    (f) => !f.includes('/actions/') && !f.includes('/routes/'),
)) {
    const ast = read(file);
    if (file.endsWith('/project-context.tsx')) {
        const lists = {};
        function collect(n) {
            if (
                ts.isVariableDeclaration(n) &&
                ['en', 'br'].includes(n.name.getText(ast)) &&
                n.initializer &&
                ts.isArrayLiteralExpression(n.initializer)
            )
                lists[n.name.getText(ast)] = [...n.initializer.elements];
            ts.forEachChild(n, collect);
        }
        collect(ast);
        for (let i = 0; i < (lists.en?.length ?? 0); i++)
            pairs(lists.en[i], lists.br?.[i]);
    }
    function visit(n) {
        if (
            ts.isCallExpression(n) &&
            ts.isIdentifier(n.expression) &&
            ['t', 'tr', 'translateUi'].includes(n.expression.text)
        ) {
            if (n.arguments.length >= 2) pairs(n.arguments[0], n.arguments[1]);
            else if (
                n.arguments.length === 1 &&
                literal(n.arguments[0]) !== null
            ) {
                const value = literal(n.arguments[0]);
                if (codes[value])
                    add(
                        codes[value],
                        pt[codes[value]] ?? null,
                        `feedback.${value}`,
                        value,
                    );
                else add(value);
            }
        }
        if (ts.isConditionalExpression(n) && n.condition.getText(ast) === 'pt')
            pairs(n.whenFalse, n.whenTrue);
        if (
            ts.isArrayLiteralExpression(n) &&
            n.elements.length === 2 &&
            /\/(?:api|errors|website-errors|source-preparation|website-sources|memory|privacy-labels|legal)\.tsx?$/.test(
                file,
            )
        )
            pairs(n.elements[0], n.elements[1]);
        if (ts.isJsxText(n) && /[\p{L}]/u.test(n.text) && n.text.trim())
            audit.push({
                file,
                line: ast.getLineAndCharacterOfPosition(n.pos).line + 1,
                text: n.text.trim().replace(/\s+/g, ' '),
            });
        ts.forEachChild(n, visit);
    }
    visit(ast);
}
const frameworkPtPath = path.join(root, 'lang/catalogs/framework-pt_BR.json');
const frameworkPt = fs.existsSync(frameworkPtPath)
    ? JSON.parse(fs.readFileSync(frameworkPtPath, 'utf8'))
    : {};
const laravel = path.join(root, 'lang/catalogs/framework-source.json');
if (fs.existsSync(laravel)) {
    for (const [key, en] of Object.entries(
        JSON.parse(fs.readFileSync(laravel, 'utf8')),
    ))
        add(en, frameworkPt[key] ?? null, `framework.${key}`, key);
}
const installer = JSON.parse(
    fs.readFileSync(
        path.join(root, 'lang/catalogs/installer-source.json'),
        'utf8',
    ),
);
for (const [en, br] of Object.entries(installer)) add(en, br);
const existingPt = JSON.parse(
    fs.readFileSync(path.join(root, 'lang/pt_BR.json'), 'utf8'),
);
for (const [en, br] of Object.entries(existingPt))
    if (typeof br === 'string') add(en, br);
for (const value of [
    '· OpenAI ·',
    '. TXT/MD:',
    'aiBlue Platform',
    'Canvas',
    'Chat',
    'English',
    'MiB ·',
    'Português',
])
    if (byText.has(value)) translations[byText.get(value)] = value;
const sorted = (obj) =>
    Object.fromEntries(
        Object.entries(obj).sort(([a], [b]) => a.localeCompare(b, 'en')),
    );
fs.mkdirSync(path.join(root, 'lang/catalogs'), { recursive: true });
fs.mkdirSync(path.join(root, 'lang/packs'), { recursive: true });
fs.writeFileSync(
    previous,
    JSON.stringify(
        {
            schema_version: 1,
            catalog_version: 1,
            namespace: 'community',
            messages: sorted(sources),
            aliases: sorted(aliases),
        },
        null,
        2,
    ) + '\n',
);
/** @type {Array<[string,string,string,Record<string,string>]>} */
const basePacks = [
    ['en', 'English', 'ltr', sources],
    ['pt_BR', 'Português (Brasil)', 'ltr', translations],
];
for (const [locale, name, dir, values] of basePacks) {
    const messages = sorted(values);
    const source_hashes = Object.fromEntries(
        Object.keys(messages).map((k) => [k, hash(sources[k])]),
    );
    fs.writeFileSync(
        path.join(root, `lang/packs/${locale}.json`),
        JSON.stringify(
            {
                schema_version: 1,
                catalog_version: 1,
                locale,
                native_name: name,
                direction: dir,
                fallback: locale === 'en' ? null : 'en',
                messages: { community: messages },
                source_hashes: { community: source_hashes },
            },
            null,
            2,
        ) + '\n',
    );
}
fs.writeFileSync(
    path.join(root, 'lang/catalogs/ui-audit.json'),
    JSON.stringify(
        {
            classification:
                'maintainer source audit, not linguistic acceptance',
            source_entries: Object.keys(sources).length,
            pt_entries: Object.keys(translations).length,
            translation_conflicts: collisions,
            unwrapped_jsx: audit,
        },
        null,
        2,
    ) + '\n',
);
// Use the already locked maintainer formatter before pinning byte hashes.
// Runtime/imported JSON never invokes this tool. Run generation in the dev container.
function formatData(files) {
    execFileSync(
        path.join(root, 'node_modules/.bin/vp'),
        ['fmt', '--write', ...files],
        { cwd: root, stdio: 'pipe' },
    );
}
formatData([
    ...fs
        .readdirSync(path.join(root, 'lang/catalogs'))
        .filter((f) => f.endsWith('.json') && f !== 'packs.json')
        .map((f) => `lang/catalogs/${f}`),
    ...fs
        .readdirSync(path.join(root, 'lang/packs'))
        .filter((f) => f.endsWith('.json'))
        .map((f) => `lang/packs/${f}`),
]);
const indexPath = path.join(root, 'lang/catalogs/packs.json');
const index = JSON.parse(fs.readFileSync(indexPath, 'utf8'));
for (const [locale, meta] of Object.entries(index)) {
    const raw = fs.readFileSync(
        path.join(root, `lang/packs/${locale}.json`),
        'utf8',
    );
    const pack = JSON.parse(raw);
    meta.sha256 = hash(raw);
    meta.total = Object.keys(sources).length;
    meta.provided = Object.entries(pack.messages.community ?? {}).filter(
        ([key, value]) => sources[key] !== undefined && value.trim() !== '',
    ).length;
}
fs.writeFileSync(indexPath, JSON.stringify(index, null, 2) + '\n');
formatData(['lang/catalogs/packs.json']);
process.stdout.write(
    JSON.stringify({
        source_entries: Object.keys(sources).length,
        pt_entries: Object.keys(translations).length,
        conflicts: collisions.length,
        unwrapped_jsx: audit.length,
    }) + '\n',
);
