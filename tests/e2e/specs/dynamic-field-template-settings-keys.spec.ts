import { test, expect, type Page, type Locator } from '@playwright/test';

/**
 * Popin du champ dynamique d'un template dont le settings.yml avait une clé
 * mal écrite (Redmine #72854).
 *
 * Template utilisé : « D14 - Testimonials » (vactory_dynamic_field_default,
 * widget 14). Son champ commun « Introduction » avait `lable` au lieu de
 * `label` : la popin du template échouait à l'affichage. Le parcours ouvre la
 * popin et vérifie le libellé du champ, sans enregistrer la page (rien en
 * base, rien à nettoyer).
 */

const TEMPLATE_TAB = 'Testimonials';
const WIDGET_ID = 'vactory_default:14';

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

test.afterEach(async () => {
  for (const e of jsErrors) console.error(`[erreur JS] ${e}`);
  expect(jsErrors, 'erreurs JavaScript non attrapées pendant le parcours').toEqual([]);
});

test('popin du template D14 : champ « Introduction » avec son libellé', async ({ page }) => {
  page.on('pageerror', (e) => jsErrors.push(`${new URL(page.url()).pathname} : ${e.message}`));

  await page.goto('/en/node/add/vactory_page');
  await expect(page.getByRole('heading', { name: /Create Page/ })).toBeVisible();
  const paraTitleInput = page.locator('[name="field_vactory_paragraphs[0][subform][field_vactory_title][0][value]"]');
  if (!(await paraTitleInput.count())) {
    await page.locator('[name="field_vactory_paragraphs_vactory_component_add_more"]').click();
    await waitAjax(page);
  }

  await page.getByRole('link', { name: 'Choose template' }).click();
  const dialog = topDialog(page);
  await expect(dialog).toBeVisible();
  await dialog.locator('.horizontal-tabs-list a', { hasText: TEMPLATE_TAB }).click();
  await dialog.locator('.form-item--template:visible')
    .filter({ has: page.locator(`input[type="radio"][value="${WIDGET_ID}"]`) })
    .locator('label').click();
  const step = page.waitForResponse((r) => r.request().method() === 'POST' && r.url().includes('/admin/config/modal_form'));
  await dialogButton(dialog, 'Next').click();
  expect((await step).status(), 'réponse de « Next »').toBe(200);
  await waitAjax(page);

  const df = topDialog(page);
  const intro = df.locator('textarea[name="components[extra_field][intro]"]');
  await expect(intro).toBeVisible();
  const id = await intro.getAttribute('id');
  await expect(df.locator(`label[for="${id}"]`)).toHaveText('Introduction');
});
