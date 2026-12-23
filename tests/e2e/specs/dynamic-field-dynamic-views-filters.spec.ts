import { test, expect } from '@playwright/test';
import {
  anonymousApi, capturer, chooseTemplate, cleanupContent, extraRestore, extraSetup, fixtureScript, frontDf,
  newPage, nidByTitle, phpJson, reopenTemplate, requireDrush, savePage, saveTemplate, storageState, storedDf,
  topDialog, watch, type Watcher,
} from '../lib/dynamic-field';

/**
 * Parcours : filtres de l'élément `dynamic_views`, Redmine #73160 :
 * filtre par étiquette déclaré par le template (`args_filters`, passé en
 * argument à la vue) et file d'entités (`entity_queue`, module entityqueue).
 *
 * fixtures/dynamic-field-extra.php (cas « views ») crée la vue de test
 * e2e_df_views (copie de content_recent : `block_terms` avec un argument
 * d'étiquette, `block_queue` avec une relation de file) et la file
 * e2e_df_queue des pages ; tout est remis à la fin. Deux étiquettes et trois
 * pages créées par drush : page 1 étiquette 1, page 2 étiquette 2, page 3
 * sans ; file : page 3 puis page 1.
 *
 * 1. args_filters, template « E2E views filters » : popin, étiquette 1
 *    choisie (autocomplétion) : page 1 seule, rendue et lue par le front ;
 *    réédition : étiquettes 1 et 2 : pages 1 et 2. Défaut connu (voir le
 *    test) : la popin ne s'ouvre pas ;
 * 2. entity_queue, template « E2E views queue » (affichage `block_queue`) :
 *    file choisie dans la popin : pages 3 puis 1, ordre de la file.
 */

const RUN = `${Date.now()}`;
const PREFIX = `e2e-df-vfilters-${RUN}`;
const createdNids: string[] = [];
let setup: { widgets: Record<string, string> };
const terms: { tid: string; name: string }[] = [];
const pages: { nid: string; title: string }[] = [];
let w: Watcher;

test.use({ storageState });

test.beforeAll(() => {
  requireDrush();
  setup = fixtureScript('dynamic-field-setup.php');
  extraSetup('views');
  for (const i of [1, 2]) {
    terms.push(phpJson(
      `$t = \\Drupal\\taxonomy\\Entity\\Term::create(['vid' => 'tags', 'name' => 'E2E DF vfilters tag ${i} ${RUN}', 'langcode' => 'en']); $t->save(); echo json_encode(['tid' => (string) $t->id(), 'name' => $t->label()]);`,
    ));
  }
  for (const i of [1, 2, 3]) {
    const title = `E2E DF vfilters ${RUN} target ${i}`;
    const tags = i < 3 ? terms[i - 1].tid : '[]';
    const r = phpJson<{ nid: string }>(
      // « changed » distinct : la vue trie sur cette date.
      `$n = \\Drupal\\node\\Entity\\Node::create(['type' => 'vactory_page', 'title' => '${title}', 'status' => 1, 'langcode' => 'en', 'field_vactory_tags' => ${tags}, 'changed' => \\Drupal::time()->getRequestTime() - 60 + ${i}]);`
      + ` if ($n->hasField('moderation_state')) { $n->set('moderation_state', 'published'); }`
      + ` $n->save(); echo json_encode(['nid' => (string) $n->id()]);`,
    );
    pages.push({ nid: r.nid, title });
    createdNids.push(r.nid);
  }
  // File : page 3 puis page 1.
  phpJson(
    `$s = \\Drupal\\entityqueue\\Entity\\EntitySubqueue::load('e2e_df_queue'); $s->set('items', [${pages[2].nid}, ${pages[0].nid}]); $s->save(); echo '{}';`,
  );
});

test.afterAll(() => {
  if (!process.env.E2E_DRUSH) return;
  cleanupContent(createdNids, PREFIX, RUN);
  if (terms.length) phpJson(`foreach ([${terms.map((t) => t.tid).join(',')}] as $tid) { \\Drupal\\taxonomy\\Entity\\Term::load($tid)?->delete(); } echo '{}';`);
  extraRestore('views');
  fixtureScript('dynamic-field-cleanup.php');
});

test.beforeEach(({ page }) => {
  w = watch(page);
});

test.afterEach(({}, testInfo) => {
  w.judge(testInfo);
});

const tagValue = (t: { tid: string; name: string }) => `${t.name} (${t.tid})`;

async function checkNodes(page: any, baseURL: string | undefined, nid: string, expected: string[], label: string, capture: (n: string) => Promise<void>) {
  await page.goto(`/en/node/${nid}`);
  await expect(page.locator('.e2e-views [data-e2e="node"]'), `rendu Drupal ${label}`).toHaveText(expected);
  await w.noErrorOnScreen('page rendue');
  await capture(`rendu-${label.replace(/ /g, '-')}`);
  const api = await anonymousApi(baseURL);
  try {
    const alias = new URL(page.url()).pathname.replace(/^\/en/, '') || `/node/${nid}`;
    const front = await frontDf(api, 'en', alias);
    const data = front.data.components[0].views.data;
    expect(data.nodes.map((n: any) => n.title), `front ${label}`).toEqual(expected);
  }
  finally {
    await api.dispose();
  }
}

/*
 * Défaut du profil trouvé par ce parcours (Redmine #73160, ticket à créer) :
 * DynamicViews::processElement() lit les filtres dans `$element['args_filters']`
 * (clé `args_filters` des options du champ) et les y laisse ; le constructeur
 * de formulaires les prend pour des éléments enfants, et leurs valeurs
 * (`type: taxonomy`…) ne sont pas des tableaux : « "type" is an invalid render
 * array key » (InvalidArgumentException, Element::children()), la popin ne
 * s'ouvre pas (500). Aucun template livré n'utilise args_filters. Test
 * attendu en échec (`test.fail`) : il passera au rouge quand le défaut sera
 * corrigé, à rendre normal alors.
 */
test('args_filters : pages de l\'étiquette choisie dans la popin, rendues, lues par le front, rééditées (défaut connu)', async ({ page, baseURL }, testInfo) => {
  test.fail(true, 'défaut : args_filters laissé dans l\'élément, InvalidArgumentException à l\'ouverture de la popin');
  const widgetId = setup.widgets.e2e_views_filters;
  expect(widgetId).toBe('vactory_dynamic_field_volatile:e2e_views_filters');
  const capture = capturer(page, testInfo);
  const title = `E2E DF vfilters ${RUN} tags`;
  let nid = '';

  await test.step('Popin : filtre par étiquette déclaré par le template, étiquette 1', async () => {
    await newPage(page, title, `E2E paragraphe ${RUN}`);
    await chooseTemplate(page, 'E2E', /E2E views filters$/);
    const df = topDialog(page);
    await expect(df.locator('[name="components[0][views][views_display_id]"]')).toHaveValue('block_terms');
    const filter = df.locator('input[name="components[0][views][filters][tags]"]');
    await expect(filter, 'champ du filtre « E2E tags filter »').toBeVisible();
    await filter.fill(tagValue(terms[0]));
    await capture('popin-filtre');
    await saveTemplate(page, widgetId);
    await savePage(page, title, 'created');
    nid = nidByTitle(title);
    createdNids.push(nid);
    const stored = storedDf(nid);
    expect(stored.data['0'].views.filters.tags.map((t: any) => String(t.target_id))).toEqual([terms[0].tid]);
  });

  await test.step('Rendu et front : page 1 seule', async () => {
    await checkNodes(page, baseURL, nid, [pages[0].title], 'étiquette 1', capture);
  });

  await test.step('Réédition : étiquette reprise, étiquettes 1 et 2', async () => {
    await reopenTemplate(page, `/en/node/${nid}/edit`);
    const filter = topDialog(page).locator('input[name="components[0][views][filters][tags]"]');
    await expect(filter).toHaveValue(tagValue(terms[0]));
    await filter.fill(`${tagValue(terms[0])}, ${tagValue(terms[1])}`);
    await saveTemplate(page, widgetId);
    await savePage(page, title, 'updated');
    const stored = storedDf(nid);
    expect(stored.data['0'].views.filters.tags.map((t: any) => String(t.target_id))).toEqual([terms[0].tid, terms[1].tid]);
  });

  await test.step('Rendu et front : pages 2 et 1 (plus récente d\'abord)', async () => {
    await checkNodes(page, baseURL, nid, [pages[1].title, pages[0].title], 'étiquettes 1 et 2', capture);
  });
});

test('entity_queue : pages de la file choisie dans la popin, dans l\'ordre de la file', async ({ page, baseURL }, testInfo) => {
  const widgetId = setup.widgets.e2e_views_queue;
  expect(widgetId).toBe('vactory_dynamic_field_volatile:e2e_views_queue');
  const capture = capturer(page, testInfo);
  const title = `E2E DF vfilters ${RUN} queue`;
  let nid = '';

  await test.step('Popin : affichage block_queue, file e2e_df_queue', async () => {
    await newPage(page, title, `E2E paragraphe ${RUN}`);
    await chooseTemplate(page, 'E2E', /E2E views queue$/);
    const df = topDialog(page);
    await expect(df.locator('[name="components[0][views][views_display_id]"]')).toHaveValue('block_queue');
    await df.locator('select[name="components[0][views][entity_queue]"]').selectOption('e2e_df_queue');
    await capture('popin-file');
    await saveTemplate(page, widgetId);
    await savePage(page, title, 'created');
    nid = nidByTitle(title);
    createdNids.push(nid);
    const stored = storedDf(nid);
    expect(stored.data['0'].views.entity_queue).toBe('e2e_df_queue');
    expect(stored.data['0'].views.views_display_id).toBe('block_queue');
  });

  await test.step('Rendu et front : pages 3 puis 1', async () => {
    await checkNodes(page, baseURL, nid, [pages[2].title, pages[0].title], 'file', capture);
  });

  await test.step('Réédition : file reprise', async () => {
    await reopenTemplate(page, `/en/node/${nid}/edit`);
    await expect(topDialog(page).locator('select[name="components[0][views][entity_queue]"]')).toHaveValue('e2e_df_queue');
    await expect(topDialog(page).locator('[name="components[0][views][views_display_id]"]')).toHaveValue('block_queue');
  });
});

test('args : argument saisi dans la popin (étiquettes 1+2), passé à la vue', async ({ page, baseURL }, testInfo) => {
  // Même chemin que les filtres args_filters (arguments de la vue), sans le
  // défaut : l'argument est saisi dans le champ « Args » de l'élément.
  const widgetId = setup.widgets.e2e_views_queue;
  const capture = capturer(page, testInfo);
  const title = `E2E DF vfilters ${RUN} args`;
  let nid = '';

  await test.step('Popin : affichage block_terms, argument « étiquette 1 + étiquette 2 »', async () => {
    await newPage(page, title, `E2E paragraphe ${RUN}`);
    await chooseTemplate(page, 'E2E', /E2E views queue$/);
    const df = topDialog(page);
    await df.locator('[name="components[0][views][views_display_id]"]').fill('block_terms');
    await df.locator('[name="components[0][views][args]"]').fill(`${terms[0].tid}+${terms[1].tid}`);
    await capture('popin-args');
    await saveTemplate(page, widgetId);
    await savePage(page, title, 'created');
    nid = nidByTitle(title);
    createdNids.push(nid);
    const stored = storedDf(nid);
    expect(stored.data['0'].views.args).toEqual([`${terms[0].tid}+${terms[1].tid}`]);
  });

  await test.step('Rendu et front : pages 2 et 1', async () => {
    await checkNodes(page, baseURL, nid, [pages[1].title, pages[0].title], 'argument', capture);
  });

  await test.step('Réédition : argument repris', async () => {
    await reopenTemplate(page, `/en/node/${nid}/edit`);
    await expect(topDialog(page).locator('[name="components[0][views][args]"]')).toHaveValue(`${terms[0].tid}+${terms[1].tid}`);
  });
});
