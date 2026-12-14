import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createHash } from 'node:crypto';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import test from 'node:test';
import vm from 'node:vm';
import ts from 'typescript';

const root = new URL('../../', import.meta.url);
function compile(path, dependencies = {}) {
    const exports = {};
    const code = ts.transpileModule(readFileSync(new URL(path, root), 'utf8'), {
        compilerOptions: {
            module: ts.ModuleKind.CommonJS,
            target: ts.ScriptTarget.ES2022,
        },
    }).outputText;
    vm.runInNewContext(code, {
        exports,
        URL,
        require(id) {
            if (Object.hasOwn(dependencies, id)) return dependencies[id];
            throw Error(`Unexpected public resolver dependency: ${id}`);
        },
    });
    return exports;
}
const catalog = compile('resources/js/extensions/catalog.ts');
const { discoverActions, admittedPurchaseAction, safeActionUrl } = compile(
    'resources/js/extensions/offer-actions.ts',
    { './catalog': catalog },
);
const now = 1800000000;
const context = { canManage: true, operator: true, now };
// Entire corpus is TEST-only, synthetic unit metadata. A receipt-shaped hash
// here is NOT evidence that any real offer/journey, SKU or payment is qualified.
const id = '12345678-1234-1234-1234-123456789012';
const base = {
    id: 'fixture.product',
    name: 'Synthetic fixture',
    category: 'skill',
    included: false,
    planned: false,
    requires_core: false,
    dependencies_satisfied: true,
    code_available: false,
    version: null,
    registered: false,
    active: false,
    revision: null,
    entitled: false,
    entitlement_status: null,
    offers: [],
};
function offer(action = 'buy', mode = 'sandbox') {
    const input = {
        id,
        product_id: base.id,
        amount: 12345,
        currency: 'USD',
        months: null,
        checkout_url: '/official-store/offers/' + id,
        mode,
    };
    const subject = {
        offer_id: id,
        product_id: base.id,
        amount: input.amount,
        currency: input.currency,
        months: input.months,
        checkout_url: input.checkout_url,
        action,
        mode,
        expires_at: now + 300,
    };
    input.purchase_action = {
        schema: 'aiblue.offer-action.v1',
        subject,
        binding_sha256: createHash('sha256')
            .update(JSON.stringify(subject))
            .digest('hex'),
        qualification: { state: 'accepted', receipt_sha256: 'a'.repeat(64) },
    };
    return input;
}
function php(input, mode = 'sandbox') {
    const run = spawnSync(
        process.env.AIBLUE_PHP ?? 'php',
        [
            fileURLToPath(
                new URL('tests/Fixtures/offer-action-projection.php', root),
            ),
        ],
        {
            input: JSON.stringify({ offer: input, mode, at: now }),
            encoding: 'utf8',
        },
    );
    assert.ifError(run.error);
    assert.equal(run.status, 0, run.stderr);
    return JSON.parse(run.stdout);
}
const result = (p, c = context) =>
    JSON.parse(JSON.stringify(discoverActions(p, c)));

await test('Core Basic and Plus show only their own admitted annual Subscribe action', () => {
    for (const [tier, amount] of [
        ['core.basic', 499000],
        ['core.plus', 1499000],
    ]) {
        const product = { ...base, id: tier, category: 'core', planned: true };
        function subscription(
            mode = 'live',
            action = 'subscribe',
            months = 12,
        ) {
            const input = offer(action, mode);
            const terms = { product_id: tier, amount, currency: 'BRL', months };
            Object.assign(input, terms);
            const subject = Object.assign(input.purchase_action.subject, terms);
            input.purchase_action.binding_sha256 = createHash('sha256')
                .update(JSON.stringify(subject))
                .digest('hex');
            return input;
        }
        const qualified = subscription();
        const internal = { ...product, offers: [qualified] };
        const external = {
            ...product,
            external_offer: subscription('sandbox'),
        };
        const denied = [{ kind: 'none', reason: 'planned' }];
        const href = qualified.checkout_url;
        assert.deepEqual(result(internal), [
            { kind: 'subscribe', href, offer_id: id },
        ]);
        assert.deepEqual(result(external), [
            { kind: 'review_test', href, offer_id: id },
        ]);
        assert.deepEqual(result(external, { ...context, canManage: false }), [
            { kind: 'none', reason: 'permission' },
        ]);
        for (const off of [
            { ...qualified, purchase_action: null },
            subscription('live', 'buy'),
            subscription('live', 'subscribe', 1),
        ]) {
            assert.deepEqual(result({ ...product, offers: [off] }), denied);
        }
        assert.deepEqual(
            result({ ...internal, external_offer: qualified }),
            denied,
        );
        assert.deepEqual(
            result(internal, { ...context, now: now + 300 }),
            denied,
        );
    }
});

await test('actual legacy/public offer fields, preview price and annual duration never infer qualification or a recurring/trial/sales action', () => {
    const current = {
        id,
        product_id: base.id,
        amount: 12345,
        currency: 'USD',
        months: 12,
        renewal: 'Fixture explicit annual use period',
        checkout_url: '/official-store/offers/' + id,
    };
    assert.equal(php(current), null);
    assert.equal(admittedPurchaseAction(current, base.id, now), null);
    assert.deepEqual(
        result({
            ...base,
            offers: [current],
            preview_price: { amount: 12345, currency: 'USD', months: 12 },
        }),
        [{ kind: 'none', reason: 'rights_or_offer_required' }],
    );
    for (const missing of [undefined, null, {}, { schema: 'future' }]) {
        assert.deepEqual(
            result({
                ...base,
                offers: [{ ...current, purchase_action: missing }],
            }),
            [{ kind: 'none', reason: 'rights_or_offer_required' }],
        );
    }
});

await test('actual PHP admission binds TEST descriptor bytes to exact offer identity, money, target, mode and expiry', () => {
    const input = offer();
    const accepted = php(input);
    assert.deepEqual(accepted, input.purchase_action);
    for (const delta of [
        { amount: 12346 },
        { currency: 'BRL' },
        { product_id: 'fixture.other' },
        { id: '87654321-1234-1234-1234-123456789012' },
        { checkout_url: '/other-target' },
        { expires_at: now + 20 },
    ])
        assert.equal(php({ ...input, ...delta }), null);
    assert.equal(php(input, 'live'), null);
    const badHash = structuredClone(input);
    badHash.purchase_action.binding_sha256 = 'b'.repeat(64);
    assert.equal(php(badHash), null);
});

await test('strict descriptor rejects unknown/private fields, wrong schema/qualification, stale state and unsafe targets rather than guessing defaults', () => {
    for (const mutate of [
        (r) => {
            r.schema = 'future';
        },
        (r) => {
            r.private_context = 'not-public';
        },
        (r) => {
            r.qualification.state = 'pending';
        },
        (r) => {
            r.qualification.receipt_sha256 = '';
        },
        (r) => {
            r.subject.expires_at = now;
        },
        (r) => {
            r.subject.action = 'run-code';
        },
        (r) => {
            r.subject.extra = true;
        },
    ]) {
        const input = offer();
        mutate(input.purchase_action);
        assert.equal(php(input), null);
        assert.equal(admittedPurchaseAction(input, base.id, now), null);
    }
    for (const url of [
        'javascript:alert(1)',
        'data:text/html,fixture',
        '//outside.test/path',
        '/\\outside.test',
        'https://user:pass@example.test/path',
        '/path%0aHeader',
        '/path%5cother',
    ])
        assert.equal(safeActionUrl(url, 'live'), false, url);
});

await test('explicitly admitted actions stay TEST review in sandbox; production labels require explicit admitted action, never months or label heuristics', () => {
    for (const action of ['buy', 'subscribe', 'free_trial', 'contact_sales']) {
        const sandbox = offer(action);
        sandbox.purchase_action = php(sandbox);
        assert.deepEqual(result({ ...base, offers: [sandbox] }), [
            { kind: 'review_test', href: sandbox.checkout_url, offer_id: id },
        ]);
        // Synthetic TEST-only unit input covers the live-label branch; no real live qualification exists.
        const live = offer(action, 'live');
        live.purchase_action = php(live, 'live');
        assert.deepEqual(result({ ...base, offers: [live] }), [
            { kind: action, href: live.checkout_url, offer_id: id },
        ]);
    }
});

await test('existing entitled configuration remains usable with empty/unavailable commerce, without a new purchase decision', () => {
    const existing = {
        ...base,
        entitled: true,
        code_available: true,
        active: true,
        registered: true,
        configuration: '/existing/authorized/configuration',
        configuration_available: true,
        offers: [],
    };
    assert.deepEqual(result(existing), [
        { kind: 'manage', href: existing.configuration },
    ]);
    assert.deepEqual(
        result({
            ...existing,
            offers: [{ ...offer(), purchase_action: null }],
        }),
        result(existing),
    );
});

await test('install and activation use existing code/rights/activation/CAS state; missing code or version plan never becomes Update platform', () => {
    const owned = {
        ...base,
        entitled: true,
        code_available: true,
        version: '1.2.3',
        activation_known: true,
    };
    assert.deepEqual(result(owned), [
        { kind: 'install', operation: 'register' },
    ]);
    assert.deepEqual(
        result({
            ...owned,
            registered: true,
            installed_version: '1.2.3',
            revision: id,
        }),
        [{ kind: 'activate', operation: 'activate', revision: id }],
    );
    assert.deepEqual(
        result({
            ...owned,
            registered: true,
            installed_version: '1.2.2',
            revision: id,
        }),
        [{ kind: 'none', reason: 'update_plan_required' }],
    );
    assert.deepEqual(result({ ...owned, code_available: false }), [
        { kind: 'none', reason: 'package_required' },
    ]);
    assert.deepEqual(result({ ...owned, activation_known: false }), [
        { kind: 'none', reason: 'state_unknown' },
    ]);
    assert.deepEqual(result({ ...owned, dependencies_satisfied: false }), [
        { kind: 'none', reason: 'dependency' },
    ]);
    assert.deepEqual(
        result({
            ...owned,
            registered: true,
            installed_version: '1.2.3',
            revision: null,
        }),
        [{ kind: 'none', reason: 'state_unknown' }],
    );
});

await test('Academy discovery and Core plan previews leave Counsel rights and activation independent', () => {
    const academy = {
        ...base,
        id: 'official.academy',
        name: 'aiBlue Academy',
        category: 'learning',
        official_catalog_listed: true,
    };
    const core = {
        ...base,
        id: 'core.plus',
        name: 'Core Plus',
        category: 'core',
        planned: true,
        preview_price: { amount: 299900, currency: 'USD', months: 12 },
    };
    const counsel = {
        ...base,
        id: 'official.ai-counsel',
        name: 'AI Counsel',
        requires_core: true,
        dependencies_satisfied: false,
        code_available: true,
        version: '0.1.0',
        activation_known: true,
        registered: true,
        installed_version: '0.1.0',
        revision: id,
    };
    const products = [academy, core, counsel];
    assert.deepEqual(
        Array.from(catalog.selectProducts(products, '', 'learning', false)),
        [academy],
    );
    assert.deepEqual(
        Array.from(catalog.selectProducts(products, '', '', true)),
        [counsel],
    );
    assert.deepEqual(result(academy), [
        { kind: 'none', reason: 'rights_or_offer_required' },
    ]);
    assert.deepEqual(result(core), [{ kind: 'none', reason: 'planned' }]);
    assert.deepEqual(result(counsel), [
        { kind: 'none', reason: 'rights_or_offer_required' },
    ]);
    const licensed = { ...counsel, entitled: true };
    assert.deepEqual(result(licensed), [
        { kind: 'none', reason: 'dependency' },
    ]);
    const eligible = { ...licensed, dependencies_satisfied: true };
    assert.deepEqual(result(eligible, { ...context, canManage: false }), [
        { kind: 'none', reason: 'permission' },
    ]);
    assert.deepEqual(result(eligible), [
        { kind: 'activate', operation: 'activate', revision: id },
    ]);
});

await test('permission/planned denial remains explicit and a recorded payment never becomes entitlement or activation', () => {
    const p = { ...base, offers: [offer()] };
    for (const c of [
        { ...context, operator: false },
        { ...context, canManage: false },
    ])
        assert.deepEqual(result(p, c), [
            { kind: 'none', reason: 'permission' },
        ]);
    assert.deepEqual(result({ ...p, planned: true }), [
        { kind: 'none', reason: 'planned' },
    ]);
    assert.deepEqual(
        result({
            ...base,
            purchases: [
                {
                    order_id: id,
                    installation_id: id,
                    state: 'fixture-existing-payment',
                    payment_recorded: true,
                },
            ],
        }),
        [{ kind: 'none', reason: 'rights_or_offer_required' }],
    );
});

await test('ambiguous duplicated offers are denied locally and a failed SKU does not disable another qualified SKU or free use', () => {
    const qualified = offer();
    assert.deepEqual(result({ ...base, offers: [qualified, qualified] }), [
        { kind: 'none', reason: 'rights_or_offer_required' },
    ]);
    assert.equal(
        result({ ...base, offers: [qualified] })[0].kind,
        'review_test',
    );
    const free = {
        ...base,
        included: true,
        code_available: true,
        configuration: '/existing/free/configure',
    };
    assert.equal(result(free)[0].kind, 'manage');
    assert.equal(result(base)[0].kind, 'none');
});
