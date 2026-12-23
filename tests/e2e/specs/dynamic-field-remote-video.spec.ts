import { test, expect, type Page } from '@playwright/test';
import {
  addOneMore, anonymousApi, capturer, chooseTemplate, cleanupContent, dialogButton, extraRestore, extraSetup,
  fixtureScript, frontDf, newPage, nidByTitle, phpJson, reopenTemplate, requireDrush, savePage, saveTemplate,
  storageState, storedDf, topDialog, waitAjax, watch, type Watcher,
} from '../lib/dynamic-field';

/**
 * Parcours : champ `remote_video` (vidéo distante, oEmbed) dans un template
 * multiple, sans réseau, Redmine #73160.
 *
 * Sans réseau : fixtures/dynamic-field-extra.php (cas « oembed ») sert au site
 * un fournisseur oEmbed local nommé YouTube (liste des fournisseurs, ressource
 * et vignette dans public://e2e-oembed, lues par PHP sur http://localhost) et
 * y fait pointer `media.settings:oembed_providers_url` ; remis à la fin. Côté
 * navigateur, toute requête vers YouTube, ytimg ou Vimeo est coupée (et
 * notée dans le rapport).
 * 1. Popin : deux éléments, une vidéo YouTube chacun, ajoutée par son adresse
 *    dans la médiathèque (type de média remote_video) ;
 * 2. en base : média remote_video et adresse ; rendu Drupal ; JSON:API lu par
 *    le front : adresse, nom, vignette servie par le site ;
 * 3. réédition : vidéos reprises, titre modifié.
 * Page, médias et vignettes supprimés à la fin.
 *
 * Le nom d'un média oEmbed vient de la ressource (non modifiable dans le
 * formulaire) : les médias sont supprimés par leur identifiant.
 */

const RUN = `${Date.now()}`;
const PREFIX = `e2e-df-rvideo-${RUN}`;
const createdNids: string[] = [];
let setup: { widgets: Record<string, string> };
let w: Watcher;
const external: string[] = [];
const mids: string[] = [];
/** Nom des médias : titre de la ressource oEmbed locale (fixtures/dynamic-field-extra.php). */
const MEDIA_NAME = 'E2E local oEmbed video';

test.use({ storageState });

test.beforeAll(() => {
  requireDrush();
  setup = fixtureScript('dynamic-field-setup.php');
  extraSetup('oembed');
});

test.afterAll(() => {
  if (!process.env.E2E_DRUSH) return;
  // Médias nommés par la ressource oEmbed locale, et leurs vignettes.
  phpJson(`$s = \\Drupal::entityTypeManager()->getStorage('media');`
    + ` foreach ($s->loadByProperties(['bundle' => 'remote_video', 'name' => '${MEDIA_NAME}']) as $m) { $t = $m->get('thumbnail')->entity; $m->delete(); $t?->delete(); } echo '{}';`);
  cleanupContent(createdNids, PREFIX, RUN);
  extraRestore('oembed');
  fixtureScript('dynamic-field-cleanup.php');
});

test.beforeEach(async ({ page }) => {
  w = watch(page);
  // Aucun appel réel aux fournisseurs de vidéos depuis le navigateur.
  await page.route(/https?:\/\/([^/]*\.)?(youtube\.com|youtu\.be|ytimg\.com|youtube-nocookie\.com|vimeo\.com|vimeocdn\.com)\//, (route) => {
    external.push(route.request().url());
    return route.abort();
  });
});

test.afterEach(({}, testInfo) => {
  // Requêtes coupées (jamais parties) : notées dans le rapport. Le thème du
  // site charge l'API d'iframe de YouTube sur une page qui porte une vidéo.
  for (const url of external) testInfo.annotations.push({ type: 'requête coupée', description: url });
  w.judge(testInfo);
});

/** Ajoute une vidéo par son adresse dans la médiathèque ouverte depuis l'élément `i`. */
async function addRemoteVideo(page: Page, i: number, url: string) {
  const item = topDialog(page).locator(`[data-drupal-selector="edit-components-${i}-video"], [data-drupal-selector^="edit-components-${i}-video"]`).first();
  await item.getByRole('button', { name: 'Add media' }).first().click();
  await waitAjax(page);
  const ml = topDialog(page);
  await expect(ml).toContainText(/Add or select media|Add media/);
  await ml.locator('input[name="url"]').fill(url);
  await ml.getByRole('button', { name: 'Add', exact: true }).click();
  await waitAjax(page);
  // Formulaire du média : nom repris de la ressource oEmbed locale (non modifiable), adresse.
  await expect(ml.locator('input[name^="media[0][fields][field_media_oembed_video]"]').first()).toHaveValue(url);
  await expect(ml).toContainText(MEDIA_NAME);
  await dialogButton(ml, /^Save( and insert)?$/).click();
  await waitAjax(page);
  const insert = dialogButton(topDialog(page), 'Insert selected');
  if (await insert.isVisible().catch(() => false)) {
    await insert.click();
    await waitAjax(page);
  }
  await expect(page.locator('.ui-dialog:visible')).toHaveCount(1);
}

test('vidéo distante : ajoutée par son adresse, enregistrée, rendue, lue par le front, rééditée, sans réseau', async ({ page, baseURL }, testInfo) => {
  const widgetId = setup.widgets.e2e_remote_video;
  expect(widgetId).toBe('vactory_dynamic_field_volatile:e2e_remote_video');
  const capture = capturer(page, testInfo);
  const title = `E2E DF remote video ${RUN}`;
  const labels = [`E2E rvideo 1 ${RUN}`, `E2E rvideo 2 ${RUN}`];
  const urls = [`https://www.youtube.com/watch?v=e2e${RUN}a`, `https://youtu.be/e2e${RUN}b`];
  const names = [MEDIA_NAME, MEDIA_NAME];
  let nid = '';

  await test.step('Popin : deux éléments, une vidéo YouTube chacun', async () => {
    await newPage(page, title, `E2E paragraphe ${RUN}`);
    await chooseTemplate(page, 'E2E', /E2E remote video$/);
    await topDialog(page).locator('[name="components[0][title]"]').fill(labels[0]);
    await addRemoteVideo(page, 0, urls[0]);
    await addOneMore(page);
    await topDialog(page).locator('[name="components[1][title]"]').fill(labels[1]);
    await addRemoteVideo(page, 1, urls[1]);
    await expect(topDialog(page).locator('.media-library-item, .js-media-library-item')).toHaveCount(2);
    await capture('popin-videos');
    await saveTemplate(page, widgetId);
    await savePage(page, title, 'created');
    nid = nidByTitle(title);
    createdNids.push(nid);
  });

  await test.step('En base : médias remote_video et adresses', async () => {
    const stored = storedDf(nid);
    for (const i of [0, 1]) {
      const selection = Object.values(stored.data[String(i)].video ?? {})[0] as any;
      const mid = String(selection?.selection?.[0]?.target_id ?? '');
      expect(mid, `média de l'élément ${i + 1}`).toMatch(/^\d+$/);
      mids.push(mid);
      const media = phpJson<{ bundle: string; url: string; name: string; thumb: string }>(
        `$m = \\Drupal\\media\\Entity\\Media::load(${Number(mid)});`
        + ` echo json_encode(['bundle' => $m->bundle(), 'url' => $m->get('field_media_oembed_video')->value, 'name' => $m->label(), 'thumb' => $m->get('thumbnail')->entity?->getFileUri()]);`,
      );
      expect(media.bundle).toBe('remote_video');
      expect(media.url).toBe(urls[i]);
      expect(media.name).toBe(names[i]);
      expect(media.thumb, 'vignette téléchargée depuis le fournisseur local').toMatch(/^public:\/\/oembed_thumbnails\//);
    }
  });

  const check = async (expectedLabels: string[], label: string) => {
    await test.step(`Rendu Drupal et front ${label}`, async () => {
      await page.goto(`/en/node/${nid}`);
      const items = page.locator('.e2e-remote-video [data-e2e="item"]');
      await expect(items.locator('[data-e2e="title"]')).toHaveText(expectedLabels);
      await expect(items.locator('[data-e2e="url"]')).toHaveText(urls);
      await expect(items.locator('[data-e2e="name"]')).toHaveText(names);
      await w.noErrorOnScreen('page rendue');
      await capture(`rendu-${label.replace(/ /g, '-')}`);
      const api = await anonymousApi(baseURL);
      try {
        const alias = new URL(page.url()).pathname.replace(/^\/en/, '') || `/node/${nid}`;
        const front = await frontDf(api, 'en', alias);
        for (const i of [0, 1]) {
          const v = front.data.components[i].video;
          expect(front.data.components[i].title).toBe(expectedLabels[i]);
          expect(v.url).toBe(urls[i]);
          expect(v.name).toBe(names[i]);
          expect(v.thumbnail.uri, 'vignette servie par le site').toMatch(/oembed_thumbnails\//);
          const thumb = await api.get(v.thumbnail.uri);
          expect(thumb.status(), 'vignette servie en anonyme').toBe(200);
        }
      }
      finally {
        await api.dispose();
      }
    });
  };

  await check(labels, 'après création');

  await test.step('Réédition : vidéos reprises, titre modifié', async () => {
    await reopenTemplate(page, `/en/node/${nid}/edit`);
    const df = topDialog(page);
    await expect(df.locator('.media-library-item, .js-media-library-item')).toHaveCount(2);
    await expect(df.locator('[name="components[1][title]"]')).toHaveValue(labels[1]);
    labels[1] = `E2E rvideo 2 modifié ${RUN}`;
    await df.locator('[name="components[1][title]"]').fill(labels[1]);
    await saveTemplate(page, widgetId);
    await savePage(page, title, 'updated');
    const stored = storedDf(nid);
    for (const i of [0, 1]) {
      const selection = Object.values(stored.data[String(i)].video ?? {})[0] as any;
      expect(String(selection?.selection?.[0]?.target_id)).toBe(mids[i]);
    }
  });

  await check(labels, 'après réédition');
});
