import assert from 'node:assert/strict';
import { readFile, writeFile } from 'node:fs/promises';
import { spawn } from 'node:child_process';
import { once } from 'node:events';

const { chromium } = await import(process.env.PLAYWRIGHT_MODULE);
const fixture = JSON.parse(
    await readFile(process.env.COUNSEL_BROWSER_FIXTURE, 'utf8'),
);
const origin = process.env.APP_URL;
const browser = await chromium.launch({
    headless: true,
    executablePath: process.env.CHROME_PATH,
});
const context = await browser.newContext({
    viewport: { width: 1440, height: 1000 },
});
const page = await context.newPage();
page.setDefaultTimeout(14000);
const failures = [];
page.on('pageerror', (error) => failures.push(error.message));
const root =
    '/tenants/' +
    fixture.tenant +
    '/workspaces/' +
    fixture.workspace +
    '/projects/' +
    fixture.project +
    '/ai-counsel';
const downloads = {};

async function worker() {
    const child = spawn(
        process.env.COUNSEL_TEST_PHP,
        [
            'tests/Browser/counsel/application.php',
            'queue:work',
            'database',
            '--stop-when-empty',
            '--sleep=0',
            '--tries=1',
        ],
        { stdio: ['ignore', 'pipe', 'pipe'] },
    );
    let log = '';
    child.stdout.on('data', (data) => {
        log += data;
    });
    child.stderr.on('data', (data) => {
        log += data;
    });
    const [code] = await once(child, 'exit');
    assert.equal(code, 0, log);
    assert.doesNotMatch(log, /FAIL/);
}

async function budget(estimate, confirm, start) {
    await page.getByRole('button', { name: estimate, exact: true }).click();
    await page.getByLabel(confirm, { exact: true }).check();
    const before = page.url();
    await Promise.all([
        page.waitForURL(
            (url) => url.pathname.startsWith(root + '/') && url.href !== before,
        ),
        page.getByRole('button', { name: start, exact: true }).click(),
    ]);
}

try {
    await page.goto(origin + '/login');
    await page.locator('input[name=email]').fill(fixture.email);
    await page.locator('input[name=password]').fill('password');
    await page.locator('button[type=submit]').first().click();
    await page.waitForURL((url) => url.pathname !== '/login');
    await page
        .getByRole('link', { name: 'AI Counsel', exact: true })
        .first()
        .click();
    await page.waitForURL((url) => url.pathname.endsWith('/ai-counsel'));
    if (new URL(page.url()).pathname === '/ai-counsel') {
        await page
            .getByRole('link', { name: 'Synthetic F2 workspace', exact: true })
            .click();
        await page.waitForURL((url) =>
            url.pathname.endsWith(fixture.workspace + '/ai-counsel'),
        );
    }
    if (
        new URL(page.url()).pathname.includes('/projects/') &&
        new URL(page.url()).pathname !== root
    ) {
        await page
            .getByRole('link', { name: 'Switch project', exact: true })
            .click();
        await page.waitForURL((url) =>
            url.pathname.endsWith(fixture.workspace + '/ai-counsel'),
        );
    }
    if (new URL(page.url()).pathname !== root) {
        await page
            .getByRole('link', { name: 'Synthetic F2', exact: true })
            .click();
    }
    await page.waitForURL((url) => url.pathname === root);
    await page
        .getByLabel('Question', { exact: true })
        .fill('What does the register show?');
    await page
        .getByLabel('Objective', { exact: true })
        .fill('Compare witness reports against the record');
    await page.getByText('Economic', { exact: true }).click();
    await page.getByRole('button', { name: 'Choose documents' }).click();
    await page.getByLabel(/Browser source/).check();
    await budget('Estimate cost', 'I confirm this budget', 'Start analysis');
    const first = page.url();
    await page.reload();
    await page.getByRole('list', { name: 'Execution progress' }).waitFor();
    await worker();
    await page
        .getByText('Recommendation with document citations', { exact: true })
        .waitFor();
    await page.getByText(/Review the evidence independently/).waitFor();
    await page
        .getByText('Independent review is needed to assess this claim.')
        .first()
        .waitFor();
    await page.getByRole('heading', { name: 'Compare responses' }).waitFor();
    await page
        .getByRole('link', { name: /Document revision/ })
        .first()
        .waitFor();
    for (const [label, ext] of [
        ['Markdown', 'md'],
        ['PDF', 'pdf'],
        ['DOCX', 'docx'],
    ]) {
        const [download] = await Promise.all([
            page.waitForEvent('download'),
            page.getByRole('button', { name: label, exact: true }).click(),
        ]);
        assert.match(
            download.suggestedFilename(),
            new RegExp('\\.' + ext + '$'),
        );
        const output = fixture.artifacts + '/counsel.' + ext;
        await download.saveAs(output);
        const contents = await readFile(output);
        downloads[ext] = contents.length;
        if (ext === 'md') {
            assert.match(contents.toString(), /The register supports 40/);
            assert.match(
                contents.toString(),
                /Review the evidence independently/,
            );
        }
        if (ext === 'pdf')
            assert.equal(contents.subarray(0, 5).toString(), '%PDF-');
        if (ext === 'docx')
            assert.equal(contents.subarray(0, 2).toString(), 'PK');
    }
    assert.match(
        await page.locator('aside a[aria-current="page"]').innerText(),
        /Completed/,
    );
    await page.evaluate(() => scrollTo(0, 0));
    await page.screenshot({
        path: fixture.artifacts + '/counsel-desktop.png',
        fullPage: true,
    });

    // Select the real application locale through its session route, then use a 390 px viewport.
    const locale = await page.evaluate(async () => {
        const token = document.cookie
            .split('; ')
            .find((value) => value.startsWith('XSRF-TOKEN='))
            ?.slice(11);
        const response = await fetch('/locale', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-XSRF-TOKEN': decodeURIComponent(token ?? ''),
            },
            body: JSON.stringify({
                locale: 'pt_BR',
                return_to: location.pathname,
            }),
        });
        return response.status;
    });
    assert.ok(locale < 400, 'Locale switch returned ' + locale);
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto(first);
    await page.getByRole('heading', { name: 'Veredito final' }).waitFor();
    await page.getByRole('button', { name: 'Criar revisão' }).click();
    await page
        .getByLabel('Pergunta', { exact: true })
        .fill('Avaliação parcial com resposta ausente');
    await page.getByRole('button', { name: 'Remover', exact: true }).click();
    await page.getByRole('radio', { name: /Padrão.*3/ }).check();
    await page.getByLabel(/Permitir veredito/).check();
    await budget('Estimar custo', 'Confirmo este orçamento', 'Iniciar análise');
    const second = page.url();
    assert.notEqual(first, second);
    await worker();
    await page.getByText('Recomendação condicional', { exact: true }).waitFor();
    await page.getByText('Resultado parcial', { exact: true }).waitFor();
    await page.getByText(/Nenhuma evidência documental externa/).waitFor();
    assert.equal(
        await page.evaluate(
            () => document.documentElement.scrollWidth <= innerWidth,
        ),
        true,
    );
    assert.match(
        await page.locator('aside a[aria-current="page"]').innerText(),
        /Resultado parcial/,
    );
    await page.evaluate(() => scrollTo(0, 0));
    await page.screenshot({
        path: fixture.artifacts + '/counsel-mobile.png',
        fullPage: true,
    });
    await page
        .getByRole('link', { name: 'Revisão anterior', exact: true })
        .click();
    await page.waitForURL(first);
    await page.getByRole('heading', { name: 'Veredito final' }).waitFor();
    assert.deepEqual(failures, []);
    const wires = (await readFile(fixture.transport_log, 'utf8'))
        .trim()
        .split('\n');
    assert.equal(wires.length, 9);
    await writeFile(
        fixture.artifacts + '/browser-result.json',
        JSON.stringify({
            downloads,
            calls: wires.length,
            desktopWidth: 1440,
            mobileWidth: 390,
        }),
    );
} catch (error) {
    await page.screenshot({
        path: fixture.artifacts + '/browser-failure.png',
        fullPage: true,
    });
    const excerpt = await page
        .locator('main')
        .first()
        .innerText({ timeout: 1000 })
        .catch(() => '');
    console.error(
        'Path:',
        new URL(page.url()).pathname,
        'Page:',
        excerpt.slice(0, 1800),
    );
    throw error;
} finally {
    await browser.close();
}
