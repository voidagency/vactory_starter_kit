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
`excluded-disable-all` (templates de test `e2e_video`, `e2e_views`, `e2e_limit`).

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
| `remote_video` (oEmbed) | — | K `DummyVideoWithoutNetworkTest` (page factice) | Demande un appel réseau (oEmbed YouTube/Vimeo) : hors parcours sans réseau. |
| `hidden` | — | — | Un seul template l'utilise ; valeur jamais saisie. |
| groupes `group_*` (`g_title`, détails repliés) | `all-field-types` (groupe avec un fichier puis un texte, suivi d'une image hors groupe) | — | — |
| champs communs `extra_fields` (et leurs groupes) | `all-field-types`, `add-one-more`, `translation` | — | — |
| `json_api_collection` | `all-field-types` (« E2E listing fields ») | U `JsonApiCollectionOptionalFiltersTest`, ES `DynamicFieldTemplatesJsonCharacterizationTest` | Filtres optionnels exposés (`optional_filters`) : unitaire seulement. |
| `decoupled_entity_reference` | `all-field-types` (« E2E listing fields ») | — | — |
| `dynamic_views` | `dynamic-views` (vue du cœur `content_recent`, limite saisie, rendu Drupal et front) ; `core-replacements` (vues intégrées par `vactory_render`) | — | Filtres par taxonomie (`args_filters`) et file d'entités (`entity_queue`) : non couverts. Parcours rouge : avertissements PHP de l'élément (voir les défauts). |
| `vactory_icon_picker` | `vactory-icon-icomoon` | — | — |
| `webform_decoupled` | — | — | Demande webform et `vactory_decoupled_webform` actifs. Ticket à créer. |
| `node_queue`, `json_api_cross_bundles`, `json_api_cross_content`, `dynamic_api_fetch` | — | ES `CrossContentEntityIdTest`, `CrossContentResponseTest` (cross content) | Éléments des sous-modules décorrélés (entityqueue, cross content) ; un parcours par module si on les juge critiques. |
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
| Glisser-déposer des éléments | #1241 (dashboard) | — | Glisser-déposer dans la popin Drupal (jQuery UI sortable) : non couvert. |
| Validation (requis) dans la popin | `all-field-types`, `add-one-more` | — | — |
| Réédition : valeurs reprises | `all-field-types`, `page-dynamic-field`, `wysiwyg`, #1241 | — | — |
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
| Rendu Drupal (Twig du template, `template.html.twig`) | `all-field-types`, `page-dynamic-field`, `wysiwyg`, `block-component`, #1241 | K `NonMultipleWidgetRenderTest` | Gabarit AMP (`template.amp.html.twig`) : non couvert. |
| Rendu découplé (JSON:API, enhancer, `DynamicFieldManager`) | `all-field-types`, `page-dynamic-field`, `wysiwyg`, `translation`, `pending-content`, `multi-template-paragraph` | ES `DynamicFieldTemplatesJsonCharacterizationTest`, `DynamicFieldLinksNormalizerTest`, `DynamicFieldEmptyMediaJsonApiTest`, K `NodeNormalizerTest` | Mode « edit live » (`decoupled_edit_live_mode`) : non couvert. |
| Bloc de contenu (`vactory_block_component`) | `block-component` | — | — |
| Traduction d'une page multilingue | `translation` | — | Arabe (RTL) : non couvert. |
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
  `lib/dynamic-field.ts`, chacun avec son ticket (vide à ce jour ; l'éditeur du
  dashboard, #73137, n'est ouvert que par la spec de #1241).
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
| Templates volatils (et importés) avec un `file_private_path` absolu hors de la racine du site : listés dans la popin mais non rendus (« Template ".../volatile-df/<id>/template.html.twig" is not defined »). | `all-field-types` › « collection JSON:API … » sur une pile au chemin privé absolu | `VactoryDynamicFieldVolatile::widgetsDirectory()` (#73138) et `VactoryPageImport::widgetsDirectory()` (#73020) ; inclusion par `templates/main.html.twig:14` |

Le parcours des captures n'attend plus le message « The configuration options
have been saved. » : `DynamicFieldScreenshot::submitForm()` n'appelle pas
`parent::submitForm()`. L'enregistrement est vérifié dans la config.
