import { useEffect, useRef, useState, type ChangeEvent } from 'react';
import { useForm } from '@inertiajs/react';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useInitials } from '@/hooks/use-initials';
import { useT } from '@/platform/i18n';
import {
    avatarSquare,
    encodeAvatar,
    loadAvatarSource,
    releaseAvatarSource,
    type AvatarSource,
} from '@/lib/profile-avatar';

export default function ProfileAvatarEditor({
    name,
    avatar,
    version,
    available,
}: {
    name: string;
    avatar?: string | null;
    version: number;
    available: boolean;
}) {
    const t = useT(),
        initials = useInitials();
    const [source, setSource] = useState<AvatarSource | null>(null);
    const [zoom, setZoom] = useState(1),
        [x, setX] = useState(0),
        [y, setY] = useState(0);
    const [error, setError] = useState(false),
        [encoding, setEncoding] = useState(false);
    const latest = useRef<AvatarSource | null>(null),
        generation = useRef(0);
    const input = useRef<HTMLInputElement>(null);
    const form = useForm<{
        action: 'replace' | 'remove';
        management_version: number;
        avatar?: File | null;
    }>({ action: 'replace', management_version: version, avatar: null });
    const busy = encoding || form.processing;
    const crop = { zoom, x, y },
        square = source
            ? avatarSquare(source.width, source.height, crop)
            : null;
    function clear() {
        generation.current++;
        if (latest.current) releaseAvatarSource(latest.current);
        latest.current = null;
        setSource(null);
        setZoom(1);
        setX(0);
        setY(0);
        if (input.current) input.current.value = '';
    }
    useEffect(
        () => () => {
            generation.current++;
            if (latest.current) releaseAvatarSource(latest.current);
        },
        [],
    );
    async function choose(event: ChangeEvent<HTMLInputElement>) {
        const file = event.target.files?.[0];
        clear();
        setError(false);
        form.clearErrors();
        if (!file) return;
        const attempt = generation.current;
        try {
            const selected = await loadAvatarSource(file);
            if (attempt !== generation.current) {
                releaseAvatarSource(selected);
                return;
            }
            latest.current = selected;
            setSource(selected);
        } catch {
            if (attempt === generation.current) setError(true);
        }
    }
    async function save() {
        if (!source || busy) return;
        const attempt = generation.current;
        setError(false);
        setEncoding(true);
        try {
            const file = await encodeAvatar(source, crop);
            if (attempt !== generation.current) return;
            form.transform(() => ({
                action: 'replace',
                management_version: version,
                avatar: file,
            }));
            form.post('/settings/profile/avatar', {
                forceFormData: true,
                preserveScroll: true,
                onSuccess: clear,
            });
        } catch {
            if (attempt === generation.current) setError(true);
        } finally {
            if (attempt === generation.current) setEncoding(false);
        }
    }
    function remove() {
        if (busy) return;
        clear();
        setError(false);
        form.clearErrors();
        form.transform(() => ({
            action: 'remove',
            management_version: version,
        }));
        form.post('/settings/profile/avatar', { preserveScroll: true });
    }
    const failure = error
        ? t(
              'Choose a valid JPEG, PNG or WebP image up to 8 MiB and 16 megapixels.',
              'Escolha uma imagem JPEG, PNG ou WebP válida de até 8 MiB e 16 megapixels.',
          )
        : form.errors.avatar === 'profile_avatar_changed'
          ? t(
                'Your profile changed. Refresh before saving your picture.',
                'Seu perfil mudou. Atualize a página antes de salvar a foto.',
            )
          : form.errors.avatar === 'profile_avatar_image_invalid'
            ? t(
                  'The image could not be processed. Choose another picture.',
                  'Não foi possível processar a imagem. Escolha outra foto.',
              )
            : form.errors.avatar;
    return (
        <section
            className="min-w-0 space-y-4"
            aria-labelledby="profile-picture-heading"
        >
            <h2 id="profile-picture-heading" className="text-base font-medium">
                {t('Profile picture', 'Foto do perfil')}
            </h2>
            <div className="flex min-w-0 flex-wrap items-center gap-4">
                <Avatar className="size-20 shrink-0">
                    <AvatarImage src={avatar ?? undefined} alt="" />
                    <AvatarFallback>{initials(name)}</AvatarFallback>
                </Avatar>
                <p className="max-w-prose text-sm text-muted-foreground">
                    {t(
                        'Your picture is private and shown only to you while signed in. Removing it restores your initials.',
                        'Sua foto é privada e exibida apenas para você enquanto estiver autenticado. Ao removê-la, suas iniciais voltam a aparecer.',
                    )}
                </p>
            </div>
            {available ? (
                <>
                    <div className="grid min-w-0 gap-2">
                        <Label htmlFor="profile-avatar-file">
                            {avatar
                                ? t('Replace picture', 'Substituir foto')
                                : t('Choose picture', 'Escolher foto')}
                        </Label>
                        <Input
                            ref={input}
                            id="profile-avatar-file"
                            type="file"
                            accept="image/jpeg,image/png,image/webp"
                            className="min-h-11 max-w-full min-w-0"
                            disabled={busy}
                            onChange={(event) => void choose(event)}
                            aria-describedby="profile-avatar-help profile-avatar-error"
                        />
                        <p
                            id="profile-avatar-help"
                            className="text-sm text-muted-foreground"
                        >
                            {t(
                                'Crop locally before saving. Only the optimized square picture is uploaded; its metadata is removed.',
                                'Recorte antes de salvar. Apenas a foto quadrada otimizada é enviada; os metadados são removidos.',
                            )}
                        </p>
                    </div>
                    {source && square && (
                        <div className="grid min-w-0 gap-4 sm:grid-cols-[minmax(0,16rem)_minmax(0,1fr)]">
                            <div
                                role="img"
                                aria-label={t(
                                    'Profile picture crop preview',
                                    'Prévia do recorte da foto de perfil',
                                )}
                                className="relative aspect-square w-full max-w-64 overflow-hidden rounded-full bg-muted"
                            >
                                <img
                                    alt=""
                                    aria-hidden="true"
                                    src={source.url}
                                    className="absolute max-w-none"
                                    style={{
                                        width: `${(source.width / square.side) * 100}%`,
                                        height: `${(source.height / square.side) * 100}%`,
                                        left: `${(-square.x / square.side) * 100}%`,
                                        top: `${(-square.y / square.side) * 100}%`,
                                    }}
                                />
                            </div>
                            <div className="grid min-w-0 content-start gap-4">
                                <div className="grid gap-2">
                                    <Label htmlFor="profile-avatar-zoom">
                                        {t('Zoom', 'Zoom')}
                                    </Label>
                                    <input
                                        id="profile-avatar-zoom"
                                        type="range"
                                        min="1"
                                        max="3"
                                        step="0.05"
                                        value={zoom}
                                        onChange={(event) =>
                                            setZoom(Number(event.target.value))
                                        }
                                        disabled={busy}
                                        className="min-h-11 w-full"
                                    />
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="profile-avatar-x">
                                        {t(
                                            'Horizontal position',
                                            'Posição horizontal',
                                        )}
                                    </Label>
                                    <input
                                        id="profile-avatar-x"
                                        type="range"
                                        min="-1"
                                        max="1"
                                        step="0.02"
                                        value={x}
                                        onChange={(event) =>
                                            setX(Number(event.target.value))
                                        }
                                        disabled={busy}
                                        className="min-h-11 w-full"
                                    />
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="profile-avatar-y">
                                        {t(
                                            'Vertical position',
                                            'Posição vertical',
                                        )}
                                    </Label>
                                    <input
                                        id="profile-avatar-y"
                                        type="range"
                                        min="-1"
                                        max="1"
                                        step="0.02"
                                        value={y}
                                        onChange={(event) =>
                                            setY(Number(event.target.value))
                                        }
                                        disabled={busy}
                                        className="min-h-11 w-full"
                                    />
                                </div>
                            </div>
                        </div>
                    )}
                    <p
                        id="profile-avatar-error"
                        role={failure ? 'alert' : undefined}
                        className="text-sm text-destructive"
                    >
                        {failure}
                    </p>
                    <div className="flex flex-wrap gap-2">
                        {source && (
                            <>
                                <Button
                                    type="button"
                                    disabled={busy}
                                    className="min-h-11"
                                    onClick={() => void save()}
                                >
                                    {t(
                                        'Save profile picture',
                                        'Salvar foto de perfil',
                                    )}
                                </Button>
                                <Button
                                    type="button"
                                    variant="outline"
                                    disabled={busy}
                                    className="min-h-11"
                                    onClick={clear}
                                >
                                    {t('Cancel crop', 'Cancelar recorte')}
                                </Button>
                            </>
                        )}
                        {avatar && (
                            <Button
                                type="button"
                                variant="outline"
                                disabled={busy}
                                className="min-h-11"
                                onClick={remove}
                            >
                                {t('Use initials', 'Usar iniciais')}
                            </Button>
                        )}
                    </div>
                    {busy && (
                        <p
                            role="status"
                            className="text-sm text-muted-foreground"
                        >
                            {t(
                                'Saving profile picture…',
                                'Salvando foto de perfil…',
                            )}
                        </p>
                    )}
                </>
            ) : (
                <p role="status" className="text-sm text-muted-foreground">
                    {t(
                        'Profile picture updates are temporarily unavailable.',
                        'As alterações da foto de perfil estão temporariamente indisponíveis.',
                    )}
                </p>
            )}
        </section>
    );
}
