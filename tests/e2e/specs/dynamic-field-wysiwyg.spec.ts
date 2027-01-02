import { execFileSync } from 'node:child_process';
import { test, expect, request, type Page, type Locator, type APIRequestContext } from '@playwright/test';
import { jsonapiUrl } from '../lib/router-client';

/**
 * Parcours contributeur : champs WYSIWYG (CKEditor 5, `text_format`) dans la
 * popin Dynamic Field (Redmine #72975, retrait du code CKEditor 4).
 *
 * 1. « D28 - Content with CTA » (vactory_default:28, un champ texte formaté) :
 *    gras, liste et lien saisis dans CKEditor 5, page enregistrée, HTML retrouvé
 *    en base, dans la page rendue, dans le JSON:API lu par le front et dans la
 *    popin rouverte.
 * 2. « D29 - Content Paragraphs 2 Cols » (vactory_default:29, multiple, un
 *    champ texte formaté par élément) : « Add one more », saisie dans chaque
 *    éditeur (y compris le premier, après les rechargements AJAX), « Remove »
 *    d'un élément, ordre changé par les poids, enregistrement, ordre et
 *    contenus retrouvés à la réouverture et dans la page rendue.
 * 3. « D17 - Contenu libre » (vactory_default:17, non multiple, un seul champ
 *    texte formaté) : gras saisi dans CKEditor 5, page enregistrée, texte
 *    affiché dans la page rendue (Redmine #73014 : le gabarit sortait vide).
 *
 * Données : trois pages publiées « E2E page DF wysiwyg … », laissées sur
 * l'instance comme les autres parcours.
 */

// Nom exact de l'onglet : « Imported content » (vactory_page_import) contient aussi « Content ».
const TEMPLATE_TAB = /^\s*Content(\s|$)/;
const SINGLE_ID = 'vactory_default:28';
const MULTIPLE_ID = 'vactory_default:29';
const FREE_CONTENT_ID = 'vactory_default:17';

type JsError = { path: string; message: string };

function drush(args: string[]): string | null {
  const cmd = process.env.E2E_DRUSH;
  if (!cmd) return null;
  const [bin, ...pre] = cmd.split(' ').filter(Boolean);
  return execFileSync(bin, [...pre, ...args], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }).trim();
}

/** La dernière popin jQuery UI ouverte. */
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

/**
 * Clic sur un bouton AJAX de la popin, puis attente de sa réponse (Redmine
 * #73080). Le bouton est recréé à chaque rechargement du formulaire : cliqué
 * avant que Drupal.ajax ne l'ait repris (attribut data-once « drupal-ajax »),
 * le clic ne lance aucune requête et l'élément n'est pas ajouté.
 */
async function clickAjax(page: Page, button: Locator) {
  await expect(button).toHaveAttribute('data-once', /drupal-ajax/);
  await Promise.all([
    page.waitForResponse((r) => r.request().method() === 'POST' && r.url().includes('_wrapper_format=drupal_ajax')),
    button.click(),
  ]);
  await waitAjax(page);
}

/** Éditeur CKEditor 5 qui remplace le textarea `name`. */
function editorOf(dialog: Locator, name: string): Locator {
  return dialog.locator(`textarea[name="${name}"] + .ck-editor .ck-editor__editable`);
}

/** Bouton de la barre d'outils de l'éditeur. */
function toolbarButton(editable: Locator, name: string): Locator {
  return editable.locator('xpath=ancestor::div[contains(concat(" ", @class, " "), " ck-editor ")][1]')
    .locator('.ck-toolbar button')
    .filter({ has: editable.page().locator('.ck-button__label', { hasText: new RegExp(`^${name}$`) }) })
    .first();
}

/** Saisie en gras par le bouton « Bold » de la barre d'outils. */
async function typeBold(page: Page, editable: Locator, text: string) {
  await toolbarButton(editable, 'Bold').click();
  await page.keyboard.type(text);
  await toolbarButton(editable, 'Bold').click();
}

/** HTML de l'éditeur, lu par l'API de CKEditor 5 (pas le DOM éditable). */
async function editorData(editable: Locator): Promise<string> {
  return editable.evaluate((el: any) => el.ckeditorInstance.getData());
}

/** Ouvre les groupes repliables autour d'un élément. */
async function openDetails(el: Locator) {
  await el.evaluate((node) => {
    for (let d = node.closest('details'); d; d = d.parentElement?.closest('details') ?? null) {
      (d as HTMLDetailsElement).open = true;
    }
  });
}

async function newPageWithTemplate(page: Page, title: string, widgetId: string) {
  await page.goto('/en/node/add/vactory_page');
  await expect(page.getByRole('heading', { name: /Create Page/ })).toBeVisible();
  await page.locator('[name="title[0][value]"]').fill(title);
  await page.getByLabel('Page description', { exact: true }).fill(`${title} (description)`);
  const paraTitle = page.locator('[name="field_vactory_paragraphs[0][subform][field_vactory_title][0][value]"]');
  if (!(await paraTitle.count())) {
    await page.locator('[name="field_vactory_paragraphs_vactory_component_add_more"]').click();
    await waitAjax(page);
  }
  await paraTitle.fill(`${title} (paragraphe)`);
  await page.getByRole('link', { name: 'Choose template' }).click();
  const dialog = topDialog(page);
  await expect(dialog).toBeVisible();
  await dialog.locator('.horizontal-tabs-list a', { hasText: TEMPLATE_TAB }).click();
  await dialog.locator('.form-item--template:visible')
    .filter({ has: page.locator(`input[type="radio"][value="${widgetId}"]`) })
    .locator('label').click();
  await dialogButton(dialog, 'Next').click();
  await waitAjax(page);
}

async function saveTemplate(page: Page) {
  await dialogButton(topDialog(page), 'Save template').click();
  await waitAjax(page);
  await expect(page.locator('.ui-dialog:visible')).toHaveCount(0);
}

/** Enregistre la page publiée ; renvoie son nid. */
async function savePage(page: Page, title: string, verb: 'created' | 'updated'): Promise<string> {
  if (verb === 'created') {
    const state = page.locator('select[name="moderation_state[0][state]"]');
    const status = page.locator('input[name="status[value]"]');
    if (await state.count()) await state.selectOption({ label: 'Published' });
    else await status.check();
  }
  await page.locator('#edit-submit, #edit-gin-sticky-actions input[value="Save"]').first().click();
  await expect(page.locator('[role="contentinfo"], .messages--status, [data-drupal-messages]').first())
    .toContainText(`Page ${title} has been ${verb}.`);
  const nid = drush(['sql:query', `SELECT nid FROM node_field_data WHERE title = '${title}' AND type='vactory_page'`]);
  if (nid) return nid;
  const edit = await page.locator('a[href*="/node/"][href$="/edit"]').first().getAttribute('href');
  return edit!.match(/\/node\/(\d+)\/edit/)![1];
}

/** Rouvre la popin du paragraphe 0 depuis l'édition du nœud. */
async function reopenTemplate(page: Page, nid: string) {
  await page.goto(`/en/node/${nid}/edit`);
  const editPara = page.locator('[name="field_vactory_paragraphs_0_edit"]');
  if (await editPara.count()) {
    await editPara.click();
    await waitAjax(page);
  }
  await page.getByRole('link', { name: 'Edit template' }).click();
  await waitAjax(page);
  await expect(topDialog(page)).toBeVisible();
}

/** widget_data du Dynamic Field tel que le front le lit (routeur puis JSON:API). */
async function frontWidgetData(api: APIRequestContext, nid: string) {
  const router = await api.get(`/en/api/router?path=${encodeURIComponent(`/node/${nid}`)}`);
  expect(router.status(), 'routeur /api/router').toBe(200);
  const r = await router.json();
  const params = new URLSearchParams({
    include: 'field_vactory_paragraphs',
    'fields[paragraph--vactory_component]': 'field_vactory_component',
  });
  const res = await api.get(jsonapiUrl(r, '', params));
  expect(res.status(), 'JSON:API du nœud').toBe(200);
  const body = await res.json();
  const para = (body.included || []).find((i: any) => i.type === 'paragraph--vactory_component');
  expect(para, 'paragraphe vactory_component inclus').toBeTruthy();
  return JSON.parse(para.attributes.field_vactory_component.widget_data);
}

const storageState = process.env.E2E_STORAGE_STATE ? JSON.parse(process.env.E2E_STORAGE_STATE) : undefined;
test.use({ storageState });

let jsErrors: JsError[] = [];
test.beforeEach(async ({ page }) => {
  jsErrors = [];
  page.on('pageerror', (e) => jsErrors.push({ path: new URL(page.url()).pathname, message: e.message }));
});
test.afterEach(async () => {
  for (const e of jsErrors) console.error(`[erreur JS] ${e.path} : ${e.message}`);
  expect(jsErrors, 'erreurs JavaScript non attrapées pendant le parcours').toEqual([]);
});

async function capture(page: Page, testInfo: any, name: string) {
  const file = testInfo.outputPath(`${name}.png`);
  await page.screenshot({ path: file });
  await testInfo.attach(name, { path: file, contentType: 'image/png' });
}

test('WYSIWYG : gras, liste et lien dans CKEditor 5, conservés en base, au rendu, en JSON:API et à la réouverture', async ({ page, baseURL }, testInfo) => {
  const run = `${Date.now()}`;
  const title = `E2E page DF wysiwyg ${run}`;
  const bold = `Gras ${run}`;
  const linkText = `Lien ${run}`;
  const href = `https://example.com/e2e-${run}`;

  await test.step('Popin « D28 - Content with CTA »', async () => {
    await newPageWithTemplate(page, title, SINGLE_ID);
    await topDialog(page).locator('input[name="components[0][title]"]').fill(`Titre ${run}`);
  });

  const field = 'components[0][description][value]';
  await test.step('CKEditor 5 : gras, liste à puces, lien', async () => {
    const df = topDialog(page);
    const editable = editorOf(df, field);
    await openDetails(editable);
    await expect(editable).toBeVisible();
    await editable.click();
    await typeBold(page, editable, bold);
    await page.keyboard.press('Enter');
    await toolbarButton(editable, 'Bulleted List').click();
    await page.keyboard.type('Item A');
    await page.keyboard.press('Enter');
    await page.keyboard.type('Item B');
    await page.keyboard.press('Enter');
    await page.keyboard.press('Enter');
    await page.keyboard.type(linkText);
    for (let i = 0; i < linkText.length; i++) await page.keyboard.press('Shift+ArrowLeft');
    await toolbarButton(editable, 'Link').click();
    // Formulaire de lien de CKEditor 5 (champ d'adresse de linkit).
    const balloon = page.locator('.ck-balloon-panel_visible');
    const url = balloon.locator('input.form-linkit-autocomplete');
    await expect(url).toBeVisible();
    await url.fill(href);
    await balloon.getByRole('button', { name: 'Insert' }).click();
    const html = await editorData(editable);
    expect(html).toContain(`<strong>${bold}</strong>`);
    expect(html).toMatch(/<ul>\s*<li[^>]*>Item A<\/li>\s*<li[^>]*>Item B<\/li>\s*<\/ul>/);
    expect(html).toContain(`<a href="${href}">${linkText}</a>`);
    await capture(page, testInfo, '01-d28-ckeditor5-saisi');
    await saveTemplate(page);
  });

  let nid = '';
  await test.step('Page enregistrée publiée', async () => {
    nid = await savePage(page, title, 'created');
  });

  await test.step('Base : HTML saisi dans widget_data', async () => {
    const hex = drush(['sql:query', `SELECT HEX(c.field_vactory_component_widget_data) FROM node__field_vactory_paragraphs n JOIN paragraph__field_vactory_component c ON c.entity_id = n.field_vactory_paragraphs_target_id WHERE n.entity_id = ${nid}`]);
    if (hex === null) return;
    const data = JSON.parse(Buffer.from(hex, 'hex').toString('utf8'));
    const value = data['0'].description.value;
    expect(value).toContain(`<strong>${bold}</strong>`);
    expect(value).toContain(`<a href="${href}">${linkText}</a>`);
    expect(value).toMatch(/<li[^>]*>Item B<\/li>/);
  });

  await test.step('Page Drupal rendue', async () => {
    const res = await page.goto(`/en/node/${nid}`);
    expect(res?.status()).toBe(200);
    await expect(page.locator('strong', { hasText: bold })).toBeVisible();
    await expect(page.locator(`a[href="${href}"]`, { hasText: linkText })).toBeVisible();
    await expect(page.locator('ul > li', { hasText: 'Item B' }).first()).toBeVisible();
    await page.locator('strong', { hasText: bold }).scrollIntoViewIfNeeded();
    await capture(page, testInfo, '02-d28-page-rendue');
  });

  await test.step('JSON:API (lecture du front)', async () => {
    const api = await request.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    try {
      const raw = JSON.stringify(await frontWidgetData(api, nid));
      expect(raw).toContain(`<strong>${bold}</strong>`);
      expect(raw).toContain(linkText);
      expect(raw).toContain(href);
      expect(raw).toContain('Item B</li>');
    } finally {
      await api.dispose();
    }
  });

  await test.step('Réouverture : la popin rend le même HTML dans CKEditor 5', async () => {
    await reopenTemplate(page, nid);
    const editable = editorOf(topDialog(page), field);
    await openDetails(editable);
    await expect(editable).toBeVisible();
    const html = await editorData(editable);
    expect(html).toContain(`<strong>${bold}</strong>`);
    expect(html).toContain(`<a href="${href}">${linkText}</a>`);
    expect(html).toMatch(/<li[^>]*>Item B<\/li>/);
    await capture(page, testInfo, '03-d28-reouverture');
  });
});

test('WYSIWYG répété : ajouter, retirer, réordonner des éléments ; chaque CKEditor 5 reste utilisable', async ({ page, baseURL }, testInfo) => {
  const run = `${Date.now()}`;
  const title = `E2E page DF wysiwyg multiple ${run}`;
  const texts = ['Un', 'Deux', 'Trois'].map((t) => `Elément ${t} ${run}`);
  const field = (i: number) => `components[${i}][description][value]`;

  await test.step('Popin « D29 - Content Paragraphs 2 Cols », élément 1', async () => {
    await newPageWithTemplate(page, title, MULTIPLE_ID);
    const df = topDialog(page);
    await df.locator('select[name="components[extra_field][col]"]').selectOption({ index: 1 });
    const ed = editorOf(df, field(0));
    await openDetails(ed);
    await ed.click();
    await page.keyboard.type(texts[0]);
  });

  await test.step('« Add one more » deux fois : un éditeur par élément, tous utilisables', async () => {
    for (const i of [1, 2]) {
      await clickAjax(page, topDialog(page).getByRole('button', { name: 'Add one more' }));
      const df = topDialog(page);
      await expect(df.locator('input[name$="][_weight]"]')).toHaveCount(i + 1);
      const ed = editorOf(df, field(i));
      await openDetails(ed);
      await expect(ed).toBeVisible();
      await ed.click();
      await typeBold(page, ed, texts[i]);
    }
    const df = topDialog(page);
    // Le premier éditeur, recréé par les rechargements AJAX, garde sa saisie et en accepte une nouvelle.
    const first = editorOf(df, field(0));
    await openDetails(first);
    expect(await editorData(first)).toContain(texts[0]);
    await first.click();
    await page.keyboard.press('End');
    await page.keyboard.type(' (suite)');
    expect(await editorData(first)).toContain(`${texts[0]} (suite)`);
    expect(await editorData(editorOf(df, field(2)))).toContain(`<strong>${texts[2]}</strong>`);
    await expect(df.locator('.ck-editor__editable')).toHaveCount(3);
    await capture(page, testInfo, '04-d29-trois-editeurs');
  });

  await test.step('Retirer l\'élément 2, puis mettre l\'élément 3 en tête par les poids', async () => {
    await clickAjax(page, topDialog(page).locator('[name="remove_component_1"]'));
    const df = topDialog(page);
    await expect(df.locator('input[name$="][_weight]"]')).toHaveCount(2);
    const contents = await df.locator('.ck-editor__editable').evaluateAll((els: any[]) => els.map((e) => e.ckeditorInstance.getData()));
    expect(contents.join('\n')).not.toContain(texts[1]);
    expect(contents[0]).toContain(`${texts[0]} (suite)`);
    expect(contents[1]).toContain(`<strong>${texts[2]}</strong>`);
    // Les éditeurs recréés après « Remove » restent utilisables.
    const last = editorOf(df, field(1));
    await openDetails(last);
    await last.click();
    await page.keyboard.press('End');
    await page.keyboard.type(' (après retrait)');
    expect(await editorData(last)).toContain('(après retrait)');
    await df.locator('[name="components[0][_weight]"]').fill('2');
    await df.locator('[name="components[1][_weight]"]').fill('1');
    await capture(page, testInfo, '05-d29-apres-retrait');
    await saveTemplate(page);
  });

  let nid = '';
  await test.step('Page enregistrée publiée ; rendu : élément 3 puis élément 1, sans l\'élément 2', async () => {
    nid = await savePage(page, title, 'created');
    await page.goto(`/en/node/${nid}`);
    const body = await page.locator('main, body').first().innerText();
    expect(body).not.toContain(texts[1]);
    const i3 = body.indexOf(texts[2]);
    const i1 = body.indexOf(`${texts[0]} (suite)`);
    expect(i3, 'élément 3 rendu').toBeGreaterThan(-1);
    expect(i1, 'élément 1 rendu').toBeGreaterThan(-1);
    expect(i3, 'élément 3 avant élément 1').toBeLessThan(i1);
    await expect(page.locator('strong', { hasText: texts[2] })).toBeVisible();
    await page.locator('strong', { hasText: texts[2] }).scrollIntoViewIfNeeded();
    await capture(page, testInfo, '06-d29-page-rendue');
  });

  await test.step('JSON:API : deux éléments, dans l\'ordre', async () => {
    const api = await request.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    try {
      const raw = JSON.stringify(await frontWidgetData(api, nid));
      expect(raw).not.toContain(texts[1]);
      expect(raw.indexOf(texts[2])).toBeGreaterThan(-1);
      expect(raw.indexOf(texts[2])).toBeLessThan(raw.indexOf(texts[0]));
    } finally {
      await api.dispose();
    }
  });

  await test.step('Réouverture : deux éditeurs, ordre et contenus conservés, toujours éditables', async () => {
    await reopenTemplate(page, nid);
    const df = topDialog(page);
    const eds = df.locator('.ck-editor__editable');
    await expect(eds).toHaveCount(2);
    const contents = await eds.evaluateAll((els: any[]) => els.map((e) => e.ckeditorInstance.getData()));
    expect(contents[0]).toContain(`<strong>${texts[2]} (après retrait)</strong>`);
    expect(contents[1]).toContain(`${texts[0]} (suite)`);
    const second = eds.nth(1);
    await openDetails(second);
    await second.click();
    await page.keyboard.press('End');
    await page.keyboard.type(' ok');
    expect(await editorData(second)).toContain(`${texts[0]} (suite) ok`);
    await capture(page, testInfo, '07-d29-reouverture');
  });
});

test('WYSIWYG seul : « D17 - Contenu libre » affiche son texte dans la page rendue', async ({ page }, testInfo) => {
  const run = `${Date.now()}`;
  const title = `E2E page DF contenu libre ${run}`;
  const text = `Contenu libre ${run}`;
  const bold = `Gras libre ${run}`;
  const field = 'components[0][content][value]';

  await test.step('Popin « D17 - Contenu libre » : texte et gras dans CKEditor 5', async () => {
    await newPageWithTemplate(page, title, FREE_CONTENT_ID);
    const editable = editorOf(topDialog(page), field);
    await openDetails(editable);
    await expect(editable).toBeVisible();
    await editable.click();
    await page.keyboard.type(`${text} `);
    await typeBold(page, editable, bold);
    const html = await editorData(editable);
    expect(html).toContain(text);
    expect(html).toContain(`<strong>${bold}</strong>`);
    await capture(page, testInfo, '08-d17-ckeditor5-saisi');
    await saveTemplate(page);
  });

  let nid = '';
  await test.step('Page enregistrée publiée', async () => {
    nid = await savePage(page, title, 'created');
  });

  await test.step('Page Drupal rendue : texte et gras affichés', async () => {
    const res = await page.goto(`/en/node/${nid}`);
    expect(res?.status()).toBe(200);
    await expect(page.getByText(text).first()).toBeVisible();
    await expect(page.locator('strong', { hasText: bold })).toBeVisible();
    await page.locator('strong', { hasText: bold }).scrollIntoViewIfNeeded();
    await capture(page, testInfo, '09-d17-page-rendue');
  });
});
