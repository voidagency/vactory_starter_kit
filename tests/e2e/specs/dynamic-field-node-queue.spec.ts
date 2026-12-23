import { test, expect } from '@playwright/test';
import {
  addOneMore, anonymousApi, capturer, chooseTemplate, cleanupContent, extraRestore, extraSetup, fixtureScript,
  frontDf, newPage, nidByTitle, phpJson, reopenTemplate, requireDrush, savePage, saveTemplate, storageState,
  storedDf, topDialog, waitAjax, watch, type Watcher,
} from '../lib/dynamic-field';

/**
 * Parcours : files de nœuds choisis à la main (`node_queue`, module
 * vactory_dynamic_field_decoupled) et contenus croisés
 * (`json_api_cross_content`, module vactory_decoupled_cross_content),
 * Redmine #73160.
 *
 * Modules activés le temps du parcours (fixtures/dynamic-field-modules.php,
 * fixtures/dynamic-field-extra.php cas « cross_content » : contenus croisés des
 * pages par leurs étiquettes, deux éléments) ; pages et étiquette de test créées
 * par drush ; tout est remis et supprimé à la fin.
 *
 * node_queue, template multiple « E2E node queue » :
 * 1. popin : deux éléments, chacun ses pages (autocomplétion) ;
 * 2. en base : ressource et pages de chaque élément ; rendu Drupal ; JSON:API
 *    lu par le front : les pages choisies, et elles seules, par élément ;
 * 3. réédition : pages reprises, une retirée ; base et front à jour.
 *
 * Contenus croisés, template « E2E cross content » :
 * 1. popin : réglages du template repris, enregistrement ;
 * 2. front : les deux pages qui partagent l'étiquette de la page, sans la page
 *    elle-même ni la page sans étiquette.
 */

const RUN = `${Date.now()}`;
const PREFIX = `e2e-df-queue-${RUN}`;
const createdNids: string[] = [];
let setup: { widgets: Record<string, string> };
let enabled: string[] = [];
const pages: { nid: string; title: string }[] = [];
let tid = '';
let w: Watcher;

test.use({ storageState });

test.beforeAll(() => {
  requireDrush();
  // Modules d'abord : le setup retire des templates copiés un élément inconnu.
  enabled = fixtureScript<{ enabled: string[] }>('dynamic-field-modules.php', ['enable', 'vactory_dynamic_field_decoupled']).enabled;
  extraSetup('cross_content');
  setup = fixtureScript('dynamic-field-setup.php');
  const term = phpJson<{ tid: string }>(
    `$t = \\Drupal\\taxonomy\\Entity\\Term::create(['vid' => 'tags', 'name' => 'E2E DF queue tag ${RUN}', 'langcode' => 'en']); $t->save(); echo json_encode(['tid' => (string) $t->id()]);`,
  );
  tid = term.tid;
  // Pages 1 et 2 : l'étiquette ; page 3 : sans étiquette.
  for (const i of [1, 2, 3]) {
    const title = `E2E DF queue ${RUN} target ${i}`;
    const r = phpJson<{ nid: string }>(
      `$n = \\Drupal\\node\\Entity\\Node::create(['type' => 'vactory_page', 'title' => '${title}', 'status' => 1, 'langcode' => 'en', 'field_vactory_tags' => ${i < 3 ? tid : '[]'}]);`
      + ` if ($n->hasField('moderation_state')) { $n->set('moderation_state', 'published'); }`
      + ` $n->save(); echo json_encode(['nid' => (string) $n->id()]);`,
    );
    pages.push({ nid: r.nid, title });
    createdNids.push(r.nid);
  }
});

test.afterAll(() => {
  if (!process.env.E2E_DRUSH) return;
  cleanupContent(createdNids, PREFIX, RUN);
  if (tid) phpJson(`\\Drupal\\taxonomy\\Entity\\Term::load(${Number(tid)})?->delete(); echo '{}';`);
  fixtureScript('dynamic-field-cleanup.php');
  extraRestore('cross_content');
  fixtureScript('dynamic-field-modules.php', ['restore', enabled.join(',')]);
});

test.beforeEach(({ page }) => {
  w = watch(page);
});

test.afterEach(({}, testInfo) => {
  w.judge(testInfo);
});

/** Nœuds d'une collection JSON:API lue par le front. */
function collectionNids(collection: any): string[] {
  return (collection?.data?.data ?? []).map((n: any) => String(n.attributes?.drupal_internal__nid)).sort();
}

const autocompleteValue = (p: { nid: string; title: string }) => `${p.title} (${p.nid})`;

test('node_queue : pages choisies par élément, enregistrées, rendues, lues par le front, rééditées', async ({ page, baseURL }, testInfo) => {
  const widgetId = setup.widgets.e2e_node_queue;
  expect(widgetId, 'template e2e_node_queue copié (élément node_queue connu)').toBe('vactory_dynamic_field_volatile:e2e_node_queue');
  const capture = capturer(page, testInfo);
  const title = `E2E DF queue ${RUN} page`;
  const labels = [`E2E queue 1 ${RUN}`, `E2E queue 2 ${RUN}`];
  let nid = '';

  const check = async (chosen: string[][], label: string) => {
    await test.step(`Base, rendu et front ${label}`, async () => {
      const stored = storedDf(nid);
      for (const [i, nids] of chosen.entries()) {
        const c = stored.data[String(i)].collection;
        expect(c.resource).toBe('node--vactory_page');
        expect(c.nodes.map((n: any) => String(n.target_id)).sort(), `pages de l'élément ${i + 1}`).toEqual([...nids].sort());
      }
      await page.goto(`/en/node/${nid}`);
      const items = page.locator('.e2e-node-queue [data-e2e="item"]');
      await expect(items).toHaveCount(chosen.length);
      for (const [i, nids] of chosen.entries()) {
        await expect(items.nth(i).locator('[data-e2e="title"]')).toHaveText(labels[i]);
        await expect(items.nth(i).locator('[data-e2e="nid"]')).toHaveText(nids);
      }
      await w.noErrorOnScreen('page rendue');
      await capture(`rendu-${label.replace(/ /g, '-')}`);

      const api = await anonymousApi(baseURL);
      try {
        const alias = new URL(page.url()).pathname.replace(/^\/en/, '') || `/node/${nid}`;
        const front = await frontDf(api, 'en', alias);
        for (const [i, nids] of chosen.entries()) {
          expect(collectionNids(front.data.components[i].collection), `front : pages de l'élément ${i + 1}`).toEqual([...nids].sort());
        }
      }
      finally {
        await api.dispose();
      }
    });
  };

  await test.step('Popin : deux éléments, chacun ses pages', async () => {
    await newPage(page, title, `E2E paragraphe ${RUN}`);
    await chooseTemplate(page, 'E2E', /E2E node queue$/);
    const df = topDialog(page);
    await expect(df.locator('select[name="components[0][collection][resource]"]')).toHaveValue('node--vactory_page');
    await df.locator('[name="components[0][title]"]').fill(labels[0]);
    await df.locator('input[name="components[0][collection][nodes]"]').fill(`${autocompleteValue(pages[0])}, ${autocompleteValue(pages[1])}`);
    await addOneMore(page);
    const df2 = topDialog(page);
    await df2.locator('[name="components[1][title]"]').fill(labels[1]);
    await df2.locator('input[name="components[1][collection][nodes]"]').fill(autocompleteValue(pages[2]));
    await capture('popin-files');
    await saveTemplate(page, widgetId);
    await savePage(page, title, 'created');
    nid = nidByTitle(title);
    createdNids.push(nid);
  });

  await check([[pages[0].nid, pages[1].nid], [pages[2].nid]], 'après création');

  await test.step('Réédition : pages reprises, une retirée', async () => {
    await reopenTemplate(page, `/en/node/${nid}/edit`);
    const df = topDialog(page);
    await expect(df.locator('input[name="components[0][collection][nodes]"]')).toHaveValue(`${autocompleteValue(pages[0])}, ${autocompleteValue(pages[1])}`);
    await expect(df.locator('input[name="components[1][collection][nodes]"]')).toHaveValue(autocompleteValue(pages[2]));
    await df.locator('input[name="components[0][collection][nodes]"]').fill(autocompleteValue(pages[1]));
    await waitAjax(page);
    await saveTemplate(page, widgetId);
    await savePage(page, title, 'updated');
  });

  await check([[pages[1].nid], [pages[2].nid]], 'après réédition');
});

test('contenus croisés : les pages qui partagent l\'étiquette, lues par le front', async ({ page, baseURL }, testInfo) => {
  const widgetId = setup.widgets.e2e_cross_content;
  expect(widgetId, 'template e2e_cross_content copié (élément json_api_cross_content connu)').toBe('vactory_dynamic_field_volatile:e2e_cross_content');
  const capture = capturer(page, testInfo);
  const title = `E2E DF queue ${RUN} cross`;
  const label = `E2E cross ${RUN}`;
  let nid = '';

  await test.step('Popin : réglages du template repris, enregistrement', async () => {
    await newPage(page, title, `E2E paragraphe ${RUN}`);
    await chooseTemplate(page, 'E2E', /E2E cross content$/);
    const df = topDialog(page);
    await expect(df.locator('select[name="components[0][cross][resource]"]')).toHaveValue('node--vactory_page');
    await df.locator('[name="components[0][title]"]').fill(label);
    await capture('popin-contenus-croises');
    await saveTemplate(page, widgetId);
    await savePage(page, title, 'created');
    nid = nidByTitle(title);
    createdNids.push(nid);
    // L'étiquette de la page (champ de la page, hors champ dynamique).
    phpJson(`$n = \\Drupal\\node\\Entity\\Node::load(${Number(nid)}); $n->set('field_vactory_tags', ${Number(tid)}); $n->save(); echo '{}';`);
    const stored = storedDf(nid);
    expect(stored.data['0'].cross.resource).toBe('node--vactory_page');
  });

  await test.step('Rendu Drupal et front : pages de même étiquette, sans la page elle-même', async () => {
    await page.goto(`/en/node/${nid}`);
    await expect(page.locator('.e2e-cross-content [data-e2e="title"]')).toHaveText(label);
    await w.noErrorOnScreen('page rendue');
    const api = await anonymousApi(baseURL);
    try {
      const alias = new URL(page.url()).pathname.replace(/^\/en/, '') || `/node/${nid}`;
      const front = await frontDf(api, 'en', alias);
      expect(collectionNids(front.data.components[0].cross)).toEqual([pages[0].nid, pages[1].nid].sort());
    }
    finally {
      await api.dispose();
    }
  });
});
