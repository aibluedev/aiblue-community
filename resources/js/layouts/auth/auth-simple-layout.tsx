import PlatformLayout from '@/platform/layout';
import OnboardingCover from '@/components/onboarding-cover';
import { usePage } from '@inertiajs/react';
import type { AuthLayoutProps } from '@/types';

export default function AuthSimpleLayout({
    children,
    title,
    description,
}: AuthLayoutProps) {
    const cover = usePage().props.branding?.onboarding_cover;
    const hasTitle = Boolean(title?.trim());
    const hasDescription = Boolean(description?.trim());
    return (
        <PlatformLayout authMode authCoverMode>
            <div className="grid min-w-0 overflow-hidden rounded-2xl border bg-background shadow-sm lg:grid-cols-[minmax(0,1fr)_minmax(0,0.95fr)]">
                <div className="order-2 min-w-0 px-5 py-8 sm:px-10 sm:py-12 lg:order-1 lg:px-12">
                    <div className="mx-auto w-full max-w-md">
                        {(hasTitle || hasDescription) && (
                            <div className="mb-8 space-y-3">
                                {hasTitle && (
                                    <h1 className="page-title">{title}</h1>
                                )}
                                {hasDescription && (
                                    <p className="page-description">
                                        {description}
                                    </p>
                                )}
                            </div>
                        )}
                        {children}
                    </div>
                </div>
                <OnboardingCover
                    url={cover?.url}
                    className="order-1 h-20 sm:h-28 lg:order-2 lg:h-full lg:min-h-[34rem]"
                />
            </div>
        </PlatformLayout>
    );
}
