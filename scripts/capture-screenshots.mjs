/**
 * Capture docs/screenshots from the fictional demo account.
 *
 * Expects `php scripts/seed-demo.php` to have filled lifedash_demo.
 * Points the app at that database for the duration of the run, then
 * restores .env. Requires Playwright (`npm install --no-save playwright`
 * and `npx playwright install chromium`) and `cwebp`.
 */

import { spawn } from 'node:child_process';
import { mkdir, readFile, writeFile, rm, readdir, stat } from 'node:fs/promises';
import { execFile } from 'node:child_process';
import { promisify } from 'node:util';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const exec = promisify(execFile);
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const outDir = path.join(root, 'docs', 'screenshots');
const base = process.env.DEMO_BASE || 'http://127.0.0.1:8091';
const user = 'demo';
const password = 'screenshot-demo';
const envPath = path.join(root, '.env');
const keep = new Set();

let server;
let envBackup;

try {
    const { chromium } = await import('playwright');
    envBackup = await readFile(envPath);
    await writeFile(envPath, demoEnv(envBackup.toString('utf8')));
    server = startServer();
    await waitFor(base + '/login');
    await mkdir(outDir, { recursive: true });

    const browser = await chromium.launch({ headless: true });
    const desktop = await browser.newContext({
        viewport: { width: 1440, height: 900 },
        deviceScaleFactor: 1,
        colorScheme: 'dark',
    });
    const page = await desktop.newPage();
    await login(page);

    await open(page, '/', '#home-briefing');
    await page.getByText('oat milk').first().waitFor();
    await save(page, 'home');

    await page.locator('#glass-ask').click();
    await page.locator('#glass-palette-input').fill('todos');
    await page.locator('#glass-palette-results').getByText('Todos').first().waitFor();
    await pause(page);
    await save(page, 'palette');
    await page.keyboard.press('Escape');

    await open(page, '/settings', 'text=Appearance and home');
    await save(page, 'settings');

    await open(page, '/todos', 'text=Draft the Friday note');
    await page.locator('.g-settings-desk').click();
    await page.locator('#tool-settings:not([hidden])').waitFor();
    await page.locator('#tool-settings-fields').getByText('Start in').waitFor();
    await pause(page);
    await save(page, 'todos-settings');

    await open(page, '/health', '#health-metrics');
    await page.locator('#health-hero').getByText('Today at a glance').waitFor();
    await page.locator('#health-metrics .g-chip').first().waitFor();
    await save(page, 'health');

    await open(page, '/money', '#money-safe');
    await page.locator('#money-latest').getByText('Corner market').waitFor();
    await page.locator('#money-safe .g-empty').waitFor({ state: 'hidden' });
    await save(page, 'money');

    await open(page, '/shopping', '#shop-groups');
    await page.getByText('oat milk').first().waitFor();
    await save(page, 'shopping');

    await open(page, '/clock', '#timer-list');
    await page.locator('#timer-list').getByText('Tea').waitFor();
    await save(page, 'clock');

    await open(page, '/trips', '#travel-next');
    await page.locator('#travel-next').getByText('Cedar Bay weekend').waitFor();
    await page.locator('#travel-pack').getByText('Passport').waitFor();
    await page.getByText('CB12').first().waitFor();
    await save(page, 'trips');

    await open(page, '/brain', '#brain-tree');
    await page.locator('#brain-tree').getByText('Pantry staples').click();
    await page.waitForFunction(() => document.getElementById('brain-title')?.value === 'Pantry staples');
    await page.locator('#brain-preview').getByText('freezer').waitFor();
    await pause(page);
    await save(page, 'vault');

    await open(page, '/settings/audit', '#tool-usage');
    await page.locator('#usage-rows').getByText('get_page').waitFor();
    await save(page, 'audit');

    await open(page, '/alerts', '#alerts-list');
    await page.locator('#alerts-list').getByText('Studio router down').waitFor();
    await save(page, 'alerts');

    await theme(page, 'light');
    await open(page, '/', '#home-briefing');
    await save(page, 'home-light');
    await theme(page, 'dark');

    const phone = await browser.newContext({
        viewport: { width: 390, height: 844 },
        deviceScaleFactor: 1,
        colorScheme: 'dark',
        isMobile: true,
        hasTouch: true,
    });
    const mobile = await phone.newPage();
    await login(mobile);
    await open(mobile, '/', '#home-briefing');
    await save(mobile, 'home-phone');
    await open(mobile, '/health', '#health-metrics');
    await mobile.locator('#health-metrics .g-chip').first().waitFor();
    await save(mobile, 'health-phone');

    await browser.close();
    await compress();
    await dropUnused();
    process.stdout.write('Wrote ' + keep.size + ' screenshots in docs/screenshots\n');
} finally {
    if (server) {
        server.kill('SIGTERM');
    }
    if (envBackup) {
        await writeFile(envPath, envBackup);
    }
}

function demoEnv(text) {
    const lines = text.split('\n').map((line) => {
        if (line.startsWith('DB_NAME=')) return 'DB_NAME=lifedash_demo';
        if (line.startsWith('APP_URL=')) return 'APP_URL=http://127.0.0.1:8091';
        if (line.startsWith('MCP_PUBLIC_URL=')) return 'MCP_PUBLIC_URL=';
        if (line.startsWith('SESSION_SECURE=')) return 'SESSION_SECURE=false';
        return line;
    });
    if (!lines.some((line) => line.startsWith('DB_NAME='))) {
        throw new Error('.env has no DB_NAME');
    }
    return lines.join('\n');
}

function startServer() {
    const child = spawn('php', ['-S', '127.0.0.1:8091', '-t', 'public', 'scripts/dev-router.php'], {
        cwd: root,
        stdio: ['ignore', 'pipe', 'pipe'],
    });
    child.stderr.on('data', () => {});
    child.stdout.on('data', () => {});
    return child;
}

async function waitFor(url) {
    const deadline = Date.now() + 15000;
    let last = 'not up';
    while (Date.now() < deadline) {
        try {
            const res = await fetch(url);
            if (res.status < 500) return;
            last = String(res.status);
        } catch (err) {
            last = err instanceof Error ? err.message : 'fetch failed';
        }
        await new Promise((resolve) => setTimeout(resolve, 200));
    }
    throw new Error('Server did not start: ' + last);
}

async function login(page) {
    await page.goto(base + '/login', { waitUntil: 'domcontentloaded' });
    await page.fill('#identifier', user);
    await page.fill('#password', password);
    await page.click('button[type="submit"]');
    await page.waitForURL((url) => !url.pathname.endsWith('/login'), { timeout: 15000 });
}

async function open(page, pathName, selector) {
    await page.goto(base + pathName, { waitUntil: 'domcontentloaded' });
    await page.waitForSelector(selector, { timeout: 15000 });
    await pause(page);
}

async function theme(page, name) {
    await page.evaluate(async (name) => {
        localStorage.setItem('dashboard_theme', name);
        const token = document.querySelector('meta[name="csrf-token"]')?.content || '';
        const res = await fetch('/api/preferences', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': token },
            body: JSON.stringify({ theme: name }),
        });
        if (!res.ok) {
            throw new Error('Could not set theme');
        }
    }, name);
    await page.reload({ waitUntil: 'domcontentloaded' });
    await pause(page);
}

async function pause(page) {
    await page.waitForTimeout(700);
}

async function save(page, name) {
    const file = path.join(outDir, name + '.png');
    await page.screenshot({ path: file, fullPage: false });
    keep.add(name + '.webp');
}

async function compress() {
    for (const name of keep) {
        const png = path.join(outDir, name.replace(/\.webp$/, '.png'));
        const webp = path.join(outDir, name);
        await exec('cwebp', ['-quiet', '-q', '72', png, '-o', webp]);
        let size = (await stat(webp)).size;
        if (size > 300 * 1024) {
            await exec('cwebp', ['-quiet', '-q', '58', png, '-o', webp]);
            size = (await stat(webp)).size;
        }
        if (size > 300 * 1024) {
            await exec('cwebp', ['-quiet', '-q', '46', png, '-o', webp]);
        }
        await rm(png);
    }
}

async function dropUnused() {
    for (const name of await readdir(outDir)) {
        if (name.endsWith('.webp') && !keep.has(name)) {
            await rm(path.join(outDir, name));
        }
    }
}
