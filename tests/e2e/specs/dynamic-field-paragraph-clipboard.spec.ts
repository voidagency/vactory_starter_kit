import { test, expect } from '@playwright/test';
import {
  capturer, chooseTemplate, cleanupContent, fixtureScript, newPage, nidByTitle, phpJson, reopenTemplate,
  requireDrush, savePage, saveTemplate, storageState, topDialog, waitAjax, watch, type Watcher,
} from '../lib/dynamic-field';

/**
 * Parcours : copier-coller d'un paragraphe à champ dynamique d'une page à une
 * autre (vactory_paragraph_clipboard, Redmine #73141).
 *
 * 1. Page source : paragraphe « E2E all fields » (fixtures/dynamic-field-setup.php)
 *    rempli par la popin ; page cible : un paragraphe vide de template.
 * 2. Formulaire de la source : icône « copier » du paragraphe ; formulaire de la
 *    cible : « Paste » ; la page se recharge.
 * 3. En base (dernière révision ; sous modération, le collage crée une
 *    révision dans l'état par défaut) : un paragraphe de plus sur la cible,
 *    nouvel identifiant, même champ dynamique ; révision rendue avec la valeur
 *    copiée.
 * 4. Source modifiée par la popin : la copie ne change pas.
 * Module activé le temps du parcours s'il ne l'était pas ; pages supprimées.
 */

const RUN = `${Date.now()}`;
const PREFIX = `e2e-df-clip-${RUN}`;
let widgetId = '';
let enabled: string[] = [];
const createdNids: string[] = [];
let w: Watcher;

test.use({ storageState });

test.beforeAll(() => {
  requireDrush();
  widgetId = fixtureScript<{ widgets: Record<string, string> }>('dynamic-field-setup.php').widgets.e2e_all_fields;
  enabled = fixtureScript<{ enabled: string[] }>('dynamic-field-modules.php', ['enable', 'vactory_paragraph_clipboard']).enabled;
});

test.afterAll(() => {
  if (!process.env.E2E_DRUSH) return;
  cleanupContent(createdNids, PREFIX);
  if (enabled.length) fixtureScript('dynamic-field-modules.php', ['restore', enabled.join(',')]);
  fixtureScript('dynamic-field-cleanup.php');
});

test.beforeEach(({ page }) => {
  w = watch(page);
});

test.afterEach(({}, testInfo) => {
  w.judge(testInfo);
});

function paragraphs(nid: string): { id: string; widget_id: string; title: string }[] {
  return phpJson(
    `$s = \\Drupal::entityTypeManager()->getStorage('node'); $n = $s->loadRevision($s->getLatestRevisionId(${Number(nid)})); $out = [];`
    + ` foreach ($n->get('field_vactory_paragraphs')->referencedEntities() as $p) { $f = $p->hasField('field_vactory_component') ? $p->get('field_vactory_component') : NULL;`
    + ` $d = $f && $f->widget_data ? json_decode($f->widget_data, TRUE) : [];`
    + ` $out[] = ['id' => (string) $p->id(), 'widget_id' => (string) ($f?->widget_id ?? ''), 'title' => (string) ($d['0']['title'] ?? '')]; } echo json_encode($out);`,
  );
}

test('copier-coller : le paragraphe et son champ dynamique sont dupliqués sur une autre page', async ({ page }, testInfo) => {
  const capture = capturer(page, testInfo);
  const source = `E2E DF source ${RUN}`;
  const target = `E2E DF cible ${RUN}`;
  const value = `E2E valeur copiée ${RUN}`;
  let sourceNid = '';
  let targetNid = '';

  await test.step('Pages source (champ rempli) et cible', async () => {
    await newPage(page, source, `E2E paragraphe source ${RUN}`);
    await chooseTemplate(page, 'E2E', /E2E all fields$/);
    await topDialog(page).locator('[name="components[0][title]"]').fill(value);
    await saveTemplate(page, widgetId);
    await savePage(page, source, 'created');
    sourceNid = nidByTitle(source);
    createdNids.push(sourceNid);
    await newPage(page, target, `E2E paragraphe cible ${RUN}`);
    await savePage(page, target, 'created');
    targetNid = nidByTitle(target);
    createdNids.push(targetNid);
  });

  const before = paragraphs(targetNid);

  await test.step('Copier sur la source, coller sur la cible', async () => {
    await page.goto(`/en/node/${sourceNid}/edit`);
    const copy = page.locator('.paragraph-clipboard-copy').first();
    await expect(copy).toBeVisible();
    await copy.click();
    await expect(page.locator('.paragraph-clipboard-toast')).toContainText('copied successfully');
    await page.goto(`/en/node/${targetNid}/edit`);
    const paste = page.locator('.paragraph-clipboard-paste').first();
    await expect(paste).toBeVisible();
    await Promise.all([
      page.waitForResponse((r) => r.url().includes('/ajax/paragraph-clipboard/paste') && r.request().method() === 'POST'),
      paste.click(),
    ]).then(([r]) => expect(r.status(), 'collage accepté').toBe(200));
    await page.waitForLoadState('load');
    await waitAjax(page);
    await capture('cible-apres-collage');
  });

  await test.step('Base et page rendue : paragraphe dupliqué avec son champ dynamique', async () => {
    const after = paragraphs(targetNid);
    expect(after.length).toBe(before.length + 1);
    const copied = after[after.length - 1];
    const original = paragraphs(sourceNid)[0];
    expect(copied.widget_id).toBe(widgetId);
    expect(copied.title).toBe(value);
    expect(copied.id, 'nouveau paragraphe, pas une référence au paragraphe source').not.toBe(original.id);
    // Sous modération, le collage crée une révision dans l'état par défaut
    // (brouillon) : dernière révision, onglet « Latest version ».
    const moderated = phpJson<{ m: boolean }>(`echo json_encode(['m' => \\Drupal::moduleHandler()->moduleExists('content_moderation') && \\Drupal::service('content_moderation.moderation_information')->isModeratedEntity(\\Drupal\\node\\Entity\\Node::load(${Number(targetNid)}))]);`).m;
    const res = await page.goto(moderated ? `/en/node/${targetNid}/latest` : `/en/node/${targetNid}`);
    expect(res?.status()).toBe(200);
    await expect(page.locator('.e2e-all-fields [data-e2e="title"]').first()).toHaveText(value);
    await w.noErrorOnScreen('cible rendue');
  });

  await test.step('Source modifiée : la copie ne change pas', async () => {
    await reopenTemplate(page, `/en/node/${sourceNid}/edit`);
    await topDialog(page).locator('[name="components[0][title]"]').fill(`${value} modifiée`);
    await saveTemplate(page, widgetId);
    await savePage(page, source, 'updated');
    const copied = paragraphs(targetNid).pop()!;
    expect(copied.title).toBe(value);
  });
});
