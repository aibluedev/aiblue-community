import { test } from 'node:test';
import assert from 'node:assert/strict';
import { googlePresentationAttributeAllowed } from '../../resources/js/ai/google-presentation-policy.ts';

await test('the real rejected SVG attribute combination is accepted with safe enum values', () => {
    for (const attribute of ['fill-rule', 'clip-rule']) {
        assert.equal(
            googlePresentationAttributeAllowed(attribute, 'evenodd'),
            true,
        );
        assert.equal(
            googlePresentationAttributeAllowed(attribute, 'nonzero'),
            true,
        );
        assert.equal(
            googlePresentationAttributeAllowed(
                attribute,
                'url(https://example.test/paint)',
            ),
            false,
        );
        assert.equal(
            googlePresentationAttributeAllowed(
                attribute,
                'javascript:alert(1)',
            ),
            false,
        );
    }
});

await test('adding SVG rules does not permit event handlers or arbitrary attributes', () => {
    for (const attribute of [
        'onclick',
        'onload',
        'srcdoc',
        'data-private',
        'formaction',
    ]) {
        assert.equal(
            googlePresentationAttributeAllowed(attribute, 'anything'),
            false,
        );
    }
});
