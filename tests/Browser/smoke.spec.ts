import { mkdirSync } from 'node:fs';
import path from 'node:path';
import { expect, test } from '@playwright/test';
import type { BrowserContext, Locator, Page } from '@playwright/test';

const EMAIL = 'smoke@example.com';
const PASSWORD = 'noongun-smoke';

const ASSET_TYPES = new Set(['script', 'stylesheet', 'image', 'font', 'media']);

let context: BrowserContext;
let page: Page;
let problems: string[] = [];
let screenshots = '';
let refusedOnPurpose = '';

function watch(target: Page): void {
    target.on('console', (message) => {
        if (
            message.type() === 'error' &&
            message.location().url !== refusedOnPurpose
        ) {
            problems.push(`console error: ${message.text()}`);
        }
    });

    target.on('pageerror', (error) => {
        problems.push(`uncaught error: ${error.message}`);
    });

    target.on('requestfailed', (request) => {
        problems.push(
            `request failed: ${request.method()} ${request.url()} (${request.failure()?.errorText ?? 'unknown'})`,
        );
    });

    target.on('response', (response) => {
        const request = response.request();
        const status = response.status();

        if (status >= 500) {
            problems.push(
                `server error ${status}: ${request.method()} ${response.url()}`,
            );
        } else if (status >= 400 && ASSET_TYPES.has(request.resourceType())) {
            problems.push(`asset answered ${status}: ${response.url()}`);
        }
    });
}

// The sidebar is on the page from the width of a tablet. On a phone it
// opens over the page from a button.
function mainNavigation(): Locator[] {
    return (page.viewportSize()?.width ?? 0) >= 768
        ? [page.getByRole('navigation', { name: 'Main' })]
        : [];
}

async function settle(): Promise<void> {
    await page.waitForLoadState('networkidle');
    await page.evaluate(() => document.fonts.ready);
    await expect(page.locator('#nprogress')).toHaveCount(0);
}

const COPY_RULES: [string, RegExp][] = [
    ['an em dash', /\u2014/],
    [
        'a contraction',
        /\b[A-Za-z]+(?:n['\u2019]t|['\u2019](?:re|ve|ll|d|m|s))\b/,
    ],
    ['a sentence that runs into the next', /[a-z]{2}[.!?][A-Z][a-z]/],
];

async function copyProblems(): Promise<string[]> {
    const text = await page.locator('body').innerText();

    return COPY_RULES.flatMap(([what, rule]) => {
        const found = rule.exec(text);

        return found
            ? [
                  `${what}: "${text.slice(Math.max(0, found.index - 30), found.index + 30)}"`,
              ]
            : [];
    });
}

// Something sticks out of its box: a text that does not wrap in its column,
// a row wider than its card, a page that scrolls sideways. A box that clips
// or scrolls what it holds is left alone, since that is its purpose.
async function layoutProblems(): Promise<string[]> {
    return page.evaluate(() => {
        const found: string[] = [];
        const root = document.documentElement;

        if (root.scrollWidth > root.clientWidth + 1) {
            found.push(
                `the page scrolls sideways by ${root.scrollWidth - root.clientWidth}px`,
            );
        }

        const offenders = Array.from(
            document.querySelectorAll<HTMLElement>('main *'),
        ).filter((element) => {
            // A row may reach into the padding of its card on purpose,
            // with a negative margin, so that its highlight has some air.
            const onPurpose = Math.max(
                0,
                ...Array.from(element.children, (child) =>
                    Math.abs(
                        Math.min(
                            0,
                            parseFloat(getComputedStyle(child).marginRight),
                        ),
                    ),
                ),
            );

            if (
                element.clientWidth === 0 ||
                element.scrollWidth <= element.clientWidth + onPurpose + 1
            ) {
                return false;
            }

            for (
                let box: HTMLElement | null = element;
                box !== null && box.tagName !== 'MAIN';
                box = box.parentElement
            ) {
                if (getComputedStyle(box).overflowX !== 'visible') {
                    return false;
                }
            }

            return true;
        });

        offenders
            .filter(
                (element) =>
                    !offenders.some(
                        (other) => other !== element && element.contains(other),
                    ),
            )
            .slice(0, 5)
            .forEach((element) => {
                const name =
                    element.closest('[data-test]')?.getAttribute('data-test') ??
                    element.tagName.toLowerCase();
                const text = (element.textContent ?? '')
                    .trim()
                    .replace(/\s+/g, ' ')
                    .slice(0, 50);

                found.push(
                    `${name} is ${element.scrollWidth - element.clientWidth}px too narrow for "${text}"`,
                );
            });

        return found;
    });
}

async function imagesAreDrawn(): Promise<void> {
    for (const image of await page.locator('main img').all()) {
        await image.scrollIntoViewIfNeeded();
        await expect
            .poll(() =>
                image.evaluate(
                    (element: HTMLImageElement) =>
                        element.complete && element.naturalWidth > 0,
                ),
            )
            .toBe(true);
    }

    await page.evaluate(() => window.scrollTo(0, 0));
}

async function open(address: string, expectedStatus = 200): Promise<void> {
    refusedOnPurpose =
        expectedStatus >= 400 ? new URL(address, page.url()).href : '';

    const response = await page.goto(address);

    expect(response?.status(), `status of ${address}`).toBe(expectedStatus);
}

async function seen(name: string, landmarks: Locator[]): Promise<void> {
    for (const landmark of landmarks) {
        await expect.soft(landmark).toBeVisible();
    }

    await settle();
    await page.screenshot({
        path: path.join(screenshots, `${name}.png`),
        fullPage: true,
    });

    expect.soft(problems, `problems on ${name}`).toEqual([]);
    expect.soft(await copyProblems(), `texts on ${name}`).toEqual([]);
    expect.soft(await layoutProblems(), `layout of ${name}`).toEqual([]);
}

test.beforeAll(async ({ browser }, testInfo) => {
    const use = testInfo.project.use;
    const origin = new URL(use.baseURL ?? '').origin;

    screenshots = path.join(
        testInfo.config.rootDir,
        'screenshots',
        testInfo.project.name,
    );
    mkdirSync(screenshots, { recursive: true });

    context = await browser.newContext({
        baseURL: use.baseURL,
        colorScheme: use.colorScheme,
        viewport: use.viewport,
        locale: use.locale,
        timezoneId: use.timezoneId,
    });

    await context.route('**/*', (route) => {
        const address = route.request().url();

        if (
            address.startsWith(origin) ||
            address.startsWith('data:') ||
            address.startsWith('blob:')
        ) {
            return route.continue();
        }

        problems.push(`request that leaves the app: ${address}`);

        return route.abort('blockedbyclient');
    });

    page = await context.newPage();
    watch(page);

    await open('/login');
    await seen('01-sign-in', [page.getByRole('button', { name: 'Log in' })]);

    await page.getByLabel('Email address').fill(EMAIL);
    await page.getByLabel('Password', { exact: true }).fill(PASSWORD);
    await page.getByRole('button', { name: 'Log in' }).click();
    await page.waitForURL('**/dashboard');
    await settle();

    expect(problems, 'problems while signing in').toEqual([]);
});

test.beforeEach(() => {
    problems = [];
});

test.afterAll(async () => {
    await context?.close();
});

test('signing in through the form lands on the dashboard', async () => {
    expect(new URL(page.url()).pathname).toBe('/dashboard');

    await seen('02-dashboard', [
        page.getByRole('heading', { level: 1, name: 'Signal Hill Coffee' }),
        ...mainNavigation(),
        page.getByText('Days since the last misfire: 0'),
    ]);
});

test('the queue lists the posts that wait', async () => {
    await open('/queue');

    await seen('03-queue', [
        page.getByRole('heading', { level: 1, name: 'Queue' }),
        page.getByText('A new lot from Limpopo arrived this morning.').first(),
        page.getByText('Roasting day.').first(),
        page.getByText('The cupping evening on Friday').first(),
    ]);
});

test('the history shows published posts with their numbers', async () => {
    await open('/queue?view=history');

    await seen('04-history', [
        page.getByRole('heading', { level: 1, name: 'Queue' }),
        page
            .getByText('Nomsa has been a regular since the first week.')
            .first(),
        page.getByText('Monday again. Coffee helps.').first(),
    ]);
});

test('the calendar shows the planned week', async () => {
    await open('/calendar');

    await seen('05-calendar', [
        page.getByRole('heading', { level: 1 }),
        ...mainNavigation(),
    ]);

    const entries = page.locator(
        '[data-test^="entry-"]:not([data-test^="entry-images-"])',
    );

    expect.soft(await entries.count()).toBeGreaterThan(0);

    for (const entry of await entries.all()) {
        const outside = await entry.evaluate((element) => {
            const day = element.closest('section')?.getBoundingClientRect();
            const own = element.getBoundingClientRect();

            return (
                day === undefined ||
                own.left < day.left ||
                own.right > day.right
            );
        });

        expect
            .soft(
                outside,
                `${await entry.getAttribute('data-test')} is wider than its day`,
            )
            .toBe(false);
    }
});

// The day the seeder puts the scheduled post on, three days ahead at 09:00
// on the clock of the seeded workspace, and another day of the same week,
// which starts on a Monday, that has not passed.
function scheduledPostOnTheCalendar(): {
    home: string;
    away: string;
    entryOn: (date: string) => Locator;
} {
    const day = (ahead: number): string =>
        new Intl.DateTimeFormat('en-CA', {
            timeZone: 'Africa/Johannesburg',
        }).format(new Date(Date.now() + ahead * 86_400_000));
    const home = day(3);

    return {
        home,
        away: new Date(`${home}T12:00:00Z`).getUTCDay() === 1 ? day(4) : day(2),
        entryOn: (date) =>
            page
                .locator(
                    `[data-test="day-${date}"] [data-test^="entry-"]:not([data-test^="entry-images-"])`,
                )
                .filter({ hasText: 'Roasting day.' }),
    };
}

test('a scheduled post is dragged to another day and moved back from its Move button', async () => {
    const { home, away, entryOn } = scheduledPostOnTheCalendar();

    await open(`/calendar?date=${home}`);

    await expect(entryOn(home)).toBeVisible();

    const id = ((await entryOn(home).getAttribute('data-test')) ?? '').replace(
        'entry-',
        '',
    );

    await entryOn(home).dragTo(page.locator(`[data-test="day-${away}"]`));

    await expect(entryOn(away)).toBeVisible();
    await expect(entryOn(home)).toHaveCount(0);
    await expect(
        page
            .getByText(
                /The post goes out on .+ at 09:00\. It stays scheduled\./,
            )
            .first(),
    ).toBeVisible();
    await expect(page.locator('[data-test="drop-hint"]')).toHaveCount(0);

    await seen('05-calendar-after-a-move', [
        entryOn(away).getByText('09:00'),
        entryOn(away).getByText('Scheduled'),
    ]);

    // Back again without a drag, the way of the keyboard and of a phone.
    await page.locator(`[data-test="move-${id}"]`).click();
    await page.locator(`[data-test="move-${id}-to-${home}"]`).click();

    // The page draws the post on its new day before the server has
    // answered, and holds the Move buttons until it has. What counts is
    // where the post is once the answer is in.
    await expect(page.locator(`[data-test="move-${id}"]`)).toBeEnabled();

    await expect(entryOn(home)).toBeVisible();
    await expect(entryOn(away)).toHaveCount(0);
    await expect(page.locator('[data-test="move-refused"]')).toHaveCount(0);
});

test('a move that the server refuses puts the post back and says why', async () => {
    const { home, away, entryOn } = scheduledPostOnTheCalendar();

    await open(`/calendar?date=${home}`);
    await expect(entryOn(home)).toBeVisible();

    // The move names a page that is out of date, as if the post had been
    // changed in another window in the meantime.
    await page.route('**/posts/*/move', (route) =>
        route.continue({
            postData: JSON.stringify({
                ...route.request().postDataJSON(),
                version: 'an-older-page',
            }),
        }),
    );

    await entryOn(home).dragTo(page.locator(`[data-test="day-${away}"]`));

    const refused = page.locator('[data-test="move-refused"]');

    await expect(refused).toContainText(
        'The post was changed after this page was loaded.',
    );
    await expect(refused).toContainText('The post of 09:00 stays on');
    await expect(entryOn(home)).toBeVisible();
    await expect(entryOn(away)).toHaveCount(0);

    await page.unroute('**/posts/*/move');

    await seen('05-calendar-move-refused', [
        refused.getByRole('link', { name: 'Open the post' }),
    ]);

    await refused.getByRole('button', { name: 'Close' }).click();
    await expect(refused).toHaveCount(0);
});

test('a draft opens in the editor with its image', async () => {
    await open('/queue');
    await page.locator('main a[href$="/posts/1"]').first().click();
    await page.waitForURL('**/posts/1');
    await settle();
    await imagesAreDrawn();

    await seen('06-editor', [
        page.getByRole('heading', { level: 1 }),
        page.locator('textarea').first(),
        page
            .getByAltText('Signal Hill at dusk, seen from the harbour.')
            .first(),
    ]);

    await expect
        .soft(page.locator('textarea').first())
        .toHaveValue(/A new lot from Limpopo arrived this morning\./);
});

test('another version of a text waits under it, and taking it fills the text field', async () => {
    await open('/posts/1');
    await settle();

    const proposal = page.locator('[data-test^="rewrite-proposal-"]').first();
    const second = page
        .locator('[data-test="text-2"], [data-test^="text-"]')
        .last();

    await second.getByRole('button', { name: 'Rewrite this text' }).click();

    await seen('06a-rewrite-directions', [
        second.getByRole('button', { name: 'Shorter' }),
        second.getByRole('button', { name: 'Cheekier' }),
        second.getByLabel('Or say it in one line'),
    ]);

    await seen('06b-rewrite-proposal', [
        proposal.getByRole('heading', { name: 'Another version: Cheekier' }),
        proposal.getByText('That is assuming the roaster leaves any of it'),
        proposal.getByText('What changed: Shorter'),
        proposal.getByText('Second shot. Keep the one that lands.'),
        proposal.getByRole('button', { name: 'Keep mine' }),
    ]);

    // The same proposal is taken in every project of the run, so the
    // press must not settle it on the server: the answer is given here,
    // as the server gives it, and the page loads the post again.
    await page.route('**/posts/1/rewrites/*/take', (route) =>
        route.fulfill({ status: 303, headers: { location: '/posts/1' } }),
    );

    await proposal.getByRole('button', { name: 'Use this text' }).click();
    await settle();
    await page.unroute('**/posts/1/rewrites/*/take');

    await expect
        .soft(page.locator('textarea').first())
        .toHaveValue(/That is assuming the roaster leaves any of it for you\./);

    await seen('06c-rewrite-taken', [
        proposal.getByText('Taking it replaces what is in the text field now'),
    ]);
});

test('a published post with long texts, a long address and a long description keeps its columns', async () => {
    await open('/queue?view=history');
    await page
        .locator('main li', { hasText: 'I took this picture in 2010' })
        .first()
        .getByRole('link', { name: 'Open' })
        .click();
    await page.waitForURL('**/posts/*');
    await settle();
    await imagesAreDrawn();

    await seen('06b-published-long', [
        page.getByRole('heading', { level: 1 }),
        page.getByText('I took this picture in 2010').first(),
        page.getByRole('link', { name: 'View on Facebook' }).first(),
    ]);

    const columns = await page
        .locator('[data-test^="variant-"]')
        .evaluateAll((elements) =>
            elements.map((element) => {
                const box = element.getBoundingClientRect();

                return {
                    left: box.left,
                    right: box.left + element.scrollWidth,
                };
            }),
        );

    expect.soft(columns.length).toBe(2);

    if (columns.length === 2 && columns[1].left > columns[0].left) {
        expect
            .soft(columns[0].right, 'the first text runs into the second')
            .toBeLessThanOrEqual(columns[1].left);
    }
});

test('insights show how the published posts did', async () => {
    await open('/insights');

    await seen('07-insights', [
        page.getByRole('heading', { level: 1, name: 'Insights' }),
        page.getByRole('heading', { level: 2, name: 'Pillars' }),
        page.getByText('People of the hill').first(),
        page
            .getByText('Nomsa has been a regular since the first week.')
            .first(),
    ]);
});

test('channels list the connected accounts', async () => {
    await open('/channels');

    await seen('08-channels', [
        page.getByRole('heading', { level: 1, name: 'Channels' }),
        page.getByText('Signal Hill Roastery').first(),
        page.getByText('Thandi Mokoena').first(),
    ]);
});

test('a page that does not exist answers 404', async () => {
    await open('/no-such-page', 404);

    await seen('09-not-found', [
        page.getByRole('heading', { name: 'Nothing on this hill.' }),
        page.getByRole('link', { name: 'Back to the queue' }),
    ]);
});
