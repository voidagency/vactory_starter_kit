import { test, expect, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';

/**
 * Pages qui passent par les fonctions du cœur remplacées (Redmine #72292) :
 * vue intégrée par vactory_render('views', ...) dans un template Dynamic
 * Field, extrait (formateur « Excerpt » de vactory_field), blocs lus par le
 * front (internal_blocks de JSON:API), lien de connexion à usage unique du
 * mail de réinitialisation échangé contre un jeton (POST /oauth/one-time-token).
 *
 * Contenu créé par fixtures/core-replacements-setup.php (drush php:script),
 * supprimé à la fin par core-replacements-cleanup.php. Le lien et le secret
 * du client restent en mémoire : jamais affichés ni joints au rapport.
 */

type Setup = {
  run: string;
  page: { nid: number; uuid: string; path: string };
  listed: string;
  block: string;
  client: { id: string; secret: string };
  link: { uid: string; timestamp: string; hash: string };
};

const FIXTURES = 'profiles/contrib/vactory_starter_kit/tests/e2e/fixtures';

function drush(args: string[]): string {
  const cmd = process.env.E2E_DRUSH;
  if (!cmd) throw new Error('E2E_DRUSH manquant : lancer par ./run.sh <instance>.');
  const [bin, ...pre] = cmd.split(' ').filter(Boolean);
  return execFileSync(bin, [...pre, ...args], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }).trim();
}

const storageState = process.env.E2E_STORAGE_STATE ? JSON.parse(process.env.E2E_STORAGE_STATE) : undefined;

let setup: Setup;

test.beforeAll(() => {
  const out = drush(['php:script', `${FIXTURES}/core-replacements-setup.php`]);
  setup = JSON.parse(out.slice(out.indexOf('{')));
});

test.afterAll(() => {
  if (setup?.run) drush(['php:script', `${FIXTURES}/core-replacements-cleanup.php`, setup.run]);
});

async function shot(page: Page, testInfo: any, name: string) {
  const file = testInfo.outputPath(`${name}.png`);
  await page.screenshot({ path: file, fullPage: true });
  await testInfo.attach(name, { path: file, contentType: 'image/png' });
}

test('visiteur : vue intégrée, extrait et blocs du front', async ({ browser }, testInfo) => {
  const context = await browser.newContext({ ignoreHTTPSErrors: true });
  const page = await context.newPage();
  const jsErrors: string[] = [];
  page.on('pageerror', (e) => jsErrors.push(e.message));

  await test.step('Page : vue « Recent content » intégrée, vue « Content » refusée', async () => {
    const res = await page.goto(setup.page.path);
    expect(res?.status()).toBe(200);
    const recent = page.locator('.e2e-view-recent .view-id-content_recent.view-display-id-block_1');
    await expect(recent).toBeVisible();
    await expect(recent).toContainText(setup.listed);
    await expect(page.locator('.e2e-view-content .view')).toHaveCount(0);
    await shot(page, testInfo, 'visiteur-page');
  });

  await test.step('Extrait : coupé à la phrase, « [...] »', async () => {
    await expect(page.locator(`[class*="field-${setup.run}"]`)).toHaveText(/^\s*First sentence of the excerpt\. \[\.\.\.\]\s*$/);
  });

  await test.step('JSON:API : le bloc placé est dans internal_blocks', async () => {
    const res = await page.request.get(`/en/api/node/vactory_page/${setup.page.uuid}`);
    expect(res.status()).toBe(200);
    const blocks = (await res.json()).data.attributes.internal_blocks as { id: string; plugin: string }[];
    const block = blocks.find((b) => b.id === setup.block);
    expect(block, 'bloc lu par le front').toBeTruthy();
    expect(block!.plugin).toMatch(/^block_content:/);
  });

  expect(jsErrors, 'erreurs JavaScript non attrapées').toEqual([]);
  await context.close();
});

test('administrateur : la vue « Content » intégrée est visible', async ({ browser }, testInfo) => {
  const context = await browser.newContext({ ignoreHTTPSErrors: true, storageState });
  const page = await context.newPage();
  await page.goto(setup.page.path);
  const content = page.locator('.e2e-view-content .view-id-content.view-display-id-page_1');
  await expect(content).toBeVisible();
  await expect(content).toContainText(setup.listed);
  await shot(page, testInfo, 'administrateur-page');
  await context.close();
});

test('lien à usage unique du mail : échangé contre un jeton', async ({ playwright }) => {
  const request = await playwright.request.newContext({ baseURL: test.info().project.use.baseURL, ignoreHTTPSErrors: true });
  const form = { ...setup.link, client_id: setup.client.id, client_secret: setup.client.secret };

  const check = await request.get('/oauth/one-time-token-check', { params: setup.link });
  expect(check.status()).toBe(200);

  const ok = await request.post('/oauth/one-time-token', { form, headers: { Accept: 'application/json' } });
  expect(ok.status()).toBe(200);
  const body = await ok.json();
  expect(typeof body.access_token).toBe('string');
  expect(body.access_token.length).toBeGreaterThan(20);

  const wrong = await request.post('/oauth/one-time-token', {
    form: { ...form, hash: `${setup.link.hash}x` },
    headers: { Accept: 'application/json' },
  });
  expect(wrong.status()).toBe(401);
  expect((await wrong.json()).error).toBe('one_time_login_failed');
  await request.dispose();
});
