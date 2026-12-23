import { test, expect, type Page } from '@playwright/test';
import {
  addOneMore, anonymousApi, capturer, chooseTemplate, cleanupContent, fixtureScript, frontDf, newPage, nidByTitle,
  reopenTemplate, requireDrush, savePage, saveTemplate, storageState, storedDf, topDialog, watch, type Watcher,
} from '../lib/dynamic-field';

/**
 * Parcours : glisser-déposer des éléments d'un template multiple dans la popin
 * Drupal (SortableJS, assets/js/drag_and_drop.js), Redmine #73160.
 *
 * Template « E2E multiple » (fixtures/dynamic-field/e2e_multiple) :
 * 1. popin : trois éléments A, B, C ; C glissé par sa poignée au-dessus de A :
 *    poids recalculés (C 1, A 2, B 3) ;
 * 2. enregistrement : ordre C, A, B en base, dans la page rendue et dans le
 *    JSON:API lu par le front ;
 * 3. réédition : ordre repris dans la popin ; B glissé en tête, enregistré :
 *    B, C, A partout.
 * Page supprimée à la fin.
 */

const RUN = `${Date.now()}`;
const PREFIX = `e2e-df-dnd-${RUN}`;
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
  cleanupContent(createdNids, PREFIX, RUN);
  fixtureScript('dynamic-field-cleanup.php');
});

test.beforeEach(({ page }) => {
  w = watch(page);
});

test.afterEach(({}, testInfo) => {
  w.judge(testInfo);
});

/** Titres des éléments de la popin, dans l'ordre affiché. */
async function popinTitles(page: Page): Promise<string[]> {
  return topDialog(page).locator('#sortable-components input[name^="components["][name$="][title]"]').evaluateAll(
    (inputs) => inputs.map((i) => (i as HTMLInputElement).value),
  );
}

/** Poids des éléments de la popin, dans l'ordre affiché. */
async function popinWeights(page: Page): Promise<string[]> {
  return topDialog(page).locator('#sortable-components input.df-components-weight').evaluateAll(
    (inputs) => inputs.map((i) => (i as HTMLInputElement).value),
  );
}

/**
 * Glisse l'élément `from` (index affiché) au-dessus de l'élément `to`, à la
 * souris, par la poignée de son titre (SortableJS, glisser-déposer HTML5).
 * Les éléments sont d'abord repliés (clic sur leur titre), comme le ferait un
 * contributeur : dépliés, ils dépassent la hauteur de la popin.
 */
async function drag(page: Page, from: number, to: number) {
  const df = topDialog(page);
  const items = df.locator('#sortable-components > details');
  for (let i = 0; i < await items.count(); i++) {
    if (await items.nth(i).getAttribute('open') !== null) {
      await items.nth(i).locator('> summary').click({ position: { x: 10, y: 10 } });
    }
  }
  await expect(df.locator('#sortable-components > details[open]')).toHaveCount(0);
  const handle = items.nth(from).locator('.df-components-sortable-handler');
  await handle.scrollIntoViewIfNeeded();
  const h = (await handle.boundingBox())!;
  await page.mouse.move(h.x + h.width / 2, h.y + h.height / 2);
  await page.mouse.down();
  await page.mouse.move(h.x + h.width / 2, h.y + h.height / 2 - 5, { steps: 5 });
  // Élément par élément, vers le haut ou le bas (animation de 150 ms).
  const step = from > to ? -1 : 1;
  for (let i = from + step; step < 0 ? i >= to : i <= to; i += step) {
    const t = (await items.nth(i).locator('> summary').boundingBox())!;
    await page.mouse.move(t.x + 40, t.y + t.height / 2, { steps: 10 });
    await page.mouse.move(t.x + 40, step < 0 ? t.y + 2 : t.y + t.height - 2, { steps: 5 });
    await page.waitForTimeout(300);
  }
  await page.mouse.up();
}

test('glisser-déposer dans la popin : ordre des poids, enregistré, rendu, lu par le front, repris', async ({ page, baseURL }, testInfo) => {
  const widgetId = setup.widgets.e2e_multiple;
  expect(widgetId).toBe('vactory_dynamic_field_volatile:e2e_multiple');
  const capture = capturer(page, testInfo);
  const title = `E2E DF dnd ${RUN}`;
  const [a, b, c] = ['A', 'B', 'C'].map((l) => `E2E item ${l} ${RUN}`);
  let nid = '';

  const checkEverywhere = async (expected: string[], label: string) => {
    await test.step(`Ordre ${label} : base, page rendue, front`, async () => {
      const stored = storedDf(nid);
      const items = Object.entries(stored.data).filter(([k]) => /^\d+$/.test(k)).map(([, v]) => v as any)
        .sort((x, y) => Number(x._weight) - Number(y._weight));
      expect(items.map((i) => i.title), 'ordre des poids en base').toEqual(expected);
      await page.goto(`/en/node/${nid}`);
      await expect(page.locator('.e2e-multiple [data-e2e="title"]')).toHaveText(expected);
      await w.noErrorOnScreen('page rendue');
      const api = await anonymousApi(baseURL);
      try {
        const alias = new URL(page.url()).pathname.replace(/^\/en/, '') || `/node/${nid}`;
        const front = await frontDf(api, 'en', alias);
        expect(front.data.components.map((i: any) => i.title), 'ordre lu par le front').toEqual(expected);
      }
      finally {
        await api.dispose();
      }
    });
  };

  await test.step('Popin : trois éléments, C glissé en tête', async () => {
    await newPage(page, title, `E2E paragraphe ${RUN}`);
    await chooseTemplate(page, 'E2E', /E2E multiple$/);
    const df = topDialog(page);
    await df.locator('[name="components[0][title]"]').fill(a);
    await addOneMore(page);
    await topDialog(page).locator('[name="components[1][title]"]').fill(b);
    await addOneMore(page);
    await topDialog(page).locator('[name="components[2][title]"]').fill(c);
    expect(await popinWeights(page)).toEqual(['1', '2', '3']);
    await drag(page, 2, 0);
    await expect.poll(() => popinTitles(page), { message: 'ordre affiché après le glisser-déposer' }).toEqual([c, a, b]);
    expect(await popinWeights(page), 'poids recalculés dans l\'ordre affiché').toEqual(['1', '2', '3']);
    // Poids de chaque élément, par son nom : C 1, A 2, B 3.
    await expect(topDialog(page).locator('[name="components[2][_weight]"]')).toHaveValue('1');
    await expect(topDialog(page).locator('[name="components[0][_weight]"]')).toHaveValue('2');
    await expect(topDialog(page).locator('[name="components[1][_weight]"]')).toHaveValue('3');
    await capture('popin-apres-glisser');
    await saveTemplate(page, widgetId);
    await savePage(page, title, 'created');
    nid = nidByTitle(title);
    createdNids.push(nid);
  });

  await checkEverywhere([c, a, b], 'après création');

  await test.step('Réédition : ordre repris, B glissé en tête', async () => {
    await reopenTemplate(page, `/en/node/${nid}/edit`);
    await expect.poll(() => popinTitles(page)).toEqual([c, a, b]);
    await drag(page, 2, 0);
    await expect.poll(() => popinTitles(page)).toEqual([b, c, a]);
    expect(await popinWeights(page)).toEqual(['1', '2', '3']);
    await capture('reedition-apres-glisser');
    await saveTemplate(page, widgetId);
    await savePage(page, title, 'updated');
  });

  await checkEverywhere([b, c, a], 'après réédition');
});
