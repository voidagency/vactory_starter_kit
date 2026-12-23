import { test, expect, type Page } from '@playwright/test';
import {
  capturer, dialogButton, fixtureScript, newPage, phpJson, requireDrush, storageState, topDialog, uniqueFile,
  waitAjax, watch, type Watcher,
} from '../lib/dynamic-field';

/**
 * Parcours : choix d'un template dans la popin du champ dynamique, et réglages
 * qui le changent (Redmine #73141). N'enregistre aucune page.
 *
 * 1. Onglets par catégorie (dont « E2E », templates volatils de
 *    fixtures/dynamic-field-setup.php), recherche dans un onglet, « Next » sans
 *    template : message.
 * 2. Réglages du champ dynamique (/admin/config/system/dynamic-field-configuration),
 *    enregistrés par le formulaire :
 *    - catégorie « All » : premier onglet, tous les templates ;
 *    - templates exclus (YAML) : le template exclu n'est plus proposé ;
 *    - mode liste déroulante : un select groupé par catégorie, « Next » ouvre
 *      le formulaire du template choisi.
 * 3. Fournisseurs autorisés du champ (réglage du champ field_vactory_component
 *    du paragraphe) : seule la plateforme volatile est proposée.
 * 4. Captures des templates (/admin/config/system/dynamic-field-screenshots) :
 *    capture envoyée pour « E2E all fields », enregistrée pour ce template
 *    seul, affichée dans la popin.
 * Réglages, captures et champ remis comme avant à la fin.
 */

let w: Watcher;
let fieldBackup = '';
let screenshotBackup = '';
const RUN = `${Date.now()}`;

test.use({ storageState });


test.beforeAll(() => {
  requireDrush();
  fixtureScript('dynamic-field-setup.php');
  fieldBackup = phpJson<{ b: string }>(
    `$f = \\Drupal\\field\\Entity\\FieldConfig::loadByName('paragraph', 'vactory_component', 'field_vactory_component');`
    + ` echo json_encode(['b' => base64_encode(serialize($f->getSetting('allowed_providers')))]);`,
  ).b;
  screenshotBackup = phpJson<{ b: string }>(
    `echo json_encode(['b' => base64_encode(serialize(\\Drupal::config('vactory_dynamic_field.screenshot_settings')->getRawData()))]);`,
  ).b;
});

test.afterAll(() => {
  if (!process.env.E2E_DRUSH) return;
  drushSetProviders(`unserialize(base64_decode('${fieldBackup}'), ['allowed_classes' => FALSE])`);
  phpJson(
    `\\Drupal::configFactory()->getEditable('vactory_dynamic_field.screenshot_settings')->setData(unserialize(base64_decode('${screenshotBackup}'), ['allowed_classes' => FALSE]) ?: [])->save();`
    + ` $fs = \\Drupal::entityTypeManager()->getStorage('file');`
    + ` foreach ($fs->getQuery()->accessCheck(FALSE)->condition('filename', 'e2e-df-shot-${RUN}%', 'LIKE')->execute() as $fid) { $fs->load($fid)?->delete(); } echo json_encode([]);`,
  );
  // Remet vactory_dynamic_field.settings tel que dynamic-field-setup.php l'a
  // gardé avant le parcours (réglages de la popin, contenu en attente).
  fixtureScript('dynamic-field-cleanup.php');
});

test.beforeEach(({ page }) => {
  w = watch(page);
});

test.afterEach(({}, testInfo) => {
  w.judge(testInfo);
});

function drushSetProviders(phpValue: string) {
  phpJson(
    `$f = \\Drupal\\field\\Entity\\FieldConfig::loadByName('paragraph', 'vactory_component', 'field_vactory_component');`
    + ` $f->setSetting('allowed_providers', ${phpValue}); $f->save(); echo json_encode(['ok' => TRUE]);`,
  );
}

async function openPopin(page: Page) {
  await newPage(page, `E2E DF popin ${Date.now()}`, 'E2E paragraphe popin');
  await page.getByRole('link', { name: 'Choose template' }).first().click();
  await waitAjax(page);
  const dialog = topDialog(page);
  await expect(dialog).toBeVisible();
  return dialog;
}

async function tabNames(page: Page): Promise<string[]> {
  return (await topDialog(page).locator('.horizontal-tabs-list a').allInnerTexts()).map((t) => t.replace(/\(active tab\)/, '').replace(/\s+/g, ' ').trim());
}

/** Formulaire de réglages : cases et texte, enregistré par son bouton. */
async function saveSettings(page: Page, values: { all?: boolean; dropdown?: boolean; excluded?: string }) {
  await page.goto('/en/admin/config/system/dynamic-field-configuration');
  if (values.all !== undefined) await page.locator('input[name="all_category"]').setChecked(values.all);
  if (values.dropdown !== undefined) await page.locator('input[name="is_dropdown_select_templates"]').setChecked(values.dropdown);
  if (values.excluded !== undefined) {
    // Textarea éventuellement remplacé par un éditeur YAML : valeur posée sur le textarea.
    await page.locator('textarea[name="excluded_widgets"]').evaluate((el: HTMLTextAreaElement, v) => {
      el.value = v;
      el.dispatchEvent(new Event('change', { bubbles: true }));
    }, values.excluded);
  }
  await page.locator('#edit-submit').click();
  await expect(page.locator('.messages--status, [data-drupal-messages]').first()).toContainText('The configuration options have been saved.');
  await w.noErrorOnScreen('réglages enregistrés');
}

test('popin : catégories, recherche, aucun template choisi', async ({ page }, testInfo) => {
  const capture = capturer(page, testInfo);
  await saveSettings(page, { all: false, dropdown: false, excluded: '' });
  const dialog = await openPopin(page);
  const tabs = await tabNames(page);
  expect(tabs).toContain('E2E');
  expect(tabs.length, 'plusieurs catégories').toBeGreaterThan(1);
  await dialog.locator('.horizontal-tabs-list a', { hasText: /^E2E\b/ }).click();
  const pane = dialog.locator('details:visible, .horizontal-tabs-pane:visible').filter({ has: page.locator('.template-name') }).first();
  await expect(pane.locator('.template-name', { hasText: /E2E all fields$/ })).toBeVisible();
  await expect(pane.locator('.template-name', { hasText: /E2E listing fields$/ })).toBeVisible();
  await pane.locator('input.template-filter').fill('listing');
  await expect(pane.locator('.template-name', { hasText: /E2E all fields$/ })).toBeHidden();
  await expect(pane.locator('.template-name', { hasText: /E2E listing fields$/ })).toBeVisible();
  await capture('recherche');
  await dialogButton(dialog, 'Next').click();
  await waitAjax(page);
  await expect(topDialog(page)).toContainText('No template has been selected!');
});

test('réglages : catégorie « All », templates exclus, liste déroulante', async ({ page }, testInfo) => {
  const capture = capturer(page, testInfo);

  await test.step('Catégorie « All » : premier onglet, contient les templates de test', async () => {
    await saveSettings(page, { all: true });
    const dialog = await openPopin(page);
    const tabs = await tabNames(page);
    expect(tabs[0]).toBe('All');
    await dialog.locator('.horizontal-tabs-list a', { hasText: /^All\b/ }).click();
    await expect(dialog.locator('.template-name:visible', { hasText: /E2E all fields$/ })).toHaveCount(1);
    await capture('categorie-all');
  });

  await test.step('Templates exclus : « E2E listing fields » n\'est plus proposé', async () => {
    await saveSettings(page, {
      all: false,
      excluded: 'vactory_dynamic_field_volatile:\n  settings:\n    widgets:\n      - e2e_listing_fields\n',
    });
    const stored = phpJson<{ v: string }>(`echo json_encode(['v' => \\Drupal::config('vactory_dynamic_field.settings')->get('excluded_widgets')]);`);
    expect(stored.v).toContain('e2e_listing_fields');
    const dialog = await openPopin(page);
    await dialog.locator('.horizontal-tabs-list a', { hasText: /^E2E\b/ }).click();
    await expect(dialog.locator('.template-name:visible', { hasText: /E2E all fields$/ })).toHaveCount(1);
    await expect(dialog.locator('.template-name', { hasText: /E2E listing fields$/ })).toHaveCount(0);
  });

  await test.step('Liste déroulante : template choisi dans le select, « Next » ouvre son formulaire', async () => {
    await saveSettings(page, { dropdown: true, excluded: '' });
    const dialog = await openPopin(page);
    const select = dialog.locator('select[name="template"]');
    await expect(select).toBeAttached();
    await expect(select.locator('optgroup[label="E2E"] option', { hasText: /E2E all fields$/ })).toHaveCount(1);
    await select.selectOption({ value: 'vactory_dynamic_field_volatile:e2e_all_fields' });
    await capture('liste-deroulante');
    await dialogButton(dialog, 'Next').click();
    await waitAjax(page);
    await expect(topDialog(page).locator('[name="components[0][title]"]')).toBeVisible();
    await saveSettings(page, { dropdown: false });
  });
});

test('champ : fournisseurs autorisés, seule la plateforme volatile est proposée', async ({ page }, testInfo) => {
  const capture = capturer(page, testInfo);
  await saveSettings(page, { all: false, dropdown: false, excluded: '' });
  drushSetProviders(`['vactory_dynamic_field_volatile' => 'vactory_dynamic_field_volatile']`);
  const dialog = await openPopin(page);
  expect(await tabNames(page)).toEqual(['E2E']);
  await expect(dialog.locator('.template-name', { hasText: /E2E all fields$/ })).toHaveCount(1);
  await capture('fournisseur-volatile');
});

test('captures des templates : capture envoyée pour un template, affichée dans la popin', async ({ page }, testInfo) => {
  const capture = capturer(page, testInfo);
  const shot = uniqueFile(testInfo, 'e2e-image.png', `e2e-df-shot-${RUN}.png`);
  const widget = 'vactory_dynamic_field_volatile:e2e_all_fields';
  const before = phpJson<Record<string, unknown>>(`echo json_encode((object) \\Drupal::config('vactory_dynamic_field.screenshot_settings')->getRawData());`);
  await saveSettings(page, { all: false, dropdown: false, excluded: '' });
  drushSetProviders(`unserialize(base64_decode('${fieldBackup}'), ['allowed_classes' => FALSE])`);

  await page.goto('/en/admin/config/system/dynamic-field-screenshots');
  await page.locator('.horizontal-tabs-list a', { hasText: /^E2E\b/ }).click();
  const card = page.locator('div').filter({ has: page.locator('h2', { hasText: /E2E all fields$/ }) })
    .filter({ has: page.locator('input[type="file"]') }).last();
  await card.locator('input[type="file"]').setInputFiles(shot);
  await waitAjax(page);
  await expect(card).toContainText(`e2e-df-shot-${RUN}`);
  await page.locator('#edit-submit').click();
  await page.waitForLoadState('load');
  await capture('captures-apres-enregistrement');
  await w.noErrorOnScreen('captures enregistrées');

  const after = phpJson<Record<string, { uri: string }>>(`echo json_encode((object) \\Drupal::config('vactory_dynamic_field.screenshot_settings')->getRawData());`);
  expect(after[widget]?.uri, 'capture enregistrée pour le template').toContain(`e2e-df-shot-${RUN}`);
  const changed = Object.keys(after).filter((k) => k !== '_core' && JSON.stringify(after[k]) !== JSON.stringify(before[k]));
  expect(changed, 'seul le template choisi a changé').toEqual([widget]);

  const dialog = await openPopin(page);
  await dialog.locator('.horizontal-tabs-list a', { hasText: /^E2E\b/ }).click();
  const item = dialog.locator('.form-item--template').filter({ has: page.locator('.template-name', { hasText: /E2E all fields$/ }) });
  await expect(item.locator('img').first()).toHaveAttribute('src', new RegExp(`e2e-df-shot-${RUN}`));
  await capture('capture-dans-la-popin');
});
