// Usage (inside the sandbox): node shoot.mjs <spec.mjs> <out-dir> <ids.json> [only-file-prefix]
// Logs in per user, opens each URL, runs simple steps, saves PNGs. Never submits a form unless a step does.
import { chromium } from 'playwright-core';
import { readFileSync, mkdirSync } from 'node:fs';
import { pathToFileURL } from 'node:url';

const [specPath, outDir, idsPath, only] = process.argv.slice(2);
const shots = (await import(pathToFileURL(specPath))).default;
const ids = JSON.parse(readFileSync(idsPath, 'utf8'));
const BASE = 'http://127.0.0.1:8000';
mkdirSync(outDir, { recursive: true });

const resolve = (url) => url.replace(/\{([^}]+)\}/g, (_, k) => {
  if (!(k in ids)) throw new Error(`unknown id ${k}`);
  return ids[k];
});

const browser = await chromium.launch({ executablePath: process.env.CHROME, args: ['--no-sandbox'] });
const contexts = {};

async function pageFor(user) {
  if (!contexts[user]) {
    const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, deviceScaleFactor: 1, locale: 'id-ID' });
    const p = await ctx.newPage();
    if (user !== 'guest') {
      await p.goto(`${BASE}/admin/login`);
      await p.locator('input[id="form.username"]').fill(user);
      await p.locator('input[id="form.password"]').fill('password');
      await p.getByRole('button', { name: /sign in|masuk|login/i }).click();
      await p.waitForURL((u) => !u.pathname.endsWith('/login'));
    }
    await p.close();
    contexts[user] = ctx;
  }
  return contexts[user].newPage();
}

const btn = (p, name) => p.getByRole('button', { name, exact: true }).or(p.getByRole('link', { name, exact: true })).or(p.getByRole('menuitem', { name, exact: true })).first();

let failed = 0;
for (const s of shots) {
  if (only && !s.file.startsWith(only)) continue;
  const p = await pageFor(s.user);
  try {
    const res = await p.goto(BASE + resolve(s.url), { waitUntil: 'networkidle' });
    if (res.status() >= 400) throw new Error(`HTTP ${res.status()} for ${s.user}`);
    // Avatars come from an external service the sandbox cannot reach; hide the broken image.
    await p.addStyleTag({ content: '.fi-avatar{visibility:hidden}' });
    // Relation managers lazy-load when scrolled into view.
    await p.evaluate(() => window.scrollTo(0, document.body.scrollHeight));
    await p.waitForLoadState('networkidle');
    await p.waitForTimeout(500);
    await p.evaluate(() => window.scrollTo(0, 0));
    for (const step of s.steps ?? []) {
      if (step.click) await btn(p, step.click).click();
      if (step.clickText) await p.getByText(step.clickText, { exact: true }).first().click();
      // row: [text in the table row, button/link name] — acts on one row when several rows have the same button.
      if (step.row) await p.locator('tr', { hasText: step.row[0] }).first().getByRole('button', { name: step.row[1], exact: true }).first().click();
      if (step.fill) await p.getByLabel(step.fill[0]).first().fill(step.fill[1]);
      if (step.scroll) await p.getByText(step.scroll, { exact: true }).first().scrollIntoViewIfNeeded();
      await p.waitForLoadState('networkidle');
      await p.waitForTimeout(step.wait ?? 400);
    }
    if (s.full) {
      // A tab switched in a step may lazy-load its table; trigger it, then shoot from the top (sticky header).
      await p.evaluate(() => window.scrollTo(0, document.body.scrollHeight));
      await p.waitForLoadState('networkidle');
      await p.waitForTimeout(800);
      await p.evaluate(() => window.scrollTo(0, 0));
    }
    await p.waitForTimeout(300);
    await p.screenshot({ path: `${outDir}/${s.file}.png`, fullPage: !!s.full });
    console.log('ok  ', s.file);
  } catch (e) {
    failed++;
    console.log('FAIL', s.file, e.message.split('\n')[0]);
    await p.screenshot({ path: `${outDir}/_fail-${s.file}.png` }).catch(() => {});
  }
  await p.close();
}
await browser.close();
process.exit(failed ? 1 : 0);
