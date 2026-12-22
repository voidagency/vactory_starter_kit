import { test, expect, type Page, type Locator } from '@playwright/test';

/**
 * Parcours contributeur : « Add one more » et « Remove » dans la popin Dynamic
 * Field d'un template multiple, avec un champ requis encore vide (Redmine
 * #72708).
 *
 * Template utilisé : « Cards » (vactory_dynamic_field_default, widget 61) :
 * multiple, image et titre de carte requis, titre de section (champ commun).
 *
 * Avant le correctif, « Add one more » validait tout le formulaire : avec
 * l'image de la carte 1 vide, aucun composant n'était ajouté et l'erreur allait
 * dans un conteneur absent de la popin (rien à l'écran).
 *
 * « Remove » renumérotait les poids d'après la position des composants :
 * l'ordre choisi par les poids avant le clic était perdu (Redmine #73136).
 *
 * Données : la page n'est jamais enregistrée (rien en base, aucun média
 * envoyé) ; rien à nettoyer.
 */

const TEMPLATE_TAB = 'Animated DFs';
const WIDGET_ID = 'vactory_default:61';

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

/** Titre de carte du composant i (components[i][title]). */
function cardTitle(dialog: Locator, i: number): Locator {
  return dialog.locator(`input[name="components[${i}][title]"]`);
}

/** Composants de la popin : un champ de poids (_weight) par composant d'un template multiple. */
function componentRows(dialog: Locator): Locator {
  return dialog.locator('input[name^="components["][name$="][_weight]"]');
}

const storageState = process.env.E2E_STORAGE_STATE ? JSON.parse(process.env.E2E_STORAGE_STATE) : undefined;
test.use({ storageState });

// Toute erreur JavaScript non attrapée fait échouer le test (même règle que
// page-dynamic-field.spec.ts, sans erreur connue à ce jour).
const jsErrors: string[] = [];

test.afterEach(async () => {
  for (const e of jsErrors) console.error(`[erreur JS] ${e}`);
  expect(jsErrors, 'erreurs JavaScript non attrapées pendant le parcours').toEqual([]);
});

test('contributeur : « Add one more » et « Remove » d\'un template multiple avec un champ requis vide', async ({ page }, testInfo) => {
  const run = `${Date.now()}`;
  const sectionTitle = `E2E section ${run}`;
  const card1Title = `E2E carte 1 ${run}`;

  page.on('pageerror', (e) => jsErrors.push(`${new URL(page.url()).pathname} : ${e.message}`));

  let shot = 0;
  const capture = async (name: string) => {
    shot += 1;
    const file = testInfo.outputPath(`${String(shot).padStart(2, '0')}-${name}.png`);
    await page.screenshot({ path: file });
    await testInfo.attach(`${String(shot).padStart(2, '0')}-${name}`, { path: file, contentType: 'image/png' });
  };

  /** Valeurs saisies toujours là, et nombre de composants attendu. */
  const expectState = async (count: number) => {
    const df = topDialog(page);
    await expect(componentRows(df)).toHaveCount(count);
    await expect(df.locator('input[name="components[extra_field][title]"]')).toHaveValue(sectionTitle);
    await expect(cardTitle(df, 0)).toHaveValue(card1Title);
  };

  await test.step('Nouvelle page, paragraphe Template', async () => {
    await page.goto('/en/node/add/vactory_page');
    await expect(page.getByRole('heading', { name: /Create Page/ })).toBeVisible();
    await page.locator('[name="title[0][value]"]').fill(`E2E page DF add one more ${run}`);
    const paraTitleInput = page.locator('[name="field_vactory_paragraphs[0][subform][field_vactory_title][0][value]"]');
    if (!(await paraTitleInput.count())) {
      await page.locator('[name="field_vactory_paragraphs_vactory_component_add_more"]').click();
      await waitAjax(page);
    }
    await paraTitleInput.fill(`E2E paragraphe ${run}`);
  });

  await test.step('Popin : template « Cards » (multiple, image et titre requis)', async () => {
    await page.getByRole('link', { name: 'Choose template' }).click();
    const dialog = topDialog(page);
    await expect(dialog).toBeVisible();
    await dialog.locator('.horizontal-tabs-list a', { hasText: TEMPLATE_TAB }).click();
    // Le template figure aussi dans l'onglet « All » (caché) : prendre celui de
    // l'onglet ouvert.
    await dialog.locator('.form-item--template:visible')
      .filter({ has: page.locator(`input[type="radio"][value="${WIDGET_ID}"]`) })
      .locator('label').click();
    await dialogButton(dialog, 'Next').click();
    await waitAjax(page);
    const df = topDialog(page);
    await expect(cardTitle(df, 0)).toBeVisible();
    await df.locator('input[name="components[extra_field][title]"]').fill(sectionTitle);
    await cardTitle(df, 0).fill(card1Title);
    await expectState(1);
  });

  await test.step('« Add one more » deux fois, image de la carte 1 vide : 3 composants, aucun message', async () => {
    for (const expected of [2, 3]) {
      const df = topDialog(page);
      await df.getByRole('button', { name: 'Add one more' }).click();
      await waitAjax(page);
      await expect(componentRows(topDialog(page)), `composants après « Add one more » (${expected - 1})`).toHaveCount(expected);
    }
    await expectState(3);
    await expect(topDialog(page).locator('[role="alert"], .messages--error')).toHaveCount(0);
    await capture('trois-composants');
  });

  await test.step('« Save template » : refus, messages des champs requis dans la popin, valeurs gardées', async () => {
    await dialogButton(topDialog(page), 'Save template').click();
    await waitAjax(page);
    const df = topDialog(page);
    await expect(df).toContainText('Card image field is required.');
    await expect(df).toContainText('Card title field is required.');
    await expectState(3);
    await capture('save-refuse');
  });

  await test.step('« Remove » du composant 3 : 2 composants', async () => {
    await topDialog(page).locator('[name="remove_component_2"]').click();
    await waitAjax(page);
    await expectState(2);
    await capture('composant-3-retire');
  });

  await test.step('Poids changés puis « Remove » : l\'ordre choisi est gardé (Redmine #73136)', async () => {
    let df = topDialog(page);
    await df.getByRole('button', { name: 'Add one more' }).click();
    await waitAjax(page);
    df = topDialog(page);
    await expect(componentRows(df)).toHaveCount(3);
    const card2Title = `E2E carte 2 ${run}`;
    const card3Title = `E2E carte 3 ${run}`;
    await cardTitle(df, 1).fill(card2Title);
    await cardTitle(df, 2).fill(card3Title);
    // Ordre choisi par les poids : carte 2, carte 3, puis carte 1.
    await df.locator('[name="components[0][_weight]"]').fill('3');
    await df.locator('[name="components[1][_weight]"]').fill('1');
    await df.locator('[name="components[2][_weight]"]').fill('2');
    // Carte 2 retirée : carte 3 reste avant carte 1.
    await df.locator('[name="remove_component_1"]').click();
    await waitAjax(page);
    df = topDialog(page);
    await expectState(2);
    await expect(cardTitle(df, 1)).toHaveValue(card3Title);
    await expect(df.locator('[name="components[0][_weight]"]')).toHaveValue('2');
    await expect(df.locator('[name="components[1][_weight]"]')).toHaveValue('1');
    await capture('poids-gardes-apres-retrait');
  });
});
