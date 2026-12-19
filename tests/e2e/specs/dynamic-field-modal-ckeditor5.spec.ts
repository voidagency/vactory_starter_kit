import { test, expect, type Page, type Locator } from '@playwright/test';

/**
 * Popin Dynamic Field : recherche d'un template, puis champ texte formaté
 * (CKEditor 5) du template « Banner default » (vactory_banner:default).
 *
 * Couvre `form-modal.js` (vactory_dynamic_field) après le retrait de sa
 * branche CKEditor 4 et le script CKEditor 4 que vactory_core attachait à
 * chaque page d'administration (Redmine #72975) : la recherche filtre les
 * templates, l'éditeur CKEditor 5 de la popin s'ouvre et se remplit, aucune
 * erreur JavaScript. Le parcours n'enregistre rien.
 */

const TEMPLATE_TAB = 'Banners';
const TEMPLATE_NAME = /Banner default$/;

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

test('popin : recherche de template et champ CKEditor 5, sans code CKEditor 4', async ({ page }, testInfo) => {
  const jsErrors: JsError[] = [];
  page.on('pageerror', (e) => jsErrors.push({ path: new URL(page.url()).pathname, message: e.message }));
  const text = `E2E CKEditor 5 ${Date.now()}`;

  await test.step('Page en création : plus de script CKEditor 4, paragraphe Template', async () => {
    await page.goto('/en/node/add/vactory_page');
    await expect(page.getByRole('heading', { name: /Create Page/ })).toBeVisible();
    // Le comportement du script CKEditor 4 de vactory_core n'est plus chargé.
    expect(await page.evaluate(() => typeof (window as any).Drupal.behaviors.dcustomCKEditorConfig)).toBe('undefined');
    const paraTitle = page.locator('[name="field_vactory_paragraphs[0][subform][field_vactory_title][0][value]"]');
    if (!(await paraTitle.count())) {
      await page.locator('[name="field_vactory_paragraphs_vactory_component_add_more"]').click();
      await waitAjax(page);
    }
    await expect(paraTitle).toBeVisible();
  });

  await test.step('Popin : la recherche filtre les templates', async () => {
    await page.getByRole('link', { name: 'Choose template' }).click();
    const dialog = topDialog(page);
    await expect(dialog).toBeVisible();
    await dialog.locator('.horizontal-tabs-list a', { hasText: TEMPLATE_TAB }).click();
    const panel = dialog.locator('.horizontal-tabs-pane:visible, details:visible').filter({ has: page.locator('.template-filter') }).last();
    const templates = panel.locator('.form-item--template');
    const total = await templates.count();
    expect(total, 'templates de l\'onglet').toBeGreaterThan(1);
    await panel.locator('.template-filter').fill('banner default');
    await expect(templates.filter({ visible: true })).toHaveCount(1);
    await expect(templates.filter({ visible: true }).locator('.template-name')).toHaveText(TEMPLATE_NAME);
    await templates.filter({ visible: true }).locator('label').click();
    await dialog.locator('.ui-dialog-buttonpane').getByRole('button', { name: 'Next' }).click();
    await waitAjax(page);
  });

  await test.step('Popin : champ CKEditor 5 du template', async () => {
    const dialog = topDialog(page);
    const editable = dialog.locator('.ck-editor__editable').first();
    await expect(editable).toBeAttached();
    // Ouvrir le groupe repliable qui contient l'éditeur.
    await editable.evaluate((el) => {
      for (let d = el.closest('details'); d; d = d.parentElement?.closest('details') ?? null) {
        (d as HTMLDetailsElement).open = true;
      }
    });
    await expect(editable).toBeVisible();
    await editable.click();
    await page.keyboard.type(text);
    await expect(editable).toContainText(text);
    expect(await page.evaluate(() => typeof (window as any).CKEDITOR)).toBe('undefined');
    const file = testInfo.outputPath('popin-ckeditor5.png');
    await page.screenshot({ path: file });
    await testInfo.attach('popin-ckeditor5', { path: file, contentType: 'image/png' });
  });

  expect(jsErrors, 'erreurs JavaScript non attrapées').toEqual([]);
});
