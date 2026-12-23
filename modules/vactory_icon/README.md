# Vactory icon
Provides icon picker form element.

### Installation
`drush en vactory_icon -y`

### Configuration
The module provides a new plugin system VactoryIconProvidersManager
which can be used to add new icon providers settings forms and logics.

By default the module provides two icon providers:
* Icomoon: The plugin implementation is under 
`vactory_icon/src/Plugin/VactoryIconProvider/IcomoonIconProvider.php`
* XML source: This plugin is generally use the frontend svg icons 
(http://localhost:3000/icons.svg), the plugin implementation is under
`vactory_icon/src/Plugin/VactoryIconProvider/XmlSourceIconProvider.php`

You could add new icon provider plugin same way as those two plugins above

### Displaying icons on pages
The stylesheet and font of the uploaded Icomoon archive
(`public://vactory_icon/`) are only loaded in the icon picker of the
back office. The module does not attach them to the pages of the site.

* Decoupled sites (Next): the front renders icons with its own `<Icon>`
  component; nothing else to do.
* Sites rendered by Drupal: the theme of the site must ship the same
  Icomoon project, with the same `icon-` class prefix. The `vactory` theme
  of vactory8 compiles it from
  `themes/vactory/assets/fonts/icons-font/vactory-icons-font/` (font,
  `selection.json`, `style.scss`).

When the icons of a project change, update both: the archive uploaded in
the `vactory_icon` settings, and the Icomoon project of the theme.
Otherwise an icon chosen in the picker shows nothing on the page.

### Maintainer

Brahim KHOUY <b.khouy@void.fr>
