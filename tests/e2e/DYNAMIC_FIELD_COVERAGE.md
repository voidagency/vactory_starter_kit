# Champ dynamique : fonctionnalités et couverture des tests

Inventaire tiré du code (`modules/vactory_dynamic_field` et ses sous-modules,
`vactory_decoupled`, `vactory_page_import`, `vactory_paragraph_clipboard`) et
croisé avec les tests (Redmine #73141). Composant critique : chaque
fonctionnalité doit avoir un parcours de bout en bout, ou dire pourquoi elle
n'en a pas.

Légende des colonnes :
- **e2e** : spec Playwright de `tests/e2e/specs/` (préfixe `dynamic-field-` omis).
- **PHP** : tests Kernel (K), ExistingSite (ES), Unit (U), Functional (F, non
  lancés par `stack test`) du profil.
- **Manque** : ce qui n'est vérifié par aucun test, avec la raison et la suite.

Templates de test : `tests/e2e/fixtures/dynamic-field/` (« E2E all fields »,
« E2E listing fields »), copiés dans les templates volatils
(`private://volatile-df`) par `fixtures/dynamic-field-setup.php`, retirés par
`dynamic-field-cleanup.php`. Ils contiennent un champ de chaque type géré par
la popin ; un type dont l'élément de formulaire n'existe pas sur le site est
retiré à la copie et signalé dans le rapport.

Parcours ajoutés par Redmine #73160 : `video`, `dynamic-views`, `limit`,
`excluded-disable-all` (templates de test `e2e_video`, `e2e_views`, `e2e_limit`) ;
puis `webform`, `node-queue`, `remote-video`, `rtl`, `edit-live`, `amp`,
`drag-drop`, `dynamic-views-filters` (templates `e2e_multiple`, `e2e_webform`,
`e2e_node_queue`, `e2e_cross_content`, `e2e_remote_video`, `e2e_views_filters`,
`e2e_views_queue` ; état du site préparé et remis par
`fixtures/dynamic-field-extra.php`).

PR en cours (pas encore sur 3.x) : #1241 (`multiple-lifecycle`, Redmine #73020 :
template multiple enregistré, ordre, éditeur du dashboard) et #1242 (Redmine
#73136 : retrait d'un élément qui garde l'ordre). Elles ne sont pas dupliquées ici.

## 1. Types de champs de la popin

| Type (settings.yml) | e2e | PHP | Manque |
|---|---|---|---|
| `text` (requis, `#maxlength`, compteur textfield_counter) | `all-field-types` ; `page-dynamic-field`, `add-one-more` (requis) | U `TextfieldCounterSettingsTest` | — |
| `textfield` | `all-field-types` | — | — |
| `textarea` | `all-field-types` ; `page-dynamic-field` | — | — |
| `text_format` (CKEditor 5, format) | `all-field-types`, `wysiwyg`, `modal-ckeditor5` | U `NoCkeditor4CodeTest` | — |
| `number` | `all-field-types` | — | — |
| `select` | `all-field-types` | — | — |
| `radios` | `all-field-types` | — | — |
| `checkbox` | `all-field-types` | — | — |
| conditions (`#states`, `conditions: visible`) | `all-field-types` | — | Conditions sur un groupe (`g_conditions`) et dans un template multiple (`{i}`) : non couvertes. |
| `date` | `all-field-types` | — | — |
| `datetime` (stocké en `Y-m-d H:i:s`) | `all-field-types` | — | — |
| `jquery_colorpicker` | `all-field-types` (si le module est actif) | — | Sélecteur de couleur lui-même (clic dans la palette) : valeur saisie au clavier. |
| `url_extended` (titre, URL, attributs) | `all-field-types`, `page-dynamic-field` (linkit) | ES `LinkitIntegrationTest`, `DynamicFieldLinksNormalizerTest` | Attributs du lien (id, class, target, rel) : non vérifiés au rendu. |
| `entity_autocomplete` (nœud, terme) | `all-field-types` | — | — |
| `image` (médiathèque) | `all-field-types`, `page-dynamic-field`, `add-one-more` | ES `DynamicFieldEmptyMediaJsonApiTest`, F `DynamicFieldMediaTest` | — |
| `file` (médiathèque, document) | `all-field-types` (dans un groupe) | ES `EmptyFileFieldRenderTest` | — |
| `video` (fichier mp4) | `video` (fixture `e2e-video.mp4`, mire de 1 s générée par ffmpeg) | — | — |
| `remote_video` (oEmbed) | `remote-video` (template multiple ; fournisseur oEmbed local nommé YouTube, aucun appel réseau ; vignette, rendu, front) | K `DummyVideoWithoutNetworkTest` (page factice) | — |
| `hidden` | — | — | Un seul template l'utilise ; valeur jamais saisie. |
| groupes `group_*` (`g_title`, détails repliés) | `all-field-types` (groupe avec un fichier puis un texte, suivi d'une image hors groupe) | — | — |
| champs communs `extra_fields` (et leurs groupes) | `all-field-types`, `add-one-more`, `translation` | — | — |
| `json_api_collection` | `all-field-types` (« E2E listing fields ») | U `JsonApiCollectionOptionalFiltersTest`, ES `DynamicFieldTemplatesJsonCharacterizationTest` | Filtres optionnels exposés (`optional_filters`) : unitaire seulement. |
| `decoupled_entity_reference` | `all-field-types` (« E2E listing fields ») | — | — |
| `dynamic_views` | `dynamic-views` (vue du cœur `content_recent`, limite saisie, rendu Drupal et front) ; `dynamic-views-filters` (file d'entités `entity_queue` choisie dans la popin, ordre de la file ; argument saisi `args` ; `args_filters`) ; `core-replacements` (vues intégrées par `vactory_render`) | — | `args_filters` : la popin ne s'ouvre pas, défaut (voir les défauts) ; test attendu en échec. |
| `vactory_icon_picker` | `vactory-icon-icomoon` | — | — |
| `webform_decoupled` | `webform` (template multiple, un webform par élément ; schéma lu par le front) | F `WebformParagraphTest` (non lancé) | — |
| `node_queue` | `node-queue` (template multiple, pages choisies par élément, rendu, front, réédition) | — | Avertissement PHP connu à chaque reconstruction AJAX (voir les défauts). |
| `json_api_cross_content` | `node-queue` (contenus croisés des pages par leur étiquette, lus par le front) | ES `CrossContent*Test` (cache, entité, imbrication, requête, réponse) | — |
| `json_api_cross_bundles`, `dynamic_api_fetch` | — | — | Non couverts : hors des huit points de Redmine #73160 ; `dynamic_api_fetch` appelle une API externe depuis PHP (un parcours demanderait un faux service local, comme pour oEmbed). |
| éléments propres à un module (`vactory_satisfaction`, `vactory_help_center*`, `vactory_seo_search`, `mailchimp_decoupled`, `dynamic_video_ask`, `media_video`, `vactory_dynamic_block_select`, `tokens_tree`) | — | K par module (installation, rendu) | Hors champ dynamique au sens strict : à couvrir par le module qui les livre. |

## 2. Popin : choix et édition d'un template

| Fonctionnalité | e2e | PHP | Manque |
|---|---|---|---|
| Onglets par catégorie, tri, « Others » | `modal-settings` | ES `WidgetsManagerCharacterizationTest` | — |
| Recherche dans un onglet | `modal-settings`, `modal-ckeditor5`, #1241 | — | — |
| « Next » sans template : message | `modal-settings` | — | — |
| Catégorie « All » (réglage) | `modal-settings` | — | — |
| Mode liste déroulante (réglage) | `modal-settings` | — | — |
| Templates exclus (`excluded_widgets`, YAML) | `modal-settings` (`widgets`), `excluded-disable-all` (`disable_all`, avec et sans `except`) | K `DynamicFieldSettingsSchemaTest` | — |
| Fournisseurs autorisés du champ (`allowed_providers`) | `modal-settings` (paragraphe), `block-component` (bloc, aucun coché) | — | — |
| Captures des templates (formulaire des captures) | `modal-settings` | — | — |
| Template multiple : « Add one more », limite, « Remove », poids | `add-one-more`, `wysiwyg`, `limit` (`limit: 2`), #1241, #1242 | ES `ModalFormAddOneMoreTest`, K `ModalFormRemoveComponentTest` (#1242) | — |
| Glisser-déposer des éléments | `drag-drop` (popin Drupal, SortableJS : poids recalculés, ordre enregistré, rendu, front, repris) ; #1241 (dashboard) | — | — |
| Validation (requis) dans la popin | `all-field-types`, `add-one-more` | — | — |
| Réédition : valeurs reprises | `all-field-types`, `page-dynamic-field`, `wysiwyg`, #1241 | — | — |
| Popin au-dessus de l'administration de Gin (barre latérale, croix cliquable) | `modal-gin-sidebar` (3 tailles d'écran) | — | — |
| Accès à la popin | — | ES `ModalFormAccessTest` | — |
| Widget introuvable (module désactivé) | — | ES `MissingWidget*Test` (formulaire, rendu, appelants, JSON:API, édition en ligne) | — |
| Champ à plusieurs valeurs (cardinalité illimitée, `field_tab_templates`) | `multi-template-paragraph` | — | — |
| Auto populate | `default-preview` | ES `AutoPopulateWidgetsTest` | — |
| Contenu en attente (case, tableau de bord) | `pending-content` | — | — |

## 3. Plateformes et sources de templates

| Fonctionnalité | e2e | PHP | Manque |
|---|---|---|---|
| Plateformes des modules (`@PlatformProvider`, dossier `widgets`) | `templates-local-assets` (liste et aperçus de chaque template) | K `MissingWidgetsFolderTest`, `DynamicFieldInstallTest` | — |
| Templates volatils (`vactory_dynamic_field_volatile`) | toutes les nouvelles specs (templates de test) | K `VolatileWidgetsFolderTest` | — |
| Pages importées (`vactory_page_import`, plateforme « Imported content ») | `page-import` (export/import Excel), `templates-missing-import-folder` | K `ImportedWidgetsFolderTest` | Import d'un fichier qui crée des templates `vactory_page_import:*` : non couvert. |
| Page factice (`vactory_dynamic_field_dummy`) | `dummy-page` | K `DummyImageWithoutNetworkTest`, `DummyVideoWithoutNetworkTest`, U `GenerateDummyPageServiceTest` | — |
| Liste et aperçu statique des templates | `templates-local-assets`, `default-preview` | K `DefaultPreviewTest` | — |
| Générateur (`vactory_dynamic_field_generator`), export JSON (`vactory_content_package`) | — | U `DynamicFieldJsonGeneratorDummyDataTest`, `MissingWidgetNormalizeTest`, F `DynamicFieldImportExportTest` | Écrans du générateur : non couverts (outillage de développement). |
| Rapport d'usage (`vactory_dynamic_field_usage`) | `all-field-types` | — | — |

## 4. Enregistrement et rendu

| Fonctionnalité | e2e | PHP | Manque |
|---|---|---|---|
| Rendu Drupal (Twig du template, `template.html.twig`) | `all-field-types`, `page-dynamic-field`, `wysiwyg`, `block-component`, #1241 | K `NonMultipleWidgetRenderTest` | — |
| Gabarit AMP (`template.amp.html.twig`) | `amp` (page `?amp` connectée et anonyme, réédition) | ES `AmpIntegrationTest` (`vactory_amp`) | — |
| Rendu découplé (JSON:API, enhancer, `DynamicFieldManager`) | `all-field-types`, `page-dynamic-field`, `wysiwyg`, `translation`, `pending-content`, `multi-template-paragraph` | ES `DynamicFieldTemplatesJsonCharacterizationTest`, `DynamicFieldLinksNormalizerTest`, `DynamicFieldEmptyMediaJsonApiTest`, K `NodeNormalizerTest` | — |
| Édition en direct (`decoupled_edit_live_mode`, marqueurs `{LiveMode}`, `POST /api/edit_live_mode`) | `edit-live` (marqueurs pour l'éditeur, aucun en anonyme, endpoint refusé en anonyme, texte modifié en base, au rendu et au front) | ES `TranslationsEndpointCacheTest` (i18n) | Réglage changé après coup : défaut (voir les défauts) ; test attendu en échec. Image en direct (`/api/edit_live_mode_image`) : non couverte. |
| Bloc de contenu (`vactory_block_component`) | `block-component` | — | — |
| Traduction d'une page multilingue | `translation` ; `rtl` (arabe : formulaire, popin et page de droite à gauche, élément ajouté dans la traduction, front) | — | — |
| Copier-coller de paragraphes | `paragraph-clipboard` | K `PasteRouteTest` | — |
| Éditeur de page du dashboard (`vactory_dashboard`, hors profil) | #1241 | — | Erreurs JS connues : Redmine #73137. |
| Contenus Google Sheets (`tx:`, `img:`, `cta:`) | — | — | Demande `vactory_content_sheets` et un accès réseau. |
| Politique d'erreur de rendu (`df_errors_policy`) | — | — | Non couverte. |
| Mises à jour (update hooks) | — | K `UpdateJqueryUiAccordionTest`, `UpdateParagraphsEditTest` | — |

## Contrôles communs des nouvelles specs

- Toute erreur JavaScript non attrapée fait échouer le test.
- Tout avertissement ou erreur PHP fait échouer le test : message d'erreur
  affiché (`.messages--error`, « Warning: », « Deprecated: »), message PHP
  dans une réponse HTML ou AJAX, entrée `php` ou `vactory_dynamic_field` de
  niveau avertissement ou plus grave dans le journal pendant le test. Liste
  des cas connus : `KNOWN_JS_ERRORS` et `KNOWN_PHP_MESSAGES` de
  `lib/dynamic-field.ts`, chacun avec son ticket (l'éditeur du dashboard,
  #73137, n'est ouvert que par la spec de #1241).
- Un défaut du profil trouvé par un parcours et pas encore corrigé : test
  attendu en échec (`test.fail`, raison dans la spec) ou entrée de
  `KNOWN_PHP_MESSAGES` ; il passe au rouge quand le défaut est corrigé.
- Lecture « comme le front » en anonyme : `anonymousApi()` part d'une session
  vide. Avant Redmine #73160, il reprenait la session de l'administrateur
  (`test.use({ storageState })`) : les lectures dites anonymes des parcours
  étaient faites connecté (corrigé, ainsi que dans `wysiwyg` et
  `page-dynamic-field`).
- Chaque spec crée, enregistre, vérifie en base (`E2E_DRUSH`), vérifie le rendu
  et nettoie ce qu'elle a créé ; les réglages changés sont remis.

## Défauts trouvés par ces parcours (pile locale, Drupal 11.4)

Chaque défaut garde son parcours rouge jusqu'au correctif (tickets à créer) :

| Défaut | Parcours rouge | Code |
|---|---|---|
| Un champ `file` (ou `remote_video`) dans un groupe laisse les `#parents` du formulaire de la popin pointer sur lui : tous les champs construits ensuite sont rangés sous `components[0][<groupe>][<fichier>]`, et leurs valeurs ne sont pas enregistrées à leur place. | `all-field-types` › « fichier dans un groupe » | `ModalForm::buildWidgetForm()`, `src/Form/ModalForm.php:586` (la remise des parents ne traite que `image`, alors que la ligne 548 les change aussi pour `file` et `remote_video`) |
| Mode « liste déroulante » des réglages : la popin ne s'ouvre plus (`TypeError: ksort(): Argument #1 ($array) must be of type array, null given`, `Drupal.AjaxError`). | `modal-settings` › « réglages … liste déroulante » | `ModalForm::buildWidgetSelectorForm()`, `src/Form/ModalForm.php:934` (`$form['templates_tabs']` n'existe pas dans ce mode) |
| Export des pages (`/admin/structure/vactory_page/export`) : `RuntimeException: Fetch mode FETCH_KEY_PAIR is not supported` en Drupal 11.4, liste vide. | `page-import` | `vactory_page_import/src/Form/Export.php:61` |
| Élément `dynamic_views` d'un template qui ne déclare pas `args`, `entity_queue` ou `vocabularies` (cas des exemples livrés) : trois avertissements PHP à chaque construction de la popin, `Undefined array key "args"` et `"entity_queue"`, et `foreach() argument must be of type array\|object, string given` (cases des vocabulaires, valeur par défaut `''`). | `dynamic-views` | `DynamicViews::processElement()`, `src/Element/DynamicViews.php:143` et `:155` (lecture sans `??`), `:180` (`#default_value` à `''` au lieu de `[]`) ; avertissement levé dans `Checkboxes::valueCallback()` |
| `args_filters` de `dynamic_views` (filtres déclarés par le template) : la popin ne s'ouvre pas, `InvalidArgumentException: "type" is an invalid render array key` (500, `Drupal.AjaxError`). Aucun template livré ne s'en sert. | `dynamic-views-filters` › « args_filters » (attendu en échec), Redmine #73227 | `DynamicViews::processElement()`, `src/Element/DynamicViews.php` : lit `$element['args_filters']` et l'y laisse ; le constructeur de formulaires le prend pour des éléments enfants (`Element::children()`) |
| Édition en direct : la valeur du champ dynamique dans le JSON:API du nœud ne porte pas le tag de cache de `vactory_dynamic_field.settings` ; `decoupled_edit_live_mode` changé, l'éditeur garde l'ancien état (marqueurs ou non) jusqu'à un vidage des caches. | `edit-live` › « réglage coupé après coup » (attendu en échec), Redmine #73228 | `DynamicFieldManager::handleEditLiveModeFormat()` et `EditLiveModeHelper::checkAccess()` (`vactory_decoupled`) : config lue sans ajouter sa cacheabilité |
| `node_queue` : à chaque reconstruction AJAX de la popin (« Add one more », enregistrement), `foreach() argument must be of type array\|object, string given` : la valeur des pages est la chaîne saisie dans l'autocomplétion. | `node-queue` (entrée de `KNOWN_PHP_MESSAGES`), Redmine #73229 | `NodeQueueElement::processElement()`, `modules/vactory_dynamic_field_decoupled/src/Element/NodeQueueElement.php:85` |
| Templates volatils (et importés) avec un `file_private_path` absolu hors de la racine du site : listés dans la popin mais non rendus (« Template ".../volatile-df/<id>/template.html.twig" is not defined »). | `all-field-types` › « collection JSON:API … » sur une pile au chemin privé absolu | `VactoryDynamicFieldVolatile::widgetsDirectory()` (#73138) et `VactoryPageImport::widgetsDirectory()` (#73020) ; inclusion par `templates/main.html.twig:14` |

Le parcours des captures n'attend pas le message « The configuration options
have been saved. » : `DynamicFieldScreenshot::submitForm()` n'appelait pas
`parent::submitForm()` (corrigé par Redmine #73160, PR #1353, avec le schéma
de `vactory_dynamic_field.screenshot_settings` ; test Kernel
`ScreenshotSettingsSubmitTest`). L'enregistrement est vérifié dans la config.
