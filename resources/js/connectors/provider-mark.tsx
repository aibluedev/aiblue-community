/** Unmodified provider artwork. Names beside the marks supply accessible text. */
export default function ProviderMark({ provider }: { provider: string }) {
    return (
        <span
            aria-hidden="true"
            className="flex size-12 shrink-0 items-center justify-center"
        >
            {provider === 'github' ? (
                <>
                    <img
                        src="/brand/identity/github-black.svg"
                        alt=""
                        width="24"
                        height="24"
                        className="size-6 object-contain dark:hidden"
                    />
                    <img
                        src="/brand/identity/github-white.svg"
                        alt=""
                        width="24"
                        height="24"
                        className="hidden size-6 object-contain dark:block"
                    />
                </>
            ) : provider === 'slack' ? (
                <img
                    src="/brand/connectors/slack.svg"
                    alt=""
                    width="48"
                    height="48"
                    className="size-12 object-contain"
                />
            ) : provider === 'notion' ? (
                <span className="flex size-8 items-center justify-center rounded-sm bg-white">
                    <img
                        src="/brand/connectors/notion.webp"
                        alt=""
                        width="24"
                        height="24"
                        className="size-6 object-contain"
                    />
                </span>
            ) : provider === 'google_calendar' ? (
                <img
                    src="/brand/connectors/google-calendar.svg"
                    alt=""
                    width="28"
                    height="28"
                    className="size-7 object-contain"
                />
            ) : provider === 'gmail' ? (
                <img
                    src="/brand/connectors/gmail.webp"
                    alt=""
                    width="28"
                    height="28"
                    className="size-7 object-contain"
                />
            ) : provider === 'google_drive' ? (
                <img
                    src="/brand/connectors/google-drive.png"
                    alt=""
                    width="28"
                    height="28"
                    className="size-7 object-contain"
                />
            ) : null}
        </span>
    );
}
