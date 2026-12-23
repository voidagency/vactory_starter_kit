import { test, expect } from '@playwright/test';
import {
  anonymousApi, capturer, chooseTemplate, cleanupContent, fixtureScript, frontDf, newPage, nidByTitle, phpJson,
  reopenTemplate, requireDrush, savePage, saveTemplate, storageState, storedDf, topDialog, watch, type Watcher,
} from '../lib/dynamic-field';

/**
 * Parcours : élément `dynamic_views` de la popin (vue de nœuds lue par
 * ViewsToApi), Redmine #73160.
 *
 * Template « E2E views » (fixtures/dynamic-field/e2e_views) : vue du cœur
 * « Recent content » (content_recent, block_1), champs id, titre et URL
 * donnés par le template ; la limite est saisie dans la popin.
 * 1. Trois pages publiées créées par drush ;
 * 2. popin : réglages du template repris, limite 2, enregistrement ;
 * 3. rendu Drupal : deux nœuds, le plus récent en premier (la page elle-même) ;
 * 4. JSON:API lu par le front : `data.nodes` (deux nœuds publiés les plus
 *    récents, titres et URL), `data.count` (2 : pager « some » de la vue) ;
 * 5. réédition : limite reprise.
 * Pages supprimées à la fin.
 */

const RUN = `${Date.now()}`;
const PREFIX = `e2e-df-views-${RUN}`;
const createdNids: string[] = [];
let setup: { widgets: Record<string, string> };
let w: Watcher;

test.use({ storageState });

test.beforeAll(() => {
  requireDrush();
  setup = fixtureScript('dynamic-field-setup.php');
  for (const i of [1, 2, 3]) {
    const r = phpJson<{ nid: string }>(
      // « changed » distinct (une minute avant le parcours, une seconde
      // d'écart) : la vue trie sur cette seule date, pas d'ex æquo.
      `$n = \\Drupal\\node\\Entity\\Node::create(['type' => 'vactory_page', 'title' => 'E2E DF views ${RUN} ${i}', 'status' => 1, 'langcode' => 'en', 'changed' => \\Drupal::time()->getRequestTime() - 60 + ${i}]);`
      + ` if ($n->hasField('moderation_state')) { $n->set('moderation_state', 'published'); }`
      + ` $n->save(); echo json_encode(['nid' => (string) $n->id()]);`,
    );
    createdNids.push(r.nid);
  }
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

/** Les nœuds publiés les plus récemment modifiés (ordre de content_recent). */
function latestPublished(count: number): { nid: string; title: string }[] {
  return phpJson(
    `$ids = \\Drupal::entityQuery('node')->accessCheck(FALSE)->condition('status', 1)->sort('changed', 'DESC')->range(0, ${count})->execute();`
    + ` $out = []; foreach (\\Drupal\\node\\Entity\\Node::loadMultiple($ids) as $n) { $out[] = ['nid' => (string) $n->id(), 'title' => $n->label()]; }`
    + ` usort($out, fn($a, $b) => array_search($a['nid'], array_values($ids)) <=> array_search($b['nid'], array_values($ids))); echo json_encode($out);`,
  );
}

test('dynamic_views : réglages du template, limite saisie, nœuds rendus et lus par le front', async ({ page, baseURL }, testInfo) => {
  const widgetId = setup.widgets.e2e_views;
  expect(widgetId).toBe('vactory_dynamic_field_volatile:e2e_views');
  const capture = capturer(page, testInfo);
  const title = `E2E DF views ${RUN} page`;
  let nid = '';

  await test.step('Popin : réglages du template repris, limite 2', async () => {
    await newPage(page, title, `E2E paragraphe ${RUN}`);
    await chooseTemplate(page, 'E2E', /E2E views$/);
    const df = topDialog(page);
    await expect(df.locator('[name="components[0][views][views_id]"]')).toHaveValue('content_recent');
    await expect(df.locator('[name="components[0][views][views_display_id]"]')).toHaveValue('block_1');
    await expect(df.locator('[name="components[0][views][fields]"]')).toHaveValue('id|id\ntitle|title\nurl|url');
    await df.locator('[name="components[0][views][limit]"]').fill('2');
    await capture('popin-views');
    await saveTemplate(page, widgetId);
    await savePage(page, title, 'created');
    nid = nidByTitle(title);
    createdNids.push(nid);
    const stored = storedDf(nid);
    expect(stored.widget_id).toBe(widgetId);
    expect(stored.data[0].views.views_id).toBe('content_recent');
    expect(String(stored.data[0].views.limit)).toBe('2');
  });

  await test.step('Rendu Drupal : deux nœuds, la page elle-même en premier', async () => {
    await page.goto(`/en/node/${nid}`);
    const nodes = page.locator('[data-e2e="node"]');
    await expect(nodes).toHaveCount(2);
    await expect(nodes.first()).toHaveText(title);
    await w.noErrorOnScreen('page rendue');
    await capture('rendu');
  });

  await test.step('JSON:API lu par le front (anonyme) : deux nœuds publiés les plus récents', async () => {
    const expected = latestPublished(2);
    const api = await anonymousApi(baseURL);
    const alias = new URL(page.url()).pathname.replace(/^\/en/, '') || `/node/${nid}`;
    const front = await frontDf(api, 'en', alias);
    expect(front.widgetId).toBe(widgetId);
    expect(front.data.template).toBe(widgetId);
    const data = front.data.components[0].views.data;
    expect(data?.nodes?.map((n: any) => n.title), 'titres des nœuds').toEqual(expected.map((e) => e.title));
    expect(data.nodes.map((n: any) => String(n.id))).toEqual(expected.map((e) => e.nid));
    expect(data.nodes[0].url).toMatch(/^\//);
    // content_recent:block_1 a un pager « some » : count = lignes rendues.
    expect(Number(data.count)).toBe(2);
    await api.dispose();
  });

  await test.step('Réédition : limite reprise', async () => {
    await reopenTemplate(page, `/en/node/${nid}/edit`);
    const df = topDialog(page);
    await expect(df.locator('[name="components[0][views][limit]"]')).toHaveValue('2');
    await expect(df.locator('[name="components[0][views][views_id]"]')).toHaveValue('content_recent');
  });
});
