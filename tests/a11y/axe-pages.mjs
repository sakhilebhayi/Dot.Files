// EA-5: an automated accessibility check of Dot.Files' pages, signed in, in both themes and at phone and desktop width.
// Run by the a11y job in .github/workflows/ci.yml against `php artisan serve` with a throwaway local account. Fails on any
// serious or critical WCAG 2.2 A/AA violation. An automated scan is not proof of full accessibility; it stops regressions.
//   BASE=http://127.0.0.1:8000 EMAIL=... PASSWORD=... TEAM_ID=2 node tests/a11y/axe-pages.mjs
import { chromium } from 'playwright';
import AxeBuilder from '@axe-core/playwright';

const base = process.env.BASE ?? 'http://127.0.0.1:8000';
const pages = ['/files', '/trash', '/shared', '/approvals', '/user/profile', `/teams/${process.env.TEAM_ID ?? 2}`, '/terms-of-service', '/privacy-policy', '/cookies', '/'];
const variants = [
    { name: 'desktop light', viewport: { width: 1280, height: 900 }, colorScheme: 'light' },
    { name: 'desktop dark', viewport: { width: 1280, height: 900 }, colorScheme: 'dark' },
    { name: 'phone light', viewport: { width: 375, height: 812 }, colorScheme: 'light' },
];

const browser = await chromium.launch();
let failures = 0;

for (const variant of variants) {
    const context = await browser.newContext({ viewport: variant.viewport, colorScheme: variant.colorScheme });
    const page = await context.newPage();

    await page.goto(`${base}/login`);
    await page.fill('input[name=email]', process.env.EMAIL);
    await page.fill('input[name=password]', process.env.PASSWORD);
    await Promise.all([page.waitForURL(/\/files/), page.click('button[type=submit]')]);

    for (const path of pages) {
        const response = await page.goto(`${base}${path}`, { waitUntil: 'networkidle' });
        if (!response || response.status() >= 400) {
            console.log(`FAIL ${variant.name} ${path}: HTTP ${response?.status()}`);
            failures++;
            continue;
        }

        const result = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21aa', 'wcag22aa']).analyze();
        const blocking = result.violations.filter((v) => ['serious', 'critical'].includes(v.impact));
        const minor = result.violations.length - blocking.length;

        if (blocking.length > 0) {
            failures += blocking.length;
            for (const v of blocking) {
                console.log(`FAIL ${variant.name} ${path}: ${v.id} (${v.impact}) x${v.nodes.length}: ${v.nodes.slice(0, 3).map((n) => n.target.join(' ')).join(' | ')}`);
            }
        } else {
            console.log(`ok   ${variant.name} ${path}${minor ? ` (${minor} minor/moderate)` : ''}`);
        }
    }

    await context.close();
}

await browser.close();
console.log(failures === 0 ? 'axe: no serious or critical violations' : `axe: ${failures} serious or critical violation(s)`);
process.exit(failures === 0 ? 0 : 1);
