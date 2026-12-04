import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import { randomUUID } from 'node:crypto';

/**
 * Onboarding smoke (M086/S04): a fresh account meets the one area screen.
 *
 * Precondition: the same as smoke.spec.ts — the stack is already running
 * (composer run dev, or PLAYWRIGHT_BASE_URL). The Playwright config spawns
 * nothing; run-uat owns the stack lifecycle.
 *
 * There is no sign-in helper and no fixture API in this harness, so each test
 * creates its own member through the real sign-up form. That form posts to the
 * register route; RegisteredUserController logs the fresh account in and sends
 * it to /en/onboarding, so every test exercises the real entry path.
 *
 * Such a member's email is unverified, and the dashboard sits behind the
 * `verified` gate: the mailed link is out of a browser spec's reach, so what
 * the spec can pin is that onboarding finishes for good, not the page beyond
 * that gate.
 *
 * Selectors are wording-independent on purpose. The Livewire directives
 * (wire:click="…") and the picker's data-area-state markers stand in for
 * button labels, so a copy change in lang/ never breaks this spec (K004).
 *
 * The tests leave their members behind: nothing here deletes an account.
 */

/** The id hooks of the real sign-up form (resources/views/auth/login.blade.php). */
const SIGNUP_DETAILS = '#auth-signup-details';
const SIGNUP_NAME = '#signup-name';
const SIGNUP_EMAIL = '#signup-email';
const SIGNUP_PASSWORD = '#signup-password';
const SIGNUP_SUBMIT = '#auth-signup-form button[type="submit"]';

/** The area screen's controls and states (the AreaPicker view). */
const SKIP = 'button[wire\\:click="skip"]';
const CHOOSE_DIFFERENT_AREA = 'button[wire\\:click="chooseDifferentArea"]';
const SUGGESTION = '[data-area-state="suggestion"]';
const HUB_LIST = '[data-area-state="list"]';
const HUB_BUTTON = '[data-area-state="list"] ul[aria-label] > li > button';
/** The suggestion card's way to a neighborhood, and the refinement it opens (the panel shows once a hub is chosen). */
const PIN_NEIGHBORHOOD = 'button[wire\\:click="refineSuggestion"]';
const REFINEMENT = '[data-area-state="refinement"]';

/** The dashboard's re-ask wrapper (resources/views/livewire/dashboard.blade.php). */
const DASHBOARD_PROMPT = '[data-dashboard-area-prompt]';

/** Where a member who finished onboarding is taken next: the email-verification notice the `verified` gate sends an unverified member to, or the dashboard on a stack without that gate. */
const AFTER_ONBOARDING = /\/[a-z]{2}\/(dashboard|verify-email)$/;

/** The cookie-consent banner a first visit shows (laravel-cookie-consent) and its minimal-consent control. */
const CONSENT_BANNER = '.js-cookie-consent';
const CONSENT_REJECT_OPTIONAL = '.js-cookie-consent-reject-optional';

/**
 * A guest's cached device cell, the way guest-location.js persists it under
 * 'rg_cell' ({ cell, source, label, timestamp }). getGuestCell() answers a
 * cell only when its source is 'browser' — a typed browse city is never a
 * suggestion (R007) — so this is what makes the screen offer one. The cell is
 * Munich's centroid (geohash-5 u281z), a hub the dev registry holds.
 */
const DEVICE_CELL = 'u281z';

/** A pre-M086 visitor's cache: a precise fix under the legacy key. */
const LEGACY_DEVICE_FIX = { lat: 48.1371, lng: 11.5754 };

/**
 * Create a member through the real sign-up form and follow the fresh account
 * to the area screen. The form lives on the login page (the combined sign-in
 * entrypoint); its sign-up branch is a <details>, opened by its summary.
 */
async function signUpThroughTheRealForm(page: Page): Promise<void> {
    await page.goto('/en/login');

    // A first visit shows the cookie-consent banner, fixed across the foot of
    // the page where the sign-up branch sits — it has to be answered first.
    // Rejecting the optional categories is the real control and the least a
    // smoke test should consent to; the choice is remembered for the context.
    const banner = page.locator(CONSENT_BANNER);
    if ((await banner.count()) > 0 && (await banner.isVisible())) {
        await page.locator(CONSENT_REJECT_OPTIONAL).click();
        await expect(banner).toBeHidden();
    }

    const details = page.locator(SIGNUP_DETAILS);
    if ((await details.getAttribute('open')) === null) {
        await details.locator(':scope > summary').click();
    }
    await expect(page.locator(SIGNUP_EMAIL)).toBeVisible();

    // An email unique to the run: users.email is unique.
    await page.locator(SIGNUP_NAME).fill('Alex Sample');
    await page.locator(SIGNUP_EMAIL).fill(`onboarding-${randomUUID()}@example.com`);
    await page.locator(SIGNUP_PASSWORD).fill(`Sm0ke-${randomUUID()}`);

    await page.locator(SIGNUP_SUBMIT).click();
    await expect(page).toHaveURL(/\/[a-z]{2}\/onboarding$/);
}

test('a fresh account meets the one area screen, and Skip finishes onboarding for good', async ({ page }) => {
    await signUpThroughTheRealForm(page);

    // One screen: its heading is the page's only one, and Skip is always offered.
    await expect(page.locator('h1')).toHaveCount(1);
    await expect(page.locator('h1')).toBeVisible();
    await expect(page.locator('h1')).toHaveText(/\S/);
    await expect(page.locator(SKIP)).toBeVisible();

    // No device fix, so no suggestion: the hub list is what there is.
    await expect(page.locator(SUGGESTION)).toHaveCount(0);
    await expect(page.locator(HUB_LIST)).toBeVisible();
    expect(await page.locator(HUB_BUTTON).count()).toBeGreaterThan(0);

    // Skip finishes onboarding, and the member is taken onward: to the
    // email-verification notice (an account from the sign-up form is unverified
    // until the mailed link is clicked), or to the dashboard where they are asked
    // again — never back to the area screen, nor to the login.
    await page.locator(SKIP).click();
    await expect(page).toHaveURL(AFTER_ONBOARDING);
    await expect(page.locator(SKIP)).toHaveCount(0);

    if (/\/dashboard$/.test(page.url())) {
        await expect(page.locator(DASHBOARD_PROMPT)).toBeVisible();
    }

    // Finished means finished: the area screen does not take them back.
    await page.goto('/en/onboarding');
    await expect(page).toHaveURL(AFTER_ONBOARDING);
    await expect(page.locator(HUB_LIST)).toHaveCount(0);
});

test('a device cell yields a suggestion, and choosing a different area shows the hub list', async ({ browser }) => {
    // A context of this test's own, with the guest's device cell seeded before
    // any page script runs. It inherits nothing from the config, so the base
    // URL is passed explicitly.
    const context = await browser.newContext({ baseURL: test.info().project.use.baseURL });
    await context.addInitScript(
        (cell) => {
            window.localStorage.setItem(
                'rg_cell',
                JSON.stringify({ cell, source: 'browser', label: null, timestamp: Date.now() }),
            );
        },
        DEVICE_CELL,
    );
    const page = await context.newPage();

    try {
        await signUpThroughTheRealForm(page);

        // The cell reaches the server through the guest-cell-updated bridge and
        // is resolved to a hub: one reverse lookup on a cold city_cells, so the
        // round trip is given room.
        await expect(page.locator(SUGGESTION)).toBeVisible({ timeout: 20_000 });
        await expect(page.locator(CHOOSE_DIFFERENT_AREA)).toBeVisible();
        await expect(page.locator(HUB_LIST)).toHaveCount(0);

        await page.locator(CHOOSE_DIFFERENT_AREA).click();
        await expect(page.locator(HUB_LIST)).toBeVisible();
        expect(await page.locator(HUB_BUTTON).count()).toBeGreaterThan(0);
        await expect(page.locator(SUGGESTION)).toHaveCount(0);
    } finally {
        await context.close();
    }
}, { timeout: 60_000 });

test('a device cell yields a suggestion, and pinning the neighborhood refines the suggested hub with that cell', async ({ browser }) => {
    // The suggestion's one tap stays at hub precision (D353). Pinning the
    // neighborhood is the way to a finer area from the suggestion itself: the
    // device cell that suggested the hub refines it, and nothing is stored
    // until the member confirms.
    const context = await browser.newContext({ baseURL: test.info().project.use.baseURL });
    await context.addInitScript(
        (cell) => {
            window.localStorage.setItem(
                'rg_cell',
                JSON.stringify({ cell, source: 'browser', label: null, timestamp: Date.now() }),
            );
        },
        DEVICE_CELL,
    );
    const page = await context.newPage();

    try {
        await signUpThroughTheRealForm(page);

        // One reverse lookup on a cold city_cells, so the round trip is given room.
        await expect(page.locator(SUGGESTION)).toBeVisible({ timeout: 20_000 });
        await expect(page.locator(PIN_NEIGHBORHOOD)).toBeVisible();

        await page.locator(PIN_NEIGHBORHOOD).click();

        // The refinement of the suggested hub, the cell's neighborhood already
        // found: the status line renders only for a pending cell. One district
        // lookup on a cold cache.
        await expect(page.locator(REFINEMENT)).toBeVisible();
        await expect(page.locator(`${REFINEMENT} [role="status"]`)).toBeVisible({ timeout: 20_000 });
        await expect(page.locator(SUGGESTION)).toHaveCount(0);
    } finally {
        await context.close();
    }
}, { timeout: 60_000 });

test('a legacy precise fix is reduced to its cell and removed, and still yields the suggestion', async ({ browser }) => {
    // A visitor who last came before the cell-only bridge still holds a
    // precise fix under the old key. The module reduces it to a cell once,
    // keeps that, and deletes the precise copy — so the browser forgets the
    // fix while the member keeps their coarse location (D352, D360).
    const context = await browser.newContext({ baseURL: test.info().project.use.baseURL });
    await context.addInitScript(
        (fix) => {
            window.localStorage.setItem(
                'rg_location',
                JSON.stringify({ ...fix, source: 'browser', timestamp: Date.now() }),
            );
        },
        LEGACY_DEVICE_FIX,
    );
    const page = await context.newPage();

    try {
        await signUpThroughTheRealForm(page);

        await expect(page.locator(SUGGESTION)).toBeVisible({ timeout: 20_000 });

        const stored = await page.evaluate(() => ({
            legacy: window.localStorage.getItem('rg_location'),
            cell: window.localStorage.getItem('rg_cell'),
        }));
        expect(stored.legacy).toBeNull();
        expect(stored.cell).not.toBeNull();
        expect(stored.cell).not.toContain(String(LEGACY_DEVICE_FIX.lat));
        expect(JSON.parse(stored.cell ?? '{}').cell).toBe(DEVICE_CELL);
    } finally {
        await context.close();
    }
}, { timeout: 60_000 });
