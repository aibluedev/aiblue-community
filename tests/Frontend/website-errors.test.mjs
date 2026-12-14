import test from 'node:test';
import assert from 'node:assert/strict';
import { websiteError } from '../../resources/js/ai/website-errors.ts';

void test('website recovery distinguishes access, quota, scope and worker failure in PT/EN', () => {
    for (const pt of [false, true]) {
        const privacy = websiteError('private_or_reserved_destination', pt);
        const limit = websiteError('page_byte_limit', pt);
        const scope = websiteError('unsafe_redirect', pt);
        const worker = websiteError('website_worker_unavailable', pt);
        assert.equal(new Set([privacy, limit, scope, worker]).size, 4);
        assert.match(privacy, pt ? /público/ : /public/);
        assert.match(limit, pt ? /escopo/ : /scope/);
        assert.match(worker, pt ? /administrador/ : /administrator/);
    }
});

void test('unrecognized transport text is never echoed as website error detail', () => {
    for (const pt of [false, true]) {
        const result = websiteError(
            '<html>SIMULATED_CONFIDENTIAL_BODY_AND_KEY</html>',
            pt,
        );
        assert.doesNotMatch(result, /SIMULATED_CONFIDENTIAL|html/);
        assert.match(result, pt ? /preservado/ : /preserved/);
    }
});
