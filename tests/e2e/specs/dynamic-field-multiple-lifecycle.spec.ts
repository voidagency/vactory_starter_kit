import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { test, expect, type Page, type Locator, type TestInfo } from '@playwright/test';

/**
 * Parcours contributeur : vie complète d'un template multiple du champ
 * dynamique, de la popin à la page rendue (Redmine #73020).
 *
 * Template utilisé : « DWidget Links » (vactory_dynamic_field_default, widget
 * 16) : multiple, une image (médiathèque), un texte alternatif, une description
 * et un lien par élément ; son gabarit rend chaque élément (`.widget-links_item`).
 * « Cards » (widget 61) n'est pas pris : son template.html.twig est vide, la page
 * rendue n'affiche rien à vérifier.
 *
 * 1. Back-office Drupal (formulaire de nœud, popin) : trois éléments remplis
 *    (image envoyée, texte, lien), ordre changé par les poids, un élément
 *    retiré, page enregistrée ; en base, deux éléments dans l'ordre ; réédition :
 *    ordre gardé, un élément modifié, enregistré ; page rendue : éléments dans
 *    l'ordre, image et lien.
 * 2. Éditeur de page de vactory_dashboard (si le module est actif) : même
 *    template, trois éléments, un retiré, ordre changé par glisser-déposer, page
 *    enregistrée ; en base et dans la page rendue, deux éléments dans l'ordre ;
 *    réédition : ordre gardé, un élément modifié, enregistré.
 *
 * Données : pages, paragraphes, médias et fichiers créés par le parcours,
 * supprimés à la fin (noms uniques « e2e-multiple-<run> »).
 */

const WIDGET_ID = 'vactory_default:16';
const TEMPLATE_NAME = /DWidget Links$/;
const RUN = `${Date.now()}`;
const FILE_PREFIX = `e2e-multiple-${RUN}`;

// ---------------------------------------------------------------------------
// Drush (run.sh donne E2E_DRUSH) : vérifications en base et nettoyage.
// ---------------------------------------------------------------------------
function drush(args: string[]): string {
  const [bin, ...pre] = (process.env.E2E_DRUSH as string).split(' ').filter(Boolean);
  return execFileSync(bin, [...pre, ...args], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }).trim();
}

/**
 * Éléments du Dynamic Field du premier paragraphe du nœud, triés par `_weight`
 * comme les lisent le formateur et la popin (l'ordre des clés stockées reste
 * celui de la saisie).
 */
function storedItems(nid: string): { weight: number; description: string; image_alt: string; link: { title: string; url: string }; media: string }[] {
  const php = `$n = \\Drupal::entityTypeManager()->getStorage('node')->loadUnchanged(${nid});`
    + ` $p = $n->get('field_vactory_paragraphs')->referencedEntities()[0];`
    + ` $f = $p->get('field_vactory_component');`
    + ` $d = json_decode($f->widget_data, TRUE); $out = [];`
    + ` foreach ($d as $k => $item) { if (!is_numeric($k)) { continue; }`
    + ` $mid = ''; array_walk_recursive($item, function ($v, $key) use (&$mid) { if ($key === 'target_id' && !$mid) { $mid = (string) $v; } });`
    + ` $m = $mid ? \\Drupal\\media\\Entity\\Media::load($mid) : NULL;`
    + ` $out[] = ['weight' => (int) ($item['_weight'] ?? 0), 'description' => $item['description'] ?? '', 'image_alt' => $item['image_alt'] ?? '', 'link' => $item['link'] ?? [], 'media' => $m ? $m->label() : ''];`
    + ` } echo json_encode(['widget' => $f->widget_id, 'items' => $out]);`;
  const res = JSON.parse(drush(['php:eval', php]));
  expect(res.widget, 'widget_id stocké').toBe(WIDGET_ID);
  return [...res.items].sort((a: any, b: any) => a.weight - b.weight);
}

/** Supprime les nœuds, paragraphes, médias et fichiers créés par le parcours. */
function cleanup(nids: string[]) {
  const ids = nids.filter((n) => /^\d+$/.test(n)).join(',');
  drush(['php:eval',
    `foreach ([${ids}] as $nid) { if ($n = \\Drupal\\node\\Entity\\Node::load($nid)) { foreach ($n->get('field_vactory_paragraphs')->referencedEntities() as $p) { $p->delete(); } $n->delete(); } }`
    + ` $s = \\Drupal::entityTypeManager()->getStorage('media');`
    + ` foreach ($s->loadMultiple($s->getQuery()->accessCheck(FALSE)->condition('name', '${FILE_PREFIX}', 'STARTS_WITH')->execute()) as $m) { $file = $m->hasField('field_media_image') ? $m->get('field_media_image')->entity : NULL; $m->delete(); $file?->delete(); }`
    + ` $fs = \\Drupal::entityTypeManager()->getStorage('file');`
    + ` foreach ($fs->getQuery()->accessCheck(FALSE)->condition('filename', '${FILE_PREFIX}%', 'LIKE')->execute() as $fid) { $fs->load($fid)?->delete(); }`,
  ]);
}

/** Image de test sous un nom unique (nom du média, nettoyage). */
function uniqueImage(testInfo: TestInfo, suffix: string): string {
  const file = testInfo.outputPath(`${FILE_PREFIX}-${suffix}.png`);
  fs.mkdirSync(path.dirname(file), { recursive: true });
  fs.copyFileSync(path.join(__dirname, '..', 'fixtures', 'e2e-image.png'), file);
  return file;
}

// ---------------------------------------------------------------------------
// Popin Dynamic Field (mêmes aides que dynamic-field-add-one-more.spec.ts).
// ---------------------------------------------------------------------------
function topDialog(page: Page): Locator {
  return page.locator('.ui-dialog:visible').last();
}

function dialogButton(dialog: Locator, name: string | RegExp): Locator {
  return dialog.locator('.ui-dialog-buttonpane').getByRole('button', { name });
}

async function waitAjax(page: Page) {
  await page.waitForLoadState('networkidle');
  await page.locator('.ajax-progress, .ajax-progress-throbber, .ajax-progress-fullscreen').first()
    .waitFor({ state: 'detached', timeout: 30_000 }).catch(() => {});
}

function componentRows(dialog: Locator): Locator {
  return dialog.locator('input[name^="components["][name$="][_weight]"]');
}

function description(dialog: Locator, i: number): Locator {
  return dialog.locator(`textarea[name="components[${i}][description]"]`);
}

/** Média choisi pour l'élément i (identifiant du média, champ caché du widget). */
function selectedMedia(dialog: Locator, i: number): Locator {
  return dialog.locator(`input[name^="components[${i}][image]"][name$="[target_id]"]`).first();
}

/** Image de l'élément i par la médiathèque : envoi d'un fichier, texte alternatif, insertion. */
async function uploadImage(page: Page, i: number, file: string, alt: string) {
  const df = topDialog(page);
  await df.locator(`input[name$="media-library-open-button-components-${i}-image"]`).click();
  await waitAjax(page);
  const ml = topDialog(page);
  await expect(ml).toContainText('Add or select media');
  const [chooser] = await Promise.all([
    page.waitForEvent('filechooser'),
    ml.getByText('Select files', { exact: true }).click(),
  ]);
  await chooser.setFiles(file);
  await waitAjax(page);
  const altInput = ml.locator('input[name="media[0][fields][field_media_image][0][alt]"]');
  await expect(altInput).toBeVisible();
  await altInput.fill(alt);
  await dialogButton(ml, /^Save( and insert)?$/).click();
  await waitAjax(page);
  const insert = dialogButton(topDialog(page), 'Insert selected');
  if (await insert.isVisible().catch(() => false)) {
    await insert.click();
    await waitAjax(page);
  }
  await expect(page.locator('.ui-dialog:visible')).toHaveCount(1);
  await expect(
    selectedMedia(topDialog(page), i),
    `image de l'élément ${i + 1} insérée`,
  ).toHaveValue(/^\d+$/);
}

async function savePage(page: Page, title: string, verb: 'created' | 'updated') {
  if (verb === 'created') {
    const state = page.locator('select[name="moderation_state[0][state]"]');
    const status = page.locator('input[name="status[value]"]');
    if (await state.count()) await state.selectOption({ label: 'Published' });
    else await status.check();
  }
  await page.locator('#edit-submit, #edit-gin-sticky-actions input[value="Save"]').first().click();
  await expect(page.locator('[role="contentinfo"], .messages--status, [data-drupal-messages]').first())
    .toContainText(`Page ${title} has been ${verb}.`);
}

/** Page rendue : les éléments du widget, dans l'ordre attendu, avec image et lien. */
async function expectRendered(page: Page, nid: string, items: { text: string; alt?: string; href: string }[], absent: string[]) {
  const res = await page.goto(`/en/node/${nid}`);
  expect(res?.status()).toBe(200);
  const rendered = page.locator('.widget-links .widget-links_item');
  await expect(rendered).toHaveCount(items.length);
  for (const [i, item] of items.entries()) {
    const el = rendered.nth(i);
    await expect(el.locator('.description-link'), `élément rendu ${i + 1}`).toHaveText(item.text);
    // Chemin saisi, rendu en adresse absolue du site.
    await expect(el.locator('a')).toHaveAttribute('href', new RegExp(`^(https?://[^/]+)?${item.href}$`));
    const img = el.locator('img');
    if (item.alt) await expect(img).toHaveAttribute('alt', item.alt);
    expect(`${await img.getAttribute('data-src')} ${await img.getAttribute('src')}`, `image de l'élément rendu ${i + 1}`).toContain(FILE_PREFIX);
  }
  const body = await page.locator('main, body').first().innerText();
  for (const a of absent) expect(body, `« ${a} » absent de la page`).not.toContain(a);
  await rendered.first().scrollIntoViewIfNeeded();
}

// ---------------------------------------------------------------------------

const storageState = process.env.E2E_STORAGE_STATE ? JSON.parse(process.env.E2E_STORAGE_STATE) : undefined;
test.use({ storageState });

const createdNids: string[] = [];
let jsErrors: string[] = [];

// Erreurs connues de vactory_dashboard : expressions Alpine.js évaluées au
// chargement de l'éditeur de page (gabarits du module, sans lien avec le champ
// dynamique). Tolérées seulement sur /admin/dashboard/, notées dans le rapport.
// Erreurs connues de l'éditeur du dashboard : Redmine #73137 (retirer cette liste avec le correctif).
const KNOWN_DASHBOARD_ERRORS = [
  /^Unexpected token '\}'$/,
  /^(field|item|fieldName|template|index|widget) is not defined$/,
  /^Cannot read properties of null \(reading 'fields'\)$/,
];

test.beforeAll(() => {
  test.skip(!process.env.E2E_DRUSH, 'E2E_DRUSH absent (lancer par run.sh) : vérifications en base impossibles');
});

test.beforeEach(() => {
  jsErrors = [];
});

test.afterEach(async ({}, testInfo) => {
  const known = jsErrors.filter((e) => {
    const [p, ...m] = e.split(' : ');
    return p.includes('/admin/dashboard/') && KNOWN_DASHBOARD_ERRORS.some((r) => r.test(m.join(' : ')));
  });
  const unknown = jsErrors.filter((e) => !known.includes(e));
  for (const e of new Set(known)) {
    testInfo.annotations.push({ type: 'erreur JS connue (vactory_dashboard)', description: e });
    console.warn(`[erreur JS connue vactory_dashboard] ${e}`);
  }
  for (const e of unknown) console.error(`[erreur JS] ${e}`);
  expect(unknown, 'erreurs JavaScript non attrapées pendant le parcours').toEqual([]);
});

test.afterAll(() => {
  if (process.env.E2E_DRUSH) cleanup(createdNids);
});

function captureFor(page: Page, testInfo: TestInfo) {
  let shot = 0;
  return async (name: string) => {
    shot += 1;
    const file = testInfo.outputPath(`${String(shot).padStart(2, '0')}-${name}.png`);
    await page.screenshot({ path: file });
    await testInfo.attach(`${String(shot).padStart(2, '0')}-${name}`, { path: file, contentType: 'image/png' });
  };
}

test('back-office : template multiple, enregistrement, réédition et rendu dans l\'ordre', async ({ page }, testInfo) => {
  page.on('pageerror', (e) => jsErrors.push(`${new URL(page.url()).pathname} : ${e.message}`));
  const capture = captureFor(page, testInfo);
  const title = `E2E page DF multiple ${RUN}`;
  const el = ['A', 'B', 'C'].map((k) => ({
    text: `E2E élément ${k} ${RUN}`,
    alt: `E2E image ${k} ${RUN}`,
    linkTitle: `E2E lien ${k} ${RUN}`,
    url: `/e2e-multiple-${k.toLowerCase()}-${RUN}`,
  }));
  const textB2 = `E2E élément B modifié ${RUN}`;
  let nid = '';

  await test.step('Nouvelle page, paragraphe Template', async () => {
    await page.goto('/en/node/add/vactory_page');
    await expect(page.getByRole('heading', { name: /Create Page/ })).toBeVisible();
    await page.locator('[name="title[0][value]"]').fill(title);
    await page.getByLabel('Page description', { exact: true }).fill(`E2E description ${RUN}`);
    const paraTitleInput = page.locator('[name="field_vactory_paragraphs[0][subform][field_vactory_title][0][value]"]');
    if (!(await paraTitleInput.count())) {
      await page.locator('[name="field_vactory_paragraphs_vactory_component_add_more"]').click();
      await waitAjax(page);
    }
    await paraTitleInput.fill(`E2E paragraphe ${RUN}`);
  });

  await test.step('Popin : templates de plusieurs plateformes, avec leur aperçu ; choix de « DWidget Links »', async () => {
    await page.getByRole('link', { name: 'Choose template' }).click();
    const dialog = topDialog(page);
    await expect(dialog).toBeVisible();
    // Plusieurs plateformes (préfixe de l'identifiant du template : vactory_default,
    // vactory_banner…) et un aperçu par template.
    const ids = await dialog.locator('.form-item--template input[type="radio"]').evaluateAll((els: any[]) => els.map((e) => e.value));
    const platforms = new Set(ids.map((v: string) => v.split(':')[0]));
    expect(platforms.size, `plateformes listées (${[...platforms].join(', ')})`).toBeGreaterThan(1);
    expect(ids).toContain(WIDGET_ID);
    const tpl = dialog.locator('.form-item--template:visible')
      .filter({ has: page.locator(`input[type="radio"][value="${WIDGET_ID}"]`) });
    if (!(await tpl.count())) {
      // Onglet du template (« Content ») : nom exact, « Imported content » existe aussi.
      await dialog.locator('.horizontal-tabs-list a', { hasText: /^\s*Content(\s|$)/ }).click();
    }
    await expect(tpl.locator('.template-name')).toHaveText(TEMPLATE_NAME);
    // Aperçus de l'onglet ouvert : chacun chargé.
    const thumbs = dialog.locator('.form-item--template:visible img');
    expect(await thumbs.count(), 'aperçus de l\'onglet ouvert').toBeGreaterThan(0);
    const broken = await thumbs.evaluateAll(async (imgs: any[]) => {
      await Promise.all(imgs.map((i) => (i.complete ? null : new Promise((r) => { i.onload = r; i.onerror = r; }))));
      return imgs.filter((i) => !i.naturalWidth).map((i) => i.getAttribute('src'));
    });
    expect(broken, 'aperçus non chargés').toEqual([]);
    await capture('popin-choix-template');
    await tpl.locator('label').click();
    await dialogButton(dialog, 'Next').click();
    await waitAjax(page);
    await expect(description(topDialog(page), 0)).toBeVisible();
  });

  await test.step('Trois éléments : image envoyée, texte alternatif, description, lien', async () => {
    for (const [i, e] of el.entries()) {
      if (i > 0) {
        await topDialog(page).getByRole('button', { name: 'Add one more' }).click();
        await waitAjax(page);
        await expect(componentRows(topDialog(page))).toHaveCount(i + 1);
      }
      await uploadImage(page, i, uniqueImage(testInfo, e.text.split(' ')[2]), e.alt);
      const df = topDialog(page);
      await df.locator(`input[name="components[${i}][image_alt]"]`).fill(e.alt);
      await description(df, i).fill(e.text);
      await df.locator(`input[name="components[${i}][link][title]"]`).fill(e.linkTitle);
      const url = df.locator(`input[name="components[${i}][link][url]"]`);
      await url.fill(e.url);
      // Fermer la liste de linkit sans Échap (Échap ferme la popin).
      await description(df, i).click();
      await expect(page.locator('ul.ui-autocomplete:visible')).toHaveCount(0);
    }
    const df = topDialog(page);
    // Les saisies des éléments précédents survivent aux rechargements AJAX.
    for (const [i, e] of el.entries()) await expect(description(df, i)).toHaveValue(e.text);
    await capture('trois-elements');
  });

  await test.step('Ordre changé par les poids (C puis B), puis A retiré', async () => {
    let df = topDialog(page);
    // Poids saisis avant « Remove » : A=1, B=3, C=2. Le retrait garde l'ordre
    // choisi (C puis B) et renumérote les poids (C=1, B=2).
    await df.locator('[name="components[0][_weight]"]').fill('1');
    await df.locator('[name="components[1][_weight]"]').fill('3');
    await df.locator('[name="components[2][_weight]"]').fill('2');
    await df.locator('[name="remove_component_0"]').click();
    await waitAjax(page);
    df = topDialog(page);
    await expect(componentRows(df)).toHaveCount(2);
    await expect(description(df, 0)).toHaveValue(el[1].text);
    await expect(description(df, 1)).toHaveValue(el[2].text);
    // Image, lien et texte alternatif de chaque élément gardés après « Remove ».
    await expect(df.locator('input[name="components[1][link][url]"]')).toHaveValue(el[2].url);
    await expect(df.locator('input[name="components[1][image_alt]"]')).toHaveValue(el[2].alt);
    await expect(selectedMedia(df, 1)).toHaveValue(/^\d+$/);
    // Ordre choisi gardé : C (élément 2 de la popin) avant B.
    await expect(df.locator('[name="components[0][_weight]"]')).toHaveValue('2');
    await expect(df.locator('[name="components[1][_weight]"]')).toHaveValue('1');
    await capture('apres-retrait-et-poids');
    await dialogButton(df, 'Save template').click();
    await waitAjax(page);
    await expect(page.locator('.ui-dialog:visible')).toHaveCount(0);
  });

  await test.step('Page enregistrée ; en base : deux éléments, C puis B, avec image et lien', async () => {
    await savePage(page, title, 'created');
    nid = drush(['sql:query', `SELECT nid FROM node_field_data WHERE title = '${title}' AND type='vactory_page'`]);
    expect(nid).toMatch(/^\d+$/);
    createdNids.push(nid);
    const items = storedItems(nid);
    expect(items.map((i) => i.description)).toEqual([el[2].text, el[1].text]);
    expect(items.map((i) => i.image_alt)).toEqual([el[2].alt, el[1].alt]);
    expect(items.map((i) => i.link.url)).toEqual([el[2].url, el[1].url]);
    expect(items.map((i) => i.link.title)).toEqual([el[2].linkTitle, el[1].linkTitle]);
    for (const i of items) expect(i.media, 'média de l\'élément').toContain(FILE_PREFIX);
  });

  await test.step('Page rendue : C puis B, image et lien ; A absent', async () => {
    await expectRendered(page, nid, [
      { text: el[2].text, alt: el[2].alt, href: el[2].url },
      { text: el[1].text, alt: el[1].alt, href: el[1].url },
    ], [el[0].text]);
    await capture('page-rendue-creation');
  });

  await test.step('Réédition : ordre gardé dans la popin, B modifié, enregistré', async () => {
    await page.goto(`/en/node/${nid}/edit`);
    const editPara = page.locator('[name="field_vactory_paragraphs_0_edit"]');
    if (await editPara.count()) {
      await editPara.click();
      await waitAjax(page);
    }
    await page.getByRole('link', { name: 'Edit template' }).click();
    await waitAjax(page);
    const df = topDialog(page);
    await expect(componentRows(df)).toHaveCount(2);
    await expect(description(df, 0)).toHaveValue(el[2].text);
    await expect(description(df, 1)).toHaveValue(el[1].text);
    await expect(df.locator('input[name="components[0][link][url]"]')).toHaveValue(el[2].url);
    await expect(selectedMedia(df, 1)).toHaveValue(/^\d+$/);
    await description(df, 1).fill(textB2);
    await capture('reedition');
    await dialogButton(df, 'Save template').click();
    await waitAjax(page);
    await expect(page.locator('.ui-dialog:visible')).toHaveCount(0);
    await savePage(page, title, 'updated');
    expect(storedItems(nid).map((i) => i.description)).toEqual([el[2].text, textB2]);
  });

  await test.step('Page rendue après modification : C puis B modifié', async () => {
    await expectRendered(page, nid, [
      { text: el[2].text, alt: el[2].alt, href: el[2].url },
      { text: textB2, alt: el[1].alt, href: el[1].url },
    ], [el[0].text, el[1].text]);
    await capture('page-rendue-modification');
  });
});

// ---------------------------------------------------------------------------
// Éditeur de page de vactory_dashboard (Alpine.js, /admin/dashboard/vactory_page).
// ---------------------------------------------------------------------------

/** Éléments du template ouverts dans le formulaire de bloc du dashboard (vue dépliée). */
function dashItems(page: Page): Locator {
  return page.locator('div[data-item-index]:visible');
}

/** Image d'un élément par la médiathèque du dashboard : envoi, puis choix du média envoyé. */
async function dashImage(page: Page, item: Locator, file: string) {
  await item.locator('button', { hasText: 'Choisir une image' }).click();
  const drawer = page.locator('div[x-show="showMediaLibrary"]:visible');
  await expect(drawer).toContainText('Médiathèque');
  await drawer.locator('#media-file-input').setInputFiles(file);
  const media = drawer.locator('button', { hasText: path.basename(file) }).first();
  await expect(media, `média ${path.basename(file)} envoyé et listé`).toBeVisible({ timeout: 30_000 });
  await media.click();
  await expect(drawer).toBeHidden();
}

test('dashboard : template multiple, enregistrement, réédition et rendu dans l\'ordre', async ({ page }, testInfo) => {
  test.skip(
    !drush(['pm:list', '--status=enabled', '--format=list']).split('\n').includes('vactory_dashboard'),
    'vactory_dashboard inactif sur le site',
  );
  page.on('pageerror', (e) => jsErrors.push(`${new URL(page.url()).pathname} : ${e.message}`));
  const capture = captureFor(page, testInfo);
  const title = `E2E dashboard DF multiple ${RUN}`;
  const el = ['A', 'B', 'C'].map((k) => ({
    text: `E2E dashboard ${k} ${RUN}`,
    alt: `E2E image dashboard ${k} ${RUN}`,
    linkTitle: `E2E lien dashboard ${k} ${RUN}`,
    url: `/e2e-multiple-dashboard-${k.toLowerCase()}-${RUN}`,
  }));
  const textA2 = `E2E dashboard A modifié ${RUN}`;
  let nid = '';

  await test.step('Nouvelle page du dashboard : « Add block », « Add Template », recherche, « DWidget Links »', async () => {
    await page.goto('/en/admin/dashboard/vactory_page/add');
    await page.getByRole('button', { name: 'Add block' }).click();
    await page.getByRole('button', { name: /Add Template/ }).click();
    const search = page.getByPlaceholder('Rechercher une template...');
    await expect(search).toBeVisible();
    // Templates de plusieurs plateformes, avec leur aperçu chargé.
    const thumbs = page.locator('button:visible img');
    await expect.poll(() => thumbs.count(), { message: 'aperçus des templates' }).toBeGreaterThan(10);
    const broken = await thumbs.evaluateAll(async (imgs: any[]) => {
      await Promise.all(imgs.map((i) => (i.complete ? null : new Promise((r) => { i.onload = r; i.onerror = r; }))));
      // Template sans capture (screenshot à FALSE dans la liste) : img sans src, rien à charger.
      return imgs.filter((i) => i.getAttribute('src') && !i.naturalWidth).map((i) => i.getAttribute('src'));
    });
    expect(broken, 'aperçus non chargés').toEqual([]);
    await capture('dashboard-templates');
    await search.fill('DWidget Links');
    await page.locator('button:visible', { hasText: /DWidget Links/ }).first().click();
    await expect(dashItems(page)).toHaveCount(1);
  });

  await test.step('Trois éléments : image, texte alternatif, description, lien', async () => {
    for (const [i, e] of el.entries()) {
      if (i > 0) {
        await page.getByRole('button', { name: 'Add Item' }).click();
        await expect(dashItems(page)).toHaveCount(i + 1);
      }
      const item = dashItems(page).nth(i);
      await dashImage(page, item, uniqueImage(testInfo, `d${e.text.split(' ')[2]}`));
      await item.locator('input[x-model="item[fieldName]"]').first().fill(e.alt);
      await item.locator('textarea[x-model="item[fieldName]"]').fill(e.text);
      await item.locator('input[x-model="item[fieldName].title"]').fill(e.linkTitle);
      await item.locator('input[x-model="item[fieldName].url"]').fill(e.url);
    }
    await capture('dashboard-trois-elements');
  });

  await test.step('B retiré, puis C glissé avant A : C puis A', async () => {
    // Boutons de l'élément (coin haut) : glisser, puis retirer.
    await dashItems(page).nth(1).locator(':scope > .absolute button').nth(1).click();
    await expect(dashItems(page)).toHaveCount(2);
    await expect(dashItems(page).nth(1).locator('textarea')).toHaveValue(el[2].text);
    // Glisser-déposer HTML5 (dragstart sur l'élément, drop sur la cible) : les
    // gestionnaires Alpine de l'éditeur, sans dépendre des mouvements de souris.
    const dt = await page.evaluateHandle(() => new DataTransfer());
    await dashItems(page).nth(1).dispatchEvent('dragstart', { dataTransfer: dt });
    await dashItems(page).nth(0).dispatchEvent('dragover', { dataTransfer: dt });
    await dashItems(page).nth(0).dispatchEvent('drop', { dataTransfer: dt });
    await dashItems(page).nth(1).dispatchEvent('dragend', { dataTransfer: dt });
    await expect(dashItems(page).nth(0).locator('textarea')).toHaveValue(el[2].text);
    await expect(dashItems(page).nth(1).locator('textarea')).toHaveValue(el[0].text);
    await capture('dashboard-apres-retrait-et-glisser');
    await page.getByRole('button', { name: 'Enregistrer' }).click();
    await expect(dashItems(page)).toHaveCount(0);
  });

  await test.step('Page enregistrée publiée ; en base : C puis A', async () => {
    await page.getByRole('button', { name: 'Settings', exact: true }).click();
    await page.locator('input[x-model="settings.title"]').fill(title);
    await page.locator('#moderation-state').selectOption({ label: 'Published' });
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await page.waitForURL(/\/admin\/dashboard\/vactory_page\/edit\/\d+/);
    nid = page.url().match(/\/edit\/(\d+)/)![1];
    createdNids.push(nid);
    const items = storedItems(nid);
    expect(items.map((i) => i.description)).toEqual([el[2].text, el[0].text]);
    expect(items.map((i) => i.link.url)).toEqual([el[2].url, el[0].url]);
    for (const i of items) expect(i.media, 'média de l\'élément').toContain(FILE_PREFIX);
  });

  await test.step('Page rendue : C puis A ; B absent', async () => {
    await expectRendered(page, nid, [
      { text: el[2].text, alt: el[2].alt, href: el[2].url },
      { text: el[0].text, alt: el[0].alt, href: el[0].url },
    ], [el[1].text]);
    await capture('dashboard-page-rendue');
  });

  await test.step('Réédition dans le dashboard : ordre gardé, A modifié, enregistré', async () => {
    await page.goto(`/en/admin/dashboard/vactory_page/edit/${nid}`);
    // Bouton « modifier » du bloc (attribut Alpine @click, pas de libellé).
    await page.evaluate(() => {
      const b = Array.from(document.querySelectorAll('button')).find((e) => e.getAttribute('@click') === 'modifyBlock(index)');
      (b as HTMLElement).click();
    });
    await expect(dashItems(page)).toHaveCount(2);
    await expect(dashItems(page).nth(0).locator('textarea')).toHaveValue(el[2].text);
    await expect(dashItems(page).nth(1).locator('textarea')).toHaveValue(el[0].text);
    await dashItems(page).nth(1).locator('textarea').fill(textA2);
    await capture('dashboard-reedition');
    // En édition, « Enregistrer » du bloc enregistre aussi la page, puis la recharge.
    const reloaded = page.waitForEvent('framenavigated', { predicate: (f) => f === page.mainFrame(), timeout: 30_000 });
    await page.getByRole('button', { name: 'Enregistrer' }).click();
    await reloaded;
    await page.waitForLoadState('load');
    await expect.poll(() => storedItems(nid).map((i) => i.description), { timeout: 20_000 }).toEqual([el[2].text, textA2]);
  });

  await test.step('Page rendue après modification : C puis A modifié', async () => {
    await expectRendered(page, nid, [
      { text: el[2].text, alt: el[2].alt, href: el[2].url },
      { text: textA2, alt: el[0].alt, href: el[0].url },
    ], [el[1].text, el[0].text]);
    await capture('dashboard-page-rendue-modification');
  });
});
