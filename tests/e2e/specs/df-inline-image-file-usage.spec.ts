import { execFileSync } from 'node:child_process';
import path from 'node:path';
import { test, expect, type Page, type Locator } from '@playwright/test';

/**
 * Image envoyée depuis le CKEditor d'un Dynamic Field (Redmine #71224).
 *
 * Page (vactory_page) avec un paragraphe « Template » (vactory_component),
 * template « D17 - Contenu libre » (vactory_default:17 : un seul champ
 * text_format, format full_html). L'image est envoyée par le bouton d'envoi
 * d'image de CKEditor 5, dans la popin.
 *
 * Attendu : à l'enregistrement de la page, le fichier est permanent (status 1)
 * et a un usage du module editor pour le paragraphe ; une modification qui
 * retire l'image crée une révision sans elle (l'usage de la révision
 * précédente reste, comme pour les champs texte du cœur) ; la suppression de
 * cette révision précédente retire l'usage.
 */

type JsError = { path: string; message: string };

function drush(args: string[]): string {
  const cmd = process.env.E2E_DRUSH;
  if (!cmd) throw new Error('E2E_DRUSH manquant : lancer par ./run.sh <instance> (voir README.md).');
  const [bin, ...pre] = cmd.split(' ').filter(Boolean);
  return execFileSync(bin, [...pre, ...args], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }).trim();
}

function sqlq(sql: string): string {
  return drush(['sql:query', sql]);
}

const WIDGET_ID = 'vactory_default:17';
const TEMPLATE_TAB = 'Content';
// Nom affiché par la popin : « D17 - » devient « D » (« DContenu libre »).
const TEMPLATE_NAME = /Contenu libre$/;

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

/** Statut du fichier et usages du module editor : « status<TAB>usages<TAB>type:id ». */
function fileState(uuid: string): { status: string; editorUsage: number; users: string } {
  const row = sqlq(
    'SELECT f.status, '
    + `(SELECT COALESCE(SUM(u.count), 0) FROM file_usage u WHERE u.fid = f.fid AND u.module = 'editor'), `
    + `(SELECT COALESCE(GROUP_CONCAT(CONCAT(u.type, ':', u.id, ':', u.count)), '-') FROM file_usage u WHERE u.fid = f.fid AND u.module = 'editor') `
    + `FROM file_managed f WHERE f.uuid = '${uuid}'`,
  );
  const [status, usage, users] = row.split('\t');
  return { status, editorUsage: Number(usage), users };
}

async function saveTemplate(page: Page, dialog: Locator) {
  await dialogButton(dialog, 'Save template').click();
  await waitAjax(page);
  await expect(page.locator('.ui-dialog:visible')).toHaveCount(0);
}

async function saveNode(page: Page, message: string) {
  await page.locator('#edit-submit, #edit-gin-sticky-actions input[value="Save"]').first().click();
  await expect(page.locator('[role="contentinfo"], .messages--status, [data-drupal-messages]').first())
    .toContainText(message);
}

const storageState = process.env.E2E_STORAGE_STATE ? JSON.parse(process.env.E2E_STORAGE_STATE) : undefined;
test.use({ storageState });

const jsErrors: JsError[] = [];

test.afterEach(async () => {
  for (const e of jsErrors) console.error(`[erreur JS] ${e.path} : ${e.message}`);
  expect(jsErrors, 'erreurs JavaScript non attrapées pendant le parcours').toEqual([]);
});

test('image envoyée dans le CKEditor d\'un Dynamic Field : fichier permanent et usage editor (#71224)', async ({ page }, testInfo) => {
  const run = `${Date.now()}`;
  const pageTitle = `E2E DF image CKEditor ${run}`;
  const text = `E2E texte ${run}`;

  page.on('pageerror', (e) => jsErrors.push({ path: new URL(page.url()).pathname, message: e.message }));

  const capture = async (name: string) => {
    const file = testInfo.outputPath(`${name}.png`);
    await page.screenshot({ path: file });
    await testInfo.attach(name, { path: file, contentType: 'image/png' });
  };

  let nid = '';
  let pid = '';
  let uuid = '';

  await test.step('Nouvelle page, paragraphe Template, popin : template « D17 - Contenu libre »', async () => {
    await page.goto('/en/node/add/vactory_page');
    await page.locator('[name="title[0][value]"]').fill(pageTitle);
    await page.getByLabel('Page description', { exact: true }).fill(`E2E description ${run}`);
    const paraTitle = page.locator('[name="field_vactory_paragraphs[0][subform][field_vactory_title][0][value]"]');
    if (!(await paraTitle.count())) {
      await page.locator('[name="field_vactory_paragraphs_vactory_component_add_more"]').click();
      await waitAjax(page);
    }
    await paraTitle.fill(`E2E paragraphe ${run}`);
    await page.getByRole('link', { name: 'Choose template' }).click();
    const dialog = topDialog(page);
    await expect(dialog).toBeVisible();
    await dialog.locator('.horizontal-tabs-list a', { hasText: TEMPLATE_TAB }).click();
    await dialog.locator('.form-item--template')
      .filter({ has: page.locator('.template-name', { hasText: TEMPLATE_NAME }) })
      .locator('label').click();
    await dialogButton(dialog, 'Next').click();
    await waitAjax(page);
    await expect(topDialog(page).locator('.ck-editor__editable').first()).toBeVisible();
  });

  await test.step('CKEditor : texte puis image envoyée par le bouton d\'envoi', async () => {
    const dialog = topDialog(page);
    const editable = dialog.locator('.ck-editor__editable').first();
    await editable.click();
    await page.keyboard.type(text);
    // CKEditor 5 : le bouton « Upload image from computer » ouvre un champ
    // fichier caché, dans la barre d'outils (ou dans le menu « Insert image »).
    const toolbar = dialog.locator('.ck-toolbar').first();
    let upload = toolbar.getByRole('button', { name: /Upload image from computer/i });
    if (!(await upload.count())) {
      await toolbar.getByRole('button', { name: /Insert image/i }).first().click();
      upload = page.locator('.ck-dropdown__panel-visible, .ck-balloon-panel_visible')
        .getByRole('button', { name: /Upload image from computer/i });
    }
    const uploaded = page.waitForResponse((r) => /\/ckeditor5\/upload-image\//.test(r.url()) && r.request().method() === 'POST');
    const [chooser] = await Promise.all([page.waitForEvent('filechooser'), upload.first().click()]);
    await chooser.setFiles(path.join(__dirname, '..', 'fixtures', 'e2e-image.png'));
    expect((await uploaded).status(), 'envoi de l\'image par CKEditor').toBe(201);
    await expect(editable.locator('img').first()).toBeVisible();
    await capture('01-ckeditor-image');
    await saveTemplate(page, dialog);
    const data = await page.locator('input[data-dynamic-widget-value]').first().inputValue();
    expect(await page.locator('input[data-dynamic-widget-id]').first().inputValue()).toBe(WIDGET_ID);
    uuid = data.match(/data-entity-uuid=\\?"([0-9a-f-]{36})\\?"/)?.[1] ?? '';
    expect(uuid, 'data-entity-uuid de l\'image dans widget_data').toMatch(/^[0-9a-f-]{36}$/);
  });

  await test.step('Avant l\'enregistrement de la page : fichier temporaire (envoi CKEditor)', async () => {
    expect(fileState(uuid)).toEqual({ status: '0', editorUsage: 0, users: '-' });
  });

  await test.step('Enregistrer la page : fichier permanent, un usage editor par le paragraphe', async () => {
    const state = page.locator('select[name="moderation_state[0][state]"]');
    if (await state.count()) await state.selectOption({ label: 'Published' });
    await saveNode(page, `Page ${pageTitle} has been created.`);
    nid = sqlq(`SELECT nid FROM node_field_data WHERE title = '${pageTitle}' AND type = 'vactory_page'`);
    expect(nid).toMatch(/^\d+$/);
    pid = sqlq(`SELECT field_vactory_paragraphs_target_id FROM node__field_vactory_paragraphs WHERE entity_id = ${nid}`);
    expect(pid).toMatch(/^\d+$/);
    await capture('02-page-creee');
    expect(fileState(uuid)).toEqual({ status: '1', editorUsage: 1, users: `paragraph:${pid}:1` });
  });

  await test.step('Modifier la page en retirant l\'image : la révision précédente garde son usage', async () => {
    await page.goto(`/en/node/${nid}/edit`);
    const editPara = page.locator('[name="field_vactory_paragraphs_0_edit"]');
    if (await editPara.count()) {
      await editPara.click();
      await waitAjax(page);
    }
    await page.getByRole('link', { name: 'Edit template' }).click();
    const dialog = topDialog(page);
    const editable = dialog.locator('.ck-editor__editable').first();
    await expect(editable.locator('img').first()).toBeVisible();
    // Sélectionner l'image (widget CKEditor) puis la supprimer.
    await editable.locator('.image, figure, img').first().click();
    await page.keyboard.press('Delete');
    await expect(editable.locator('img')).toHaveCount(0);
    await expect(editable).toContainText(text);
    await saveTemplate(page, dialog);
    expect(await page.locator('input[data-dynamic-widget-value]').first().inputValue()).not.toContain(uuid);
    await saveNode(page, `Page ${pageTitle} has been updated.`);
    await capture('03-image-retiree');
    // Nouvelle révision (vactory_page) sans l'image : comme le cœur pour les
    // champs texte, l'usage de la révision précédente, qui la contient, reste.
    expect(fileState(uuid)).toEqual({ status: '1', editorUsage: 1, users: `paragraph:${pid}:1` });
  });

  await test.step('Supprimer la révision précédente (Révisions > Supprimer) : usage retiré', async () => {
    const vids = sqlq(`SELECT vid FROM node_revision WHERE nid = ${nid} ORDER BY vid`).split('\n');
    expect(vids.length, 'révisions de la page').toBe(2);
    await page.goto(`/en/node/${nid}/revisions/${vids[0]}/delete`);
    await page.locator('#edit-submit, input[type="submit"][value="Delete"]').first().click();
    await expect(page.locator('[data-drupal-messages]').first()).toContainText('has been deleted');
    expect(sqlq(`SELECT COUNT(*) FROM paragraphs_item_revision WHERE id = ${pid}`), 'révisions du paragraphe').toBe('1');
    const st = fileState(uuid);
    expect(st.editorUsage, `usages editor après suppression de la révision (${st.users})`).toBe(0);
  });

  testInfo.annotations.push({ type: 'nœud', description: `nid ${nid}, paragraphe ${pid}, fichier ${uuid}` });
});
