import { test, expect } from '@playwright/test';
import {
  anonymousApi, capturer, chooseTemplate, cleanupContent, fixtureScript, frontDf, newPage, nidByTitle, phpJson,
  reopenTemplate, requireDrush, savePage, saveTemplate, storageState, storedDf, topDialog, waitAjax, watch,
  type Watcher,
} from '../lib/dynamic-field';

/**
 * Parcours contributeur : traduction d'une page dont un paragraphe porte un
 * champ dynamique (Redmine #73141).
 *
 * Template « E2E all fields » (fixtures/dynamic-field-setup.php), champs texte.
 * 1. Page anglaise créée par la popin, publiée.
 * 2. Traduction française (« Translate » > « Add ») : la popin reprend les
 *    valeurs anglaises ; textes traduits ; enregistrée.
 * 3. En base : une valeur par langue (paragraphe traduit). Pages rendues en
 *    /en et /fr, JSON:API lu par le front dans chaque langue.
 * 4. Réédition de la traduction : l'anglais ne change pas.
 * Page et paragraphes supprimés à la fin.
 */

const RUN = `${Date.now()}`;
const PREFIX = `e2e-df-trad-${RUN}`;

let widgetId = '';
const createdNids: string[] = [];
let w: Watcher;

test.use({ storageState });

test.beforeAll(() => {
  requireDrush();
  const setup = fixtureScript<{ widgets: Record<string, string> }>('dynamic-field-setup.php');
  widgetId = setup.widgets.e2e_all_fields;
  const langs = phpJson<{ langcodes: string[] }>(`echo json_encode(['langcodes' => array_keys(\\Drupal::languageManager()->getLanguages())]);`);
  test.skip(!langs.langcodes.includes('fr'), 'langue fr absente du site');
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

test('traduction : valeurs du champ dynamique par langue, rendu et JSON:API par langue', async ({ page, baseURL }, testInfo) => {
  const capture = capturer(page, testInfo);
  const en = { page: `E2E DF trad EN ${RUN}`, title: `E2E title EN ${RUN}`, extra: `E2E extra EN ${RUN}` };
  const fr = { page: `E2E DF trad FR ${RUN}`, title: `E2E titre FR ${RUN}`, extra: `E2E commun FR ${RUN}` };
  const fr2 = `E2E titre FR modifié ${RUN}`;
  let nid = '';

  await test.step('Page anglaise par la popin, publiée', async () => {
    await newPage(page, en.page, `E2E paragraphe ${RUN}`);
    await chooseTemplate(page, 'E2E', /E2E all fields$/);
    const df = topDialog(page);
    await df.locator('[name="components[0][title]"]').fill(en.title);
    await df.locator('[name="components[extra_field][extra_title]"]').fill(en.extra);
    await saveTemplate(page, widgetId);
    await savePage(page, en.page, 'created');
    nid = nidByTitle(en.page);
    createdNids.push(nid);
  });

  await test.step('Traduction française : popin reprise, textes traduits, enregistrée', async () => {
    await page.goto(`/fr/node/${nid}/translations/add/en/fr`);
    await expect(page.locator('[name="title[0][value]"]')).toHaveValue(en.page);
    await page.locator('[name="title[0][value]"]').fill(fr.page);
    await reopenTemplate(page, page.url());
    const df = topDialog(page);
    await expect(df.locator('[name="components[0][title]"]'), 'valeur anglaise reprise').toHaveValue(en.title);
    await df.locator('[name="components[0][title]"]').fill(fr.title);
    await df.locator('[name="components[extra_field][extra_title]"]').fill(fr.extra);
    await capture('popin-traduction');
    await saveTemplate(page, widgetId);
    await page.locator('#edit-submit, #edit-gin-sticky-actions input[value="Save"], input[value="Save (this translation)"]').first().click();
    await expect(page.locator('[role="contentinfo"], .messages--status, [data-drupal-messages]').first())
      .toContainText(new RegExp(`${fr.page}.*(has been (created|updated)|a été)`));
    await w.noErrorOnScreen('traduction enregistrée');
  });

  const check = async (frTitle: string, label: string) => {
    await test.step(`Base ${label} : une valeur par langue`, async () => {
      const sEn = storedDf(nid, 'en');
      const sFr = storedDf(nid, 'fr');
      expect(sEn.data['0'].title).toBe(en.title);
      expect(sEn.data.extra_field.extra_title).toBe(en.extra);
      expect(sFr.widget_id).toBe(widgetId);
      expect(sFr.data['0'].title).toBe(frTitle);
      expect(sFr.data.extra_field.extra_title).toBe(fr.extra);
      expect(sFr.paragraph_id, 'même paragraphe, traduit').toBe(sEn.paragraph_id);
    });

    const aliases: Record<string, string> = {};
    await test.step(`Pages rendues ${label} : /en et /fr`, async () => {
      for (const [lang, title, extra, other] of [['en', en.title, en.extra, frTitle], ['fr', frTitle, fr.extra, en.title]] as const) {
        const res = await page.goto(`/${lang}/node/${nid}`);
        expect(res?.status()).toBe(200);
        aliases[lang] = new URL(page.url()).pathname.replace(new RegExp(`^/${lang}`), '') || `/node/${nid}`;
        const r = page.locator('.e2e-all-fields').first();
        await expect(r.locator('[data-e2e="title"]')).toHaveText(title);
        await expect(r.locator('[data-e2e="extra_title"]')).toHaveText(extra);
        await expect(r).not.toContainText(other);
        await w.noErrorOnScreen(`page ${lang}`);
      }
      await capture(`page-fr-${label.replace(/ /g, '-')}`);
    });

    await test.step(`JSON:API ${label} : chaque langue lue par le front`, async () => {
      const api = await anonymousApi(baseURL);
      try {
        const dEn = await frontDf(api, 'en', aliases.en);
        expect(dEn.data.components[0].title).toBe(en.title);
        const dFr = await frontDf(api, 'fr', aliases.fr);
        expect(dFr.para.attributes.langcode).toBe('fr');
        expect(dFr.data.components[0].title).toBe(frTitle);
        expect(dFr.data.extra_field.extra_title).toBe(fr.extra);
      } finally {
        await api.dispose();
      }
    });
  };

  await check(fr.title, 'après traduction');

  await test.step('Réédition de la traduction : titre modifié, anglais inchangé', async () => {
    await reopenTemplate(page, `/fr/node/${nid}/edit`);
    const df = topDialog(page);
    await expect(df.locator('[name="components[0][title]"]')).toHaveValue(fr.title);
    await df.locator('[name="components[0][title]"]').fill(fr2);
    await saveTemplate(page, widgetId);
    await page.locator('#edit-submit, #edit-gin-sticky-actions input[value="Save"], input[value="Save (this translation)"]').first().click();
    await waitAjax(page);
    await expect(page.locator('[role="contentinfo"], .messages--status, [data-drupal-messages]').first())
      .toContainText(new RegExp(`${fr.page}.*(has been updated|a été)`));
  });

  await check(fr2, 'après modification de la traduction');
});
