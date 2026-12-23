import { test, expect, type Locator } from '@playwright/test';
import {
  capturer, chooseTemplate, cleanupContent, fixtureScript, newPage, nidByTitle, reopenTemplate, requireDrush,
  savePage, saveTemplate, storageState, storedDf, topDialog, waitAjax, watch, type Watcher,
} from '../lib/dynamic-field';

/**
 * Parcours : template multiple limité (réglage `limit` du settings.yml),
 * Redmine #73160.
 *
 * Template « E2E limit » (fixtures/dynamic-field/e2e_limit, `limit: 2`), copié
 * dans les templates volatils par fixtures/dynamic-field-setup.php :
 * 1. popin : un élément, « Add one more » l'amène à deux, puis le bouton
 *    disparaît ;
 * 2. enregistrement : deux éléments en base, rendus dans la page ;
 * 3. réédition : deux éléments repris, toujours pas de « Add one more » ;
 *    « Remove » d'un élément le fait revenir.
 * Page supprimée, templates retirés à la fin.
 */

const RUN = `${Date.now()}`;
const PREFIX = `e2e-df-limit-${RUN}`;
const createdNids: string[] = [];
let setup: { widgets: Record<string, string> };
let w: Watcher;

test.use({ storageState });

test.beforeAll(() => {
  requireDrush();
  setup = fixtureScript('dynamic-field-setup.php');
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

function rows(df: Locator): Locator {
  return df.locator('input[name^="components["][name$="][_weight]"]');
}

function addOneMore(df: Locator): Locator {
  return df.getByRole('button', { name: 'Add one more' });
}

test('template multiple limité à 2 : « Add one more » disparaît à la limite, enregistré, réédité', async ({ page }, testInfo) => {
  const widgetId = setup.widgets.e2e_limit;
  expect(widgetId, 'template e2e_limit copié par le setup').toBe('vactory_dynamic_field_volatile:e2e_limit');
  const capture = capturer(page, testInfo);
  const title = `E2E DF limit ${RUN}`;
  const items = [`E2E élément 1 ${RUN}`, `E2E élément 2 ${RUN}`];
  let nid = '';

  await test.step('Popin : un élément, « Add one more » proposé', async () => {
    await newPage(page, title, `E2E paragraphe ${RUN}`);
    await chooseTemplate(page, 'E2E', /E2E limit$/);
    const df = topDialog(page);
    await expect(rows(df)).toHaveCount(1);
    await expect(addOneMore(df)).toBeVisible();
    await df.locator('[name="components[0][label]"]').fill(items[0]);
  });

  await test.step('« Add one more » : deux éléments, le bouton disparaît (limite atteinte)', async () => {
    await addOneMore(topDialog(page)).click();
    await waitAjax(page);
    const df = topDialog(page);
    await expect(rows(df)).toHaveCount(2);
    await expect(addOneMore(df)).toHaveCount(0);
    await expect(df.locator('[name="components[0][label]"]')).toHaveValue(items[0]);
    await df.locator('[name="components[1][label]"]').fill(items[1]);
    await capture('limite-atteinte');
  });

  await test.step('Enregistrement : deux éléments en base et dans la page', async () => {
    await saveTemplate(page, widgetId);
    await savePage(page, title, 'created');
    nid = nidByTitle(title);
    createdNids.push(nid);
    const stored = storedDf(nid);
    expect(stored.widget_id).toBe(widgetId);
    const labels = Object.entries(stored.data)
      .filter(([k]) => /^\d+$/.test(k))
      .map(([, v]: [string, any]) => v.label);
    expect(labels).toEqual(items);
    await page.goto(`/en/node/${nid}`);
    await expect(page.locator('[data-e2e="item"]')).toHaveText(items);
    await w.noErrorOnScreen('page rendue');
  });

  await test.step('Réédition : deux éléments repris, pas de « Add one more » ; « Remove » le rend', async () => {
    await reopenTemplate(page, `/en/node/${nid}/edit`);
    let df = topDialog(page);
    await expect(rows(df)).toHaveCount(2);
    await expect(df.locator('[name="components[1][label]"]')).toHaveValue(items[1]);
    await expect(addOneMore(df)).toHaveCount(0);
    await df.locator('[name="remove_component_1"]').click();
    await waitAjax(page);
    df = topDialog(page);
    await expect(rows(df)).toHaveCount(1);
    await expect(addOneMore(df)).toBeVisible();
    await capture('apres-retrait');
  });
});
