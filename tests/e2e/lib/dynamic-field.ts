import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { test, expect, request, type Page, type Locator, type TestInfo, type APIRequestContext } from '@playwright/test';

/**
 * Aides communes des parcours du champ dynamique (Redmine #73141).
 *
 * Les specs plus anciennes gardent leurs propres copies (aucun changement de
 * leur code ici) ; les nouvelles specs passent par ce fichier.
 */

/** Chemin des fixtures vu par drush dans l'instance (profil monté dans le site). */
export const FIXTURES = 'profiles/contrib/vactory_starter_kit/tests/e2e/fixtures';
export const FIXTURES_LOCAL = path.join(__dirname, '..', 'fixtures');

// ---------------------------------------------------------------------------
// Drush (run.sh donne E2E_DRUSH, ex. « scripts/stack/stack drush e2e »).
// ---------------------------------------------------------------------------
export function hasDrush(): boolean {
  return !!process.env.E2E_DRUSH;
}

export function drush(args: string[]): string {
  const cmd = process.env.E2E_DRUSH;
  if (!cmd) throw new Error('E2E_DRUSH manquant : lancer par ./run.sh <instance>.');
  const [bin, ...pre] = cmd.split(' ').filter(Boolean);
  return execFileSync(bin, [...pre, ...args], {
    encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'], maxBuffer: 64 * 1024 * 1024,
  }).trim();
}

/** `drush php:eval` dont la sortie est un objet JSON (texte avant le JSON ignoré). */
export function phpJson<T = any>(php: string): T {
  const out = drush(['php:eval', php]);
  const start = out.search(/[[{]/);
  if (start < 0) throw new Error(`php:eval sans JSON : ${out.slice(0, 500)}`);
  return JSON.parse(out.slice(start));
}

/** `drush php:script <fixture>` dont la sortie est un objet JSON. */
export function fixtureScript<T = any>(name: string, args: string[] = []): T {
  const out = drush(['php:script', `${FIXTURES}/${name}`, ...(args.length ? ['--', ...args] : [])]);
  const start = out.indexOf('{');
  if (start < 0) throw new Error(`${name} sans JSON : ${out.slice(0, 500)}`);
  return JSON.parse(out.slice(start));
}

/** Champ dynamique stocké (premier paragraphe vactory_component du nœud, langue donnée). */
export function storedDf(nid: string, langcode = 'en'): { widget_id: string; data: any; paragraph_id: string } {
  return phpJson(
    `$n = \\Drupal::entityTypeManager()->getStorage('node')->loadUnchanged(${Number(nid)});`
    + ` $n = $n->hasTranslation('${langcode}') ? $n->getTranslation('${langcode}') : $n;`
    + ` $p = NULL; foreach ($n->get('field_vactory_paragraphs')->referencedEntities() as $item) { if ($item->bundle() === 'vactory_component') { $p = $item; break; } }`
    + ` if ($p && $p->hasTranslation('${langcode}')) { $p = $p->getTranslation('${langcode}'); }`
    + ` $f = $p ? $p->get('field_vactory_component') : NULL;`
    + ` echo json_encode(['widget_id' => $f ? $f->widget_id : NULL, 'data' => $f ? json_decode($f->widget_data, TRUE) : NULL, 'paragraph_id' => $p ? (string) $p->id() : '']);`,
  );
}

/** Nœud d'une page par son titre (dernier créé). */
export function nidByTitle(title: string): string {
  const res = phpJson<{ nid: string }>(
    `$ids = \\Drupal::entityQuery('node')->accessCheck(FALSE)->condition('type', 'vactory_page')->condition('title', ${JSON.stringify(title)})->sort('nid', 'DESC')->range(0, 1)->execute();`
    + ` echo json_encode(['nid' => (string) (reset($ids) ?: '')]);`,
  );
  return res.nid;
}

/**
 * Supprime les nœuds (et leurs paragraphes), puis les médias et fichiers dont
 * le nom commence par `prefix`. `titleContains` : aussi les pages dont le
 * titre contient ce texte (page enregistrée mais pas encore notée par le
 * parcours, quand il s'est arrêté avant).
 */
export function cleanupContent(nids: string[], prefix: string, titleContains = '') {
  const byTitle = titleContains
    ? phpJson<{ nids: string[] }>(`echo json_encode(['nids' => array_values(\\Drupal::entityQuery('node')->accessCheck(FALSE)->condition('type', 'vactory_page')->condition('title', ${JSON.stringify(titleContains)}, 'CONTAINS')->execute())]);`).nids
    : [];
  const ids = [...new Set([...nids, ...byTitle.map(String)])].filter((n) => /^\d+$/.test(n)).join(',');
  drush(['php:eval',
    `foreach ([${ids}] as $nid) { if ($n = \\Drupal\\node\\Entity\\Node::load($nid)) { foreach ($n->get('field_vactory_paragraphs')->referencedEntities() as $p) { $p->delete(); } $n->delete(); } }`
    + ` $s = \\Drupal::entityTypeManager()->getStorage('media');`
    + ` foreach ($s->loadMultiple($s->getQuery()->accessCheck(FALSE)->condition('name', ${JSON.stringify(prefix)}, 'STARTS_WITH')->execute()) as $m) {`
    + ` $src = $m->getSource()->getConfiguration()['source_field'] ?? NULL; $file = $src && $m->hasField($src) ? $m->get($src)->entity : NULL; $m->delete(); $file?->delete(); }`
    + ` $fs = \\Drupal::entityTypeManager()->getStorage('file');`
    + ` foreach ($fs->getQuery()->accessCheck(FALSE)->condition('filename', ${JSON.stringify(prefix + '%')}, 'LIKE')->execute() as $fid) { $fs->load($fid)?->delete(); }`,
  ]);
}

/** Copie d'un fichier de fixture sous un nom unique (nom du média, nettoyage). */
export function uniqueFile(testInfo: TestInfo, source: string, name: string): string {
  const file = testInfo.outputPath(name);
  fs.mkdirSync(path.dirname(file), { recursive: true });
  fs.copyFileSync(path.join(FIXTURES_LOCAL, source), file);
  return file;
}

/** Fichier texte de test sous un nom unique. */
export function textFile(testInfo: TestInfo, name: string, contents: string): string {
  const file = testInfo.outputPath(name);
  fs.mkdirSync(path.dirname(file), { recursive: true });
  fs.writeFileSync(file, contents);
  return file;
}

// ---------------------------------------------------------------------------
// Erreurs : JavaScript non attrapées, messages PHP affichés, journal PHP.
// ---------------------------------------------------------------------------
export type KnownIssue = { id: string; message: RegExp; path?: RegExp };

/**
 * Erreurs connues, chacune avec son ticket Redmine. Le parcours les note
 * (annotations, sortie) sans échouer. Celles de l'éditeur du dashboard
 * (#73137) sont dans la spec de #73020, qui seule l'ouvre.
 */
export const KNOWN_JS_ERRORS: KnownIssue[] = [];
export const KNOWN_PHP_MESSAGES: KnownIssue[] = [
  // NodeQueueElement::processElement() : à chaque reconstruction AJAX de la
  // popin (« Add one more », enregistrement), la valeur saisie des pages est
  // la chaîne de l'autocomplétion, parcourue comme un tableau : « foreach()
  // argument must be of type array|object, string given ». Trouvé par
  // dynamic-field-node-queue (Redmine #73160). Redmine #73229.
  { id: '#73229', message: /NodeQueueElement::processElement\(\) \(line 85 /, path: /^journal php$/ },
];

/** Message PHP rendu dans une page ou une réponse AJAX (error_level verbose ou some). */
const PHP_MESSAGE = /(?:<em class="placeholder">|\b)(Warning|Deprecated|Notice|User warning|User notice|User deprecated|Fatal error|TypeError|Error)<\/em>: (.{0,300})|\b(Warning|Deprecated|Notice): ([^<\n]{0,300}) in [^<\n]+ \(line \d+/g;

export type Watcher = {
  js: { path: string; message: string; stack?: string }[];
  php: { path: string; message: string }[];
  console: string[];
  since: number;
  /** Vérifie l'écran : aucun message d'erreur Drupal visible (hors validation attendue). */
  noErrorOnScreen: (where: string, allowed?: RegExp[]) => Promise<void>;
  /** Juge tout ce qui a été vu ; à appeler dans afterEach. */
  judge: (testInfo: TestInfo) => void;
};

function isKnown(list: KnownIssue[], message: string, p: string) {
  return list.find((k) => k.message.test(message) && (!k.path || k.path.test(p)));
}

/**
 * Surveille une page : erreurs JS, messages PHP dans les réponses HTML et
 * AJAX, erreurs de console (jointes au rapport). `judge` fait échouer le test
 * sur toute erreur inconnue, et sur les entrées « php » du journal Drupal
 * écrites pendant le test (E2E_DRUSH).
 */
export function watch(page: Page): Watcher {
  const w: Watcher = {
    js: [],
    php: [],
    console: [],
    since: Math.floor(Date.now() / 1000) - 1,
    noErrorOnScreen: async (where, allowed = []) => {
      const msgs = page.locator('.messages--error, [data-drupal-message-type="error"], .messages.error');
      const n = await msgs.count();
      for (let i = 0; i < n; i++) {
        const t = (await msgs.nth(i).innerText().catch(() => '')).trim();
        if (t && !allowed.some((r) => r.test(t))) {
          w.php.push({ path: `${new URL(page.url()).pathname} (${where})`, message: `message d'erreur affiché : ${t.slice(0, 400)}` });
        }
      }
      const body = await page.locator('body').innerText().catch(() => '');
      for (const m of body.matchAll(/\b(Warning|Deprecated|Notice|Fatal error): ([^\n]{0,300})/g)) {
        w.php.push({ path: `${new URL(page.url()).pathname} (${where})`, message: `${m[1]}: ${m[2]}` });
      }
    },
    judge: (testInfo) => {
      if (hasDrush()) {
        const rows = phpJson<{ type: string; message: string }[] | { nolog: true }>(
          `if (!\\Drupal::database()->schema()->tableExists('watchdog')) { echo json_encode(['nolog' => TRUE]); return; }`
          + ` $q = \\Drupal::database()->select('watchdog', 'w')->fields('w', ['type', 'message', 'variables', 'severity'])`
          + `->condition('timestamp', ${w.since}, '>=')->condition('type', ['php', 'vactory_dynamic_field'], 'IN')->condition('severity', 4, '<=');`
          + ` $out = []; foreach ($q->execute() as $r) { $v = @unserialize($r->variables, ['allowed_classes' => FALSE]) ?: [];`
          + ` $out[] = ['type' => $r->type, 'message' => mb_substr(strip_tags((string) t($r->message, is_array($v) ? array_filter($v, 'is_scalar') : [])), 0, 400)]; } echo json_encode($out);`,
        );
        if (Array.isArray(rows)) {
          for (const r of rows) w.php.push({ path: `journal ${r.type}`, message: r.message });
        }
        else {
          testInfo.annotations.push({ type: 'journal non lu', description: 'dblog inactif : pas de table watchdog' });
        }
      }
      const unknownJs: Watcher['js'] = [];
      for (const e of w.js) {
        const k = isKnown(KNOWN_JS_ERRORS, e.message, e.path);
        if (k) testInfo.annotations.push({ type: `erreur JS connue ${k.id}`, description: `${e.path} : ${e.message}` });
        else unknownJs.push(e);
      }
      const unknownPhp: Watcher['php'] = [];
      for (const e of w.php) {
        const k = isKnown(KNOWN_PHP_MESSAGES, e.message, e.path);
        if (k) testInfo.annotations.push({ type: `message PHP connu ${k.id}`, description: `${e.path} : ${e.message}` });
        else unknownPhp.push(e);
      }
      if (w.console.length) {
        testInfo.attachments.push({ name: 'console-errors', contentType: 'text/plain', body: Buffer.from(w.console.join('\n')) });
      }
      for (const u of unknownJs) console.error(`[erreur JS] ${u.path} : ${u.message}\n    ${u.stack || ''}`);
      for (const u of unknownPhp) console.error(`[PHP] ${u.path} : ${u.message}`);
      expect.soft(unknownJs, 'erreurs JavaScript non attrapées pendant le parcours').toEqual([]);
      expect(unknownPhp, 'avertissements / erreurs PHP (écran, réponses, journal) pendant le parcours').toEqual([]);
    },
  };
  page.on('pageerror', (e) => w.js.push({
    path: new URL(page.url()).pathname,
    message: e.message,
    stack: (e.stack || '').split('\n').slice(1, 4).map((l) => l.trim().replace(/\?[^:)]*/, '')).join(' | '),
  }));
  page.on('console', (m) => { if (m.type() === 'error') w.console.push(`${new URL(page.url()).pathname} ${m.text().slice(0, 300)}`); });
  page.on('response', async (res) => {
    const type = res.request().resourceType();
    if (!['document', 'xhr', 'fetch'].includes(type)) return;
    const ct = res.headers()['content-type'] || '';
    if (!/html|json/.test(ct)) return;
    const body = await res.text().catch(() => '');
    for (const m of body.matchAll(PHP_MESSAGE)) {
      w.php.push({ path: new URL(res.url()).pathname, message: `${m[1] || m[3]}: ${(m[2] || m[4] || '').replace(/<[^>]+>/g, '')}` });
    }
  });
  return w;
}

/** Captures nommées des étapes (rapport HTML et dossier de sortie). */
export function capturer(page: Page, testInfo: TestInfo) {
  let shot = 0;
  return async (name: string) => {
    shot += 1;
    const file = testInfo.outputPath(`${String(shot).padStart(2, '0')}-${name}.png`);
    await page.screenshot({ path: file, fullPage: false });
    await testInfo.attach(`${String(shot).padStart(2, '0')}-${name}`, { path: file, contentType: 'image/png' });
  };
}

// ---------------------------------------------------------------------------
// Popin du champ dynamique.
// ---------------------------------------------------------------------------
export function topDialog(page: Page): Locator {
  return page.locator('.ui-dialog:visible').last();
}

export function dialogButton(dialog: Locator, name: string | RegExp): Locator {
  return dialog.locator('.ui-dialog-buttonpane').getByRole('button', { name });
}

export async function waitAjax(page: Page) {
  await page.waitForLoadState('networkidle');
  await page.locator('.ajax-progress, .ajax-progress-throbber, .ajax-progress-fullscreen').first()
    .waitFor({ state: 'detached', timeout: 30_000 }).catch(() => {});
}

/** Nouvelle page : titre, description, paragraphe Template présent et titré. */
export async function newPage(page: Page, title: string, paraTitle: string, langPrefix = '/en') {
  await page.goto(`${langPrefix}/node/add/vactory_page`);
  await expect(page.locator('[name="title[0][value]"]')).toBeVisible();
  await page.locator('[name="title[0][value]"]').fill(title);
  // « Page description » (node_summary, requis, vactory_field), par son nom :
  // son libellé accessible varie selon le thème d'administration (« * » des
  // champs requis), et un compte webmaster ne le trouvait pas (Redmine #73215).
  const desc = page.locator('[name="node_summary[0][value]"]');
  if (await desc.count()) await desc.fill(`E2E description ${title}`);
  const paraTitleInput = page.locator('[name="field_vactory_paragraphs[0][subform][field_vactory_title][0][value]"]');
  if (!(await paraTitleInput.count())) {
    await page.locator('[name="field_vactory_paragraphs_vactory_component_add_more"]').click();
    await waitAjax(page);
  }
  await paraTitleInput.fill(paraTitle);
}

/** Popin : choix d'un template (onglet, nom) puis « Next ». */
export async function chooseTemplate(page: Page, tab: string | RegExp, name: string | RegExp, opener: Locator | null = null) {
  await (opener ?? page.getByRole('link', { name: 'Choose template' }).first()).click();
  const dialog = topDialog(page);
  await expect(dialog).toBeVisible();
  await dialog.locator('.horizontal-tabs-list a', { hasText: tab }).first().click();
  await dialog.locator('.form-item--template')
    .filter({ has: page.locator('.template-name', { hasText: name }) })
    .locator('label').first().click();
  await dialogButton(dialog, 'Next').click();
  await waitAjax(page);
  await expect(topDialog(page).locator('[name^="components["]').first()).toBeAttached();
}

/** « Save template » réussi : popin fermée, données dans le widget du formulaire. */
export async function saveTemplate(page: Page, widgetId: string) {
  await dialogButton(topDialog(page), 'Save template').click();
  await waitAjax(page);
  await expect(page.locator('.ui-dialog:visible')).toHaveCount(0);
  await expect(page.getByRole('link', { name: 'Edit template' }).first()).toBeVisible();
  expect(await page.locator('input[data-dynamic-widget-id]').first().inputValue()).toBe(widgetId);
}

/** Enregistre le nœud ; « created » le publie. */
export async function savePage(page: Page, title: string, verb: 'created' | 'updated', type = 'Page') {
  if (verb === 'created') {
    const state = page.locator('select[name="moderation_state[0][state]"]');
    const status = page.locator('input[name="status[value]"]');
    if (await state.count()) await state.selectOption({ label: 'Published' });
    else if (await status.count()) await status.check();
  }
  await page.locator('#edit-submit, #edit-gin-sticky-actions input[value="Save"]').first().click();
  await expect(page.locator('[role="contentinfo"], .messages--status, [data-drupal-messages]').first())
    .toContainText(`${type} ${title} has been ${verb}.`);
}

/** Ouvre la popin du paragraphe d'un nœud existant (« Edit template »). */
export async function reopenTemplate(page: Page, editPath: string) {
  await page.goto(editPath);
  const editPara = page.locator('[name="field_vactory_paragraphs_0_edit"]');
  if (await editPara.count()) {
    await editPara.click();
    await waitAjax(page);
  }
  await page.getByRole('link', { name: 'Edit template' }).first().click();
  await waitAjax(page);
  await expect(topDialog(page).locator('[name^="components["]').first()).toBeAttached();
}

/**
 * Média par la médiathèque, depuis le bouton « Add media » de `scope` :
 * envoi d'un fichier, texte alternatif si l'image en demande, insertion.
 */
export async function addMedia(page: Page, scope: Locator, file: string, alt?: string) {
  await scope.getByRole('button', { name: 'Add media' }).first().click();
  await waitAjax(page);
  const ml = topDialog(page);
  await expect(ml).toContainText(/Add or select media|Add media/);
  // Zone d'envoi (dropzonejs) : « Select files » ouvre le sélecteur de fichiers.
  const [chooser] = await Promise.all([
    page.waitForEvent('filechooser'),
    ml.getByText('Select files', { exact: true }).click(),
  ]);
  await chooser.setFiles(file);
  await waitAjax(page);
  // Formulaire du média envoyé : nom, puis texte alternatif pour une image.
  await expect(ml.locator('input[name^="media[0][fields][name]"]').first()).toBeVisible();
  if (alt) {
    const altInput = ml.locator('input[name="media[0][fields][field_media_image][0][alt]"]');
    await expect(altInput).toBeVisible();
    await altInput.fill(alt);
  }
  await dialogButton(ml, /^Save( and insert)?$/).click();
  await waitAjax(page);
  const insert = dialogButton(topDialog(page), 'Insert selected');
  if (await insert.isVisible().catch(() => false)) {
    await insert.click();
    await waitAjax(page);
  }
  await expect(page.locator('.ui-dialog:visible')).toHaveCount(1);
  await expect(scope.locator('.media-library-item, .js-media-library-item').first()).toBeVisible();
}

/** Éditeur CKEditor 5 d'un textarea de la popin. */
export function ckEditable(dialog: Locator, name: string): Locator {
  return dialog.locator(`textarea[name="${name}"] + .ck-editor .ck-editor__editable, textarea[name="${name}"] ~ .ck-editor .ck-editor__editable`).first();
}

/** Saisie dans CKEditor 5 : texte, puis un mot en gras par la barre d'outils. */
export async function typeRich(page: Page, editable: Locator, text: string, bold: string) {
  await editable.click();
  await page.keyboard.press('ControlOrMeta+a');
  await page.keyboard.press('Delete');
  await page.keyboard.type(`${text} `);
  const bar = editable.locator('xpath=ancestor::div[contains(concat(" ", @class, " "), " ck-editor ")][1]').locator('.ck-toolbar');
  const boldButton = bar.locator('button').filter({ has: page.locator('.ck-button__label', { hasText: /^Bold$/ }) }).first();
  await boldButton.click();
  await page.keyboard.type(bold);
  await boldButton.click();
}

/** Autocomplete jQuery UI (entity_autocomplete, linkit) : saisie puis suggestion. */
export async function pickAutocomplete(page: Page, input: Locator, typed: string, suggestion: string | RegExp) {
  await input.fill('');
  await input.pressSequentially(typed, { delay: 60 });
  const item = page.locator('ul.ui-autocomplete:visible li, ul.linkit-ui-autocomplete:visible li').filter({ hasText: suggestion }).first();
  await expect(item, `suggestion « ${suggestion} »`).toBeVisible();
  await item.click();
}

// ---------------------------------------------------------------------------
// Lecture comme le front (vactory_next) : routeur puis ressource JSON:API.
// ---------------------------------------------------------------------------
/**
 * Contexte de requêtes anonyme. Sans `storageState` vide, `request.newContext()`
 * reprend celui de `test.use({ storageState })` : la session de
 * l'administrateur (constaté par Redmine #73160).
 */
export async function anonymousApi(baseURL: string | undefined): Promise<APIRequestContext> {
  return request.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
}

/**
 * Nœud lu comme le front : `/<lang>/api/router` puis la ressource du nœud avec
 * ses paragraphes ; renvoie le Dynamic Field (widget_data décodé) du premier
 * paragraphe vactory_component.
 */
export async function frontDf(api: APIRequestContext, lang: string, alias: string) {
  const router = await api.get(`/${lang}/api/router?path=${encodeURIComponent(alias)}`);
  expect(router.status(), `routeur /${lang}/api/router?path=${alias}`).toBe(200);
  const r = await router.json();
  expect(r.jsonapi?.individual, 'jsonapi.individual du routeur').toBeTruthy();
  const params = new URLSearchParams({
    include: 'field_vactory_paragraphs',
    'fields[node--vactory_page]': 'title,langcode,field_vactory_paragraphs',
    'fields[paragraph--vactory_component]': 'drupal_internal__id,langcode,field_vactory_component,field_vactory_title',
  });
  const res = await api.get(`${r.jsonapi.individual}${r.jsonapi.individual.includes('?') ? '&' : '?'}${params}`);
  expect(res.status(), 'JSON:API du nœud').toBe(200);
  const body = await res.json();
  const para = (body.included || []).find((i: any) => i.type === 'paragraph--vactory_component');
  expect(para, 'paragraphe vactory_component inclus dans la réponse JSON:API').toBeTruthy();
  const df = para.attributes.field_vactory_component;
  return { node: body.data, para, widgetId: df?.widget_id as string, data: JSON.parse(df?.widget_data || '{}'), router: r };
}

/** Saute le test sans drush (vérifications en base et préparation impossibles). */
export function requireDrush() {
  test.skip(!hasDrush(), 'E2E_DRUSH absent (lancer par run.sh) : préparation et vérifications en base impossibles');
}

export const storageState = process.env.E2E_STORAGE_STATE ? JSON.parse(process.env.E2E_STORAGE_STATE) : undefined;

// ---------------------------------------------------------------------------
// État du site des parcours de Redmine #73160 (fixtures/dynamic-field-extra.php).
// ---------------------------------------------------------------------------
export type ExtraCase = 'ar' | 'oembed' | 'views' | 'amp' | 'cross_content';

/** Prépare le site pour un cas (langue, fournisseur oEmbed local, vue, AMP…). */
export function extraSetup<T = any>(name: ExtraCase): T {
  return fixtureScript<T>('dynamic-field-extra.php', ['setup', name]);
}

/** Remet le site comme avant `extraSetup`. */
export function extraRestore(name: ExtraCase) {
  return fixtureScript('dynamic-field-extra.php', ['restore', name]);
}

/** « Add one more » d'un template multiple : un élément de plus dans la popin. */
export async function addOneMore(page: Page) {
  const df = topDialog(page);
  const before = await df.locator('input[name^="components["][name$="][_weight]"]').count();
  await df.getByRole('button', { name: 'Add one more' }).click();
  await waitAjax(page);
  await expect(topDialog(page).locator('input[name^="components["][name$="][_weight]"]')).toHaveCount(before + 1);
}
