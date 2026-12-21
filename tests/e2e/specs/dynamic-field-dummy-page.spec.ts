import { execFileSync } from 'node:child_process';
import { test, expect } from '@playwright/test';

/**
 * Page factice du champ dynamique : formulaire « Generate page »
 * (/admin/dyanmic_fields/generate, module vactory_dynamic_field_dummy), template
 * « Banner default » (vactory_banner:default, deux images) (Redmine #72981).
 *
 * Les images de la page venaient de picsum.photos : sans accès au réseau, la
 * génération levait un avertissement et créait des médias sans image. Elles
 * viennent maintenant du module (assets/images, fichiers
 * generated-media-for-dummy-content-dummy-<n>.jpg). Le parcours lance le
 * formulaire et son batch, puis lit en base les médias de la page, qu'il
 * supprime ensuite avec la page.
 */

const TEMPLATE_TAB = 'Banners';
const WIDGET_ID = 'vactory_banner:default';
const SHIPPED_FILE = /^generated-media-for-dummy-content-dummy-\d+\.jpg$/;

function drush(args: string[]): string {
  const [bin, ...pre] = (process.env.E2E_DRUSH as string).split(' ').filter(Boolean);
  return execFileSync(bin, [...pre, ...args], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }).trim();
}

const storageState = process.env.E2E_STORAGE_STATE ? JSON.parse(process.env.E2E_STORAGE_STATE) : undefined;
test.use({ storageState });

const title = `E2E dummy page ${Date.now()}`;
let nid = '';

test.beforeAll(() => {
  test.skip(!process.env.E2E_DRUSH, 'E2E_DRUSH absent (lancer par run.sh) : vérifications en base impossibles');
  drush(['pm:install', 'vactory_dynamic_field_dummy', '-y']);
});

test.afterAll(() => {
  if (!nid) return;
  // La page, ses paragraphes et les médias générés pour elle.
  drush(['php:eval', `$n = \\Drupal\\node\\Entity\\Node::load(${nid}); if ($n) { foreach ($n->get('field_vactory_paragraphs')->referencedEntities() as $p) { foreach (json_decode($p->get('field_vactory_component')->widget_data, TRUE) ?? [] as $item) { array_walk_recursive($item, function ($v, $k) { if ($k === 'target_id') { \\Drupal\\media\\Entity\\Media::load($v)?->delete(); } }); } $p->delete(); } $n->delete(); }`]);
});

test('page factice : images livrées par le module, sans téléchargement', async ({ page }) => {
  const jsErrors: string[] = [];
  page.on('pageerror', (e) => jsErrors.push(e.message));

  await test.step('Formulaire : titre, anglais, template « Banner default »', async () => {
    await page.goto('/en/admin/dyanmic_fields/generate');
    await page.getByLabel('Page Title').fill(title);
    await page.locator('select[name="languages[]"]').selectOption(['en']);
    await page.locator('summary', { hasText: 'Available widgets' }).click();
    // Onglet « Banners » : le premier, ouvert par défaut.
    await expect(page.getByText(TEMPLATE_TAB, { exact: true }).first()).toBeVisible();
    await page.locator(`input[name="${WIDGET_ID}"]`).check({ force: true });
  });

  await test.step('Batch de génération', async () => {
    await page.getByRole('button', { name: 'Run generate page' }).click();
    await expect(page.getByText('Creating pages with process was successful.')).toBeVisible({ timeout: 120_000 });
    await expect(page.locator('.messages--error')).toHaveCount(0);
  });

  await test.step('En base : images de la page livrées par le module', async () => {
    nid = drush(['sql:query', `SELECT nid FROM node_field_data WHERE title = '${title}' LIMIT 1`]);
    expect(nid).toMatch(/^\d+$/);
    const files = JSON.parse(drush(['php:eval', `$out = []; foreach (\\Drupal\\node\\Entity\\Node::load(${nid})->get('field_vactory_paragraphs')->referencedEntities() as $p) { $data = json_decode($p->get('field_vactory_component')->widget_data, TRUE); array_walk_recursive($data, function ($v, $k) use (&$out) { if ($k === 'target_id') { $m = \\Drupal\\media\\Entity\\Media::load($v); $f = $m?->get('field_media_image')->entity; $out[] = $f ? basename($f->getFileUri()) . ' ' . filesize($f->getFileUri()) : 'none'; } }); } echo json_encode($out);`])) as string[];
    // Image et image mobile du template.
    expect(files).toHaveLength(2);
    for (const file of files) {
      const [name, size] = file.split(' ');
      expect(name).toMatch(SHIPPED_FILE);
      expect(Number(size)).toBeGreaterThan(0);
    }
  });

  expect(jsErrors).toEqual([]);
});
