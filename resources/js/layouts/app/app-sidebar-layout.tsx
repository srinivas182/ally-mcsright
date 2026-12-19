import { AppContent } from '@/components/app-content';
import { YourAiAssistant } from '@/components/assistant/your-ai-assistant';
import { AppShell } from '@/components/app-shell';
import { AppSidebar } from '@/components/app-sidebar';
import { AppSidebarHeader } from '@/components/app-sidebar-header';
import { CreditConsentHost } from '@/components/credit-consent';
import { CreditsBanner } from '@/components/credits-banner';
import { HelpMe } from '@/components/help-me';
import { KeyboardHelp } from '@/components/keyboard-help';
import { MissedEnquiries } from '@/components/missed-enquiries';
import { ProfileReminder } from '@/components/profile-reminder';
import { SecondFactorReminder } from '@/components/second-factor-reminder';
import { MenuTabs } from '@/components/menu/menu-tabs';
import { SectionLayout } from '@/components/menu/section-nav';
import { ImpersonationBanner } from '@/components/impersonation-banner';
import { MilestonePopup } from '@/components/milestone-popup';
import { LicenceAlert } from '@/components/licence-alert';
import { MobileNav } from '@/components/mobile-nav';
import { PaymentsTestBanner } from '@/components/payments-test-banner';
import { PasskeyPrompt } from '@/components/passkey-prompt';
import { PasswordCheckHost } from '@/components/password-check';
import {
    SkipLink,
    useEasierReading,
} from '@/components/reading/easier-reading';
import { ChooseView, TalkButton } from '@/components/simple/view-switch';
import type { AppLayoutProps } from '@/types';
import { usePage } from '@inertiajs/react';
import { useEffect } from 'react';

export default function AppSidebarLayout({
    children,
    breadcrumbs = [],
}: AppLayoutProps) {
    const { simple: simpleProps, reading, tenant } = usePage().props;
    // HQ4: Your AI Assistant and "Help" are for brokerages; HQ uses the guides on each menu instead.
    const hq = tenant?.isHq === true;
    const simple = simpleProps?.mode === 'simple';
    useEffect(() => {
        document.documentElement.classList.toggle('simple', simple);
    }, [simple]);
    useEasierReading(reading);

    return (
        <AppShell variant="sidebar">
            <SkipLink />
            <AppSidebar />
            <AppContent
                variant="sidebar"
                id="main-content"
                tabIndex={-1}
                // QA 17 Dec (Dinakar BUG-014), 18 Dec (Lakshmi B084): room at the bottom on every screen, so the
                // floating assistant button never sits over the last buttons of a page (Publish, Save).
                className="min-w-0 overflow-x-clip pb-28 focus:outline-none lg:pb-20"
            >
                <PaymentsTestBanner />
                <ImpersonationBanner />
                <CreditsBanner />
                <SecondFactorReminder />
                <KeyboardHelp />
                <MissedEnquiries />
                <ProfileReminder />
                <AppSidebarHeader breadcrumbs={breadcrumbs} />
                <MenuTabs />
                <ChooseView />
                {/* QA3: room under the page for the floating buttons and the phone menu, so they never hide the last lines. */}
                <div className="pb-44 md:pb-24">
                    <SectionLayout>{children}</SectionLayout>
                </div>
            </AppContent>
            <MobileNav />
            <PasskeyPrompt />
            <LicenceAlert />
            <MilestonePopup />
            <PasswordCheckHost />
            <CreditConsentHost />
            <TalkButton />
            {!hq && <HelpMe />}
            {!hq && <YourAiAssistant />}
        </AppShell>
    );
}
