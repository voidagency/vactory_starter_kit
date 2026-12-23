import { test, expect } from '@playwright/test';
import {
  addOneMore, anonymousApi, capturer, chooseTemplate, cleanupContent, extraRestore, extraSetup, fixtureScript,
  newPage, nidByTitle, reopenTemplate, requireDrush, savePage, saveTemplate, storageState, storedDf, topDialog,
  watch, type Watcher,
} from '../lib/dynamic-field';

/**
 * Parcours : gabarit AMP d'un template (`template.amp.html.twig`), rendu à la
 * place de `template.html.twig` sur une page AMP, Redmine #73160.
 *
 * fixtures/dynamic-field-extra.php (cas « amp ») active amp et vactory_amp et
 * l'affichage AMP des pages (copie de leur affichage par défaut) ; tout est
 * remis à la fin. Template « E2E multiple » : deux gabarits marqués
 * (`data-e2e-variant` html ou amp), le gabarit AMP sans la description.
 * 1. Popin : deux éléments, enregistrés ;
 * 2. page normale : gabarit html ; même page en `?amp` (connecté et en
 *    anonyme) : gabarit AMP, mêmes éléments ;
 * 3. réédition : titre modifié, repris par la page AMP.
 * Page supprimée à la fin.
 */

const RUN = `${Date.now()}`;
const PREFIX = `e2e-df-amp-${RUN}`;
const createdNids: string[] = [];
let setup: { widgets: Record<string, string> };
let w: Watcher;

test.use({ storageState });

test.beforeAll(() => {
  requireDrush();
  setup = fixtureScript('dynamic-field-setup.php');
  extraSetup('amp');
});

test.afterAll(() => {
  if (!process.env.E2E_DRUSH) return;
  cleanupContent(createdNids, PREFIX, RUN);
  extraRestore('amp');
  fixtureScript('dynamic-field-cleanup.php');
});

test.beforeEach(({ page }) => {
  w = watch(page);
});

test.afterEach(({}, testInfo) => {
  w.judge(testInfo);
});

test('gabarit AMP : rendu à la place du gabarit html sur la page AMP, réédité', async ({ page, baseURL }, testInfo) => {
  const widgetId = setup.widgets.e2e_multiple;
  const capture = capturer(page, testInfo);
  const title = `E2E DF amp ${RUN}`;
  const items = [`E2E amp item 1 ${RUN}`, `E2E amp item 2 ${RUN}`];
  const description = `E2E amp description ${RUN}`;
  const changed = `E2E amp item 2 modifié ${RUN}`;
  let nid = '';

  await test.step('Popin : deux éléments, enregistrés', async () => {
    await newPage(page, title, `E2E paragraphe ${RUN}`);
    await chooseTemplate(page, 'E2E', /E2E multiple$/);
    await topDialog(page).locator('[name="components[0][title]"]').fill(items[0]);
    await topDialog(page).locator('[name="components[0][description]"]').fill(description);
    await addOneMore(page);
    await topDialog(page).locator('[name="components[1][title]"]').fill(items[1]);
    await saveTemplate(page, widgetId);
    await savePage(page, title, 'created');
    nid = nidByTitle(title);
    createdNids.push(nid);
    expect(storedDf(nid).widget_id).toBe(widgetId);
  });

  const checkAmp = async (expected: string[], label: string) => {
    await test.step(`Page normale et page AMP ${label}`, async () => {
      const res = await page.goto(`/en/node/${nid}`);
      expect(res?.status()).toBe(200);
      const html = page.locator('.e2e-multiple');
      await expect(html).toHaveAttribute('data-e2e-variant', 'html');
      await expect(html.locator('[data-e2e="title"]')).toHaveText(expected);
      await expect(html.locator('[data-e2e="description"]').first()).toHaveText(description);
      await w.noErrorOnScreen('page normale');

      const amp = await page.goto(`/en/node/${nid}?amp`);
      expect(amp?.status()).toBe(200);
      const ampTpl = page.locator('.e2e-multiple');
      await expect(ampTpl, 'un seul rendu du template, le gabarit AMP').toHaveCount(1);
      await expect(ampTpl).toHaveAttribute('data-e2e-variant', 'amp');
      await expect(ampTpl.locator('[data-e2e="title"]')).toHaveText(expected);
      await expect(ampTpl.locator('[data-e2e="description"]')).toHaveCount(0);
      await w.noErrorOnScreen('page AMP');
      await capture(`page-amp-${label.replace(/ /g, '-')}`);

      // En anonyme : même gabarit AMP (cache de page compris).
      const api = await anonymousApi(baseURL);
      try {
        const alias = new URL(page.url()).pathname;
        const anon = await api.get(`${alias}?amp`);
        expect(anon.status()).toBe(200);
        const body = await anon.text();
        expect(body).toContain('data-e2e-variant="amp"');
        expect(body).not.toContain('data-e2e-variant="html"');
        for (const t of expected) expect(body).toContain(t);
        const normal = await api.get(alias);
        expect(await normal.text()).toContain('data-e2e-variant="html"');
      }
      finally {
        await api.dispose();
      }
    });
  };

  await checkAmp(items, 'après création');

  await test.step('Réédition : titre modifié', async () => {
    await reopenTemplate(page, `/en/node/${nid}/edit`);
    const df = topDialog(page);
    await expect(df.locator('[name="components[1][title]"]')).toHaveValue(items[1]);
    await df.locator('[name="components[1][title]"]').fill(changed);
    await saveTemplate(page, widgetId);
    await savePage(page, title, 'updated');
  });

  await checkAmp([items[0], changed], 'après réédition');
});
