import { test, expect, type Page, type Locator } from '@playwright/test';

/**
 * Popin Dynamic Field, template « Banner default » (vactory_banner:default) :
 * le champ « Image Mobile » porte sa description (Redmine #72261).
 *
 * Le settings.yml du template plaçait les options de l'image mobile sous le
 * groupe « Banner » : la description était perdue. Le parcours ouvre la popin
 * depuis une page en création, choisit le template et lit le champ. Il
 * n'enregistre rien.
 */

const TEMPLATE_TAB = 'Banners';
const TEMPLATE_NAME = /Banner default$/;
const MOBILE_DESCRIPTION = 'Cette image sera utiliser dans la version mobile.';

type JsError = { path: string; message: string };

/** La dernière popin jQuery UI ouverte. */
function topDialog(page: Page): Locator {
  return page.locator('.ui-dialog:visible').last();
}

async function waitAjax(page: Page) {
  await page.waitForLoadState('networkidle');
  await page.locator('.ajax-progress, .ajax-progress-throbber, .ajax-progress-fullscreen').first()
    .waitFor({ state: 'detached', timeout: 30_000 }).catch(() => {});
}

const storageState = process.env.E2E_STORAGE_STATE ? JSON.parse(process.env.E2E_STORAGE_STATE) : undefined;
test.use({ storageState });

test('popin : le template « Banner default » décrit l\'image mobile', async ({ page }, testInfo) => {
  const jsErrors: JsError[] = [];
  page.on('pageerror', (e) => jsErrors.push({ path: new URL(page.url()).pathname, message: e.message }));

  await test.step('Page en création, paragraphe Template', async () => {
    await page.goto('/en/node/add/vactory_page');
    await expect(page.getByRole('heading', { name: /Create Page/ })).toBeVisible();
    const paraTitle = page.locator('[name="field_vactory_paragraphs[0][subform][field_vactory_title][0][value]"]');
    if (!(await paraTitle.count())) {
      await page.locator('[name="field_vactory_paragraphs_vactory_component_add_more"]').click();
      await waitAjax(page);
    }
    await expect(paraTitle).toBeVisible();
  });

  await test.step('Popin : choisir « Banner default »', async () => {
    await page.getByRole('link', { name: 'Choose template' }).click();
    const dialog = topDialog(page);
    await expect(dialog).toBeVisible();
    await dialog.locator('.horizontal-tabs-list a', { hasText: TEMPLATE_TAB }).click();
    await dialog.locator('.form-item--template')
      .filter({ has: page.locator('.template-name', { hasText: TEMPLATE_NAME }) })
      .locator('label').click();
    await dialog.locator('.ui-dialog-buttonpane').getByRole('button', { name: 'Next' }).click();
    await waitAjax(page);
  });

  await test.step('Groupe « Banner » : description de l\'image mobile', async () => {
    const dialog = topDialog(page);
    const group = dialog.locator('[data-drupal-selector="edit-components-0-group-banner"]');
    await expect(group).toBeAttached();
    if (!(await group.evaluate((el) => (el as HTMLDetailsElement).open))) {
      await group.locator('summary').first().click();
    }
    // Le champ image (médiathèque) : sélecteur suffixé d'un hachage.
    const mobile = group.locator('[data-drupal-selector^="edit-components-0-group-banner-image-mobile"][data-drupal-selector$="-wrapper"]');
    await expect(mobile).toBeVisible();
    const file = testInfo.outputPath('popin-banner-default.png');
    await page.screenshot({ path: file });
    await testInfo.attach('popin-banner-default', { path: file, contentType: 'image/png' });
    await expect(mobile).toContainText(MOBILE_DESCRIPTION);
  });

  expect(jsErrors, 'erreurs JavaScript non attrapées').toEqual([]);
});
