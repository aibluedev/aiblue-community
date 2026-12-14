import { useT } from '@/platform/i18n';
export const words = {
    pt_BR: {
        workspace: 'Workspace',
        assistants: 'Assistentes',
        knowledge: 'Conhecimento',
        artifacts: 'Artefatos',
        extensions: 'Extensões',
        settings: 'Configurações',
        administration: 'Administração',
        logout: 'Sair',
        welcome: 'Seu espaço de trabalho',
        intro: 'Selecione um workspace para começar. Seus dados permanecem restritos aos membros autorizados.',
        empty: 'Nenhum conteúdo ainda',
        pending:
            'Os recursos de IA serão disponibilizados nas próximas etapas.',
        invite: 'Convidar membro',
        send: 'Enviar convite',
        back: 'Todos os workspaces',
        skip: 'Ir para o conteúdo',
        private: 'Acesso privado',
        accept: 'Aceitar convite',
        name: 'Nome',
        password: 'Senha (mínimo 12 caracteres)',
        confirm: 'Confirmar senha',
        login: 'Entrar',
        operator: 'Controle da instalação',
        operatorInfo:
            'Acesso restrito a operadores com MFA e autenticação recente.',
        invited:
            'Crie sua conta para acessar o workspace. Se já possui uma conta, entre com o e-mail convidado antes de aceitar.',
        signin: 'Entrar com uma conta existente',
    },
    en: {
        workspace: 'Workspace',
        assistants: 'Assistants',
        knowledge: 'Knowledge',
        artifacts: 'Artifacts',
        extensions: 'Extensions',
        settings: 'Settings',
        administration: 'Administration',
        logout: 'Sign out',
        welcome: 'Your workspace',
        intro: 'Select a workspace to get started. Your data stays restricted to authorized members.',
        empty: 'No content yet',
        pending: 'AI capabilities will be available in future milestones.',
        invite: 'Invite a member',
        send: 'Send invitation',
        back: 'All workspaces',
        skip: 'Skip to content',
        private: 'Private access',
        accept: 'Accept invitation',
        name: 'Name',
        password: 'Password (at least 12 characters)',
        confirm: 'Confirm password',
        login: 'Sign in',
        operator: 'Installation control',
        operatorInfo:
            'Restricted to operators with MFA and recent authentication.',
        invited:
            'Create your account to access the workspace. If you already have an account, sign in with the invited email before accepting.',
        signin: 'Sign in with an existing account',
    },
};
export function useWords() {
    const t = useT();
    return Object.fromEntries(
        Object.entries(words.en).map(([key, value]) => [
            key,
            t(value, words.pt_BR[key as keyof typeof words.pt_BR]),
        ]),
    ) as typeof words.en;
}
