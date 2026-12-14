import assert from 'node:assert/strict';
import { EventEmitter } from 'node:events';
import test from 'node:test';
import { checkCommunityOverview } from '../../scripts/community_browser_overview.mjs';

const origin = 'https://localhost';

void test('a 200 password confirmation after operator MFA redirect fails before the dashboard assertions', async () => {
    const page = new EventEmitter();
    const chain = [
        { path: '/operator/overview', status: 302 },
        { path: '/settings/security', status: 302 },
        { path: '/user/confirm-password', status: 200 },
    ];
    page.url = () => origin + chain[2].path + '?test_query=discard';
    page.goto = async () => {
        for (const { path, status } of chain) {
            page.emit('response', {
                url: () => origin + path,
                status: () => status,
                request: () => ({ resourceType: () => 'document' }),
            });
        }
        return { status: () => 200 };
    };
    let headingQueries = 0;
    page.getByRole = () => {
        headingQueries++;
        throw new Error('A redirected page is not an overview');
    };
    const reports = [];
    await assert.rejects(
        checkCommunityOverview(page, origin, 'regression', (result) =>
            reports.push(result),
        ),
        (error) => {
            assert.deepEqual(error.diagnostic, {
                action: 'regression.verify_overview_destination',
                outcome: 'failed',
                http_status: 200,
                final_path: '/user/confirm-password',
                navigation: chain,
                browser_error_codes: [],
            });
            return true;
        },
    );
    assert.equal(reports.length, 1);
    assert.equal(headingQueries, 0);
    assert.equal(page.listenerCount('response'), 0);
});
