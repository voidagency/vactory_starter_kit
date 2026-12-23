import { test, expect } from '@playwright/test';
import {
  addOneMore, anonymousApi, capturer, chooseTemplate, cleanupContent, drush, fixtureScript, frontDf, newPage,
  nidByTitle, reopenTemplate, requireDrush, savePage, saveTemplate, storageState, storedDf, topDialog, watch,
  type Watcher,
} from '../lib/dynamic-field';

/**
 * Parcours : élément `webform_decoupled` (module vactory_decoupled_webform)
 * dans un template multiple, Redmine #73160.
 *
 * Deux webforms de test créés par drush (`e2e_df_wf_a`, champ `e2e_name` ;
 * `e2e_df_wf_b`, champ `e2e_email`), supprimés à la fin ; modules activés le
 * temps du parcours s'ils ne l'étaient pas. Template « E2E webform ».
 * 1. Popin : deux éléments, un webform chacun ; enregistrement ;
 * 2. en base : identifiant du webform par élément ; rendu Drupal : webform et
 *    éléments normalisés ; JSON:API lu par le front en anonyme : `id` et
 *    `elements` (schéma du webform, champ de chaque webform) ;
 * 3. réédition : webforms repris, le 2e changé ; base, rendu et front à jour.
 */

const RUN = `${Date.now()}`;
const PREFIX = `e2e-df-webform-${RUN}`;
const createdNids: string[] = [];
let setup: { widgets: Record<string, string> };
let enabled: string[] = [];
let w: Watcher;

const FORMS: Record<string, { title: string; element: string; yaml: string }> = {
  e2e_df_wf_a: { title: 'E2E DF webform A', element: 'e2e_name', yaml: "e2e_name:\n  '#type': textfield\n  '#title': 'E2E name'\n" },
  e2e_df_wf_b: { title: 'E2E DF webform B', element: 'e2e_email', yaml: "e2e_email:\n  '#type': email\n  '#title': 'E2E email'\n" },
};

test.use({ storageState });

test.beforeAll(() => {
  requireDrush();
  // Modules d'abord : le setup retire des templates copiés un élément inconnu.
  enabled = fixtureScript<{ enabled: string[] }>('dynamic-field-modules.php', ['enable', 'webform,vactory_decoupled_webform']).enabled;
  setup = fixtureScript('dynamic-field-setup.php');
  for (const [id, f] of Object.entries(FORMS)) {
    drush(['php:eval',
      `if (!\\Drupal\\webform\\Entity\\Webform::load('${id}')) { \\Drupal\\webform\\Entity\\Webform::create(['id' => '${id}', 'title' => '${f.title}', 'elements' => ${JSON.stringify(f.yaml)}])->save(); }`]);
  }
});

test.afterAll(() => {
  if (!process.env.E2E_DRUSH) return;
  cleanupContent(createdNids, PREFIX, RUN);
  drush(['php:eval', `foreach (${JSON.stringify(Object.keys(FORMS)).replace(/"/g, "'")} as $id) { \\Drupal\\webform\\Entity\\Webform::load($id)?->delete(); }`]);
  fixtureScript('dynamic-field-modules.php', ['restore', enabled.join(',')]);
  fixtureScript('dynamic-field-cleanup.php');
});

test.beforeEach(({ page }) => {
  w = watch(page);
});

test.afterEach(({}, testInfo) => {
  w.judge(testInfo);
});

test('webform découplé : un webform par élément, enregistré, rendu, lu par le front, réédité', async ({ page, baseURL }, testInfo) => {
  const widgetId = setup.widgets.e2e_webform;
  expect(widgetId, 'template e2e_webform copié (élément webform_decoupled connu)').toBe('vactory_dynamic_field_volatile:e2e_webform');
  const capture = capturer(page, testInfo);
  const title = `E2E DF webform ${RUN}`;
  const labels = [`E2E form 1 ${RUN}`, `E2E form 2 ${RUN}`];
  let nid = '';

  const check = async (forms: string[], label: string) => {
    await test.step(`Base, rendu et front ${label}`, async () => {
      const stored = storedDf(nid);
      expect([stored.data['0'].webform.id, stored.data['1'].webform.id]).toEqual(forms);
      expect([stored.data['0'].title, stored.data['1'].title]).toEqual(labels);

      await page.goto(`/en/node/${nid}`);
      const items = page.locator('.e2e-webform [data-e2e="item"]');
      await expect(items).toHaveText(labels);
      for (const [i, id] of forms.entries()) {
        await expect(items.nth(i)).toHaveAttribute('data-webform', id);
        expect(Number(await items.nth(i).getAttribute('data-elements')), `éléments normalisés du webform ${id}`).toBeGreaterThan(0);
      }
      await w.noErrorOnScreen('page rendue');
      await capture(`rendu-${label.replace(/ /g, '-')}`);

      const api = await anonymousApi(baseURL);
      try {
        const alias = new URL(page.url()).pathname.replace(/^\/en/, '') || `/node/${nid}`;
        const front = await frontDf(api, 'en', alias);
        expect(front.widgetId).toBe(widgetId);
        for (const [i, id] of forms.entries()) {
          const wf = front.data.components[i].webform;
          expect(wf.id).toBe(id);
          expect(wf.elements, `schéma du webform ${id}`).toBeTruthy();
          expect(JSON.stringify(wf.elements), `champ ${FORMS[id].element} dans le schéma`).toContain(`"${FORMS[id].element}"`);
          expect(wf.autosave).toBe(false);
        }
      }
      finally {
        await api.dispose();
      }
    });
  };

  await test.step('Popin : deux éléments, un webform chacun', async () => {
    await newPage(page, title, `E2E paragraphe ${RUN}`);
    await chooseTemplate(page, 'E2E', /E2E webform$/);
    const df = topDialog(page);
    await df.locator('[name="components[0][title]"]').fill(labels[0]);
    await df.locator('select[name="components[0][webform][id]"]').selectOption('e2e_df_wf_a');
    await addOneMore(page);
    await topDialog(page).locator('[name="components[1][title]"]').fill(labels[1]);
    await topDialog(page).locator('select[name="components[1][webform][id]"]').selectOption('e2e_df_wf_b');
    await capture('popin-webforms');
    await saveTemplate(page, widgetId);
    await savePage(page, title, 'created');
    nid = nidByTitle(title);
    createdNids.push(nid);
  });

  await check(['e2e_df_wf_a', 'e2e_df_wf_b'], 'après création');

  await test.step('Réédition : webforms repris, le 2e changé', async () => {
    await reopenTemplate(page, `/en/node/${nid}/edit`);
    const df = topDialog(page);
    await expect(df.locator('select[name="components[0][webform][id]"]')).toHaveValue('e2e_df_wf_a');
    await expect(df.locator('select[name="components[1][webform][id]"]')).toHaveValue('e2e_df_wf_b');
    await df.locator('select[name="components[1][webform][id]"]').selectOption('e2e_df_wf_a');
    await saveTemplate(page, widgetId);
    await savePage(page, title, 'updated');
  });

  await check(['e2e_df_wf_a', 'e2e_df_wf_a'], 'après réédition');
});
