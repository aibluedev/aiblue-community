import { test } from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import {
    mkdtemp,
    mkdir,
    readFile,
    rm,
    symlink,
    writeFile,
} from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

await test('frontend check and fix do not read or modify private storage fixtures', async () => {
    const root = fileURLToPath(new URL('../../', import.meta.url));
    const temp = await mkdtemp(
        path.join(os.tmpdir(), 'aiblue-format-fixture-'),
    );
    try {
        await mkdir(path.join(temp, 'storage/app/private'), {
            recursive: true,
        });
        await mkdir(path.join(temp, 'resources/css'), { recursive: true });
        await mkdir(path.join(temp, 'resources/js'), { recursive: true });
        for (const name of [
            'vite.config.ts',
            'package.json',
            'tsconfig.json',
            'resources/css/app.css',
        ]) {
            await writeFile(
                path.join(temp, name),
                await readFile(path.join(root, name)),
            );
        }
        await symlink(
            path.join(root, 'node_modules'),
            path.join(temp, 'node_modules'),
            'dir',
        );
        const privatePaths = [
            'storage/app/private/SIMULATED.ts',
            '.aiblue-install/SIMULATED.ts',
            '.aiblue-install.pending-synthetic/SIMULATED.ts',
        ].map((name) => path.join(temp, name));
        const privateBytes =
            'const privateFixture = ;  // SIMULATED, invalid on purpose\n';
        for (const privatePath of privatePaths) {
            await mkdir(path.dirname(privatePath), { recursive: true });
            await writeFile(privatePath, privateBytes);
        }
        await writeFile(
            path.join(temp, 'resources/js/fixture.ts'),
            'export const example=1\n',
        );
        const output = execFileSync(
            path.join(root, 'node_modules/.bin/vp'),
            ['check', '--fix'],
            {
                cwd: temp,
                encoding: 'utf8',
                timeout: 30000,
                env: { ...process.env, NO_COLOR: '1' },
            },
        );
        for (const privatePath of privatePaths) {
            assert.equal(await readFile(privatePath, 'utf8'), privateBytes);
        }
        assert.match(
            await readFile(path.join(temp, 'resources/js/fixture.ts'), 'utf8'),
            /example = 1/,
        );
        assert.doesNotMatch(output, /storage\/app\/private|aiblue-install/);
    } finally {
        await rm(temp, { recursive: true, force: true });
    }
});
