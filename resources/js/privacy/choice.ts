import { api } from '../ai/api';
import type { PrivacyState } from './types';

export function savePrivacyChoice(
    version: string | null,
    choices: Record<string, boolean>,
    action: 'accept' | 'reject' | 'custom' | 'withdraw',
) {
    // api accepts the request DATA, not fetch options. It supplies JSON, method and CSRF.
    return api<{ privacy: PrivacyState }>('/privacy/preferences', {
        version,
        choices,
        action,
    });
}
