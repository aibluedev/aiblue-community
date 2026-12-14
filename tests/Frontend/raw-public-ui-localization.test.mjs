import assert from 'node:assert/strict';
import fs from 'node:fs';
import { createRequire } from 'node:module';
import test from 'node:test';
import vm from 'node:vm';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import ts from 'typescript';

const require = createRequire(import.meta.url);
const runtime = require('react/jsx-runtime');
const source = (rel) =>
    fs.readFileSync(
        new URL(`../../resources/js/${rel}`, import.meta.url),
        'utf8',
    );
const native = source('ai/native-work.tsx');
const compile = (value) =>
    ts.transpileModule(value, {
        compilerOptions: {
            module: ts.ModuleKind.CommonJS,
            jsx: ts.JsxEmit.ReactJSX,
            target: ts.ScriptTarget.ES2022,
        },
    }).outputText;
// Literal translation fixture is checked in the artifact handoff; no catalog mutation in this test.
const translations = {
    'Institutional work': 'Trabajo institucional',
    'Dossier with pending items': 'Expediente con asuntos pendientes',
    'Ready for the request': 'Listo para la solicitud',
    'Institutional admission unavailable':
        'Admisión institucional no disponible',
    'Institutional execution in progress': 'Ejecución institucional en curso',
    'Human review 1': 'Revisión humana 1',
    'Human review 2': 'Revisión humana 2',
    'V2 approved': 'V2 aprobada',
    'Work closed by professional decision':
        'Trabajo cerrado por decisión profesional',
    'Execution paused for checking': 'Ejecución en pausa para comprobación',
    'Changed after checking': 'Modificado después de la comprobación',
    'Open Canvas': 'Abrir Canvas',
    'Authorized request': 'Solicitud autorizada',
    'With Core': 'Con Core',
    'Without Core': 'Sin Core',
    '· Limit': '· Límite',
    'Usage pending': 'Uso pendiente',
    'Accounted usage :usage': 'Uso contabilizado :usage',
    'First review directions': 'Orientaciones de la primera revisión',
    'Changes in V2': 'Cambios en V2',
    'Applicable gate passed': 'Control aplicable aprobado',
    'Gate not applicable with justification':
        'Control no aplicable con justificación',
    'Gate pending or with caveats · diagnostic':
        'Control pendiente o con salvedades · diagnóstico',
    'Check case sources': 'Revisar fuentes del caso',
    'Changed after checking. Approval requires a critique of the current revision.':
        'Modificado después de la comprobación. La aprobación requiere una crítica de la revisión actual.',
    'Professional decision': 'Decisión profesional',
    'Select a professional decision': 'Seleccione una decisión profesional',
    'Guide V2': 'Orientar la V2',
    'Guide toward diagnosis': 'Orientar hacia el diagnóstico',
    'Approve V2': 'Aprobar la V2',
    'Return for correction': 'Devolver para corrección',
    Reformulate: 'Reformular',
    Abandon: 'Abandonar',
    'Directions for V2': 'Orientaciones para la V2',
    'Review rationale': 'Motivo del dictamen',
    'Record professional review': 'Registrar dictamen profesional',
    'Work history': 'Historial del trabajo',
    'Connectors and environment': 'Conectores y entorno',
    'Check service, dossier and sources':
        'Revisar atención, expediente y fuentes',
    'The host must enable an institutional plan and validate the case sources.':
        'El host debe habilitar un plan institucional y validar las fuentes del caso.',
    'Forwarding depends on signing and delivery services and authorization for the effect.':
        'El envío posterior depende de los servicios de firma y entrega y de la autorización del efecto.',
    'The work is not accessible. Check the dossier and permissions.':
        'El trabajo no está accesible. Revise el expediente y los permisos.',
    'Loading work…': 'Cargando trabajo…',
};
function render(state, locale = 'en') {
    const exports = {};
    let calls = 0;
    const element =
        (type) =>
        ({ children, variant: _variant, size: _size, ...props }) =>
            React.createElement(type, props, children);
    vm.runInNewContext(compile(native), {
        exports,
        require: (name) => {
            if (name === 'react')
                return {
                    useCallback: (fn) => fn,
                    useEffect() {},
                    useState: (initial) => [initial, () => {}],
                };
            if (name === '@/platform/i18n')
                return {
                    useT:
                        () =>
                        (en, pt, variables = {}) =>
                            Object.entries(variables).reduce(
                                (s, [k, v]) => s.replaceAll(`:${k}`, String(v)),
                                locale === 'es'
                                    ? (translations[en] ?? en)
                                    : locale === 'pt_BR'
                                      ? pt
                                      : en,
                            ),
                };
            if (name === 'lucide-react')
                return { Check: () => null, FileText: () => null };
            if (name === '@/ai/api')
                return {
                    api: () => {
                        calls++;
                        throw Error(
                            'No operation is authorized by presentation',
                        );
                    },
                };
            if (name === '@/ai/markdown') return { default: element('div') };
            if (name === '@/components/ui/button')
                return { Button: element('button') };
            return name === 'react/jsx-runtime' ? runtime : require(name);
        },
    });
    const html = renderToStaticMarkup(
        React.createElement(exports.NativeWorkPanel, {
            url: '/private-fixture',
            state,
            dirty: true,
            revisionSynced: false,
            openCanvas() {},
            refresh() {},
            unavailable: false,
        }),
    );
    assert.equal(calls, 0);
    return html;
}
const state = {
    phase: 'review2',
    digest: 'fixture',
    document: { id: 'synthetic', revision: 'changed' },
    generated: null,
    checked: 'previous',
    gate: 'passed',
    critique: 'Texto protegido de la crítica',
    directions: 'Orientação original do profissional',
    changes: 'Mudança original do profissional',
    instruction: 'Pedido original do cliente',
    plan: {
        id: 'fixture',
        producer: 'fixture-producer',
        critic: 'fixture-critic',
        core: false,
        limit: 250,
    },
    plans: [],
    canApprove: false,
    canOrient: false,
    reviewReceipt: 'synthetic-parent',
    history: ['Histórico original privado'],
    pending: ['Pendência original privada'],
    usage: 7,
    connectors: { Ambiente: 'Ambiente original privado' },
    preparation: '/private-fixture/dossier',
};
void test('actual native work panel localizes public labels in EN PT and ES without translating protected server content', () => {
    const en = render(state, 'en'),
        pt = render(state, 'pt_BR'),
        es = render(state, 'es');
    assert.match(en, /Human review 2|Professional decision/);
    assert.match(pt, /Revisão humana 2/);
    assert.match(es, /Revisión humana 2|Decisión profesional/);
    for (const html of [en, pt, es]) {
        for (const value of [
            state.instruction,
            state.directions,
            state.changes,
            ...state.history,
            ...state.pending,
            state.connectors.Ambiente,
        ])
            assert.ok(html.includes(value));
        assert.doesNotMatch(html, /<option value="approved"/);
        assert.match(html, /<button[^>]*disabled/);
    }
    assert.match(es, /Uso contabilizado 7/);
    assert.match(es, /aria-label="Trabajo institucional"/);
});
void test('preparation and unavailable states are translated without changing phase semantics', () => {
    assert.match(
        render({ ...state, phase: 'preparation' }, 'es'),
        /Expediente con asuntos pendientes|Revisar atención, expediente y fuentes/,
    );
    assert.match(render(null, 'es'), /Cargando trabajo…/);
    assert.match(
        render({ ...state, phase: 'ready', plans: [] }, 'en'),
        /Institutional admission unavailable/,
    );
});
void test('settings and provider descriptions are passed through actual literal translation calls', () => {
    for (const [file, en] of [
        [
            'components/manage-two-factor.tsx',
            'Manage your two-factor authentication settings',
        ],
        [
            'layouts/settings/layout.tsx',
            'Manage your profile and account settings',
        ],
        [
            'pages/settings/appearance.tsx',
            "Update your account's appearance settings",
        ],
        ['pages/platform/authentication.tsx', 'Client ID'],
    ]) {
        const ast = ts.createSourceFile(
            file,
            source(file),
            ts.ScriptTarget.Latest,
            true,
            ts.ScriptKind.TSX,
        );
        let found = false;
        const walk = (node) => {
            if (
                ts.isCallExpression(node) &&
                node.expression.getText(ast) === 't' &&
                node.arguments[0] &&
                ts.isStringLiteral(node.arguments[0]) &&
                node.arguments[0].text === en &&
                node.arguments.length >= 2
            )
                found = true;
            ts.forEachChild(node, walk);
        };
        walk(ast);
        assert.ok(found, file);
    }
});
void test('actual Canvas byte-display expressions use the selected locale without changing the 128000-byte limit', () => {
    const ast = ts.createSourceFile(
        'canvas.tsx',
        source('documents/canvas.tsx'),
        ts.ScriptTarget.Latest,
        true,
        ts.ScriptKind.TSX,
    );
    let maximum, numerator;
    const walk = (node) => {
        if (ts.isJsxExpression(node) && node.expression) {
            const value = node.expression.getText(ast);
            if (
                value.includes('128000') &&
                value.includes('toLocaleString(locale)')
            )
                maximum = value;
            if (
                value.includes('new TextEncoder()') &&
                value.includes('toLocaleString(locale)')
            )
                numerator = value;
        }
        ts.forEachChild(node, walk);
    };
    walk(ast);
    assert.ok(maximum);
    assert.ok(numerator);
    for (const [locale, expected] of [
        ['en-US', '128,000'],
        ['pt-BR', '128.000'],
        ['es-ES', '128.000'],
    ]) {
        const context = {
            locale,
            content: 'a'.repeat(128000),
            historical: null,
            TextEncoder,
        };
        assert.equal(vm.runInNewContext(maximum, context), expected);
        assert.equal(vm.runInNewContext(numerator, context), expected);
    }
});
