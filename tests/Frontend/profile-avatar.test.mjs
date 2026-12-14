import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';
import { resolve, dirname } from 'node:path';
import vm from 'node:vm';
import test from 'node:test';
const root = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const require = createRequire(
    process.env.AIBLUE_TEST_DEPENDENCIES || resolve(root, 'package.json'),
);
const ts = require('typescript');
const module = { exports: {} };
const code = ts.transpileModule(
    readFileSync(resolve(root, 'resources/js/lib/profile-avatar.ts'), 'utf8'),
    {
        compilerOptions: {
            module: ts.ModuleKind.CommonJS,
            target: ts.ScriptTarget.ES2022,
        },
    },
).outputText;
let created = 0;
vm.runInNewContext(code, {
    module,
    exports: module.exports,
    Uint8Array,
    DataView,
    ArrayBuffer,
    Error,
    Number,
    Math,
    String,
    URL: {
        createObjectURL() {
            created++;
            throw new Error('Must not decode an invalid header');
        },
        revokeObjectURL() {},
    },
});
const { avatarDimensions, avatarSquare, loadAvatarSource, avatarPolicy } =
    module.exports;
function png(w, h) {
    const b = new Uint8Array(45),
        v = new DataView(b.buffer);
    v.setUint32(8, 13);
    b.set([137, 80, 78, 71, 13, 10, 26, 10]);
    b.set([73, 72, 68, 82], 12);
    v.setUint32(16, w);
    v.setUint32(20, h);
    b.set([73, 69, 78, 68], 37);
    return b.buffer;
}
function webp(kind, w, h) {
    const b = new Uint8Array(32),
        v = new DataView(b.buffer);
    for (const [at, s] of [
        [0, 'RIFF'],
        [8, 'WEBP'],
        [12, kind],
    ])
        b.set(
            [...s].map((c) => c.charCodeAt(0)),
            at,
        );
    v.setUint32(4, 24, true);
    if (kind === 'VP8X') {
        v.setUint32(24, w - 1, true);
        v.setUint32(27, h - 1, true);
    } else if (kind === 'VP8 ') {
        b.set([0x9d, 1, 0x2a], 23);
        v.setUint16(26, w, true);
        v.setUint16(28, h, true);
    } else {
        b[20] = 0x2f;
        const n = (w - 1) | ((h - 1) << 14);
        v.setUint32(21, n, true);
    }
    return b.buffer;
}
function jpeg(w, h) {
    const b = new Uint8Array(30),
        v = new DataView(b.buffer);
    b.set([255, 216, 255, 192]);
    v.setUint16(4, 8);
    b[6] = 8;
    v.setUint16(7, h);
    v.setUint16(9, w);
    return b.buffer;
}
await test('bounded actual raster headers support PNG, JPEG and three WebP headers without trusting MIME/name', () => {
    for (const data of [
        png(800, 600),
        jpeg(800, 600),
        webp('VP8X', 800, 600),
        webp('VP8 ', 800, 600),
        webp('VP8L', 800, 600),
    ]) {
        const d = avatarDimensions(data);
        assert.equal(d.width, 800);
        assert.equal(d.height, 600);
    }
});
await test('decompression and byte limits are checked before native decoding', async () => {
    for (const data of [
        png(8193, 1),
        png(5000, 5000),
        png(0, 16),
        new TextEncoder().encode('<svg>not a native raster</svg>').buffer,
    ])
        await assert.rejects(
            loadAvatarSource({
                size: data.byteLength,
                arrayBuffer: async () => data,
            }),
        );
    await assert.rejects(
        loadAvatarSource({ size: avatarPolicy.sourceBytes + 1 }),
    );
    assert.equal(created, 0);
});
await test('malformed chunks and animated rasters do not reach image decoder', () => {
    const apng = new Uint8Array(png(32, 32));
    apng.set([97, 99, 84, 76], 37);
    assert.throws(() => avatarDimensions(apng.buffer));
    const animated = new Uint8Array(webp('VP8X', 32, 32));
    animated[20] = 2;
    assert.throws(() => avatarDimensions(animated.buffer));
    const malformed = new Uint8Array(webp('VP8L', 32, 32));
    malformed[4] = 0;
    assert.throws(() => avatarDimensions(malformed.buffer));
    assert.throws(() => avatarDimensions(new ArrayBuffer(23)));
});
await test('crop coordinates remain bounded at edges and all zoom/pan extremes', () => {
    for (const [w, h] of [
        [800, 600],
        [600, 800],
        [512, 512],
    ])
        for (const zoom of [1, 2, 3])
            for (const x of [-1, 0, 1])
                for (const y of [-1, 0, 1]) {
                    const c = avatarSquare(w, h, { zoom, x, y });
                    assert.ok(
                        c.x >= 0 &&
                            c.y >= 0 &&
                            c.x + c.side <= w + 1e-9 &&
                            c.y + c.side <= h + 1e-9,
                    );
                    assert.equal(c.side, Math.min(w, h) / zoom);
                }
});
await test('unknown/nonfinite crop input cannot produce arbitrary canvas dimensions or offsets', () => {
    for (const crop of [
        { zoom: 0, x: 0, y: 0 },
        { zoom: 4, x: 0, y: 0 },
        { zoom: 1, x: 2, y: 0 },
        { zoom: 1, x: 0, y: NaN },
        { zoom: Infinity, x: 0, y: 0 },
    ])
        assert.throws(() => avatarSquare(800, 600, crop));
    const c = avatarSquare(800, 600, { zoom: 1, x: 0, y: 0 });
    assert.equal(c.x, 100);
    assert.equal(c.y, 0);
    assert.equal(c.side, 600);
});
