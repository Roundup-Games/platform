import { expect, test } from '@playwright/test';

/**
 * Every page a visitor reaches before signing in boots without a runtime
 * error. They share the guest layout, which loads the app bundle: the
 * Livewire in that bundle started twice there until 2026-12-08, because the
 * page gave it no script config, and the second start threw on every load.
 *
 * Precondition: the stack is already running locally — either via
 * `composer run dev` (server on http://localhost:8000) or with an explicit
 * PLAYWRIGHT_BASE_URL override pointing at a reachable environment.
 * The Playwright config never spawns servers itself; run-uat owns the
 * stack lifecycle.
 */
const guestPages = [
    'en/login',
    'de/login',
    'en/forgot-password',
    // Both land on the sign-in page: registration starts there, and a page
    // that needs an account sends a visitor there.
    'en/register',
    'en/games',
];

declare global {
    interface Window {
        Livewire?: { initialRenderIsFinished?: boolean };
        livewireScriptConfig?: unknown;
    }
}

for (const path of guestPages) {
    test(`/${path} boots without a runtime error`, async ({ page }) => {
        const runtimeErrors: string[] = [];
        page.on('pageerror', (error) => runtimeErrors.push(error.message));

        const response = await page.goto(`/${path}`);

        if (!response) {
            throw new Error(`page.goto("/${path}") returned no response — expected a document response`);
        }

        expect(response.status()).toBeLessThan(400);

        // The bundle is a module: it runs once the document is parsed, and
        // Livewire finishes starting right after.
        await page.waitForLoadState('networkidle');
        await page.waitForFunction(() => window.Livewire?.initialRenderIsFinished === true, null, { timeout: 15_000 });

        // What keeps Livewire to one start: the page hands it its config.
        expect(await page.evaluate(() => typeof window.livewireScriptConfig)).toBe('object');

        expect(runtimeErrors).toEqual([]);
    });
}
