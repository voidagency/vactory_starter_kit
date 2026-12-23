import { execFileSync } from 'node:child_process';
import { test, expect, type Page, type Locator } from '@playwright/test';

/**
 * Réglages JSON:API d'un champ dynamique qu'un webmaster ne peut pas changer
 * (Redmine #73134).
 *
 * Les réglages qui décident de la requête d'un élément `json_api_collection`
 * (ressource, filtres, file, vocabulaires, identifiant, cache) étaient masqués
 * en CSS seulement pour un compte sans « administer field views dynamic field
 * settings » : une valeur envoyée était enregistrée. Le parcours, lancé avec
 * un compte webmaster (`E2E_USER=<compte webmaster> tests/e2e/run.sh …`),
 * ouvre le template « Three Columns » de vactory_news, réactive et modifie
 * les filtres masqués comme le ferait un navigateur trafiqué, enregistre la
 * page, puis lit la valeur enregistrée : les filtres du template sont gardés.
 * Avec un compte administrateur, les réglages sont visibles : le parcours est
 * ignoré.
 */

const TEMPLATE_TAB = 'News';
const WIDGET_ID = 'vactory_news:three-columns';
const TAMPERED = 'fields[user--user]=name,mail';

function drush(args: string[]): string {
  const [bin, ...pre] = (process.env.E2E_DRUSH as string).split(' ').filter(Boolean);
  return execFileSync(bin, [...pre, ...args], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }).trim();
}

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

const storageState = process.env.E2E_STORAGE_STATE ? JSON.parse(process.env.E2E_STORAGE_STATE) : undefined;
test.use({ storageState });

let nid: string | null = null;

test.beforeAll(() => {
  test.skip(!process.env.E2E_DRUSH, 'E2E_DRUSH absent (lancer par run.sh)');
  const active = drush(['pm:list', '--status=enabled', '--type=module', '--field=name']).split('\n');
  if (!active.includes('vactory_news')) drush(['pm:install', 'vactory_news', '-y']);
});

test.afterAll(() => {
  if (nid && process.env.E2E_DRUSH) drush(['entity:delete', 'node', nid]);
});

test('webmaster : les filtres JSON:API masqués ne sont pas enregistrés', async ({ page }) => {
  const run = `${Date.now()}`;
  await page.goto('/en/node/add/vactory_page');
  await expect(page.getByRole('heading', { name: /Create Page/ })).toBeVisible();
  await page.locator('[name="title[0][value]"]').fill(`E2E page JSON:API verrouillé ${run}`);
  const paraTitleInput = page.locator('[name="field_vactory_paragraphs[0][subform][field_vactory_title][0][value]"]');
  if (!(await paraTitleInput.count())) {
    await page.locator('[name="field_vactory_paragraphs_vactory_component_add_more"]').click();
    await waitAjax(page);
  }
  await paraTitleInput.fill(`E2E paragraphe ${run}`);

  await page.getByRole('link', { name: 'Choose template' }).click();
  const dialog = topDialog(page);
  await dialog.locator('.horizontal-tabs-list a', { hasText: TEMPLATE_TAB }).click();
  await dialog.locator('.form-item--template:visible')
    .filter({ has: page.locator(`input[type="radio"][value="${WIDGET_ID}"]`) })
    .locator('label').click();
  await dialogButton(dialog, 'Next').click();
  await waitAjax(page);

  const df = topDialog(page);
  const filters = df.locator('textarea[name$="[collection][filters]"]');
  await expect(filters).toHaveCount(1);
  test.skip(await filters.isVisible(), 'compte administrateur des réglages : lancer avec E2E_USER=<webmaster>');
  await expect(filters, 'filtres masqués et désactivés').toBeDisabled();

  // Navigateur trafiqué : le champ est réactivé et modifié avant l'envoi.
  await filters.evaluate((el, value) => {
    const area = el as HTMLTextAreaElement;
    area.disabled = false;
    area.value = value;
  }, TAMPERED);
  await dialogButton(df, 'Save template').click();
  await waitAjax(page);
  await page.locator('#edit-submit, [data-drupal-selector="edit-submit"]').first().click();
  await expect(page.locator('.messages--status, [role="contentinfo"]')).toContainText(/has been created/);

  nid = drush(['php:eval', `$ids = \\Drupal::entityQuery('node')->accessCheck(FALSE)->condition('title', 'E2E page JSON:API verrouillé ${run}')->execute(); echo $ids ? reset($ids) : '';`]) || null;
  expect(nid, 'page enregistrée').toBeTruthy();
  const stored = drush(['php:eval', `$p = \\Drupal\\node\\Entity\\Node::load(${nid})->get('field_vactory_paragraphs')->entity; echo $p->get('field_vactory_component')->widget_data;`]);
  expect(stored, 'filtre envoyé non enregistré').not.toContain('user--user');
});
