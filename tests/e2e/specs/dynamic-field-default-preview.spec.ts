import { execFileSync } from 'node:child_process';
import { test, expect, type Page, type Locator } from '@playwright/test';

/**
 * Parcours contributeur : un template sans static.html.twig posé avec « Auto
 * populate » (Redmine #72725).
 *
 * Template utilisé : « DF: Temoignage rating » (vactory_dynamic_field_default,
 * widget 33), sans static.html.twig. Avant le correctif, la page affichait
 * l'alerte « Static template doesn't exist for the widget … ! ». Elle affiche
 * l'aperçu par défaut : le nom du template et le badge « Static template to
 * adapt ». La page de démo du template (/vactory/templates/view/…) aussi.
 *
 * « Auto populate » est une option du champ dynamique (inactive par défaut) :
 * activée par drush le temps du test (E2E_DRUSH, donné par run.sh), puis remise.
 */

const TEMPLATE_TAB = 'Testimonials';
const WIDGET_ID = 'vactory_default:33';
const WIDGET_NAME = 'DF: Temoignage rating';
const BADGE = 'Static template to adapt';
const ALERT = "Static template doesn't exist";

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

// Toute erreur JavaScript non attrapée fait échouer le test (même règle que
// page-dynamic-field.spec.ts, sans erreur connue à ce jour).
const jsErrors: string[] = [];
let autoPopulateBefore: string | null = null;
// Page créée, supprimée à la fin avec ses paragraphes (Redmine #73160 : elle
// restait sur le site).
let createdNid = '';

test.beforeAll(() => {
  test.skip(!process.env.E2E_DRUSH, 'E2E_DRUSH absent (lancer par run.sh) : « Auto populate » non activable');
  autoPopulateBefore = drush(['config:get', 'vactory_dynamic_field.settings', 'auto_populate', '--format=string']);
  drush(['config:set', 'vactory_dynamic_field.settings', 'auto_populate', '1', '-y']);
});

test.afterAll(() => {
  if (createdNid) {
    drush(['php:eval', `if ($n = \\Drupal\\node\\Entity\\Node::load(${Number(createdNid)})) { foreach ($n->get('field_vactory_paragraphs')->referencedEntities() as $p) { $p->delete(); } $n->delete(); }`]);
  }
  if (autoPopulateBefore !== null) {
    const value = ['1', 'true'].includes(autoPopulateBefore) ? '1' : '0';
    drush(['config:set', 'vactory_dynamic_field.settings', 'auto_populate', value, '-y']);
  }
});

test.afterEach(async () => {
  for (const e of jsErrors) console.error(`[erreur JS] ${e}`);
  expect(jsErrors, 'erreurs JavaScript non attrapées pendant le parcours').toEqual([]);
});

test('contributeur : template sans static.html.twig avec « Auto populate » : nom et badge, pas d\'alerte', async ({ page }, testInfo) => {
  const run = `${Date.now()}`;
  const pageTitle = `E2E page DF aperçu ${run}`;

  page.on('pageerror', (e) => jsErrors.push(`${new URL(page.url()).pathname} : ${e.message}`));

  let shot = 0;
  const capture = async (name: string) => {
    shot += 1;
    const file = testInfo.outputPath(`${String(shot).padStart(2, '0')}-${name}.png`);
    await page.screenshot({ path: file });
    await testInfo.attach(`${String(shot).padStart(2, '0')}-${name}`, { path: file, contentType: 'image/png' });
  };

  /** L'aperçu par défaut, sans l'alerte. */
  const expectDefaultPreview = async (scope: Locator) => {
    const preview = scope.locator('.df-default-preview').first();
    await expect(preview).toContainText(WIDGET_NAME);
    await expect(preview.locator('.badge')).toHaveText(BADGE);
    await expect(scope).not.toContainText(ALERT);
  };

  await test.step('Nouvelle page, paragraphe Template', async () => {
    await page.goto('/en/node/add/vactory_page');
    await expect(page.getByRole('heading', { name: /Create Page/ })).toBeVisible();
    await page.locator('[name="title[0][value]"]').fill(pageTitle);
    await page.getByLabel('Page description', { exact: true }).fill(`E2E description ${run}`);
    const paraTitleInput = page.locator('[name="field_vactory_paragraphs[0][subform][field_vactory_title][0][value]"]');
    if (!(await paraTitleInput.count())) {
      await page.locator('[name="field_vactory_paragraphs_vactory_component_add_more"]').click();
      await waitAjax(page);
    }
    await paraTitleInput.fill(`E2E paragraphe ${run}`);
  });

  await test.step('Popin : template sans static.html.twig, « Auto populate », Next', async () => {
    await page.getByRole('link', { name: 'Choose template' }).click();
    const dialog = topDialog(page);
    await expect(dialog).toBeVisible();
    await dialog.locator('input[name="auto_populate"]').check();
    await dialog.locator('.horizontal-tabs-list a', { hasText: TEMPLATE_TAB }).click();
    // Le template figure aussi dans l'onglet « All » (caché) : prendre celui de
    // l'onglet ouvert.
    await dialog.locator('.form-item--template:visible')
      .filter({ has: page.locator(`input[type="radio"][value="${WIDGET_ID}"]`) })
      .locator('label').click();
    await capture('popin-auto-populate');
    await dialogButton(dialog, 'Next').click();
    await waitAjax(page);
    // « Auto populate » : la popin se ferme, le widget du champ est rempli.
    await expect(page.locator('.ui-dialog:visible')).toHaveCount(0);
    expect(await page.locator('input[data-dynamic-widget-id]').first().inputValue()).toBe(WIDGET_ID);
    expect(await page.locator('input[data-dynamic-widget-value]').first().inputValue()).toContain('"auto-populate":true');
  });

  let nid = '';
  await test.step('Enregistrer la page (publiée)', async () => {
    const state = page.locator('select[name="moderation_state[0][state]"]');
    const status = page.locator('input[name="status[value]"]');
    if (await state.count()) await state.selectOption({ label: 'Published' });
    else {
      await expect(status, 'case « Published » du formulaire de nœud').toHaveCount(1);
      await status.check();
    }
    await page.locator('#edit-submit, #edit-gin-sticky-actions input[value="Save"]').first().click();
    await expect(page.locator('[role="contentinfo"], .messages--status, [data-drupal-messages]').first())
      .toContainText(`Page ${pageTitle} has been created.`);
    nid = drush(['sql:query', `SELECT nid FROM node_field_data WHERE title = '${pageTitle}' AND type='vactory_page'`]);
    expect(nid, 'nid de la page créée').toMatch(/^\d+$/);
    createdNid = nid;
  });

  await test.step('Page rendue : nom du template et badge, pas d\'alerte', async () => {
    const res = await page.goto(`/en/node/${nid}`);
    expect(res?.status()).toBe(200);
    await expectDefaultPreview(page.locator('body'));
    await page.locator('.df-default-preview').first().scrollIntoViewIfNeeded();
    await capture('page-apercu-par-defaut');
  });

  await test.step('Page de démo du template : même aperçu', async () => {
    const res = await page.goto(`/en/vactory/templates/view/${encodeURIComponent(WIDGET_ID)}`);
    expect(res?.status()).toBe(200);
    await expectDefaultPreview(page.locator('body'));
    await expect(page.locator('body')).not.toContainText('Template non disponible');
    await capture('demo-apercu-par-defaut');
  });
});
