import { test, expect, type Page, type Locator } from '@playwright/test';
import { execFileSync } from 'node:child_process';

/**
 * Icônes Icomoon (`vactory_icon`, Redmine #73021) : de l'archive envoyée dans
 * les réglages jusqu'à l'icône choisie dans un champ et rendue sur la page.
 *
 * 1. Réglages des icônes (fournisseur Icomoon) : envoi d'une archive Icomoon
 *    (paquet livré par le module, préfixe de classe `icon-`) : succès, fichiers
 *    inutiles ignorés et nommés.
 * 2. Sélecteur d'icônes (`vactory_icon_picker`) du template Dynamic Field
 *    « Toolbox with tooltip » (`vactory_default:36`) : les icônes de l'archive
 *    sont listées et dessinées par la police envoyée (pas de case vide).
 * 3. Icône choisie, page enregistrée : la page Drupal (visiteur) rend
 *    `<i class="icon-…">`. Le thème du site ne charge pas la feuille de style
 *    de l'archive (seul le sélecteur, et le front qui l'utilise, la chargent).
 * 4. Archive avec un chemin `../` : refusée avec un message, rien n'est écrit
 *    hors du dossier, et les icônes en place restent dans le sélecteur.
 *
 * État préparé par fixtures/vactory-icon-setup.php (drush php:script), remis
 * comme avant par vactory-icon-cleanup.php.
 */

type Setup = { valid: string; refused: string };

const FIXTURES = 'profiles/contrib/vactory_starter_kit/tests/e2e/fixtures';
const WIDGET_ID = 'vactory_default:36';
const ICON = 'pencil';

function drush(args: string[]): string {
  const cmd = process.env.E2E_DRUSH;
  if (!cmd) throw new Error('E2E_DRUSH manquant : lancer par ./run.sh <instance>.');
  const [bin, ...pre] = cmd.split(' ').filter(Boolean);
  return execFileSync(bin, [...pre, ...args], {
    encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'], maxBuffer: 64 * 1024 * 1024,
  }).trim();
}

function topDialog(page: Page): Locator {
  return page.locator('.ui-dialog:visible').last();
}

async function waitAjax(page: Page) {
  await page.waitForLoadState('networkidle');
  await page.locator('.ajax-progress, .ajax-progress-throbber, .ajax-progress-fullscreen').first()
    .waitFor({ state: 'detached', timeout: 30_000 }).catch(() => {});
}

/** Envoie une archive dans les réglages des icônes et enregistre. */
async function submitArchive(page: Page, name: string, base64: string) {
  await page.goto('/en/admin/config/content/vactory-icon');
  await expect(page.locator('select[name="provider_plugin"]')).toHaveValue('icomoon_icon_provider');
  // Archive déjà enregistrée : « Remove » la retire du champ (pas du site).
  const input = page.locator('input[type="file"][name="files[selection]"]');
  const remove = page.getByRole('button', { name: 'Remove', exact: true });
  await expect(async () => {
    if (await remove.count()) {
      await remove.click();
      await waitAjax(page);
    }
    await expect(input).toBeAttached({ timeout: 3_000 });
  }).toPass({ timeout: 30_000 });
  await input.setInputFiles({ name, mimeType: 'application/zip', buffer: Buffer.from(base64, 'base64') });
  await waitAjax(page);
  await expect(page.getByRole('link', { name })).toBeVisible();
  await page.getByRole('button', { name: 'Save configuration' }).click();
  await page.waitForLoadState('networkidle');
}

/** Ouvre la popin du template « Toolbox with tooltip » d'une nouvelle page. */
async function openToolboxTemplate(page: Page, title: string) {
  await page.goto('/en/node/add/vactory_page');
  await page.locator('[name="title[0][value]"]').fill(title);
  const paraTitle = page.locator('[name="field_vactory_paragraphs[0][subform][field_vactory_title][0][value]"]');
  if (!(await paraTitle.count())) {
    await page.locator('[name="field_vactory_paragraphs_vactory_component_add_more"]').click();
    await waitAjax(page);
  }
  await paraTitle.fill('E2E boîte à outils');
  await page.getByRole('link', { name: 'Choose template' }).click();
  const dialog = topDialog(page);
  await dialog.locator('.horizontal-tabs-list a', { hasText: 'Toolbox' }).click();
  await dialog.locator('.form-item--template:visible')
    .filter({ has: page.locator(`input[type="radio"][value="${WIDGET_ID}"]`) })
    .locator('label').click();
  await dialog.locator('.ui-dialog-buttonpane').getByRole('button', { name: 'Next' }).click();
  await waitAjax(page);
  await expect(topDialog(page).locator('select[name="components[0][icon]"]')).toBeAttached();
}

/** Ouvre le sélecteur du champ Icon requis ; rend la popup des icônes. */
async function openPicker(page: Page): Promise<Locator> {
  const field = topDialog(page).locator('.js-form-item-components-0-icon');
  await field.locator('.selector-button').click();
  const popup = field.locator('.selector-popup');
  await expect(popup).toBeVisible();
  return popup;
}

/** Contenu et police du pseudo-élément ::before d'une icône du sélecteur. */
async function glyph(popup: Locator, name: string) {
  const icon = popup.locator(`i.icon-${name}`);
  await expect(icon).toBeVisible();
  await icon.evaluate(() => document.fonts.ready);
  return icon.evaluate((el) => {
    const before = getComputedStyle(el, '::before');
    return { content: before.content, font: before.fontFamily, loaded: document.fonts.check('16px icomoon') };
  });
}

const storageState = process.env.E2E_STORAGE_STATE ? JSON.parse(process.env.E2E_STORAGE_STATE) : undefined;
test.use({ storageState });
test.describe.configure({ mode: 'serial' });

let setup: Setup;
const jsErrors: string[] = [];

test.beforeAll(() => {
  const out = drush(['php:script', `${FIXTURES}/vactory-icon-setup.php`]);
  setup = JSON.parse(out.slice(out.indexOf('{')));
});

test.afterAll(() => {
  drush(['php:script', `${FIXTURES}/vactory-icon-cleanup.php`]);
});

test.afterEach(async () => {
  expect(jsErrors, 'erreurs JavaScript non attrapées pendant le parcours').toEqual([]);
});

test('contributeur : archive Icomoon envoyée, icône choisie dans le sélecteur, rendue sur la page', async ({ page, browser }, testInfo) => {
  page.on('pageerror', (e) => jsErrors.push(`${new URL(page.url()).pathname} : ${e.message}`));
  const shot = async (name: string) => {
    const file = testInfo.outputPath(`${name}.png`);
    await page.screenshot({ path: file });
    await testInfo.attach(name, { path: file, contentType: 'image/png' });
  };
  const title = `E2E icones ${Date.now()}`;

  await test.step('Réglages : archive Icomoon envoyée, succès', async () => {
    await submitArchive(page, 'e2e-icomoon-valid.zip', setup.valid);
    await expect(page.getByRole('contentinfo', { name: 'Status message' })).toContainText('file uploaded');
    await expect(page.getByRole('contentinfo', { name: 'Warning message' })).toContainText('demo.html');
    await expect(page.getByRole('contentinfo', { name: 'Error message' })).toHaveCount(0);
    await shot('01-archive-envoyee');
  });

  await test.step('Sélecteur : icônes de l\'archive listées et dessinées', async () => {
    await openToolboxTemplate(page, title);
    const popup = await openPicker(page);
    await expect(popup).toContainText('(451)');
    const g = await glyph(popup, ICON);
    expect(g.content, 'glyphe de l\'icône (::before)').not.toBe('none');
    expect(g.font).toContain('icomoon');
    expect(g.loaded, 'police icomoon chargée').toBe(true);
    await shot('02-selecteur');
    await popup.locator(`i.icon-${ICON}`).click();
    await expect(topDialog(page).locator('select[name="components[0][icon]"]')).toHaveValue(`icon-${ICON}`);
  });

  await test.step('Icône choisie, page enregistrée et rendue', async () => {
    const dialog = topDialog(page);
    await dialog.locator('input[name="components[0][link][title]"]').fill('Contact');
    await dialog.locator('input[name="components[0][link][url]"]').fill('https://www.example.com/contact');
    await dialog.locator('.ui-dialog-buttonpane').getByRole('button', { name: 'Save template' }).click();
    await waitAjax(page);
    await expect(page.locator('.ui-dialog:visible')).toHaveCount(0);
    await page.getByLabel('Page description').fill('E2E icones Icomoon');
    await page.locator('select[name="moderation_state[0][state]"]').selectOption('published');
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(page.getByText(`Page ${title} has been created.`)).toBeVisible();
    const url = page.url();

    const visitor = await browser.newContext({ ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    const anon = await visitor.newPage();
    const res = await anon.goto(url);
    expect(res?.status()).toBe(200);
    expect(await anon.content()).toContain(`<i class="icon-${ICON}"></i>`);
    await visitor.close();
  });

  await test.step('Archive avec un chemin « ../ » : refusée, icônes en place gardées', async () => {
    await submitArchive(page, 'e2e-icomoon-refused.zip', setup.refused);
    await expect(page.getByRole('contentinfo', { name: 'Error message' }))
      .toContainText('The icon archive was refused: an entry has an unsafe path.');
    await shot('03-archive-refusee');
    const escaped = drush(['php:eval', 'echo (int) file_exists("public://e2e-escape.css") . (int) file_exists("public://vactory_icon/e2e-shell.php");']);
    expect(escaped, 'aucun fichier écrit par l\'archive refusée').toBe('00');

    await openToolboxTemplate(page, `${title} bis`);
    const popup = await openPicker(page);
    await expect(popup).toContainText('(451)');
    expect((await glyph(popup, ICON)).content).not.toBe('none');
    await shot('04-selecteur-apres-refus');
  });
});
