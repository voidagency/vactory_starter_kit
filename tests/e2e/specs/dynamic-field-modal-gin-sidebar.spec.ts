import { test, expect, type Page } from '@playwright/test';
import { drush, phpJson, requireDrush, storageState, topDialog, watch, capturer, type Watcher } from '../lib/dynamic-field';

/**
 * Popin « Choose template » du champ dynamique au-dessus de la barre latérale
 * du formulaire de nœud de Gin (Redmine #72497).
 *
 * Depuis que `dynamic.modal` dépend de `jquery_ui_accordion/accordion`, le
 * core.css de jquery_ui (contrib, `.ui-front { z-index: 100 }`) est chargé
 * après le theme.css de Claro / Gin (`.ui-dialog { z-index:
 * var(--jui-dialog-z-index) }`, 1260), à spécificité égale : la popin passait
 * sous la barre latérale de Gin (`.layout-region-node-secondary`, z-index 103)
 * et sa croix n'était plus cliquable.
 *
 * Le parcours met Gin en thème d'administration le temps du test (remis comme
 * avant à la fin), ouvre la barre latérale, puis vérifie pour trois tailles
 * d'écran que l'élément au point de la croix est la croix et qu'elle ferme la
 * popin. N'enregistre rien.
 *
 * Compte : `stack_editor` par défaut ; `E2E_USER=<compte webmaster>` pour le
 * parcours d'un éditeur.
 */

const VIEWPORTS = [
  { width: 1280, height: 800 },
  { width: 1440, height: 900 },
  { width: 1920, height: 1080 },
];

test.use({ storageState });

let previous: { admin: string; ginInstalled: boolean } | null = null;

test.beforeAll(() => {
  if (!process.env.E2E_DRUSH) return;
  previous = phpJson(
    `echo json_encode(['admin' => (string) \\Drupal::config('system.theme')->get('admin'),`
    + ` 'ginInstalled' => \\Drupal::service('theme_handler')->themeExists('gin')]);`,
  );
  if (!previous!.ginInstalled) drush(['theme:install', 'gin', '-y']);
  drush(['config:set', 'system.theme', 'admin', 'gin', '-y']);
});

test.afterAll(() => {
  if (!previous) return;
  drush(['config:set', 'system.theme', 'admin', previous.admin, '-y']);
  if (!previous.ginInstalled) drush(['theme:uninstall', 'gin', '-y']);
});

let w: Watcher;
test.afterEach(async ({}, testInfo) => { w?.judge(testInfo); });

/** Ouvre la barre latérale de Gin si elle est repliée. */
async function openGinSidebar(page: Page) {
  const trigger = page.locator('.meta-sidebar__trigger').first();
  await expect(trigger, 'bouton de la barre latérale de Gin').toBeVisible();
  if (!(await trigger.evaluate((el) => el.classList.contains('is-active')))) {
    await trigger.click();
  }
  await expect(page.locator('.layout-region-node-secondary').first()).toBeVisible();
}

test('popin « Choose template » au-dessus de la barre latérale de Gin, croix cliquable', async ({ page }, testInfo) => {
  requireDrush();
  w = watch(page);
  const capture = capturer(page, testInfo);

  for (const vp of VIEWPORTS) {
    await test.step(`${vp.width}×${vp.height}`, async () => {
      await page.setViewportSize(vp);
      await page.goto('/en/node/add/vactory_page');
      await expect(page.locator('body.gin--edit-form, .gin--edit-form').first(), 'thème Gin, formulaire d\'édition').toBeAttached();
      await openGinSidebar(page);

      const opener = page.getByRole('link', { name: 'Choose template' }).first();
      if (!(await opener.count())) {
        await page.locator('[name="field_vactory_paragraphs_vactory_component_add_more"]').click();
        await page.waitForLoadState('networkidle');
      }
      await page.getByRole('link', { name: 'Choose template' }).first().click();
      const dialog = topDialog(page);
      await expect(dialog).toBeVisible();
      const close = dialog.locator('.ui-dialog-titlebar-close');
      await expect(close).toBeVisible();
      await capture(`popin-${vp.width}`);

      const probe = await close.evaluate((btn) => {
        const r = btn.getBoundingClientRect();
        const x = r.left + r.width / 2;
        const y = r.top + r.height / 2;
        const sidebar = document.querySelector('.layout-region-node-secondary');
        const s = sidebar?.getBoundingClientRect();
        const hit = document.elementFromPoint(x, y);
        const dlg = btn.closest('.ui-dialog') as HTMLElement;
        return {
          underSidebar: !!s && x >= s.left && x <= s.right && y >= s.top && y <= s.bottom,
          hitIsClose: !!hit && !!hit.closest('.ui-dialog-titlebar-close'),
          hit: hit ? `${hit.tagName.toLowerCase()}.${[...hit.classList].join('.')}` : 'aucun',
          dialogZ: getComputedStyle(dlg).zIndex,
          sidebarZ: sidebar ? getComputedStyle(sidebar).zIndex : 'absente',
        };
      });
      console.log(`[${vp.width}×${vp.height}] croix sous la zone de la barre : ${probe.underSidebar} ; élément au point : ${probe.hit} ; z-index popin ${probe.dialogZ}, barre ${probe.sidebarZ}`);
      // Sans recouvrement, le test ne prouverait rien.
      expect(probe.underSidebar, 'la croix de la popin est dans la zone de la barre latérale ouverte').toBe(true);
      expect(Number(probe.dialogZ), `z-index de la popin (${probe.dialogZ}) au-dessus de la barre (${probe.sidebarZ})`)
        .toBeGreaterThan(Number(probe.sidebarZ));
      expect(probe.hitIsClose, `élément au point de la croix : ${probe.hit}`).toBe(true);

      await close.click({ timeout: 10_000 });
      await expect(page.locator('.ui-dialog:visible')).toHaveCount(0);
    });
  }
});
