import { execFileSync } from 'node:child_process';
import { test, expect, type Page, type Locator } from '@playwright/test';

/**
 * Parcours contributeur : un bloc de contenu « vactory_block_component » rempli
 * par la popin du champ dynamique (Redmine #72623).
 *
 * Le champ field_dynamic_block_components a désormais un schéma (valeur et
 * réglages) et une valeur par défaut vide au lieu de `{value: {template: -1}}`,
 * clé qui n'est pas une propriété du champ. Le parcours vérifie que rien ne
 * change pour le contributeur :
 * 1. les réglages du champ s'enregistrent par Field UI ; puis les réglages
 *    livrés par le module (deux fournisseurs décochés) sont réappliqués par
 *    l'API de config, comme sur un site neuf : avec le schéma, un fournisseur
 *    décoché est enregistré en "0" (au lieu de 0) et doit rester ignoré, la
 *    popin proposant tous les fournisseurs, comme avant ;
 * 2. nouveau bloc : le champ est vide (« Choose template ») ;
 * 3. popin : template « D47 - Ancre V1 » (vactory_default:47, onglet Content),
 *    deux éléments, « Save template » ;
 * 4. enregistrement du bloc, données en base ;
 * 5. bloc placé dans la région content du thème par défaut : la page rendue
 *    affiche les éléments (gabarit du template). Placement retiré à la fin.
 */

const BUNDLE = 'vactory_block_component';
const FIELD = 'field_dynamic_block_components';
const FIELD_CONFIG = `field.field.block_content.${BUNDLE}.${FIELD}`;
// Nom exact de l'onglet : « Imported content » (vactory_page_import) contient aussi « Content ».
const TEMPLATE_TAB = /^\s*Content(\s|$)/;
const WIDGET_ID = 'vactory_default:47';

function drush(args: string[]): string {
  const [bin, ...pre] = (process.env.E2E_DRUSH as string).split(' ').filter(Boolean);
  return execFileSync(bin, [...pre, ...args], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }).trim();
}

/** La dernière popin jQuery UI ouverte. */
function topDialog(page: Page): Locator {
  return page.locator('.ui-dialog:visible').last();
}

/** Bouton de la barre de boutons de la popin (Drupal y recopie les submits). */
function dialogButton(dialog: Locator, name: string | RegExp): Locator {
  return dialog.locator('.ui-dialog-buttonpane').getByRole('button', { name });
}

async function waitAjax(page: Page) {
  await page.waitForLoadState('networkidle');
  await page.locator('.ajax-progress, .ajax-progress-throbber, .ajax-progress-fullscreen').first()
    .waitFor({ state: 'detached', timeout: 30_000 }).catch(() => {});
}

const storageState = process.env.E2E_STORAGE_STATE ? JSON.parse(process.env.E2E_STORAGE_STATE) : undefined;
test.use({ storageState });

const jsErrors: string[] = [];
let placedBlock = '';
let settingsBefore = '';

/** Enregistre les réglages du champ par l'API de config (valeurs typées par le schéma). */
function saveFieldSettings(json: string) {
  drush(['php:eval', `$f = \\Drupal\\field\\Entity\\FieldConfig::loadByName('block_content', '${BUNDLE}', '${FIELD}'); $f->setSetting('allowed_providers', json_decode('${json}', TRUE)); $f->save();`]);
}

test.beforeAll(() => {
  test.skip(!process.env.E2E_DRUSH, 'E2E_DRUSH absent (lancer par run.sh) : vérifications en base impossibles');
  settingsBefore = drush(['php:eval', `echo json_encode(\\Drupal::config('${FIELD_CONFIG}')->get('settings.allowed_providers'));`]);
});

test.afterAll(() => {
  if (settingsBefore) saveFieldSettings(settingsBefore);
  if (placedBlock) {
    drush(['php:eval', `\\Drupal\\block\\Entity\\Block::load('${placedBlock}')?->delete();`]);
  }
});

test.afterEach(async () => {
  for (const e of jsErrors) console.error(`[erreur JS] ${e}`);
  expect(jsErrors, 'erreurs JavaScript non attrapées pendant le parcours').toEqual([]);
});

test('contributeur : bloc « vactory_block_component » rempli par la popin, enregistré et rendu', async ({ page }, testInfo) => {
  const run = `${Date.now()}`;
  const blockInfo = `E2E bloc DF ${run}`;
  const items = [`E2E ancre A ${run}`, `E2E ancre B ${run}`];

  page.on('pageerror', (e) => jsErrors.push(`${new URL(page.url()).pathname} : ${e.message}`));

  let shot = 0;
  const capture = async (name: string) => {
    shot += 1;
    const file = testInfo.outputPath(`${String(shot).padStart(2, '0')}-${name}.png`);
    await page.screenshot({ path: file });
    await testInfo.attach(`${String(shot).padStart(2, '0')}-${name}`, { path: file, contentType: 'image/png' });
  };

  await test.step('Réglages du champ enregistrés tels quels (Field UI)', async () => {
    await page.goto(`/en/admin/structure/block-content/manage/${BUNDLE}/fields/block_content.${BUNDLE}.${FIELD}`);
    await expect(page.locator('input[name^="settings[allowed_providers]"]').first()).toBeAttached();
    await page.locator('#edit-submit, #edit-gin-sticky-actions input[value="Save"], input[value="Save settings"], input[value="Save"]').first().click();
    await expect(page.locator('.messages--error')).toHaveCount(0);
    await expect(page.locator('.messages--status, [role="status"]').filter({ hasText: 'Saved' }).first()).toBeVisible();
    // Les fournisseurs restent décochés : aucune valeur cochée dans la config.
    const checked = drush(['php:eval', `echo json_encode(array_values(array_filter(\\Drupal::config('${FIELD_CONFIG}')->get('settings.allowed_providers') ?? [])));`]);
    expect(checked).toBe('[]');
  });

  await test.step('Réglages livrés par le module réappliqués (site neuf)', async () => {
    saveFieldSettings('{"vactory_froala":0,"vactory_dynamic_sliders":0}');
    const saved = drush(['php:eval', `echo json_encode(\\Drupal::config('${FIELD_CONFIG}')->get('settings.allowed_providers'));`]);
    // Avec le schéma : "0" ; sans : 0. Dans les deux cas, aucun fournisseur coché.
    expect(saved).toMatch(/^\{"vactory_froala":"?0"?,"vactory_dynamic_sliders":"?0"?\}$/);
  });

  await test.step('Nouveau bloc : champ dynamique vide', async () => {
    await page.goto(`/en/block/add/${BUNDLE}`);
    await page.locator('[name="info[0][value]"]').fill(blockInfo);
    // Nom machine du bloc, requis sur les sites du profil.
    const machineName = page.getByRole('textbox', { name: /Machine Name/ });
    if (await machineName.count()) await machineName.fill(`e2e_df_${run}`);
    await expect(page.getByRole('link', { name: 'Choose template' })).toHaveCount(1);
    expect(await page.locator('input[data-dynamic-widget-id]').first().inputValue()).toBe('');
    await capture('nouveau-bloc');
  });

  await test.step('Popin : tous les fournisseurs, template « D47 - Ancre V1 », deux éléments', async () => {
    await page.getByRole('link', { name: 'Choose template' }).click();
    const dialog = topDialog(page);
    await expect(dialog).toBeVisible();
    await dialog.locator('.horizontal-tabs-list a', { hasText: TEMPLATE_TAB }).first().click();
    // Le template figure aussi dans l'onglet « All » (caché) : prendre celui de
    // l'onglet ouvert. Il vient de vactory_default, fournisseur décoché comme
    // tous les autres : la popin les propose tous.
    await dialog.locator('.form-item--template:visible')
      .filter({ has: page.locator(`input[type="radio"][value="${WIDGET_ID}"]`) })
      .locator('label').click();
    await capture('popin-choix-template');
    await dialogButton(dialog, 'Next').click();
    await waitAjax(page);

    const form = topDialog(page);
    await form.locator('input[name="components[0][title]"]').fill(items[0]);
    await form.locator('input[name="components[0][paragraphId]"]').fill('e2e-a');
    await form.locator('input[name="add_more"], input[value="Add one more"], button:has-text("Add one more")').first().click();
    await waitAjax(page);
    await topDialog(page).locator('input[name="components[1][title]"]').fill(items[1]);
    await topDialog(page).locator('input[name="components[1][paragraphId]"]').fill('e2e-b');
    await capture('popin-elements');
    await dialogButton(topDialog(page), 'Save template').click();
    await waitAjax(page);
    await expect(page.locator('.ui-dialog:visible')).toHaveCount(0);
    expect(await page.locator('input[data-dynamic-widget-id]').first().inputValue()).toBe(WIDGET_ID);
    await capture('bloc-template-pose');
  });

  let id = '';
  await test.step('Enregistrer le bloc', async () => {
    await page.locator('#edit-submit, #edit-gin-sticky-actions input[value="Save"]').first().click();
    await expect(page.locator('.messages--status, [role="status"]').filter({ hasText: `${blockInfo} has been created` }).first()).toBeVisible();
    id = drush(['sql:query', `SELECT id FROM block_content_field_data WHERE info = '${blockInfo}'`]);
    expect(id, 'id du bloc créé').toMatch(/^\d+$/);
    const stored = drush(['sql:query', `SELECT CONCAT(${FIELD}_widget_id, ' ', ${FIELD}_widget_data) FROM block_content__${FIELD} WHERE entity_id = ${id}`]);
    expect(stored.startsWith(`${WIDGET_ID} `)).toBe(true);
    for (const item of items) expect(stored).toContain(item);
  });

  await test.step('Bloc placé dans la région content : page rendue', async () => {
    const uuid = drush(['sql:query', `SELECT uuid FROM block_content WHERE id = ${id}`]);
    placedBlock = `e2e_df_${run}`;
    const theme = drush(['config:get', 'system.theme', 'default', '--format=string']);
    drush(['php:eval', `\\Drupal\\block\\Entity\\Block::create(['id' => '${placedBlock}', 'theme' => '${theme}', 'region' => 'content', 'plugin' => 'block_content:${uuid}', 'weight' => -100, 'settings' => ['label_display' => '0']])->save();`]);
    const res = await page.goto('/en/user');
    expect(res?.status()).toBe(200);
    for (const item of items) await expect(page.getByText(item, { exact: true })).toBeVisible();
    await page.getByText(items[0], { exact: true }).scrollIntoViewIfNeeded();
    await capture('page-rendue');
  });
});
