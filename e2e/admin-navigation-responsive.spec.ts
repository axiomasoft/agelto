import { expect, test, type Page } from '@playwright/test';

// Filament renders only groups that contain at least one visible item, in the
// order of AdminNavigationGroup.
const visibleNavigationGroups = [
    'Закупки',
    'Площадки',
    'Сбор и обработка',
    'ИИ · Подключения',
    'ИИ · Маршрутизация',
    'ИИ · Инструкции',
    'ИИ · Качество',
    'Прокси',
    'Прокси · Диагностика',
    'Система',
];

const viewports = [
    { name: 'desktop', width: 1440, height: 1000 },
    { name: 'mobile', width: 390, height: 844 },
];

const roleRoute = {
    'super-admin-navigation': '/admin/procurement/platform/status-mappings',
    'operator-navigation': '/admin/procurement/crawler/crawlers/create',
    'analyst-navigation': '/admin/procurement/procurements',
};

function collectFailures(page: Page): string[] {
    const failures: string[] = [];
    const baseUrl = process.env.E2E_BASE_URL;

    if (!baseUrl) {
        throw new Error('E2E_BASE_URL is required.');
    }

    const applicationOrigin = new URL(baseUrl).origin;

    page.on('pageerror', (error) => failures.push(`pageerror: ${error.message}`));
    page.on('console', (message) => {
        if (message.type() === 'error') {
            failures.push(`console: ${message.text()}`);
        }
    });
    page.on('response', (response) => {
        if (response.status() >= 400 && new URL(response.url()).origin === applicationOrigin) {
            failures.push(`response: ${response.status()} ${response.url()}`);
        }
    });

    return failures;
}

async function expectNoHorizontalOverflow(page: Page): Promise<void> {
    await expect.poll(() => page.locator('html').evaluate(
        (element) => element.scrollWidth <= element.clientWidth,
    )).toBeTruthy();
}

async function expectNavigationGroupOrder(page: Page): Promise<void> {
    const positions: number[] = [];

    for (const group of visibleNavigationGroups) {
        const label = page.getByText(group, { exact: true }).first();
        await expect(label).toBeVisible();

        const box = await label.boundingBox();
        expect(box, `navigation group ${group} has no visible position`).not.toBeNull();
        positions.push(box!.y);
    }

    expect(positions).toEqual([...positions].sort((left, right) => left - right));
}

test('проверяет navigation и responsive route для каждой назначенной роли', async ({ page }, testInfo) => {
    const failures = collectFailures(page);
    const route = roleRoute[testInfo.project.name as keyof typeof roleRoute];

    expect(route, `unexpected browser role project ${testInfo.project.name}`).toBeTruthy();

    await page.setViewportSize(viewports[0]);
    await page.goto('/admin');
    await expect(page).toHaveURL(/\/admin$/);
    await expect(page.getByRole('main')).toBeVisible();

    if (testInfo.project.name === 'super-admin-navigation') {
        await expectNavigationGroupOrder(page);
    }

    for (const viewport of viewports) {
        await page.setViewportSize(viewport);
        const response = await page.goto(route);

        expect(response?.ok(), `${testInfo.project.name} ${viewport.name} ${route}`).toBeTruthy();
        await expect(page.getByRole('main')).toBeVisible();
        await expectNoHorizontalOverflow(page);
    }

    expect(failures).toEqual([]);
});

test('доказывает exact owner routes, Sections и mobile table actions', async ({ page }, testInfo) => {
    test.skip(testInfo.project.name !== 'super-admin-navigation');

    const failures = collectFailures(page);

    await page.setViewportSize(viewports[1]);
    await page.goto('/admin/procurement/platform/status-mappings');
    await expect(page.getByRole('heading', { name: 'Статусы площадок' })).toBeVisible();
    await expect(page.getByText('Статус на площадке', { exact: true }).first()).toBeVisible();
    await expect(page.getByText('Статус в реестре закупок', { exact: true }).first()).toBeAttached();
    await expectNoHorizontalOverflow(page);

    for (const viewport of viewports) {
        await page.setViewportSize(viewport);
        await page.goto('/admin/procurement/crawler/crawlers/create');
        await expect(page.getByText('Задание сбора', { exact: true })).toBeVisible();
        await expect(page.getByRole('textbox', { name: /Название/ })).toBeVisible();
        await expect(page.getByText('Расписание и доступность', { exact: true })).toBeVisible();
        await expect(page.getByRole('button', { name: 'Создать', exact: true })).toBeVisible();
        await expectNoHorizontalOverflow(page);

        await page.goto('/admin/ai/prompts');
        await page.getByRole('link', { name: /Просмотр/i }).first().click();
        await expect(page).toHaveURL(/\/admin\/ai\/prompts\/[^/]+$/);
        await expect(page.getByRole('heading', { name: 'Просмотр инструкции', exact: true })).toBeVisible();
        await expect(page.getByText('Настройки инструкции', { exact: true })).toBeVisible();
        await expect(page.getByText('Текст инструкции', { exact: true }).first()).toBeVisible();
        await expect(page.getByText('История версий', { exact: true })).toBeVisible();
        await expectNoHorizontalOverflow(page);
        await expect(page.getByRole('main')).not.toContainText('controllm::');
        if (process.env.E2E_COMPOSE_PROJECT?.startsWith('agelto_e2e_')) {
            await testInfo.attach(`prompt-settings-${viewport.name}`, {
                body: await page.screenshot({ animations: 'disabled', mask: [page.locator('.whitespace-pre-wrap.font-mono')] }),
                contentType: 'image/png',
            });
        }
    }

    expect(failures).toEqual([]);
});

test('различает role denial и unauthenticated redirect для прямых URL', async ({ page, browser }, testInfo) => {
    // The AzGuard role pages are not exposed by this panel, so they answer 404 for every role.
    const deniedRoutes = {
        'super-admin-navigation': null,
        'operator-navigation': { route: '/admin/azguard-roles', status: 404 },
        'analyst-navigation': { route: '/admin/procurement/platform/platforms', status: 403 },
    };
    const denied = deniedRoutes[testInfo.project.name as keyof typeof deniedRoutes];

    if (denied) {
        const response = await page.goto(denied.route);

        expect(response?.status()).toBe(denied.status);
        await expect(page).toHaveURL(new RegExp(`${denied.route}$`));
    }

    const context = await browser.newContext({ storageState: { cookies: [], origins: [] } });
    const unauthenticatedPage = await context.newPage();

    await unauthenticatedPage.goto('/admin');
    await expect(unauthenticatedPage).toHaveURL(/\/admin\/login/);
    await context.close();
});
