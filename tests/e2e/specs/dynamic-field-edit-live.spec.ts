import { test, expect } from '@playwright/test';
import {
  addOneMore, anonymousApi, capturer, chooseTemplate, cleanupContent, drush, fixtureScript, frontDf, newPage,
  nidByTitle, requireDrush, savePage, saveTemplate, storageState, storedDf, topDialog, watch, type Watcher,
} from '../lib/dynamic-field';

/**
 * Parcours : édition en direct (« edit live », réglage
 * `vactory_dynamic_field.settings:decoupled_edit_live_mode`), Redmine #73160.
 *
 * Le front (vactory_next) lit le champ dynamique avec la session de
 * l'éditeur : chaque texte modifiable lui arrive entouré de
 * `{LiveMode id="<chemin>"}…{/LiveMode}` ; il renvoie le texte modifié à
 * `POST /api/edit_live_mode`. Le parcours fait ces deux appels comme le front,
 * avec la session de l'administrateur (permission « edit content live
 * mode »). Template multiple « E2E multiple ».
 * 1. Popin : deux éléments et un champ commun, enregistrés ;
 * 2. réglage actif : marqueurs pour l'éditeur (chemins `0.title`,
 *    `1.title`, `extra_field.intro`), aucun en anonyme ;
 * 3. `POST /api/edit_live_mode` : titre du 2e élément et champ commun
 *    modifiés ; en base, page rendue, front ; refusé en anonyme ;
 * 4. anonyme après l'éditeur : aucun marqueur ; réglage coupé après coup :
 *    défaut connu, dernier test.
 * Réglage remis par dynamic-field-cleanup.php ; page supprimée à la fin.
 */

const RUN = `${Date.now()}`;
const PREFIX = `e2e-df-live-${RUN}`;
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

function setLiveMode(on: boolean) {
  drush(['config:set', 'vactory_dynamic_field.settings', 'decoupled_edit_live_mode', on ? '1' : '0', '-y']);
}

const marked = (id: string, text: string) => `{LiveMode id="${id}"}${text}{/LiveMode}`;

// Page du parcours, relue par les tests des défauts.
let nid = '';
let alias = '';
const items = [`E2E live item 1 ${RUN}`, `E2E live item 2 ${RUN}`];

test.describe.configure({ mode: 'serial' });

test('édition en direct : marqueurs pour l\'éditeur, texte modifié par l\'endpoint, refusé en anonyme', async ({ page, baseURL }, testInfo) => {
  const widgetId = setup.widgets.e2e_multiple;
  const capture = capturer(page, testInfo);
  const title = `E2E DF live ${RUN}`;
  const intro = `E2E live intro ${RUN}`;
  const edited = { item: `E2E live item 2 en direct ${RUN}`, intro: `E2E live intro en direct ${RUN}` };
  let paragraphId = '';

  await test.step('Popin : deux éléments et un champ commun, enregistrés', async () => {
    // Réglage actif avant toute lecture de la page (voir les défauts plus bas).
    setLiveMode(true);
    await newPage(page, title, `E2E paragraphe ${RUN}`);
    await chooseTemplate(page, 'E2E', /E2E multiple$/);
    await topDialog(page).locator('[name="components[0][title]"]').fill(items[0]);
    await addOneMore(page);
    await topDialog(page).locator('[name="components[1][title]"]').fill(items[1]);
    await topDialog(page).locator('[name="components[extra_field][intro]"]').fill(intro);
    await saveTemplate(page, widgetId);
    await savePage(page, title, 'created');
    nid = nidByTitle(title);
    createdNids.push(nid);
    paragraphId = storedDf(nid).paragraph_id;
    expect(paragraphId).toMatch(/^\d+$/);
    alias = new URL(page.url()).pathname.replace(/^\/en/, '') || `/node/${nid}`;
  });

  await test.step('Front lu par l\'éditeur : chaque texte entouré de son marqueur', async () => {
    const editor = await frontDf(page.request, 'en', alias);
    expect(editor.data.components[0].title).toBe(marked('0.title', items[0]));
    expect(editor.data.components[1].title).toBe(marked('1.title', items[1]));
    expect(editor.data.extra_field.intro).toBe(marked('extra_field.intro', intro));
  });

  await test.step('POST /api/edit_live_mode : refusé en anonyme, accepté pour l\'éditeur', async () => {
    const body = (id: string, content: string) => ({ data: { nid: Number(nid), paragraphId: Number(paragraphId), id, content } });
    const anon = await anonymousApi(baseURL);
    try {
      const refused = await anon.post('/en/api/edit_live_mode', body('1.title', 'E2E anonyme'));
      expect(refused.status(), 'anonyme refusé').toBe(400);
    }
    finally {
      await anon.dispose();
    }
    for (const [id, content] of [['1.title', edited.item], ['extra_field.intro', edited.intro]]) {
      const res = await page.request.post('/en/api/edit_live_mode', body(id, content));
      expect(res.status(), `${id} : ${await res.text()}`).toBe(200);
      expect((await res.json()).status).toBe(true);
    }
    const stored = storedDf(nid);
    expect(stored.data['0'].title).toBe(items[0]);
    expect(stored.data['1'].title).toBe(edited.item);
    expect(stored.data.extra_field.intro).toBe(edited.intro);
  });

  await test.step('Texte modifié : page rendue, front lu par l\'éditeur', async () => {
    await page.goto(`/en/node/${nid}`);
    await expect(page.locator('.e2e-multiple [data-e2e="title"]')).toHaveText([items[0], edited.item]);
    await expect(page.locator('.e2e-multiple [data-e2e="intro"]')).toHaveText(edited.intro);
    await w.noErrorOnScreen('page rendue');
    await capture('page-apres-edition-directe');
    const editor = await frontDf(page.request, 'en', alias);
    expect(editor.data.components[1].title).toBe(marked('1.title', edited.item));
    expect(editor.data.extra_field.intro).toBe(marked('extra_field.intro', edited.intro));
    items[1] = edited.item;
  });
});

test('après une lecture de l\'éditeur, aucun marqueur pour un visiteur anonyme', async ({ page, baseURL }) => {
  expect(nid, 'page du premier test').toMatch(/^\d+$/);
  setLiveMode(true);
  const editor = await frontDf(page.request, 'en', alias);
  expect(editor.data.components[0].title).toBe(marked('0.title', items[0]));
  const anon = await anonymousApi(baseURL);
  try {
    const visitor = await frontDf(anon, 'en', alias);
    expect(visitor.data.components[0].title, 'anonyme : texte sans marqueur').toBe(items[0]);
  }
  finally {
    await anon.dispose();
  }
});

/*
 * Défaut du profil trouvé par ce parcours (Redmine #73160, ticket à créer) :
 * la valeur du champ dynamique dans la réponse JSON:API du nœud ne porte pas
 * le tag de cache de la config vactory_dynamic_field.settings, alors que les
 * marqueurs dépendent du réglage decoupled_edit_live_mode
 * (EditLiveModeHelper::checkAccess()) : le réglage coupé, l'éditeur reçoit
 * encore les marqueurs (et, réglage activé, ne les reçoit pas) jusqu'à un
 * vidage des caches. Test attendu en échec (`test.fail`) : il passera au
 * rouge quand le défaut sera corrigé, à rendre normal alors.
 */
test('réglage coupé après coup : plus de marqueur pour l\'éditeur (défaut connu)', async ({ page }) => {
  test.fail(true, 'défaut : valeur du champ dynamique sans le tag de cache de vactory_dynamic_field.settings');
  expect(nid, 'page du premier test').toMatch(/^\d+$/);
  setLiveMode(true);
  const before = await frontDf(page.request, 'en', alias);
  expect(before.data.components[0].title).toBe(marked('0.title', items[0]));
  setLiveMode(false);
  const after = await frontDf(page.request, 'en', alias);
  expect(after.data.components[0].title, 'réglage coupé : texte sans marqueur').toBe(items[0]);
});
