import { test, expect, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';

/**
 * Bloc « Social Media Links » livré par le profil
 * (config/install/block.block.socialmedialinks.yml) et module
 * social_media_links (exigé en ^2.11, Redmine #72409).
 *
 * 1. Visiteur : le bloc, activé, est rendu dans le thème par défaut avec ses
 *    liens (plateformes remplies, ordre des poids, préfixe d'URL de la
 *    plateforme).
 * 2. Ce que lit le front : /api/available-social-media (vactory_decoupled)
 *    liste les plateformes du module.
 * 3. Administrateur : le formulaire du bloc s'enregistre ; la config stockée
 *    suit son schéma (poids entiers, show_name booléen) et la page rend la
 *    nouvelle valeur.
 *
 * État préparé par fixtures/social-media-links-setup.php (drush php:script),
 * remis comme avant par social-media-links-cleanup.php.
 */

type Link = { id: string; weight: number; prefix: string; url: string };
type Setup = { theme: string; default_theme: string; links: Link[]; platforms: string[] };

const FIXTURES = 'profiles/contrib/vactory_starter_kit/tests/e2e/fixtures';
const E2E_VALUE = 'e2e-social-media-links';

function drush(args: string[]): string {
  const cmd = process.env.E2E_DRUSH;
  if (!cmd) throw new Error('E2E_DRUSH manquant : lancer par ./run.sh <instance>.');
  const [bin, ...pre] = cmd.split(' ').filter(Boolean);
  return execFileSync(bin, [...pre, ...args], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }).trim();
}

function json<T>(out: string): T {
  return JSON.parse(out.slice(out.indexOf('{')));
}

async function shot(page: Page, testInfo: any, name: string) {
  const file = testInfo.outputPath(`${name}.png`);
  await page.screenshot({ path: file, fullPage: true });
  await testInfo.attach(name, { path: file, contentType: 'image/png' });
}

/** Les liens d'icône du bloc, dans l'ordre du rendu. */
async function renderedLinks(page: Page): Promise<string[]> {
  const block = page.locator('.block-social-media-links').first();
  await expect(block).toBeVisible();
  return block.locator('a[class^="social-media-link-icon--"]').evaluateAll(
    (as) => as.map((a) => `${a.className.replace('social-media-link-icon--', '')} ${a.getAttribute('href')}`),
  );
}

const storageState = process.env.E2E_STORAGE_STATE ? JSON.parse(process.env.E2E_STORAGE_STATE) : undefined;

let setup: Setup;

test.describe.configure({ mode: 'serial' });

test.beforeAll(() => {
  setup = json<Setup>(drush(['php:script', `${FIXTURES}/social-media-links-setup.php`]));
});

test.afterAll(() => {
  drush(['php:script', `${FIXTURES}/social-media-links-cleanup.php`]);
});

test('visiteur : bloc rendu avec ses liens, dans l\'ordre des poids', async ({ browser }, testInfo) => {
  expect(setup.theme, 'bloc livré pour le thème par défaut').toBe(setup.default_theme);
  expect(setup.links.length, 'plateformes remplies dans la config livrée').toBeGreaterThan(0);

  const context = await browser.newContext({ ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
  const page = await context.newPage();
  const jsErrors: string[] = [];
  page.on('pageerror', (e) => jsErrors.push(e.message));

  const res = await page.goto('/en');
  expect(res?.status()).toBe(200);
  const links = await renderedLinks(page);
  await page.locator('.block-social-media-links').first().scrollIntoViewIfNeeded();
  await shot(page, testInfo, 'bloc-social-media-links-visiteur');
  expect(links).toEqual(setup.links.map((l) => `${l.id} ${l.url}`));
  expect(jsErrors, 'erreurs JavaScript non attrapées').toEqual([]);
  await context.close();
});

test('front : /api/available-social-media liste les plateformes du module', async ({ request }, testInfo) => {
  const res = await request.get('/api/available-social-media?_format=json');
  expect(res.status()).toBe(200);
  const body = await res.json();
  await testInfo.attach('available-social-media.json', { body: JSON.stringify(body, null, 2), contentType: 'application/json' });
  const ids = body.data.map((p: { id: string }) => p.id).sort();
  expect(ids).toEqual([...setup.platforms].sort());
  for (const platform of body.data) {
    expect(Object.keys(platform)).toEqual(expect.arrayContaining(['id', 'name']));
  }
});

test.describe('administrateur', () => {
  test.use({ storageState });

  test('formulaire du bloc enregistré, config conforme au schéma, page à jour', async ({ page, browser }, testInfo) => {
    const first = setup.links[0];

    await test.step('Formulaire du bloc', async () => {
      await page.goto('/en/admin/structure/block/manage/socialmedialinks');
      const value = page.locator(`[name="settings[platforms][${first.id}][value]"]`);
      await expect(value).toBeVisible();
      await value.fill(E2E_VALUE);
      const showName = page.locator('[name="settings[appearance][show_name]"]');
      // Groupe « Appearance » replié : l'ouvrir comme le ferait l'utilisateur.
      if (!(await showName.isVisible())) {
        await page.locator('details', { has: showName }).locator('summary').first().click();
      }
      await showName.check();
      await shot(page, testInfo, 'bloc-social-media-links-formulaire');
      await page.getByRole('button', { name: 'Save block' }).click();
      await expect(page.locator('.messages--status, [data-drupal-messages] [role="contentinfo"]').first())
        .toContainText('The block configuration has been saved.');
    });

    await test.step('Config stockée : types du schéma', async () => {
      const stored = json<{ settings: any; schema: true | Record<string, string> }>(
        drush(['php:script', `${FIXTURES}/social-media-links-config.php`]),
      );
      // Réglages du bloc : schéma du module, sans clé inconnue ni valeur au
      // mauvais type. Les third_party_settings de vactory_field (conteneur
      // du bloc) n'ont pas de schéma : hors de ce parcours.
      const errors = stored.schema === true ? {} : stored.schema;
      const settingsErrors = Object.entries(errors)
        .filter(([key, error]) => key.includes(':settings.') || error !== 'missing schema');
      expect(settingsErrors).toEqual([]);
      expect(stored.settings.platforms[first.id].value).toBe(E2E_VALUE);
      expect(stored.settings.appearance.show_name).toBe(true);
      for (const platform of Object.values<any>(stored.settings.platforms)) {
        expect(typeof platform.weight).toBe('number');
      }
    });

    await test.step('Page rendue : nouvelle valeur et nom de la plateforme', async () => {
      const context = await browser.newContext({ ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
      const visitor = await context.newPage();
      await visitor.goto('/en');
      const links = await renderedLinks(visitor);
      expect(links[0]).toBe(`${first.id} ${first.prefix}${E2E_VALUE}`);
      await expect(visitor.locator(`.block-social-media-links a.social-media-link--${first.id}`)).toBeVisible();
      await visitor.locator('.block-social-media-links').first().scrollIntoViewIfNeeded();
      await shot(visitor, testInfo, 'bloc-social-media-links-apres-enregistrement');
      await context.close();
    });
  });
});
