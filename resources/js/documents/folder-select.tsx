import { useT } from '@/platform/i18n';
import type { Folder } from './types';
import { folderPath } from './editing';
export default function FolderSelect({
    folders,
    value,
    onChange,
    id,
    exclude,
}: {
    folders: Folder[];
    value: string | null;
    onChange: (id: string | null) => void;
    id: string;
    pt: boolean;
    exclude?: string;
}) {
    const translateUi = useT();
    return (
        <select
            id={id}
            className="w-full rounded-lg border bg-background p-2 text-sm"
            value={value ?? ''}
            onChange={(e) => onChange(e.target.value || null)}
        >
            <option value="">
                {translateUi('Project root', 'Raiz do projeto')}
            </option>
            {folders
                .filter((f) => !f.trashed_at && f.id !== exclude)
                .map((f) => (
                    <option key={f.id} value={f.id}>
                        {folderPath(folders, f.id)}
                    </option>
                ))}
        </select>
    );
}
