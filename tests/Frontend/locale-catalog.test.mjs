import assert from 'node:assert/strict';
import test from 'node:test';
import {
    catalogText,
    replaceVariables,
    intlLocale,
} from '../../resources/js/lib/locale-catalog.ts';

await test('published data supports semantic keys and legacy variants without executable templates', () => {
    const data = {
        messages: {
            community: { chat: 'محادثة', variant: 'SIMULATED variante' },
            extension: { chat: 'Extension' },
        },
        aliases: {
            community: { Chat: 'chat', 'Chat\u0000Conversa': 'variant' },
            extension: {},
        },
    };
    assert.equal(catalogText(data, 'community', 'Chat'), 'محادثة');
    assert.equal(catalogText(data, 'community', 'chat'), 'محادثة');
    assert.equal(
        catalogText(data, 'community', 'Chat', 'Conversa'),
        'SIMULATED variante',
    );
    assert.equal(catalogText(data, 'extension', 'chat'), 'Extension');
    assert.equal(catalogText(data, 'unknown', 'Chat'), undefined);
    assert.equal(catalogText(undefined, 'community', 'Chat'), undefined);
});
await test('placeholder substitution is literal, preserves unknown names and does not rescan injected values', () => {
    assert.equal(
        replaceVariables('Hello :name, {count}; :unknown', {
            name: '$& :unknown <script>',
            count: 3,
        }),
        'Hello $& :unknown <script>, 3; :unknown',
    );
    assert.equal(
        replaceVariables('https://host.test :Name :name', {
            Name: 'Upper',
            name: 'lower',
        }),
        'https://host.test Upper lower',
    );
});
await test('locale formatting normalizes region/script identifiers without modifying stored amounts', () => {
    assert.equal(intlLocale('pt_BR'), 'pt-BR');
    assert.equal(intlLocale('zh_Hans_CN'), 'zh-Hans-CN');
    assert.equal(intlLocale('../../bad'), 'en');
    const amount = 1234.5;
    assert.equal(
        new Intl.NumberFormat(intlLocale('pt_BR')).format(amount),
        '1.234,5',
    );
    assert.equal(
        new Intl.NumberFormat(intlLocale('en')).format(amount),
        '1,234.5',
    );
    assert.equal(amount, 1234.5);
});
