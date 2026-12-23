import { test, expect, type Page } from '@playwright/test';
import {
  capturer, dialogButton, fixtureScript, newPage, phpJson, requireDrush, storageState, topDialog, waitAjax, watch,
  type Watcher,
} from '../lib/dynamic-field';

/**
 * Parcours : templates exclus par plateforme entière (`disable_all`), sauf
 * certains (`except`), Redmine #73160. La variante `widgets` (liste de
 * templates exclus) est couverte par dynamic-field-modal-settings.
 *
 * Réglage enregistré par le formulaire
 * (/admin/config/system/dynamic-field-configuration) :
 *   vactory_dynamic_field_volatile:
 *     settings:
 *       disable_all: true
 *       except:
 *         - e2e_all_fields
 * Attendu dans la popin : de la plateforme volatile (onglet « E2E »), seul
 * « E2E all fields » reste ; les templates des autres plateformes restent
 * proposés ; le template gardé s'ouvre. Sans `except` : plus d'onglet « E2E ».
 * Réglages remis à la fin (dynamic-field-cleanup.php).
 */

let w: Watcher;

test.use({ storageState });

test.beforeAll(() => {
  requireDrush();
  fixtureScript('dynamic-field-setup.php');
});

test.afterAll(() => {
  if (!process.env.E2E_DRUSH) return;
  fixtureScript('dynamic-field-cleanup.php');
});

test.beforeEach(({ page }) => {
  w = watch(page);
});

test.afterEach(({}, testInfo) => {
  w.judge(testInfo);
});

async function saveExcluded(page: Page, yaml: string) {
  await page.goto('/en/admin/config/system/dynamic-field-configuration');
  await page.locator('input[name="all_category"]').setChecked(false);
  await page.locator('input[name="is_dropdown_select_templates"]').setChecked(false);
  await page.locator('textarea[name="excluded_widgets"]').evaluate((el: HTMLTextAreaElement, v) => {
    el.value = v;
    el.dispatchEvent(new Event('change', { bubbles: true }));
  }, yaml);
  await page.locator('#edit-submit').click();
  await expect(page.locator('.messages--status, [data-drupal-messages]').first()).toContainText('The configuration options have been saved.');
  await w.noErrorOnScreen('réglages enregistrés');
  const stored = phpJson<{ v: string }>(`echo json_encode(['v' => \\Drupal::config('vactory_dynamic_field.settings')->get('excluded_widgets')]);`);
  expect(stored.v.replace(/\r\n/g, '\n')).toBe(yaml);
}

async function openPopin(page: Page) {
  await newPage(page, `E2E DF disable all ${Date.now()}`, 'E2E paragraphe disable all');
  await page.getByRole('link', { name: 'Choose template' }).first().click();
  await waitAjax(page);
  const dialog = topDialog(page);
  await expect(dialog).toBeVisible();
  return dialog;
}

async function tabNames(page: Page): Promise<string[]> {
  return (await topDialog(page).locator('.horizontal-tabs-list a').allInnerTexts())
    .map((t) => t.replace(/\(active tab\)/, '').replace(/\s+/g, ' ').trim());
}

test('disable_all + except : seul le template gardé de la plateforme est proposé, les autres plateformes restent', async ({ page }, testInfo) => {
  const capture = capturer(page, testInfo);

  await test.step('Référence sans exclusion : plusieurs templates dans « E2E », d\'autres onglets', async () => {
    await saveExcluded(page, '');
    const dialog = await openPopin(page);
    const tabs = await tabNames(page);
    expect(tabs).toContain('E2E');
    expect(tabs.length).toBeGreaterThan(1);
    await dialog.locator('.horizontal-tabs-list a', { hasText: /^E2E\b/ }).click();
    expect(await dialog.locator('.template-name:visible').count()).toBeGreaterThan(1);
  });

  await test.step('disable_all + except e2e_all_fields : « E2E all fields » seul dans « E2E »', async () => {
    await saveExcluded(page, 'vactory_dynamic_field_volatile:\n  settings:\n    disable_all: true\n    except:\n      - e2e_all_fields\n');
    const dialog = await openPopin(page);
    const tabs = await tabNames(page);
    expect(tabs).toContain('E2E');
    expect(tabs.length, 'les autres plateformes restent proposées').toBeGreaterThan(1);
    await dialog.locator('.horizontal-tabs-list a', { hasText: /^E2E\b/ }).click();
    await expect(dialog.locator('.template-name:visible')).toHaveText([/E2E all fields$/]);
    await expect(dialog.locator('input[type="radio"][value^="vactory_dynamic_field_volatile:"]')).toHaveCount(1);
    await capture('disable-all-except');
    await dialog.locator('.form-item--template:visible').filter({ has: page.locator('.template-name', { hasText: /E2E all fields$/ }) })
      .locator('label').first().click();
    await dialogButton(dialog, 'Next').click();
    await waitAjax(page);
    await expect(topDialog(page).locator('[name="components[0][title]"]')).toBeVisible();
  });

  await test.step('disable_all sans except : plus aucun template de la plateforme', async () => {
    await saveExcluded(page, 'vactory_dynamic_field_volatile:\n  settings:\n    disable_all: true\n');
    const dialog = await openPopin(page);
    expect(await tabNames(page)).not.toContain('E2E');
    await expect(dialog.locator('input[type="radio"][value^="vactory_dynamic_field_volatile:"]')).toHaveCount(0);
    expect((await tabNames(page)).length, 'les autres plateformes restent proposées').toBeGreaterThan(0);
    await capture('disable-all');
  });
});
