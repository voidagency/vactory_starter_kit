import { execFileSync } from 'node:child_process';
import { test, expect } from '@playwright/test';

/**
 * Langues d'un paragraphe collé par le presse-papiers des paragraphes
 * (Redmine #73135).
 *
 * Un paragraphe collé gardait toutes les traductions de sa source, même celles
 * des langues que la page n'a pas. Le parcours prépare par drush une page
 * source dont le paragraphe a une traduction française et une page cible en
 * anglais seulement, colle le paragraphe par le bouton « Paste » du
 * formulaire de la page cible (le bouton « Copy » met l'id du paragraphe dans
 * le localStorage), puis lit les langues du paragraphe collé : anglais
 * seulement. Les pages sont supprimées à la fin.
 */

function drush(args: string[]): string {
  const [bin, ...pre] = (process.env.E2E_DRUSH as string).split(' ').filter(Boolean);
  return execFileSync(bin, [...pre, ...args], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }).trim();
}

function php(code: string): string {
  return drush(['php:eval', code]);
}

const storageState = process.env.E2E_STORAGE_STATE ? JSON.parse(process.env.E2E_STORAGE_STATE) : undefined;
test.use({ storageState });

const created: string[] = [];
let source = { nid: '', pid: '' };
let target = '';

test.beforeAll(() => {
  test.skip(!process.env.E2E_DRUSH, 'E2E_DRUSH absent (lancer par run.sh)');
  const active = drush(['pm:list', '--status=enabled', '--type=module', '--field=name']).split('\n');
  for (const module of ['language', 'vactory_paragraph_clipboard']) {
    if (!active.includes(module)) drush(['pm:install', module, '-y']);
  }
  php(`if (!\\Drupal\\language\\Entity\\ConfigurableLanguage::load('fr')) { \\Drupal\\language\\Entity\\ConfigurableLanguage::createFromLangcode('fr')->save(); }`);
  const run = `${Date.now()}`;
  source = JSON.parse(php(`
    $p = \\Drupal\\paragraphs\\Entity\\Paragraph::create(['type' => 'vactory_component', 'langcode' => 'en', 'field_vactory_title' => 'E2E 73135 EN']);
    $p->addTranslation('fr', ['field_vactory_title' => 'E2E 73135 FR']);
    $p->save();
    $n = \\Drupal\\node\\Entity\\Node::create(['type' => 'vactory_page', 'langcode' => 'en', 'title' => 'E2E 73135 source ${run}', 'status' => 1, 'field_vactory_paragraphs' => [$p]]);
    $n->addTranslation('fr', ['title' => 'E2E 73135 source FR ${run}']);
    $n->save();
    echo json_encode(['nid' => (string) $n->id(), 'pid' => (string) $p->id()]);
  `));
  created.push(source.nid);
  target = php(`
    $n = \\Drupal\\node\\Entity\\Node::create(['type' => 'vactory_page', 'langcode' => 'en', 'title' => 'E2E 73135 cible ${run}', 'status' => 1]);
    $n->save();
    echo $n->id();
  `);
  created.push(target);
});

test.afterAll(() => {
  if (process.env.E2E_DRUSH && created.length) drush(['entity:delete', 'node', created.join(',')]);
});

test('paragraphe collé : seulement les langues de la page cible', async ({ page }) => {
  await page.goto(`/en/node/${target}/edit`);
  await page.evaluate((pid) => localStorage.setItem('paragraphToCopy', pid), source.pid);
  await page.reload();

  const paste = page.locator('.paragraph-clipboard-paste').first();
  await expect(paste, 'bouton « Paste »').toBeVisible();
  const answer = page.waitForResponse((r) => r.url().includes('/ajax/paragraph-clipboard/paste'));
  await paste.click();
  expect((await answer).status(), 'réponse du collage').toBe(200);
  await page.waitForLoadState('load');

  const languages = JSON.parse(php(`
    $n = \\Drupal::entityTypeManager()->getStorage('node')->loadUnchanged(${target});
    $p = $n->get('field_vactory_paragraphs')->entity;
    echo json_encode($p ? array_keys($p->getTranslationLanguages()) : NULL);
  `));
  expect(languages, 'langues du paragraphe collé').toEqual(['en']);

  // La source garde sa traduction.
  const sourceLanguages = JSON.parse(php(`echo json_encode(array_keys(\\Drupal\\paragraphs\\Entity\\Paragraph::load(${source.pid})->getTranslationLanguages()));`));
  expect(sourceLanguages).toEqual(['en', 'fr']);
});
