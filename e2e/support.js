import { expect } from '@playwright/test';
import { existsSync, readFileSync, statSync } from 'node:fs';

export async function login(page) {
    await loginAs(page, 'admin@example.test');
}

export async function loginAs(page, email, password = 'password') {
    await page.context().clearCookies();

    for (let attempt = 0; attempt < 2; attempt++) {
        const response = await page.goto('/login');

        if (response?.status() >= 500) {
            if (attempt === 0) {
                await page.waitForTimeout(1000);
                continue;
            }

            throw new Error(`Login page returned ${response.status()}`);
        }

        if (page.url().includes('/personal/finance')) {
            await expect(page.getByTestId('app-shell')).toBeVisible({ timeout: 30000 });
            return;
        }

        await expect(page.locator('#email')).toBeVisible({ timeout: 15000 });
        break;
    }

    await page.locator('#email').fill(email);
    await page.locator('#password').fill(password);

    const loginResponse = page.waitForResponse(
        (response) => response.url().endsWith('/login') && response.request().method() === 'POST',
        { timeout: 30000 },
    );

    await page.locator('button[type="submit"]').click();
    await loginResponse;
    await page.waitForURL('**/personal/finance', { timeout: 30000 });
    await expect(page.getByTestId('app-shell')).toBeVisible({ timeout: 30000 });
}

export async function inertiaProps(page) {
    return page.evaluate(() => JSON.parse(document.querySelector('#app')?.dataset.page || '{}').props || {});
}

export async function csrfRequest(page, method, url, options = {}) {
    const cookies = await page.context().cookies();
    const xsrfToken = cookies.find((cookie) => cookie.name === 'XSRF-TOKEN')?.value || '';
    const headers = {
        'X-XSRF-TOKEN': decodeURIComponent(xsrfToken),
        'X-Requested-With': 'XMLHttpRequest',
        Accept: 'text/html, application/xhtml+xml',
        ...(options.headers || {}),
    };

    return page.request.fetch(url, {
        method,
        headers,
        failOnStatusCode: false,
        maxRedirects: options.maxRedirects ?? 0,
        ...options,
        headers,
    });
}

export async function setLanguage(page, language) {
    const target = language.toUpperCase();
    const currentLanguage = (await page.getByTestId('language-menu').innerText()).trim();

    if (currentLanguage.includes(target)) {
        return;
    }

    await page.getByTestId('language-menu').click();
    await page.getByTestId(`language-option-${language}`).click();
    await expect(page.getByTestId('language-menu')).toContainText(target, { timeout: 30000 });
}

export async function selectAppOption(page, selectTestId, optionName) {
    const select = page.getByTestId(selectTestId);
    await expect(select).toBeVisible();

    const selectedLabel = select.locator('.multiselect-single-label');
    if (await selectedLabel.count()) {
        const currentText = (await selectedLabel.innerText()).trim();
        const alreadySelected = optionName instanceof RegExp
            ? optionName.test(currentText)
            : currentText.includes(optionName);

        if (alreadySelected) {
            return;
        }
    }

    await select.click();
    const option = page.locator('.multiselect-dropdown:not(.is-hidden) .multiselect-option').filter({ hasText: optionName }).first();

    await expect(option).toBeVisible();
    await option.click();
    await expect(page.locator('.multiselect-dropdown:not(.is-hidden)')).toHaveCount(0);
}


// These scenarios run with Laravel's log mailer and one isolated inbox per database.
export async function openRegisteredTeamInvitation(page, invitePath, mailLog) {
    await page.goto(invitePath);
    const accept = page.getByTestId('team-invitation-accept');
    const verify = page.locator('a[href="/email/verify"]');
    await expect(accept.or(verify)).toBeVisible();
    if (await accept.isVisible()) return;

    await verify.click();
    const offset = existsSync(mailLog) ? statSync(mailLog).size : 0;
    const send = page.waitForResponse(r => r.request().method() === 'POST' && r.url().endsWith('/email/verification-notification'));
    await page.locator('main button').click();
    await send;
    let path;
    await expect.poll(() => {
        const text = readFileSync(mailLog).subarray(offset).toString('utf8').replace(/=\r?\n/g, '');
        path = text.match(/\/email\/verify\/[A-Za-z0-9]+/)?.[0];
        return Boolean(path);
    }).toBe(true);
    await page.goto(path);
    await page.locator('main button').click();
    await expect(page).toHaveURL(url => url.pathname === invitePath);
    await expect(accept).toBeVisible();
}
