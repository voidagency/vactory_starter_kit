import { test, expect, type Locator, type Page } from '@playwright/test';
import {
  anonymousApi, capturer, cleanupContent, dialogButton, fixtureScript, newPage, nidByTitle, phpJson, requireDrush,
  savePage, storageState, topDialog, waitAjax, watch, type Watcher,
} from '../lib/dynamic-field';

/**
 * Parcours : champ dynamique à plusieurs valeurs, paragraphe « multi
 * templates » (onglets) dont chaque onglet porte un champ field_tab_templates
 * illimité (Redmine #73141).
 *
 * 1. Nouvelle page, paragraphe vactory_paragraph_multi_template (affichage en
 *    onglets), onglet titré.
 * 2. Premier template de l'onglet par la popin (« E2E all fields ») ; à
 *    l'enregistrement de la popin, le champ ajoute une valeur vide (« Choose
 *    template » de la valeur suivante) ; second template par la popin.
 * 3. Page enregistrée : en base deux valeurs dans l'ordre ; page rendue avec les
 *    deux ; JSON:API lu par le front (onglet inclus) : deux templates.
 * Page et paragraphes supprimés à la fin.
 */

const RUN = `${Date.now()}`;
const PREFIX = `e2e-df-multi-${RUN}`;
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
  cleanupContent(createdNids, PREFIX);
  fixtureScript('dynamic-field-cleanup.php');
});

test.beforeEach(({ page }) => {
  w = watch(page);
});

test.afterEach(({}, testInfo) => {
  w.judge(testInfo);
});

/** Popin ouverte depuis `link`, template « E2E all fields », titre saisi, enregistrée. */
async function fillTemplate(page: Page, link: Locator, title: string) {
  await link.click();
  const dialog = topDialog(page);
  await expect(dialog).toBeVisible();
  await dialog.locator('.horizontal-tabs-list a', { hasText: /^E2E$/ }).click();
  await dialog.locator('.form-item--template')
    .filter({ has: page.locator('.template-name', { hasText: /E2E all fields$/ }) })
    .locator('label').first().click();
  await dialogButton(dialog, 'Next').click();
  await waitAjax(page);
  await topDialog(page).locator('[name="components[0][title]"]').fill(title);
  await dialogButton(topDialog(page), 'Save template').click();
  await waitAjax(page);
  await expect(page.locator('.ui-dialog:visible')).toHaveCount(0);
}

test('champ à plusieurs valeurs : deux templates dans un onglet, enregistrés dans l\'ordre, rendus, lus par le front', async ({ page, baseURL }, testInfo) => {
  const capture = capturer(page, testInfo);
  const pageTitle = `E2E DF multi ${RUN}`;
  const first = `E2E onglet valeur 1 ${RUN}`;
  const second = `E2E onglet valeur 2 ${RUN}`;
  let nid = '';

  await test.step('Paragraphe multi templates, affichage en onglets, onglet titré', async () => {
    await newPage(page, pageTitle, `E2E paragraphe vide ${RUN}`);
    await page.locator('[name="field_vactory_paragraphs_vactory_paragraph_multi_template_add_more"]').dispatchEvent('mousedown');
    await waitAjax(page);
    const sub = 'field_vactory_paragraphs[1][subform]';
    await expect(page.locator(`[name="${sub}[field_vactory_title][0][value]"]`)).toBeVisible();
    await page.locator(`[name="${sub}[field_vactory_title][0][value]"]`).fill(`E2E multi ${RUN}`);
    await page.locator(`[name="${sub}[field_multi_paragraph_type]"][value="tab"]`).check();
    const tabTitle = page.locator(`[name="${sub}[field_vactory_paragraph_tab][0][subform][field_vactory_title][0][value]"]`);
    if (!(await tabTitle.count())) {
      await page.locator('[name="field_vactory_paragraphs_1_subform_field_vactory_paragraph_tab_vactory_paragraph_tab_add_more"]').dispatchEvent('mousedown');
      await waitAjax(page);
    }
    await tabTitle.fill(`E2E onglet ${RUN}`);
  });

  const scope = page.locator('[data-drupal-selector^="edit-field-vactory-paragraphs-1-subform-field-vactory-paragraph-tab-0-subform-field-tab-templates"]').first();

  await test.step('Deux templates par la popin, une valeur ajoutée après chaque enregistrement', async () => {
    await fillTemplate(page, scope.getByRole('link', { name: 'Choose template' }).first(), first);
    await waitAjax(page);
    // La valeur suivante, vide, est ajoutée par le champ (« update-templates-deltas »).
    await expect(scope.getByRole('link', { name: 'Edit template' })).toHaveCount(1);
    const next = scope.locator('.multiple-choose-template:visible').getByRole('link', { name: 'Choose template' });
    await expect(next).toHaveCount(1);
    await fillTemplate(page, next, second);
    await waitAjax(page);
    await expect(scope.getByRole('link', { name: 'Edit template' })).toHaveCount(2);
    await capture('deux-templates');
    await savePage(page, pageTitle, 'created');
    nid = nidByTitle(pageTitle);
    createdNids.push(nid);
  });

  await test.step('Base : deux valeurs dans l\'ordre', async () => {
    const rows = phpJson<{ widget_id: string; title: string }[]>(
      `$n = \\Drupal\\node\\Entity\\Node::load(${Number(nid)}); $out = [];`
      + ` foreach ($n->get('field_vactory_paragraphs')->referencedEntities() as $p) { if ($p->bundle() !== 'vactory_paragraph_multi_template') { continue; }`
      + ` foreach ($p->get('field_vactory_paragraph_tab')->referencedEntities() as $tab) { foreach ($tab->get('field_tab_templates') as $item) {`
      + ` $d = json_decode($item->widget_data ?? '{}', TRUE); $out[] = ['widget_id' => (string) $item->widget_id, 'title' => (string) ($d['0']['title'] ?? '')]; } } } echo json_encode($out);`,
    );
    expect(rows.filter((r) => r.widget_id)).toEqual([
      { widget_id: widgetId, title: first },
      { widget_id: widgetId, title: second },
    ]);
  });

  let alias = '';
  await test.step('Page rendue : les deux templates', async () => {
    const res = await page.goto(`/en/node/${nid}`);
    expect(res?.status()).toBe(200);
    alias = new URL(page.url()).pathname.replace(/^\/en/, '') || `/node/${nid}`;
    const titles = page.locator('.e2e-all-fields [data-e2e="title"]');
    await expect(titles).toHaveText([first, second]);
    await w.noErrorOnScreen('page rendue');
  });

  await test.step('JSON:API (front, anonyme) : deux templates dans l\'onglet', async () => {
    const api = await anonymousApi(baseURL);
    try {
      const router = await (await api.get(`/en/api/router?path=${encodeURIComponent(alias)}`)).json();
      const params = new URLSearchParams({ include: 'field_vactory_paragraphs,field_vactory_paragraphs.field_vactory_paragraph_tab' });
      const res = await api.get(`${router.jsonapi.individual}${router.jsonapi.individual.includes('?') ? '&' : '?'}${params}`);
      expect(res.status()).toBe(200);
      const body = await res.json();
      const tab = (body.included || []).find((i: any) => i.type === 'paragraph--vactory_paragraph_tab');
      expect(tab, 'onglet inclus').toBeTruthy();
      const values = (tab.attributes.field_tab_templates || []).filter((v: any) => v.widget_id);
      expect(values.map((v: any) => JSON.parse(v.widget_data).components[0].title)).toEqual([first, second]);
    } finally {
      await api.dispose();
    }
  });
});
