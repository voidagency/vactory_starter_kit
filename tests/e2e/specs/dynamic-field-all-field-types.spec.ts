import { test, expect, type Locator } from '@playwright/test';
import {
  addMedia, anonymousApi, capturer, chooseTemplate, ckEditable, cleanupContent, dialogButton, fixtureScript,
  frontDf, newPage, nidByTitle, pickAutocomplete, reopenTemplate, requireDrush, savePage, saveTemplate,
  storageState, storedDf, textFile, topDialog, typeRich, uniqueFile, waitAjax, watch, type Watcher,
} from '../lib/dynamic-field';

/**
 * Parcours contributeur : chaque type de champ de la popin du champ dynamique,
 * de la saisie au rendu Drupal et à la réponse lue par le front (Redmine
 * #73141).
 *
 * Templates de test copiés dans les templates volatils par
 * fixtures/dynamic-field-setup.php (plateforme vactory_dynamic_field_volatile) :
 * - « E2E all fields » : text (requis, longueur maximale et compteur),
 *   textfield, textarea, text_format (CKEditor 5), number, select, radios,
 *   checkbox et champ conditionnel (#states), date, datetime,
 *   jquery_colorpicker, url_extended, entity_autocomplete (nœud, terme),
 *   fichier (médiathèque), groupe (image par la médiathèque, texte), champs
 *   communs (extra_fields) avec un groupe (lien, case) ;
 * - « E2E group file » : un fichier dans un groupe, suivi d'un champ ;
 * - « E2E listing fields » : json_api_collection, decoupled_entity_reference.
 *
 * Pour chacun : popin, validation d'un champ requis vide, enregistrement de la
 * page, valeurs en base, page Drupal rendue, JSON:API lu par le front en
 * anonyme, réédition (valeurs reprises, modification), rapport d'usage des
 * templates. Pages, paragraphes, médias et fichiers supprimés à la fin ;
 * templates, page et terme cibles retirés par dynamic-field-cleanup.php.
 */

const RUN = `${Date.now()}`;
const PREFIX = `e2e-df-types-${RUN}`;
const TAB = 'E2E';

type Setup = {
  widgets: Record<string, string>;
  removed: string[];
  node: { id: string; title: string };
  term: { id: string; name: string };
};

let setup: Setup;
const createdNids: string[] = [];
let w: Watcher;

test.use({ storageState });

test.beforeAll(() => {
  requireDrush();
  setup = fixtureScript<Setup>('dynamic-field-setup.php');
});

test.afterAll(() => {
  if (!process.env.E2E_DRUSH) return;
  cleanupContent(createdNids, PREFIX);
  fixtureScript('dynamic-field-cleanup.php');
});

test.beforeEach(({ page }, testInfo) => {
  w = watch(page);
  if (setup?.removed?.length) {
    testInfo.annotations.push({ type: 'champs retirés (élément absent du site)', description: setup.removed.join(', ') });
  }
});

test.afterEach(({}, testInfo) => {
  w.judge(testInfo);
});

function field(df: Locator, name: string): Locator {
  return df.locator(`[name="${name}"]`);
}

/** Détails (groupe) de la popin ouverts. */
async function openGroup(df: Locator, title: string): Promise<Locator> {
  const details = df.locator('details').filter({ has: df.page().locator('summary', { hasText: title }) }).first();
  if (!(await details.getAttribute('open').then((v) => v !== null).catch(() => false))) {
    await details.locator('summary').first().click();
  }
  return details;
}

/** Élément de formulaire de la popin dont le libellé est donné (média, groupe). */
function itemByLabel(df: Locator, label: string): Locator {
  return df.locator('.js-form-item, .form-item, fieldset, .js-form-wrapper')
    .filter({ hasText: label })
    .filter({ has: df.page().getByRole('button', { name: 'Add media' }) })
    .last();
}

test('popin : chaque type de champ, enregistré, rendu, lu par le front, réédité', async ({ page, baseURL }, testInfo) => {
  const widgetId = setup.widgets.e2e_all_fields;
  const capture = capturer(page, testInfo);
  const pageTitle = `E2E DF types ${RUN}`;
  const v = {
    title: `E2E titre ${RUN}`,
    subtitle: `E2E sous-titre ${RUN}`,
    summary: `E2E résumé ${RUN}\nsur deux lignes`,
    bodyText: `E2E corps ${RUN}`,
    bodyBold: `gras${RUN}`,
    count: '7',
    choice: 'beta',
    layout: 'right',
    more: `E2E plus ${RUN}`,
    day: '2026-12-24',
    momentDate: '2026-12-25',
    momentTime: '10:30:00',
    color: '#ff0000',
    linkTitle: `E2E lien ${RUN}`,
    caption: `E2E légende ${RUN}`,
    imageAlt: `E2E alt ${RUN}`,
    after: `E2E après groupe ${RUN}`,
    extraTitle: `E2E commun ${RUN}`,
    extraLinkTitle: `E2E lien commun ${RUN}`,
    extraLinkUrl: 'https://www.example.org/e2e-df',
  };
  const titleV2 = `E2E titre modifié ${RUN}`;
  const image = uniqueFile(testInfo, 'e2e-image.png', `${PREFIX}-image.png`);
  const doc = textFile(testInfo, `${PREFIX}-document.txt`, `E2E document ${RUN}\n`);
  let nid = '';

  await test.step('Nouvelle page, popin : onglet « E2E », template « E2E all fields »', async () => {
    await newPage(page, pageTitle, `E2E paragraphe ${RUN}`);
    await chooseTemplate(page, TAB, /E2E all fields$/);
    const df = topDialog(page);
    await expect(field(df, 'components[0][title]')).toBeVisible();
    await capture('popin-tous-les-champs');
  });

  await test.step('Champ requis vide : « Save template » refusé, message dans la popin', async () => {
    const df = topDialog(page);
    await dialogButton(df, 'Save template').click();
    await waitAjax(page);
    await expect(topDialog(page)).toContainText('E2E title field is required.');
    await expect(page.locator('.ui-dialog:visible')).toHaveCount(1);
  });

  await test.step('Textes, compteur de longueur, texte formaté (CKEditor 5)', async () => {
    const df = topDialog(page);
    await field(df, 'components[0][title]').fill(v.title);
    // textfield_counter : « longueur/maximum » après le champ.
    await expect(field(df, 'components[0][title]').locator('xpath=following::span[contains(@class, "maxlength_count")][1]')).toHaveText('40');
    await field(df, 'components[0][subtitle]').fill(v.subtitle);
    await field(df, 'components[0][summary]').fill(v.summary);
    const editable = ckEditable(df, 'components[0][body][value]');
    await expect(editable).toBeVisible();
    await typeRich(page, editable, v.bodyText, v.bodyBold);
    await expect(editable.locator('strong')).toHaveText(v.bodyBold);
  });

  await test.step('Nombre, liste, boutons radio, case et champ conditionnel', async () => {
    const df = topDialog(page);
    await field(df, 'components[0][count]').fill(v.count);
    await field(df, 'components[0][choice]').selectOption(v.choice);
    await df.locator(`input[name="components[0][layout]"][value="${v.layout}"]`).check();
    const more = field(df, 'components[0][more_text]');
    await expect(more, 'champ conditionnel caché, case décochée').toBeHidden();
    await field(df, 'components[0][show_more]').check();
    await expect(more, 'champ conditionnel affiché, case cochée').toBeVisible();
    await more.fill(v.more);
  });

  await test.step('Date, date et heure, couleur', async () => {
    const df = topDialog(page);
    await field(df, 'components[0][day]').fill(v.day);
    await field(df, 'components[0][moment][date]').fill(v.momentDate);
    await field(df, 'components[0][moment][time]').fill(v.momentTime);
    const color = field(df, 'components[0][color]');
    // jquery_colorpicker cache le champ derrière sa pastille : valeur posée
    // comme le fait le sélecteur (champ, puis événement change).
    if (await color.count()) {
      await color.evaluate((el: HTMLInputElement, val) => { el.value = val; el.dispatchEvent(new Event('change', { bubbles: true })); }, v.color);
    }
  });

  await test.step('Lien (url_extended) et autocomplete : nœud, terme', async () => {
    const df = topDialog(page);
    await field(df, 'components[0][link][title]').fill(v.linkTitle);
    await field(df, 'components[0][link][url]').fill(`/node/${setup.node.id}`);
    await pickAutocomplete(page, field(df, 'components[0][node_ref]'), setup.node.title.slice(0, 13), setup.node.title);
    await expect(field(df, 'components[0][node_ref]')).toHaveValue(`${setup.node.title} (${setup.node.id})`);
    await pickAutocomplete(page, field(df, 'components[0][term_ref]'), setup.term.name.slice(0, 11), setup.term.name);
    await expect(field(df, 'components[0][term_ref]')).toHaveValue(`${setup.term.name} (${setup.term.id})`);
  });

  await test.step('Document par la médiathèque ; groupe : image par la médiathèque, légende ; texte après le groupe', async () => {
    let df = topDialog(page);
    await addMedia(page, itemByLabel(df, 'E2E document'), doc);
    df = topDialog(page);
    const group = await openGroup(df, 'E2E media group');
    await addMedia(page, itemByLabel(group, 'E2E image'), image, v.imageAlt);
    df = topDialog(page);
    await (await openGroup(df, 'E2E media group')).locator('input[name="components[0][group_media][group_caption]"]').fill(v.caption);
    await field(df, 'components[0][image_alt]').fill(v.imageAlt);
    await field(df, 'components[0][after_group]').fill(v.after);
  });

  await test.step('Champs communs (extra_fields) et leur groupe', async () => {
    const df = topDialog(page);
    await field(df, 'components[extra_field][extra_title]').fill(v.extraTitle);
    const group = await openGroup(df, 'E2E extra group');
    await group.locator('input[name="components[extra_field][group_extra][extra_link][title]"]').fill(v.extraLinkTitle);
    await group.locator('input[name="components[extra_field][group_extra][extra_link][url]"]').fill(v.extraLinkUrl);
    await group.locator('input[name="components[extra_field][group_extra][extra_flag]"]').check();
    await capture('popin-remplie');
    // Message de l'étape « champ requis vide », encore affiché dans la popin.
    await w.noErrorOnScreen('popin remplie', [/E2E title field is required\./]);
  });

  await test.step('« Save template », page enregistrée publiée', async () => {
    await saveTemplate(page, widgetId);
    await savePage(page, pageTitle, 'created');
    nid = nidByTitle(pageTitle);
    expect(nid).toMatch(/^\d+$/);
    createdNids.push(nid);
    await w.noErrorOnScreen('page créée');
  });

  const checkAll = async (title: string, label: string) => {
    await test.step(`Base ${label} : valeurs stockées par type`, async () => {
      const s = storedDf(nid);
      expect(s.widget_id).toBe(widgetId);
      const c = s.data['0'];
      expect(c.title).toBe(title);
      expect(c.subtitle).toBe(v.subtitle);
      expect(c.summary.replace(/\r\n/g, '\n')).toBe(v.summary);
      expect(c.body.value).toContain(`<strong>${v.bodyBold}</strong>`);
      expect(c.body.format).toBe('full_html');
      expect(String(c.count)).toBe(v.count);
      expect(c.choice).toBe(v.choice);
      expect(c.layout).toBe(v.layout);
      expect(Number(c.show_more)).toBe(1);
      expect(c.more_text).toBe(v.more);
      expect(c.day).toBe(v.day);
      expect(c.moment, 'datetime stocké en « Y-m-d H:i:s »').toBe(`${v.momentDate} ${v.momentTime}`);
      if ('color' in c) expect(String(c.color).toLowerCase()).toBe(v.color);
      expect(c.link.title).toBe(v.linkTitle);
      expect(c.link.url).toBe(`/node/${setup.node.id}`);
      expect(String(c.node_ref)).toBe(setup.node.id);
      expect(String(c.term_ref)).toBe(setup.term.id);
      expect(JSON.stringify(c.document), 'document : média référencé').toMatch(/"target_id":"?\d+/);
      expect(c.group_media.group_caption).toBe(v.caption);
      expect(JSON.stringify(c.group_media.group_image), 'image du groupe : média référencé').toMatch(/"target_id":"?\d+/);
      expect(c.image_alt).toBe(v.imageAlt);
      expect(c.after_group).toBe(v.after);
      const x = s.data.extra_field;
      expect(x.extra_title).toBe(v.extraTitle);
      expect(x.group_extra.extra_link.title).toBe(v.extraLinkTitle);
      expect(x.group_extra.extra_link.url).toBe(v.extraLinkUrl);
      expect(Number(x.group_extra.extra_flag)).toBe(1);
    });

    let alias = '';
    await test.step(`Page Drupal rendue ${label}`, async () => {
      const res = await page.goto(`/en/node/${nid}`);
      expect(res?.status()).toBe(200);
      alias = new URL(page.url()).pathname.replace(/^\/en/, '') || `/node/${nid}`;
      const r = page.locator('.e2e-all-fields').first();
      await expect(r).toBeVisible();
      const e = (k: string) => r.locator(`[data-e2e="${k}"]`);
      await expect(e('title')).toHaveText(title);
      await expect(e('subtitle')).toHaveText(v.subtitle);
      await expect(e('summary')).toContainText(`E2E résumé ${RUN}`);
      await expect(e('body').locator('strong')).toHaveText(v.bodyBold);
      await expect(e('count')).toHaveText(v.count);
      await expect(e('choice')).toHaveText(v.choice);
      await expect(e('layout')).toHaveText(v.layout);
      await expect(e('show_more')).toHaveText('yes');
      await expect(e('more_text')).toHaveText(v.more);
      await expect(e('day')).toHaveText(v.day);
      await expect(e('moment')).toHaveText(`${v.momentDate} ${v.momentTime}`);
      await expect(e('link')).toHaveText(v.linkTitle);
      const href = await e('link').getAttribute('href');
      const target = await page.request.get(new URL(href!, baseURL).toString());
      expect(target.status(), 'lien vers la page cible').toBe(200);
      expect(await target.text()).toContain(setup.node.title);
      await expect(e('node_ref')).toHaveText(setup.node.id);
      await expect(e('term_ref')).toHaveText(setup.term.id);
      const fileHref = await e('document').getAttribute('href');
      expect(fileHref, 'adresse du document').toContain(PREFIX);
      const fileRes = await page.request.get(new URL(fileHref!, baseURL).toString());
      expect(fileRes.status(), 'document servi').toBe(200);
      await expect(e('group_caption')).toHaveText(v.caption);
      await expect(e('image')).toHaveAttribute('alt', v.imageAlt);
      expect(await e('image').getAttribute('src')).toContain(PREFIX);
      await expect(e('after_group')).toHaveText(v.after);
      await expect(e('extra_title')).toHaveText(v.extraTitle);
      await expect(e('extra_link')).toHaveAttribute('href', v.extraLinkUrl);
      await expect(e('extra_flag')).toHaveText('yes');
      await r.scrollIntoViewIfNeeded();
      await capture(`page-rendue-${label.replace(/ /g, '-')}`);
      await w.noErrorOnScreen('page rendue');
    });

    await test.step(`JSON:API (lecture du front, anonyme) ${label}`, async () => {
      const api = await anonymousApi(baseURL);
      try {
        const { widgetId: wid, data } = await frontDf(api, 'en', alias);
        testInfo.attachments.push({ name: `jsonapi-${label}`, contentType: 'application/json', body: Buffer.from(JSON.stringify(data, null, 2)) });
        expect(wid).toBe(widgetId);
        expect(data.template).toBe(widgetId);
        const c = data.components[0];
        expect(c.title).toBe(title);
        expect(c.subtitle).toBe(v.subtitle);
        expect(c.body.value['#text'], 'texte formaté traité (check_markup)').toContain(`<strong>${v.bodyBold}</strong>`);
        expect(c.choice).toBe(v.choice);
        expect(c.day).toBe(v.day);
        expect(c.moment).toBe(`${v.momentDate} ${v.momentTime}`);
        expect(c.link.title).toBe(v.linkTitle);
        const route = await api.get(`/en/api/router?path=${encodeURIComponent(c.link.url.replace(/^\/en/, '') || '/')}`);
        expect(route.status()).toBe(200);
        const routed = await route.json();
        expect(routed.entity?.id, `nœud cible du lien ${c.link.url} (routeur du front, statut ${routed.status})`).toBe(setup.node.id);
        expect(String(c.node_ref)).toBe(setup.node.id);
        expect(c.document[0]._default, 'document : adresse absolue').toMatch(new RegExp(`${PREFIX}.*\\.txt$`));
        expect((await api.get(c.document[0]._default)).status(), 'document servi au front').toBe(200);
        const img = c.group_media.group_image[0];
        expect(img._default).toContain(PREFIX);
        expect(img.meta.alt).toBe(v.imageAlt);
        expect((await api.get(img._default)).status(), 'image servie au front').toBe(200);
        expect(data.extra_field.extra_title).toBe(v.extraTitle);
        expect(data.extra_field.group_extra.extra_link.url).toBe(v.extraLinkUrl);
      } finally {
        await api.dispose();
      }
    });
  };

  await checkAll(v.title, 'après création');

  await test.step('Réédition : valeurs reprises dans la popin, titre modifié', async () => {
    await reopenTemplate(page, `/en/node/${nid}/edit`);
    const df = topDialog(page);
    await expect(field(df, 'components[0][title]')).toHaveValue(v.title);
    await expect(field(df, 'components[0][subtitle]')).toHaveValue(v.subtitle);
    await expect(ckEditable(df, 'components[0][body][value]').locator('strong')).toHaveText(v.bodyBold);
    await expect(field(df, 'components[0][count]')).toHaveValue(v.count);
    await expect(field(df, 'components[0][choice]')).toHaveValue(v.choice);
    await expect(df.locator(`input[name="components[0][layout]"][value="${v.layout}"]`)).toBeChecked();
    await expect(field(df, 'components[0][show_more]')).toBeChecked();
    await expect(field(df, 'components[0][more_text]')).toHaveValue(v.more);
    await expect(field(df, 'components[0][day]')).toHaveValue(v.day);
    await expect(field(df, 'components[0][moment][date]')).toHaveValue(v.momentDate);
    await expect(field(df, 'components[0][moment][time]')).toHaveValue(v.momentTime);
    await expect(field(df, 'components[0][link][url]')).toHaveValue(`/node/${setup.node.id}`);
    await expect(field(df, 'components[0][node_ref]')).toHaveValue(`${setup.node.title} (${setup.node.id})`);
    await expect(field(df, 'components[0][term_ref]')).toHaveValue(`${setup.term.name} (${setup.term.id})`);
    await expect(itemByLabel(df, 'E2E document').locator('.media-library-item, .js-media-library-item').first(), 'document repris').toBeVisible();
    const group = await openGroup(df, 'E2E media group');
    await expect(group.locator('.media-library-item, .js-media-library-item').first(), 'image reprise').toBeVisible();
    await expect(field(df, 'components[extra_field][extra_title]')).toHaveValue(v.extraTitle);
    await capture('popin-reedition');
    await field(df, 'components[0][title]').fill(titleV2);
    await saveTemplate(page, widgetId);
    await savePage(page, pageTitle, 'updated');
  });

  await checkAll(titleV2, 'après modification');

  await test.step('Rapport d\'usage des templates : la page est listée pour le template', async () => {
    const { enabled } = fixtureScript<{ enabled: string[] }>('dynamic-field-modules.php', ['enable', 'vactory_dynamic_field_usage']);
    try {
      const res = await page.goto(`/en/admin/reports/dynamic-field-report?widget=${encodeURIComponent(widgetId)}`);
      expect(res?.status()).toBe(200);
      const table = page.locator('table').first();
      await expect(table).toContainText(widgetId);
      await table.locator('summary, details').first().click().catch(() => {});
      await expect(table.locator(`a[href$="/node/${nid}/edit"]`)).toHaveCount(1);
      await w.noErrorOnScreen('rapport d\'usage');
    } finally {
      if (enabled.length) fixtureScript('dynamic-field-modules.php', ['restore', enabled.join(',')]);
    }
  });
});

test('popin : collection JSON:API et référence d\'entités, lues par le front', async ({ page, baseURL }, testInfo) => {
  const widgetId = setup.widgets.e2e_listing_fields;
  const capture = capturer(page, testInfo);
  const pageTitle = `E2E DF listes ${RUN}`;
  const heading = `E2E titre liste ${RUN}`;
  let nid = '';

  await test.step('Popin : template « E2E listing fields », réglages de la collection repris', async () => {
    await newPage(page, pageTitle, `E2E paragraphe listes ${RUN}`);
    await chooseTemplate(page, TAB, /E2E listing fields$/);
    const df = topDialog(page);
    await field(df, 'components[0][heading]').fill(heading);
    const resource = df.locator('select[name="components[0][collection][resource]"]');
    if (await resource.count()) await expect(resource).toHaveValue('node--vactory_page');
    const entityType = df.locator('select[name="components[0][terms][entity_reference][entity_type]"]');
    if (await entityType.count()) {
      await entityType.selectOption('taxonomy_term');
      await waitAjax(page);
      const bundle = topDialog(page).locator('select[name="components[0][terms][entity_reference][bundle]"]');
      await expect(bundle).toBeVisible();
      await bundle.selectOption('tags');
    }
    await capture('popin-listes');
    await saveTemplate(page, widgetId);
    await savePage(page, pageTitle, 'created');
    nid = nidByTitle(pageTitle);
    createdNids.push(nid);
  });

  await test.step('Base : réglages de la collection et de la référence stockés', async () => {
    const s = storedDf(nid);
    expect(s.widget_id).toBe(widgetId);
    const c = s.data['0'];
    expect(c.heading).toBe(heading);
    if (c.collection) expect(c.collection.resource).toBe('node--vactory_page');
    if (c.terms) expect(c.terms.entity_reference).toMatchObject({ entity_type: 'taxonomy_term', bundle: 'tags' });
  });

  let alias = '';
  await test.step('Page Drupal rendue', async () => {
    const res = await page.goto(`/en/node/${nid}`);
    expect(res?.status()).toBe(200);
    alias = new URL(page.url()).pathname.replace(/^\/en/, '') || `/node/${nid}`;
    await expect(page.locator('.e2e-listing-fields [data-e2e="heading"]')).toHaveText(heading);
    await w.noErrorOnScreen('page rendue');
  });

  await test.step('JSON:API (front, anonyme) : la collection liste la page, la référence liste le terme', async () => {
    const api = await anonymousApi(baseURL);
    try {
      const { data } = await frontDf(api, 'en', alias);
      const c = data.components[0];
      expect(c.heading).toBe(heading);
      if (c.collection) {
        const titles = JSON.stringify(c.collection);
        expect(titles, 'collection : pages publiées, la plus récente comprise').toContain(pageTitle);
      }
      if (c.terms) {
        expect(Array.isArray(c.terms)).toBe(true);
        expect(c.terms.map((t: any) => t.label)).toContain(setup.term.name);
      }
      testInfo.attachments.push({ name: 'jsonapi-listes', contentType: 'application/json', body: Buffer.from(JSON.stringify(data, null, 2)) });
    } finally {
      await api.dispose();
    }
  });
});

test('popin : fichier dans un groupe, suivi d\'un champ hors groupe', async ({ page }, testInfo) => {
  const widgetId = setup.widgets.e2e_group_file;
  const capture = capturer(page, testInfo);
  const pageTitle = `E2E DF groupe fichier ${RUN}`;
  const after = `E2E après ${RUN}`;
  const doc = textFile(testInfo, `${PREFIX}-groupe.txt`, `E2E document groupe ${RUN}\n`);

  await newPage(page, pageTitle, `E2E paragraphe groupe ${RUN}`);
  await chooseTemplate(page, TAB, /E2E group file$/);
  const df = topDialog(page);
  // Les champs hors groupe gardent leur nom (components[0][after]) : le
  // fichier du groupe ne doit pas changer les parents des champs suivants.
  await expect(field(df, 'components[0][after]'), 'nom du champ qui suit le groupe').toHaveCount(1);
  await expect(df.locator('[name*="[group_file][components]"]'), 'aucun champ rangé sous le fichier du groupe').toHaveCount(0);
  const group = await openGroup(df, 'E2E documents group');
  await addMedia(page, group, doc);
  await field(topDialog(page), 'components[0][after]').fill(after);
  await capture('popin-groupe-fichier');
  await saveTemplate(page, widgetId);
  await savePage(page, pageTitle, 'created');
  const nid = nidByTitle(pageTitle);
  createdNids.push(nid);
  const c = storedDf(nid).data['0'];
  expect(c.after).toBe(after);
  expect(JSON.stringify(c.group_docs?.group_file ?? null), 'document du groupe : média référencé').toMatch(/"target_id":"?\d+/);
  const res = await page.goto(`/en/node/${nid}`);
  expect(res?.status()).toBe(200);
  await expect(page.locator('.e2e-group-file [data-e2e="after"]')).toHaveText(after);
  expect(await page.locator('.e2e-group-file [data-e2e="group_file"]').getAttribute('href')).toContain(PREFIX);
});
