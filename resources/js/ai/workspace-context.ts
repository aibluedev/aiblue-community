export type ContextSection = {
    id: string;
    title: string;
    kind: 'instructions' | 'factual';
    visibility: 'workspace_members' | 'administrators';
    text: string;
};
export type ContextVersion = {
    id: string;
    number: number;
    digest: string;
    sections: ContextSection[];
};
export type ContextSelection = {
    enabled: boolean;
    version_id: string | null;
    instruction_sections: string[];
    factual_sections: string[];
};
export type ContextView = {
    revision: number;
    active_version_id: string | null;
    active: ContextVersion | null;
    versions: { id: string; number: number; digest: string }[];
    draft: {
        lock_version: number;
        base_revision: number;
        version_id: string | null;
        configuration: { schema_version: 1; sections: ContextSection[] };
    } | null;
};
export function emptyInheritance(): ContextSelection {
    return {
        enabled: false,
        version_id: null,
        instruction_sections: [],
        factual_sections: [],
    };
}
export function selectContextSection(
    selection: ContextSelection,
    section: ContextSection,
    checked: boolean,
): ContextSelection {
    const key =
        section.kind === 'instructions'
            ? 'instruction_sections'
            : 'factual_sections';
    return {
        ...selection,
        [key]: checked
            ? [...new Set([...selection[key], section.id])]
            : selection[key].filter((id) => id !== section.id),
    };
}
export function contextError(code: string, pt: boolean): string {
    if (/changed|conflict/.test(code))
        return pt
            ? 'Outra aba ou administrador alterou a configuração. Seu texto foi preservado. Recarregue explicitamente antes de tentar novamente.'
            : 'Another tab or administrator changed the configuration. Your text was preserved. Explicitly reload before trying again.';
    if (/inactive/.test(code))
        return pt
            ? 'O contexto do workspace foi desativado. Peça ao administrador para revisar.'
            : 'Workspace context was deactivated. Ask an administrator to review it.';
    if (/section_unavailable|404/.test(code))
        return pt
            ? 'A versão ou seção selecionada não está disponível para sua conta neste workspace.'
            : 'The selected version or section is unavailable to your account in this workspace.';
    if (/context|publication_model/.test(code))
        return pt
            ? 'Não foi possível ativar. Confira as seções, os limites de contexto e a configuração de modelos. O rascunho e a configuração ativa foram preservados.'
            : 'Could not activate. Check the sections, context limits and model configuration. The draft and active configuration were preserved.';
    return pt
        ? 'Não foi possível salvar. Confira os campos e sua autorização. Nenhuma solicitação de IA foi enviada.'
        : 'Could not save. Check the fields and your authorization. No AI request was sent.';
}
