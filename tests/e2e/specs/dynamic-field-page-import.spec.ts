import fs from 'node:fs';
import { test, expect } from '@playwright/test';
import {
  capturer, chooseTemplate, cleanupContent, fixtureScript, newPage, nidByTitle, phpJson, requireDrush, savePage,
  saveTemplate, storageState, storedDf, topDialog, waitAjax, watch, type Watcher,
} from '../lib/dynamic-field';

/**
 * Parcours : export puis import Excel d'une page à champ dynamique
 * (vactory_page_import, Redmine #73141).
 *
 * 1. Page « E2E all fields » (fixtures/dynamic-field-setup.php) créée par la
 *    popin : titre, sous-titre, titre commun.
 * 2. Export (/admin/structure/vactory_page/export) : page cochée, batch,
 *    fichier .xlsx téléchargé depuis la page de téléchargement.
 * 3. Valeurs du champ dynamique changées en base (comme une modification faite
 *    après l'export).
 * 4. Import du fichier (/admin/structure/vactory_page/import) : batch, message
 *    de succès ; le champ dynamique de la page reprend les valeurs exportées,
 *    page rendue avec elles.
 * Module activé le temps du parcours s'il ne l'était pas ; page supprimée.
 */

const RUN = `${Date.now()}`;
const PREFIX = `e2e-df-import-${RUN}`;
let widgetId = '';
let enabled: string[] = [];
const createdNids: string[] = [];
let w: Watcher;

test.use({ storageState });

test.beforeAll(() => {
  requireDrush();
  widgetId = fixtureScript<{ widgets: Record<string, string> }>('dynamic-field-setup.php').widgets.e2e_all_fields;
  enabled = fixtureScript<{ enabled: string[] }>('dynamic-field-modules.php', ['enable', 'vactory_page_import']).enabled;
});

test.afterAll(() => {
  if (!process.env.E2E_DRUSH) return;
  cleanupContent(createdNids, PREFIX);
  if (enabled.length) fixtureScript('dynamic-field-modules.php', ['restore', enabled.join(',')]);
  fixtureScript('dynamic-field-cleanup.php');
});

test.beforeEach(({ page }) => {
  w = watch(page);
});

test.afterEach(({}, testInfo) => {
  w.judge(testInfo);
});

/** Attend la fin d'un batch Drupal (page de progression puis redirection). */
async function waitBatch(page: import('@playwright/test').Page) {
  await page.waitForURL((u) => !/\/batch/.test(u.pathname), { timeout: 120_000 });
  await waitAjax(page);
}

test('export puis import Excel : le champ dynamique reprend les valeurs exportées', async ({ page }, testInfo) => {
  const capture = capturer(page, testInfo);
  const pageTitle = `E2E DF import ${RUN}`;
  const v = { title: `E2E titre exporté ${RUN}`, subtitle: `E2E sous-titre exporté ${RUN}`, extra: `E2E commun exporté ${RUN}` };
  let nid = '';
  let xlsx = '';

  await test.step('Page créée par la popin', async () => {
    await newPage(page, pageTitle, `E2E paragraphe ${RUN}`);
    await chooseTemplate(page, 'E2E', /E2E all fields$/);
    const df = topDialog(page);
    await df.locator('[name="components[0][title]"]').fill(v.title);
    await df.locator('[name="components[0][subtitle]"]').fill(v.subtitle);
    await df.locator('[name="components[extra_field][extra_title]"]').fill(v.extra);
    await saveTemplate(page, widgetId);
    await savePage(page, pageTitle, 'created');
    nid = nidByTitle(pageTitle);
    createdNids.push(nid);
  });

  await test.step('Export : page cochée, batch, fichier .xlsx téléchargé', async () => {
    await page.goto('/en/admin/structure/vactory_page/export');
    const row = page.locator('table tr').filter({ hasText: pageTitle });
    await expect(row).toHaveCount(1);
    await row.locator('input[type="checkbox"]').check();
    await page.getByRole('button', { name: 'Export pages' }).click();
    await waitBatch(page);
    await expect(page).toHaveURL(/\/admin\/structure\/vactory_page\/download/);
    const link = page.getByRole('link', { name: 'Download File' });
    await expect(link).toBeVisible();
    await capture('export-telechargement');
    const href = await link.getAttribute('href');
    const res = await page.request.get(href!);
    expect(res.status(), 'fichier exporté servi').toBe(200);
    const body = await res.body();
    expect(body.subarray(0, 2).toString(), 'archive .xlsx (zip)').toBe('PK');
    xlsx = testInfo.outputPath(`${PREFIX}.xlsx`);
    fs.writeFileSync(xlsx, body);
    await w.noErrorOnScreen('export');
  });

  await test.step('Valeurs changées en base après l\'export', async () => {
    phpJson(
      `$n = \\Drupal\\node\\Entity\\Node::load(${Number(nid)}); $p = $n->get('field_vactory_paragraphs')->referencedEntities()[0];`
      + ` $f = $p->get('field_vactory_component'); $d = json_decode($f->widget_data, TRUE); $d['0']['title'] = 'E2E changé'; $d['extra_field']['extra_title'] = 'E2E changé';`
      + ` $p->set('field_vactory_component', ['widget_id' => $f->widget_id, 'widget_data' => json_encode($d)]); $p->save(); echo json_encode([]);`,
    );
    expect(storedDf(nid).data['0'].title).toBe('E2E changé');
  });

  await test.step('Import du fichier : batch, succès, valeurs exportées reprises', async () => {
    await page.goto('/en/admin/structure/vactory_page/import');
    await page.locator('input[type="file"]').first().setInputFiles(xlsx);
    await waitAjax(page);
    await page.getByRole('button', { name: 'Start process' }).click();
    await waitBatch(page);
    await expect(page.locator('.messages--status, [data-drupal-messages]').first()).toContainText(/Successfully processed 1 pages?\./);
    await capture('import-termine');
    await w.noErrorOnScreen('import');
    const s = storedDf(nid);
    expect(s.widget_id).toBe(widgetId);
    expect(s.data['0'].title).toBe(v.title);
    expect(s.data['0'].subtitle).toBe(v.subtitle);
    expect(s.data.extra_field.extra_title).toBe(v.extra);
    const res = await page.goto(`/en/node/${nid}`);
    expect(res?.status()).toBe(200);
    await expect(page.locator('.e2e-all-fields [data-e2e="title"]').first()).toHaveText(v.title);
  });
});
