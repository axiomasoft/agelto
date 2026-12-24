import type { Page } from '@playwright/test';

// These GETs share the existing authenticated session. Keep all login, reload,
// asset and revocation checks outside the concurrent part of the scenario.
export async function visitDiagramPages(
    page: Page,
    paths: string[],
    observe: (tab: Page) => void,
    visit: (tab: Page, path: string) => Promise<void>,
): Promise<void> {
    const tabs = [page];
    try {
        while (tabs.length < Math.min(paths.length, 3)) {
            const tab = await page.context().newPage();
            tabs.push(tab);
            observe(tab);
        }

        let next = 0;
        const visits = await Promise.allSettled(tabs.map(async (tab) => {
            while (next < paths.length) {
                const path = paths[next++];
                await visit(tab, path);
            }
        }));
        for (const result of visits) {
            if (result.status === 'rejected') {
                throw result.reason;
            }
        }
    } finally {
        await Promise.all(tabs.slice(1).map((tab) => tab.close()));
    }
}
