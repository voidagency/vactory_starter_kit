import { test, expect } from '@playwright/test';
import {
  addOneMore, anonymousApi, capturer, chooseTemplate, cleanupContent, extraRestore, extraSetup, fixtureScript,
  frontDf, newPage, nidByTitle, reopenTemplate, requireDrush, savePage, saveTemplate, storageState, storedDf,
  topDialog, waitAjax, watch, type Watcher,
} from '../lib/dynamic-field';

/**
 * Parcours : traduction arabe (sens de lecture de droite à gauche) d'une page
 * dont le champ dynamique porte un template multiple, Redmine #73160.
 *
 * fixtures/dynamic-field-extra.php (cas « ar ») crée la langue arabe si le
 * site ne l'a pas, et rend traduisibles les pages et leurs paragraphes ; tout
 * est remis à la fin. Template « E2E multiple ».
 * 1. Page anglaise, deux éléments ;
 * 2. traduction arabe : formulaire et popin en RTL, valeurs anglaises
 *    reprises, textes arabes, un 3e élément ; enregistrée ;
 * 3. en base : une valeur par langue ; page /ar rendue en RTL avec les textes
 *    arabes ; JSON:API arabe lu par le front ; l'anglais ne change pas ;
 * 4. réédition de la traduction : valeurs arabes reprises.
 * Page supprimée à la fin.
 */

const RUN = `${Date.now()}`;
const PREFIX = `e2e-df-rtl-${RUN}`;
const createdNids: string[] = [];
let setup: { widgets: Record<string, string> };
let w: Watcher;

test.use({ storageState });

test.beforeAll(() => {
  requireDrush();
  setup = fixtureScript('dynamic-field-setup.php');
  const ar = extraSetup<{ direction: string }>('ar');
  expect(ar.direction, 'langue arabe en RTL').toBe('rtl');
});

test.afterAll(() => {
  if (!process.env.E2E_DRUSH) return;
  cleanupContent(createdNids, PREFIX, RUN);
  extraRestore('ar');
  fixtureScript('dynamic-field-cleanup.php');
});

test.beforeEach(({ page }) => {
  w = watch(page);
});

test.afterEach(({}, testInfo) => {
  w.judge(testInfo);
});

test('arabe (RTL) : popin et page de droite à gauche, valeurs par langue, rendu et front', async ({ page, baseURL }, testInfo) => {
  const widgetId = setup.widgets.e2e_multiple;
  const capture = capturer(page, testInfo);
  const en = { page: `E2E DF rtl EN ${RUN}`, items: [`E2E rtl item 1 ${RUN}`, `E2E rtl item 2 ${RUN}`], intro: `E2E rtl intro ${RUN}` };
  const ar = {
    page: `صفحة اختبار ${RUN}`,
    items: [`العنصر الأول ${RUN}`, `العنصر الثاني ${RUN}`, `العنصر الثالث ${RUN}`],
    intro: `مقدمة ${RUN}`,
  };
  const ar2 = `العنصر الثاني معدل ${RUN}`;
  let nid = '';

  await test.step('Page anglaise : deux éléments', async () => {
    await newPage(page, en.page, `E2E paragraphe ${RUN}`);
    await chooseTemplate(page, 'E2E', /E2E multiple$/);
    await topDialog(page).locator('[name="components[0][title]"]').fill(en.items[0]);
    await addOneMore(page);
    await topDialog(page).locator('[name="components[1][title]"]').fill(en.items[1]);
    await topDialog(page).locator('[name="components[extra_field][intro]"]').fill(en.intro);
    await saveTemplate(page, widgetId);
    await savePage(page, en.page, 'created');
    nid = nidByTitle(en.page);
    createdNids.push(nid);
  });

  await test.step('Traduction arabe : formulaire et popin en RTL, valeurs reprises, 3e élément', async () => {
    await reopenTemplate(page, `/ar/node/${nid}/translations/add/en/ar`);
    await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');
    await expect(page.locator('html')).toHaveAttribute('lang', 'ar');
    const df = topDialog(page);
    expect(await df.evaluate((el) => getComputedStyle(el).direction), 'popin de droite à gauche').toBe('rtl');
    await expect(df.locator('[name="components[0][title]"]'), 'valeur anglaise reprise').toHaveValue(en.items[0]);
    await expect(df.locator('[name="components[1][title]"]')).toHaveValue(en.items[1]);
    await df.locator('[name="components[0][title]"]').fill(ar.items[0]);
    await df.locator('[name="components[1][title]"]').fill(ar.items[1]);
    await df.locator('[name="components[extra_field][intro]"]').fill(ar.intro);
    await addOneMore(page);
    await topDialog(page).locator('[name="components[2][title]"]').fill(ar.items[2]);
    expect(await topDialog(page).locator('[name="components[2][title]"]').evaluate((el) => getComputedStyle(el).direction)).toBe('rtl');
    await capture('popin-arabe');
    await saveTemplate(page, widgetId);
    await page.locator('[name="title[0][value]"]').fill(ar.page);
    await page.locator('#edit-submit, #edit-gin-sticky-actions input[type="submit"][id^="edit-submit"]').first().click();
    await waitAjax(page);
    await expect(page.locator('.messages--error')).toHaveCount(0);
    await w.noErrorOnScreen('traduction enregistrée');
  });

  const check = async (arItems: string[], label: string) => {
    await test.step(`Base ${label} : une valeur par langue`, async () => {
      const sEn = storedDf(nid, 'en');
      const sAr = storedDf(nid, 'ar');
      expect([sEn.data['0'].title, sEn.data['1'].title]).toEqual(en.items);
      expect(sEn.data['2'], 'anglais : deux éléments').toBeUndefined();
      expect(sEn.data.extra_field.intro).toBe(en.intro);
      expect(sAr.widget_id).toBe(widgetId);
      expect([0, 1, 2].map((i) => sAr.data[String(i)].title)).toEqual(arItems);
      expect(sAr.data.extra_field.intro).toBe(ar.intro);
      expect(sAr.paragraph_id, 'même paragraphe, traduit').toBe(sEn.paragraph_id);
    });

    let aliasAr = '';
    let aliasEn = '';
    await test.step(`Pages rendues ${label} : /ar en RTL, /en inchangée`, async () => {
      const resAr = await page.goto(`/ar/node/${nid}`);
      expect(resAr?.status()).toBe(200);
      await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');
      aliasAr = new URL(page.url()).pathname.replace(/^\/ar/, '') || `/node/${nid}`;
      const tpl = page.locator('.e2e-multiple');
      await expect(tpl.locator('[data-e2e="title"]')).toHaveText(arItems);
      await expect(tpl.locator('[data-e2e="intro"]')).toHaveText(ar.intro);
      expect(await tpl.evaluate((el) => getComputedStyle(el).direction), 'rendu de droite à gauche').toBe('rtl');
      await w.noErrorOnScreen('page arabe');
      await capture(`page-ar-${label.replace(/ /g, '-')}`);
      await page.goto(`/en/node/${nid}`);
      aliasEn = new URL(page.url()).pathname.replace(/^\/en/, '') || `/node/${nid}`;
      await expect(page.locator('html')).toHaveAttribute('dir', 'ltr');
      await expect(page.locator('.e2e-multiple [data-e2e="title"]')).toHaveText(en.items);
    });

    await test.step(`JSON:API ${label} : arabe et anglais lus par le front`, async () => {
      const api = await anonymousApi(baseURL);
      try {
        const dAr = await frontDf(api, 'ar', aliasAr);
        expect(dAr.para.attributes.langcode).toBe('ar');
        expect(dAr.data.components.map((c: any) => c.title)).toEqual(arItems);
        expect(dAr.data.extra_field.intro).toBe(ar.intro);
        const dEn = await frontDf(api, 'en', aliasEn);
        expect(dEn.data.components.map((c: any) => c.title)).toEqual(en.items);
      }
      finally {
        await api.dispose();
      }
    });
  };

  await check(ar.items, 'après traduction');

  await test.step('Réédition de la traduction : valeurs arabes reprises, une modifiée', async () => {
    await reopenTemplate(page, `/ar/node/${nid}/edit`);
    const df = topDialog(page);
    await expect(df.locator('[name="components[0][title]"]')).toHaveValue(ar.items[0]);
    await expect(df.locator('[name="components[2][title]"]')).toHaveValue(ar.items[2]);
    await expect(df.locator('[name="components[extra_field][intro]"]')).toHaveValue(ar.intro);
    await df.locator('[name="components[1][title]"]').fill(ar2);
    await saveTemplate(page, widgetId);
    await page.locator('#edit-submit, #edit-gin-sticky-actions input[type="submit"][id^="edit-submit"]').first().click();
    await waitAjax(page);
    await w.noErrorOnScreen('traduction modifiée');
  });

  await check([ar.items[0], ar2, ar.items[2]], 'après réédition');
});
