import { Breadcrumbs } from '@/components/breadcrumbs';
import { HelpMe } from '@/components/help-me';
import { CommandBar } from '@/components/command-bar';
import { NotificationBell } from '@/components/notification-bell';
import { PhoneAllyButton } from '@/components/phone-ally';
import { TextSizeButton } from '@/components/reading/easier-reading';
import { VisitWebsite } from '@/components/visit-website';
import { ShowMe } from '@/components/simple/show-me';
import { ViewSwitch } from '@/components/simple/view-switch';
import { SidebarTrigger } from '@/components/ui/sidebar';
import type { BreadcrumbItem as BreadcrumbItemType } from '@/types';

export function AppSidebarHeader({
    breadcrumbs = [],
}: {
    breadcrumbs?: BreadcrumbItemType[];
}) {
    return (
        <header
            data-slot="app-topbar"
            // QA 15 Dec (Dinakar BUG-009): sized by the header's own width (the sidebar takes part of the window), so
            // on a narrow laptop window the buttons drop their words and none is pushed off the screen.
            className="@container/topbar flex h-16 shrink-0 items-center gap-2 border-b border-[rgb(6_22_63/0.07)] px-4 transition-[width,height] ease-linear group-has-data-[collapsible=icon]/sidebar-wrapper:h-12 md:px-4"
        >
            <div className="flex min-w-0 items-center gap-2">
                <SidebarTrigger className="-ml-1 hidden md:inline-flex" />
                <div className="hidden min-w-0 @3xl/topbar:block">
                    <Breadcrumbs breadcrumbs={breadcrumbs} />
                </div>
            </div>
            {/* QA 16 Dec (Dinakar BUG-009): on a narrow top bar the two least-used buttons step aside, and as a last resort
                the row scrolls sideways, so Visit website and Notifications always stay reachable. */}
            <div className="ml-auto flex min-w-0 flex-1 [scrollbar-width:none] items-center justify-end gap-1 overflow-x-auto sm:gap-2 md:flex-none">
                <div className="hidden items-center gap-1 sm:gap-2 @2xl/topbar:flex">
                    <ShowMe />
                </div>
                {/* QA 19 Dec (Dinakar BUG-040): the text-size button always stays, so a bigger size can be undone. */}
                <TextSizeButton />
                <ViewSwitch />
                <CommandBar />
                <PhoneAllyButton />
                <HelpMe inHeader />
                <VisitWebsite />
                <NotificationBell />
            </div>
        </header>
    );
}
