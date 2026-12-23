import { test, expect } from '@playwright/test';
import {
  anonymousApi, capturer, chooseTemplate, cleanupContent, dialogButton, fixtureScript, frontDf, newPage, nidByTitle,
  phpJson, reopenTemplate, requireDrush, savePage, saveTemplate, storageState, storedDf, topDialog, uniqueFile,
  waitAjax, watch, type Watcher,
} from '../lib/dynamic-field';

/**
 * Parcours : champ `video` de la popin (fichier mp4 par la médiathèque, type
 * de média « video »), Redmine #73160.
 *
 * Template « E2E video » (fixtures/dynamic-field/e2e_video) copié dans les
 * templates volatils par fixtures/dynamic-field-setup.php. Vidéo de test :
 * fixtures/e2e-video.mp4 (1 s, 160x90, mire générée par ffmpeg :
 * `ffmpeg -f lavfi -i testsrc=size=160x90:rate=10:duration=1 -c:v libx264
 * -pix_fmt yuv420p -profile:v baseline -movflags +faststart -an`).
 *
 * 1. Popin : envoi du mp4 dans la médiathèque, insertion, titre ;
 * 2. enregistrement : média en base, rendu Drupal (URL du fichier, nom du
 *    média), JSON:API lu par le front en anonyme (URL servie du fichier) ;
 * 3. réédition : vidéo reprise, titre modifié.
 * Page, média et fichier supprimés à la fin.
 */

const RUN = `${Date.now()}`;
const PREFIX = `e2e-df-video-${RUN}`;
const createdNids: string[] = [];
let setup: { widgets: Record<string, string>; removed: string[] };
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

test('champ vidéo : mp4 par la médiathèque, enregistré, rendu, lu par le front, réédité', async ({ page, baseURL }, testInfo) => {
  const widgetId = setup.widgets.e2e_video;
  expect(widgetId).toBe('vactory_dynamic_field_volatile:e2e_video');
  const capture = capturer(page, testInfo);
  const title = `E2E DF video ${RUN}`;
  const videoTitle = `E2E titre vidéo ${RUN}`;
  const videoTitle2 = `E2E titre vidéo modifié ${RUN}`;
  const video = uniqueFile(testInfo, 'e2e-video.mp4', `${PREFIX}.mp4`);
  let nid = '';
  let mid = '';

  await test.step('Popin : template « E2E video », mp4 envoyé par la médiathèque', async () => {
    await newPage(page, title, `E2E paragraphe ${RUN}`);
    await chooseTemplate(page, 'E2E', /E2E video$/);
    const df = topDialog(page);
    await df.locator('[name="components[0][title]"]').fill(videoTitle);
    await df.getByRole('button', { name: 'Add media' }).first().click();
    await waitAjax(page);
    const ml = topDialog(page);
    await expect(ml).toContainText(/Add or select media|Add media/);
    const [chooser] = await Promise.all([
      page.waitForEvent('filechooser'),
      ml.getByText('Select files', { exact: true }).click(),
    ]);
    await chooser.setFiles(video);
    await waitAjax(page);
    await expect(ml.locator('input[name^="media[0][fields][name]"]').first()).toBeVisible();
    await capture('mediatheque-video');
    await dialogButton(ml, /^Save( and insert)?$/).click();
    await waitAjax(page);
    const insert = dialogButton(topDialog(page), 'Insert selected');
    if (await insert.isVisible().catch(() => false)) {
      await insert.click();
      await waitAjax(page);
    }
    await expect(page.locator('.ui-dialog:visible')).toHaveCount(1);
    await expect(topDialog(page).locator('.media-library-item, .js-media-library-item').first()).toBeVisible();
    await capture('video-inseree');
  });

  await test.step('Enregistrement : média vidéo en base', async () => {
    await saveTemplate(page, widgetId);
    await savePage(page, title, 'created');
    nid = nidByTitle(title);
    createdNids.push(nid);
    const stored = storedDf(nid);
    expect(stored.widget_id).toBe(widgetId);
    expect(stored.data[0].title).toBe(videoTitle);
    const selection = Object.values(stored.data[0].video ?? {})[0] as any;
    mid = String(selection?.selection?.[0]?.target_id ?? '');
    expect(mid, 'média choisi enregistré').toMatch(/^\d+$/);
    const media = phpJson<{ bundle: string; uri: string; name: string }>(
      `$m = \\Drupal\\media\\Entity\\Media::load(${Number(mid)});`
      + ` echo json_encode(['bundle' => $m->bundle(), 'uri' => $m->get('field_media_video_file')->entity?->getFileUri(), 'name' => $m->label()]);`,
    );
    expect(media.bundle).toBe('video');
    expect(media.uri).toMatch(new RegExp(`${PREFIX}(_\\d+)?\\.mp4$`));
  });

  await test.step('Rendu Drupal : URL du fichier et nom du média', async () => {
    await page.goto(`/en/node/${nid}`);
    await expect(page.locator('[data-e2e="title"]')).toHaveText(videoTitle);
    const tag = page.locator('video[data-e2e="video"]');
    await expect(tag).toHaveAttribute('src', new RegExp(`${PREFIX}(_\\d+)?\\.mp4$`));
    const src = await tag.getAttribute('src');
    const res = await page.request.get(src!);
    expect(res.status(), 'fichier vidéo servi').toBe(200);
    expect(res.headers()['content-type']).toContain('video/mp4');
    await w.noErrorOnScreen('page rendue');
    await capture('rendu');
  });

  await test.step('JSON:API lu par le front (anonyme) : URL de la vidéo', async () => {
    const api = await anonymousApi(baseURL);
    const alias = new URL(page.url()).pathname.replace(/^\/en/, '') || `/node/${nid}`;
    const front = await frontDf(api, 'en', alias);
    expect(front.widgetId).toBe(widgetId);
    expect(front.data.template).toBe(widgetId);
    const v = front.data.components[0].video;
    const first = Array.isArray(v) ? v[0] : v;
    expect(first?._default, 'URL de la vidéo dans la réponse').toMatch(new RegExp(`${PREFIX}(_\\d+)?\\.mp4$`));
    const file = await api.get(first._default);
    expect(file.status(), 'vidéo servie en anonyme').toBe(200);
    await api.dispose();
  });

  await test.step('Réédition : vidéo reprise, titre modifié', async () => {
    await reopenTemplate(page, `/en/node/${nid}/edit`);
    const df = topDialog(page);
    await expect(df.locator('[name="components[0][title]"]')).toHaveValue(videoTitle);
    await expect(df.locator('.media-library-item, .js-media-library-item').first()).toBeVisible();
    await df.locator('[name="components[0][title]"]').fill(videoTitle2);
    await saveTemplate(page, widgetId);
    await savePage(page, title, 'updated');
    const stored = storedDf(nid);
    expect(stored.data[0].title).toBe(videoTitle2);
    const selection = Object.values(stored.data[0].video ?? {})[0] as any;
    expect(String(selection?.selection?.[0]?.target_id)).toBe(mid);
  });
});
