import { test, expect } from '@playwright/test';
import {
  anonymousApi, capturer, chooseTemplate, cleanupContent, fixtureScript, frontDf, newPage, nidByTitle, phpJson,
  reopenTemplate, requireDrush, savePage, saveTemplate, storageState, storedDf, topDialog, waitAjax, watch,
  type Watcher,
} from '../lib/dynamic-field';

/**
 * Parcours : contenu en attente du champ dynamique (Redmine #73141).
 *
 * Réglage « Enable pending static content feature » coché par le formulaire
 * de réglages ; template « E2E all fields » (fixtures/dynamic-field-setup.php).
 * 1. Page créée par la popin (le contenu en attente demande une entité
 *    enregistrée : contexte de la popin).
 * 2. Réédition : case « en attente » du texte alternatif cochée : champ rempli d'un
 *    contenu par défaut ; page enregistrée.
 * 3. En base : ligne content_progress en attente, `pending_content` du champ ;
 *    tableau de bord /admin/content/pending : le champ et la page ; JSON:API :
 *    `pending_content` donné au front.
 * 4. Case décochée : plus en attente (base, tableau de bord).
 * Page, lignes content_progress et réglages remis comme avant.
 */

const RUN = `${Date.now()}`;
const PREFIX = `e2e-df-pending-${RUN}`;
let widgetId = '';
const createdNids: string[] = [];
let w: Watcher;

test.use({ storageState });

test.beforeAll(() => {
  requireDrush();
  widgetId = fixtureScript<{ widgets: Record<string, string> }>('dynamic-field-setup.php').widgets.e2e_all_fields;
});

test.afterAll(() => {
  if (!process.env.E2E_DRUSH) return;
  const ids = createdNids.filter((n) => /^\d+$/.test(n)).join(',');
  if (ids) phpJson(`\\Drupal::database()->delete('content_progress')->condition('entity_id', [${ids}], 'IN')->execute(); echo json_encode([]);`);
  cleanupContent(createdNids, PREFIX);
  // Remet vactory_dynamic_field.settings tel que dynamic-field-setup.php l'a
  // gardé avant le parcours (réglages de la popin, contenu en attente).
  fixtureScript('dynamic-field-cleanup.php');
});

test.beforeEach(({ page }) => {
  w = watch(page);
});

test.afterEach(({}, testInfo) => {
  w.judge(testInfo);
});

function progressRows(nid: string): { field_name: string; pending: string; widget_id: string }[] {
  return phpJson(
    `echo json_encode(\\Drupal::database()->select('content_progress', 'c')->fields('c', ['field_name', 'pending', 'widget_id'])`
    + `->condition('entity_id', ${Number(nid)})->execute()->fetchAll());`,
  );
}

test('contenu en attente : case de la popin, base, tableau de bord, JSON:API', async ({ page, baseURL }, testInfo) => {
  const capture = capturer(page, testInfo);
  const pageTitle = `E2E DF attente ${RUN}`;
  let nid = '';

  await test.step('Réglages : contenu en attente activé', async () => {
    await page.goto('/en/admin/config/system/dynamic-field-configuration');
    await page.locator('input[name="pending_content"]').check();
    await page.locator('#edit-submit').click();
    await expect(page.locator('.messages--status, [data-drupal-messages]').first()).toContainText('The configuration options have been saved.');
  });

  await test.step('Page créée par la popin', async () => {
    await newPage(page, pageTitle, `E2E paragraphe ${RUN}`);
    await chooseTemplate(page, 'E2E', /E2E all fields$/);
    const df = topDialog(page);
    // Pas encore d'entité : pas de case « en attente ».
    await expect(df.locator('[name="components[0][dummy_image_alt]"]')).toHaveCount(0);
    await df.locator('[name="components[0][title]"]').fill(`E2E titre ${RUN}`);
    await saveTemplate(page, widgetId);
    await savePage(page, pageTitle, 'created');
    nid = nidByTitle(pageTitle);
    createdNids.push(nid);
  });

  await test.step('Réédition : texte alternatif mis en attente, contenu par défaut, page enregistrée', async () => {
    await reopenTemplate(page, `/en/node/${nid}/edit`);
    const df = topDialog(page);
    const box = df.locator('[name="components[0][dummy_image_alt]"]');
    await expect(box).toBeVisible();
    await expect(box).not.toBeChecked();
    await box.check();
    await waitAjax(page);
    await expect(topDialog(page).locator('[name="components[0][image_alt]"]'), 'contenu par défaut posé').not.toHaveValue('');
    await capture('popin-en-attente');
    await saveTemplate(page, widgetId);
    await savePage(page, pageTitle, 'updated');
  });

  await test.step('Base, tableau de bord et JSON:API : le champ est en attente', async () => {
    const rows = progressRows(nid);
    expect(rows.map((r) => [r.field_name, String(r.pending), r.widget_id])).toContainEqual(['components.0.image_alt', '1', widgetId]);
    const s = storedDf(nid);
    expect(s.data.pending_content).toContain('0.image_alt');
    await page.goto('/en/admin/content/pending');
    await expect(page.locator('main, body').first()).toContainText('E2E image alt');
    await expect(page.locator('main, body').first()).toContainText(pageTitle);
    await capture('tableau-de-bord');
    await w.noErrorOnScreen('tableau de bord');
    const api = await anonymousApi(baseURL);
    try {
      const res = await page.goto(`/en/node/${nid}`);
      expect(res?.status()).toBe(200);
      const alias = new URL(page.url()).pathname.replace(/^\/en/, '') || `/node/${nid}`;
      const { data } = await frontDf(api, 'en', alias);
      expect(data.pending_content).toContain('components.0.image_alt');
    } finally {
      await api.dispose();
    }
  });

  await test.step('Case décochée : le champ n\'est plus en attente', async () => {
    await reopenTemplate(page, `/en/node/${nid}/edit`);
    const box = topDialog(page).locator('[name="components[0][dummy_image_alt]"]');
    await expect(box).toBeChecked();
    await box.uncheck();
    await waitAjax(page);
    await saveTemplate(page, widgetId);
    await savePage(page, pageTitle, 'updated');
    const rows = progressRows(nid).filter((r) => r.field_name === 'components.0.image_alt');
    expect(rows.map((r) => String(r.pending))).toEqual(['0']);
    expect(storedDf(nid).data.pending_content ?? []).not.toContain('0.image_alt');
  });
});
