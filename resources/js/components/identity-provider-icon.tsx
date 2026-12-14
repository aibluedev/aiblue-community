import { cn } from '@/lib/utils';

/** Official local brand assets; button text supplies the accessible name. */
export default function IdentityProviderIcon({
    provider,
}: {
    provider: string;
}) {
    return (
        <span
            aria-hidden="true"
            className={cn(
                'inline-flex size-6 shrink-0 items-center justify-center',
                provider === 'google' && 'rounded-full bg-identity-mark p-0.5',
            )}
        >
            {provider === 'google' ? (
                <img
                    src="/brand/identity/google-g.png"
                    alt=""
                    width="20"
                    height="20"
                    className="size-full object-contain"
                />
            ) : (
                <>
                    <img
                        src="/brand/identity/github-black.svg"
                        alt=""
                        width="24"
                        height="24"
                        className="size-full object-contain dark:hidden"
                    />
                    <img
                        src="/brand/identity/github-white.svg"
                        alt=""
                        width="24"
                        height="24"
                        className="hidden size-full object-contain dark:block"
                    />
                </>
            )}
        </span>
    );
}
