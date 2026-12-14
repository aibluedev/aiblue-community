import assert from 'node:assert/strict';
import { EventEmitter } from 'node:events';
import test from 'node:test';
import {
    CommunityBrowserLoginError,
    communityBrowserLoginAfterRestart,
    openCommunityLogin,
} from '../../scripts/community_browser_login.mjs';

const origin = 'https://localhost';
const phase = 'post_restart_login';

function testPage({
    failureCode,
    missingForm = false,
    navigationStatus,
    redirected = false,
    submitFails = false,
    events = [],
} = {}) {
    const page = new EventEmitter();
    const frame = {};
    let path = 'about:blank';
    page.mainFrame = () => frame;
    page.url = () => path;
    page.locator = (selector) => ({
        isVisible: async () => !failureCode && !missingForm,
        waitFor: async () => {
            if (missingForm) throw new Error('private locator details');
        },
        fill: async () => events.push(`fill ${selector}`),
        click: async () => {
            events.push('POST /login');
            if (submitFails) throw new Error('net::ERR_NETWORK_CHANGED');
        },
    });
    page.waitForURL = async () => {};
    page.goto = async (url, options) => {
        events.push('GET /login');
        assert.equal(options.waitUntil, 'commit');
        const request = {
            isNavigationRequest: () => true,
            frame: () => frame,
            method: () => 'GET',
            url: () => url,
            redirectedFrom: () => (redirected ? {} : null),
            failure: () => ({ errorText: `net::${failureCode}` }),
        };
        if (failureCode) {
            if (navigationStatus) {
                page.emit('response', {
                    request: () => request,
                    status: () => navigationStatus,
                });
            }
            page.emit('requestfailed', request);
            throw new Error('private navigation details');
        }
        path = url + '?private=value';
        const response = { request: () => request, status: () => 200 };
        page.emit('response', response);
        return response;
    };
    return page;
}

void test('reports the sanitized main document failure without a response or form', async () => {
    const page = testPage({ failureCode: 'ERR_CERT_AUTHORITY_INVALID' });
    await assert.rejects(openCommunityLogin(page, origin, phase), (error) => {
        assert.ok(error instanceof CommunityBrowserLoginError);
        assert.deepEqual(error.diagnostic, {
            action: 'post_restart_login.open_login',
            outcome: 'failed',
            http_status: null,
            final_path: null,
            main_document_failure_code: 'ERR_CERT_AUTHORITY_INVALID',
            document_committed: false,
            login_form_rendered: false,
        });
        return true;
    });
});

void test('distinguishes an HTTP 200 without a login form from a navigation failure', async () => {
    const page = testPage({ missingForm: true });
    await assert.rejects(openCommunityLogin(page, origin, phase), (error) => {
        assert.deepEqual(error.diagnostic, {
            action: 'post_restart_login.find_email',
            outcome: 'failed',
            http_status: 200,
            final_path: '/login',
            main_document_failure_code: null,
            document_committed: true,
            login_form_rendered: false,
        });
        return true;
    });
});

void test('records a rendered login form at document commit without waiting for page load', async () => {
    const page = testPage();
    const reports = [];
    await openCommunityLogin(page, origin, phase, (evidence) =>
        reports.push(evidence),
    );
    assert.deepEqual(reports, [
        {
            action: 'post_restart_login.open_login',
            outcome: 'passed',
            http_status: 200,
            final_path: '/login',
            main_document_failure_code: null,
            document_committed: true,
            login_form_rendered: true,
        },
    ]);
});

const credentials = {
    origin,
    phase,
    email: 'owner@example.test',
    password: 'fixture-only',
};

function testLauncher(events, ...attempts) {
    return async () => {
        events.push('launch fresh browser');
        assert.ok(attempts.length, 'no unexpected browser launch');
        return testPage({ ...attempts.shift(), events });
    };
}

void test('restarts Chromium once on a pre-response ERR_NETWORK_CHANGED and submits once', async () => {
    const events = [];
    const reports = [];
    await communityBrowserLoginAfterRestart(
        testLauncher(events, { failureCode: 'ERR_NETWORK_CHANGED' }, {}),
        { ...credentials, report: (entry) => reports.push(entry) },
    );
    assert.deepEqual(events, [
        'launch fresh browser',
        'GET /login',
        'launch fresh browser',
        'GET /login',
        'fill #email',
        'fill #password',
        'POST /login',
    ]);
    assert.deepEqual(
        reports.map((entry) => entry.outcome),
        ['retrying_get_once', 'passed'],
    );
});

void test('a second network change stops without submitting or launching again', async () => {
    const events = [];
    const failure = { failureCode: 'ERR_NETWORK_CHANGED' };
    await assert.rejects(
        communityBrowserLoginAfterRestart(
            testLauncher(events, failure, failure),
            credentials,
        ),
        CommunityBrowserLoginError,
    );
    assert.deepEqual(events, [
        'launch fresh browser',
        'GET /login',
        'launch fresh browser',
        'GET /login',
    ]);
});

void test('never retries TLS failures, responses already received, redirects, or password submissions', async () => {
    for (const fixture of [
        { failureCode: 'ERR_CERT_AUTHORITY_INVALID' },
        { failureCode: 'ERR_NETWORK_CHANGED', navigationStatus: 200 },
        { failureCode: 'ERR_NETWORK_CHANGED', redirected: true },
        { submitFails: true },
    ]) {
        const events = [];
        await assert.rejects(
            communityBrowserLoginAfterRestart(
                testLauncher(events, fixture),
                credentials,
            ),
            CommunityBrowserLoginError,
        );
        assert.deepEqual(
            events,
            fixture.submitFails
                ? [
                      'launch fresh browser',
                      'GET /login',
                      'fill #email',
                      'fill #password',
                      'POST /login',
                  ]
                : ['launch fresh browser', 'GET /login'],
        );
    }
});
