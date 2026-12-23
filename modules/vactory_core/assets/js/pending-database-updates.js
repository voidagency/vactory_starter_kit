/**
 * @file
 * Blocking message while database updates are pending (Redmine #71720).
 *
 * The message is normally printed in page_top. Some admin themes do not print
 * page_top (the vactory_admin theme of the dashboard): the message is then
 * built from drupalSettings.
 */
((Drupal, drupalSettings, once) => {
  Drupal.behaviors.vactoryPendingDatabaseUpdates = {
    attach(context) {
      const settings = drupalSettings.vactoryPendingDatabaseUpdates;
      if (!settings || document.getElementById('vactory-pending-updates')) {
        return;
      }
      once('vactory-pending-updates', 'body', context).forEach((body) => {
        const overlay = document.createElement('div');
        overlay.className = 'vactory-pending-updates';
        overlay.id = 'vactory-pending-updates';
        overlay.setAttribute('role', 'alertdialog');
        overlay.setAttribute('aria-modal', 'true');
        overlay.setAttribute('aria-labelledby', 'vactory-pending-updates-title');
        // Inline styles: the theme may not load the stylesheet of the library.
        overlay.style.cssText = 'position:fixed;top:0;right:0;bottom:0;left:0;z-index:2147483000;display:flex;align-items:center;justify-content:center;padding:16px;background:rgba(0,0,0,0.6);';
        const dialog = document.createElement('div');
        dialog.className = 'vactory-pending-updates__dialog';
        dialog.style.cssText = 'max-width:560px;width:100%;padding:24px;border-radius:8px;background:#fff;color:#1d1d1d;box-shadow:0 8px 32px rgba(0,0,0,0.3);font-size:15px;line-height:1.5;';
        const title = document.createElement('h2');
        title.className = 'vactory-pending-updates__title';
        title.id = 'vactory-pending-updates-title';
        title.textContent = settings.title;
        title.style.cssText = 'margin:0 0 12px;font-size:20px;color:#b3261e;';
        dialog.appendChild(title);
        [settings.message, settings.modules].forEach((text) => {
          const p = document.createElement('p');
          p.textContent = text;
          dialog.appendChild(p);
        });
        const links = document.createElement('p');
        links.className = 'vactory-pending-updates__links';
        settings.links.forEach((link) => {
          const a = document.createElement('a');
          a.href = link.url;
          a.textContent = link.label;
          a.style.marginRight = '16px';
          links.appendChild(a);
        });
        dialog.appendChild(links);
        overlay.appendChild(dialog);
        body.appendChild(overlay);
      });
    },
  };
})(Drupal, drupalSettings, once);
