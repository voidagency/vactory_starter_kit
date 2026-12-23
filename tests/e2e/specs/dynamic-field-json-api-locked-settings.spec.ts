import { test, expect } from '@playwright/test';
import { dialogButton, drush, newPage, storageState, topDialog, waitAjax } from '../lib/dynamic-field';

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

test.use({ storageState });

let nid: string | null = null;
// Module activé par cette spec : remis dans son état d'avant à la fin, pour
// que les specs suivantes tournent sur le même site (Redmine #73238).
let newsInstalledHere = false;

test.beforeAll(() => {
  test.skip(!process.env.E2E_DRUSH, 'E2E_DRUSH absent (lancer par run.sh)');
  const active = drush(['pm:list', '--status=enabled', '--type=module', '--field=name']).split('\n');
  if (!active.includes('vactory_news')) {
    drush(['pm:install', 'vactory_news', '-y']);
    newsInstalledHere = true;
  }
});

test.afterAll(() => {
  if (!process.env.E2E_DRUSH) return;
  if (nid) drush(['entity:delete', 'node', nid]);
  if (newsInstalledHere) drush(['pm:uninstall', 'vactory_news', '-y']);
});

test('webmaster : les filtres JSON:API masqués ne sont pas enregistrés', async ({ page }) => {
  const run = `${Date.now()}`;
  // Champs requis du type de contenu (titre, « Page description »), puis
  // paragraphe Template (Redmine #73215).
  await newPage(page, `E2E page JSON:API verrouillé ${run}`, `E2E paragraphe ${run}`);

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
  // Messages du thème de la page affichée (front), comme savePage() de la bibliothèque.
  await expect(page.locator('[role="contentinfo"], .messages--status, [data-drupal-messages]').first()).toContainText(/has been created/);

  nid = drush(['php:eval', `$ids = \\Drupal::entityQuery('node')->accessCheck(FALSE)->condition('title', 'E2E page JSON:API verrouillé ${run}')->execute(); echo $ids ? reset($ids) : '';`]) || null;
  expect(nid, 'page enregistrée').toBeTruthy();
  const stored = drush(['php:eval', `$p = \\Drupal\\node\\Entity\\Node::load(${nid})->get('field_vactory_paragraphs')->entity; echo $p->get('field_vactory_component')->widget_data;`]);
  expect(stored, 'filtre envoyé non enregistré').not.toContain('user--user');
});
