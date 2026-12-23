import { execFileSync } from 'node:child_process';
import { test, expect } from '@playwright/test';

/**
 * Liste des templates du champ dynamique sans dossier des pages importées
 * (Redmine #73020).
 *
 * La plateforme de vactory_page_import lisait
 * sites/default/private/imported-pages-df, créé sans ses parents : sur un site
 * sans sites/default/private, les listes de templates (WidgetsManager :
 * /vactory/templates/list, popin du champ dynamique, modèles du tableau de
 * bord) répondaient 500. Le parcours active vactory_page_import, met de côté
 * sites/default/private le temps du test, puis ouvre la liste des templates :
 * 200 et des templates listés. Le dossier est remis en place à la fin.
 *
 * vactory_page_import reste actif (comme les modules de widgets des autres
 * parcours).
 */

const PRIVATE_DIR = 'sites/default/private';
const ASIDE_DIR = 'sites/default/private.e2e-73020';

function drush(args: string[]): string {
  const [bin, ...pre] = (process.env.E2E_DRUSH as string).split(' ').filter(Boolean);
  return execFileSync(bin, [...pre, ...args], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }).trim();
}

function php(code: string): string {
  return drush(['php:eval', `chdir(DRUPAL_ROOT); ${code}`]);
}

const storageState = process.env.E2E_STORAGE_STATE ? JSON.parse(process.env.E2E_STORAGE_STATE) : undefined;
test.use({ storageState, trace: 'off', video: 'off', screenshot: 'only-on-failure' });

test.beforeAll(() => {
  test.skip(!process.env.E2E_DRUSH, 'E2E_DRUSH absent (lancer par run.sh) : site non préparable');
  const active = drush(['pm:list', '--status=enabled', '--type=module', '--field=name']).split('\n');
  if (!active.includes('vactory_page_import')) drush(['pm:install', 'vactory_page_import', '-y']);
  // Site sans sites/default/private, comme celui du ticket.
  php(`if (is_dir("${PRIVATE_DIR}") && !file_exists("${ASIDE_DIR}")) { rename("${PRIVATE_DIR}", "${ASIDE_DIR}"); }`);
  drush(['cr']);
});

test.afterAll(() => {
  if (!process.env.E2E_DRUSH) return;
  // Retire ce que la liste a pu créer, puis remet le dossier d'origine.
  php(`if (is_dir("${ASIDE_DIR}")) { if (is_dir("${PRIVATE_DIR}")) { \\Drupal::service("file_system")->deleteRecursive("${PRIVATE_DIR}"); } rename("${ASIDE_DIR}", "${PRIVATE_DIR}"); }`);
});

test('liste des templates : 200 sans dossier des pages importées', async ({ page }) => {
  const res = await page.goto('/en/vactory/templates/list', { waitUntil: 'load' });
  expect(res?.status(), '/vactory/templates/list').toBe(200);

  const tabs = await page.locator('.navbar-nav a.nav-link').evaluateAll(
    (links) => links.map((a) => (a as HTMLAnchorElement).pathname),
  );
  expect(tabs.length, 'onglets de la liste').toBeGreaterThan(0);

  let views = 0;
  for (const tab of tabs) {
    const tabRes = await page.goto(tab, { waitUntil: 'load' });
    expect(tabRes?.status(), tab).toBe(200);
    views += await page.locator('a[href*="/vactory/templates/view/"]').count();
  }
  expect(views, 'templates listés').toBeGreaterThan(0);
});
