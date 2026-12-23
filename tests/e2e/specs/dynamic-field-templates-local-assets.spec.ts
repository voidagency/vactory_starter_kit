import { execFileSync } from 'node:child_process';
import { test, expect } from '@playwright/test';

/**
 * Liste et aperçus des templates du champ dynamique sans requête externe
 * (Redmine #72981).
 *
 * Les aperçus (static.html.twig) chargeaient leurs images sur un service
 * d'images factices : le back-office dépendait d'un service externe. Le
 * parcours ouvre chaque onglet de la liste des templates
 * (/vactory/templates/list) puis l'aperçu de chaque template
 * (/vactory/templates/view/…) des modules de widgets du profil, et échoue si
 * une requête part vers un autre domaine que le site, ou si une image de
 * vactory_placeholder_image() (SVG en ligne de vactory_core) ne s'affiche pas.
 *
 * Les modules de widgets inactifs sont activés par drush (E2E_DRUSH, donné par
 * run.sh) et restent actifs, comme vactory_dynamic_field_default pour les
 * autres parcours : vactory_dynamic_field_sliders laisse ses styles d'image à
 * la désinstallation, ce qui empêche de le réactiver.
 */

const WIDGET_MODULES = [
  'vactory_dynamic_field_default',
  'vactory_dynamic_field_bootstrap',
  'vactory_dynamic_field_froala',
  'vactory_dynamic_field_sliders',
  'vactory_dynamic_field_wysiwyg_templates',
];

function drush(args: string[]): string {
  const [bin, ...pre] = (process.env.E2E_DRUSH as string).split(' ').filter(Boolean);
  return execFileSync(bin, [...pre, ...args], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }).trim();
}

const storageState = process.env.E2E_STORAGE_STATE ? JSON.parse(process.env.E2E_STORAGE_STATE) : undefined;
test.use({ storageState, trace: 'off', video: 'off', screenshot: 'only-on-failure' });

test.beforeAll(() => {
  test.skip(!process.env.E2E_DRUSH, 'E2E_DRUSH absent (lancer par run.sh) : modules de widgets non activables');
  const active = drush(['pm:list', '--status=enabled', '--type=module', '--field=name']).split('\n');
  const missing = WIDGET_MODULES.filter((m) => !active.includes(m));
  if (missing.length) drush(['pm:install', ...missing, '-y']);
});

test('liste et aperçus des templates : aucune requête vers un domaine externe', async ({ page, baseURL }) => {
  test.setTimeout(15 * 60 * 1000);
  const siteHost = new URL(baseURL as string).host;
  const external: string[] = [];
  let current = '';
  // Toute requête vers un autre domaine est notée puis coupée (le parcours ne
  // dépend pas du réseau, et une ressource externe lente ne le bloque pas).
  await page.context().route((url) => url.host !== siteHost, async (route) => {
    const url = new URL(route.request().url());
    external.push(`${current} -> ${url.origin}${url.pathname}`);
    await route.abort('blockedbyclient');
  });

  // Images de vactory_placeholder_image() (SVG en ligne) : affichées.
  let placeholders = 0;
  const brokenPlaceholders: string[] = [];

  const visit = async (path: string) => {
    current = path;
    const res = await page.goto(path, { waitUntil: 'load' });
    expect(res?.status(), path).toBe(200);
    // Images différées (lazyload) : faire défiler la page.
    await page.evaluate(() => window.scrollTo(0, document.body.scrollHeight));
    await page.waitForLoadState('networkidle');
    const images = await page.locator('img[src^="data:image/svg+xml"]').evaluateAll(
      (imgs) => imgs.map((img) => (img as HTMLImageElement).complete && (img as HTMLImageElement).naturalWidth > 0),
    );
    placeholders += images.length;
    if (images.includes(false)) brokenPlaceholders.push(path);
  };

  const views = new Set<string>();
  await test.step('Liste des templates, chaque onglet', async () => {
    await visit('/en/vactory/templates/list');
    const tabs = await page.locator('.navbar-nav a.nav-link').evaluateAll(
      (links) => links.map((a) => (a as HTMLAnchorElement).pathname),
    );
    expect(tabs.length, 'onglets de la liste').toBeGreaterThan(0);
    for (const tab of tabs) {
      await visit(tab);
      for (const href of await page.locator('a[href*="/vactory/templates/view/"]').evaluateAll(
        (links) => links.map((a) => (a as HTMLAnchorElement).pathname),
      )) views.add(href);
    }
  });

  await test.step('Aperçu de chaque template', async () => {
    const own = [...views].filter((v) => /\/view\/vactory_(default|bootstrap|froala|sliders|wysiwyg)/.test(decodeURIComponent(v)));
    expect(own.length, 'aperçus des modules de widgets du profil').toBeGreaterThan(100);
    for (const view of views) await visit(view);
  });

  expect(placeholders, 'images de vactory_placeholder_image() affichées').toBeGreaterThan(0);
  expect(brokenPlaceholders, 'pages dont une image de vactory_placeholder_image() ne s\'affiche pas').toEqual([]);

  const found = [...new Set(external)];
  for (const line of found) console.error(`[requête externe] ${line}`);
  expect(found, 'requêtes vers un domaine externe').toEqual([]);
});
