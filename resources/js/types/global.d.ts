import type { Auth } from '@/types/auth';
import type { NavGroup, TenantInfo } from '@/types/navigation';
import type { Reading } from '@/types/reading';

declare module 'react' {
    interface InputHTMLAttributes<T> {
        passwordrules?: string;
    }
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string;
            auth: Auth;
            sidebarOpen: boolean;
            tenant: TenantInfo | null;
            navigation: NavGroup[];
            simple: {
                mode: 'simple' | 'full' | null;
                locale: 'en' | 'es';
                words: Record<string, string>;
                locales: Record<string, string>;
            } | null;
            reading: Reading;
            paymentsTestMode: boolean;
            /** LV3: licences the owner should renew, and what the website shows meanwhile. */
            profileProgress?: number | null;
            missedEnquiries?: { asked: number; url: string } | null;
            pushKey?: string | null;
            milestone?: {
                id: number;
                milestone: number;
                share_cents: number;
                fee_cents: number;
                agents: number;
                month: string;
                headline: string;
            } | null;
            licenceAlert: {
                licences: { state: string; number: string; status: string }[];
                mode: 'full' | 'landing' | 'closed';
                landing_design: boolean;
            } | null;
            platformUrl: string;
            impersonation: {
                by: string;
                target: string;
                expires_at: number;
            } | null;
            security: {
                secondFactorMissing: boolean;
                secondFactorDaysLeft: number | null;
                passkeyPrompt: boolean;
            } | null;
            [key: string]: unknown;
        };
    }
}
