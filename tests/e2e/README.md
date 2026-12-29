# Parcours navigateur (Playwright)

Parcours de bout en bout d'un contributeur, dans un vrai navigateur, sur un site
du profil. Rejoués à chaque release du profil et sur les PR qui touchent
l'administration (thème gin, paragraphs, Dynamic Field, médiathèque, linkit).
Suivi : Redmine #71385 (parcours), #71564 (stratégie de tests).

Outillage de développement : exclu de l'archive installée par Composer
(`.gitattributes`).

## Lancer

Contre une instance `stack` (`docs/dev-stack.md`) :

```sh
scripts/stack/stack up e2e            # si l'instance n'existe pas
tests/e2e/run.sh e2e                  # toutes les specs
tests/e2e/run.sh e2e --headed         # options passées à « playwright test »
```

`run.sh` :

1. lit l'adresse du site (`stack url`) ;
2. prépare le site : active `vactory_dynamic_field_default` (les templates
   utilisés par les parcours), `E2E_SKIP_PREPARE=1` pour ne pas le faire ;
3. installe les dépendances (`npm ci`) et Chromium si besoin ;
4. demande un lien de connexion à usage unique (`stack uli`, compte
   `stack_editor`) et le passe à Playwright par variable d'environnement : il
   n'est ni affiché ni écrit. La connexion se fait avant les tests, sans trace
   ni vidéo (`global-setup.ts`) ;
5. donne au test une commande drush de l'instance (`E2E_DRUSH`) pour les
   vérifications en base.

Résultats : `test-results/` (captures nommées des étapes, vidéo, trace),
`playwright-report/` (`npx playwright show-report`). `E2E_OUTPUT_DIR` et
`E2E_REPORT_DIR` changent ces dossiers. `E2E_USER=<compte>` connecte un
autre compte que `stack_editor` (administrateur), par exemple un compte au seul
rôle `webmaster` pour vérifier les droits d'un éditeur. Les traces contiennent le cookie de
session de l'instance : ne pas les publier ailleurs.

Hors `stack`, sur un autre site local : `E2E_BASE_URL`, `E2E_LOGIN_URL`
(`drush uli`) et, optionnel, `E2E_DRUSH` (ex. `ddev drush`), puis
`npx playwright test`.

## Parcours

`specs/page-dynamic-field.spec.ts` : créer puis modifier une page (`vactory_page`)
avec un paragraphe « Template » (`vactory_component`) rempli par la popin Dynamic
Field, template « DWidget Links » (`vactory_default:16` : image, texte
alternatif, description, lien).

1. Contenu > Add content > Page ; titre, description de page, titre du paragraphe.
2. Popin : « Choose template », onglet Content, « DWidget Links », Next.
3. Image : « Add media », envoi de `fixtures/e2e-image.png` dans la
   médiathèque, texte alternatif, Save, insertion.
4. Description, titre du lien, lien choisi dans l'autocomplete linkit
   (« Homepage » → `/node/<nid>`), « Save template ».
5. Enregistrement de la page publiée : message « has been created ».
6. Vérifications : base (nœud publié, données du Dynamic Field), page Drupal
   rendue (texte, image, lien vers la page choisie), JSON:API lu comme le front
   (`/api/router` puis la ressource du nœud avec ses paragraphes, en anonyme :
   texte, URL de l'image servie, lien résolu vers le nœud choisi).
7. Modification : rouvrir la popin (« Edit template »), valeurs reprises,
   nouveau texte, enregistrement : message « has been updated », mêmes
   vérifications, l'ancien texte a disparu.

Erreurs JavaScript : toute erreur non attrapée d'une page fait échouer le test,
sauf celles de `KNOWN_JS_ERRORS` (spec), chacune liée à son ticket Redmine,
limitée aux pages où elle est connue et signalée dans la sortie et les
annotations du rapport. Les erreurs de console sont jointes au rapport.

`specs/dynamic-field-add-one-more.spec.ts` : popin Dynamic Field d'un template
multiple, « Cards » (`vactory_default:61` : image et titre de carte requis, titre
de section commun), sans enregistrer la page (rien en base, rien à nettoyer)
(Redmine #72708).

1. Nouvelle page (`/node/add/vactory_page`), paragraphe Template ; popin :
   onglet « Animated DFs », « Cards », Next ; titre de section et titre de la
   carte 1, image vide.
2. « Add one more » deux fois : 3 composants, valeurs saisies gardées, aucun
   message d'erreur.
3. « Save template » : refusé, « Card image field is required. » et « Card title
   field is required. » dans la popin, valeurs gardées.
4. « Remove » du composant 3 : 2 composants, valeurs gardées.

`specs/dynamic-field-multiple-lifecycle.spec.ts` : vie complète d'un template
multiple enregistré, « DWidget Links » (`vactory_default:16` : image, texte
alternatif, description, lien par élément ; « Cards » n'a pas de gabarit rendu)
(Redmine #73020). Pages, paragraphes, médias et fichiers créés supprimés à la fin
(`E2E_DRUSH` ; sans lui, le parcours est sauté).

1. Back-office Drupal : popin, templates de plusieurs plateformes et aperçus de
   l'onglet chargés ; trois éléments (image envoyée dans la médiathèque, texte
   alternatif, description, lien) ; ordre changé par les poids, puis
   « Remove » du premier : valeurs et ordre choisi gardés (Redmine #73136) ;
   page enregistrée publiée.
2. En base : deux éléments dans l'ordre des poids, image, texte, lien.
3. Page rendue : éléments dans l'ordre, image et lien ; élément retiré absent.
4. Réédition : ordre et valeurs repris dans la popin ; un élément modifié,
   enregistré ; base et page rendue à jour.
5. Éditeur de page de `vactory_dashboard` (si le module est actif) : « Add
   block », « Add Template », aperçus chargés, recherche du template ; trois
   éléments (image envoyée dans la médiathèque du dashboard) ; un retiré, un
   glissé en tête (glisser-déposer HTML5) ; page enregistrée publiée ; base et
   page rendue dans l'ordre ; réédition : ordre repris, un élément modifié,
   enregistré par « Enregistrer » du bloc (qui enregistre la page) ; base et
   page rendue à jour. Erreurs JavaScript connues du dashboard au chargement de
   l'éditeur (expressions Alpine.js, `KNOWN_DASHBOARD_ERRORS`) notées dans le
   rapport, sans faire échouer le test.

`specs/dynamic-field-default-preview.spec.ts` : template sans `static.html.twig`
posé avec « Auto populate », « DF: Temoignage rating » (`vactory_default:33`)
(Redmine #72725). « Auto populate » est activé par drush (`E2E_DRUSH`) le temps
du parcours, puis remis ; sans `E2E_DRUSH`, le parcours est sauté.

1. Nouvelle page, paragraphe Template ; popin : « Auto populate » coché, onglet
   « Testimonials », le template, Next : la popin se ferme, le champ est rempli.
2. Page enregistrée publiée.
3. Page rendue : aperçu par défaut, nom du template et badge « Static template
   to adapt », sans l'alerte « Static template doesn't exist ».
4. Page de démo du template (`/vactory/templates/view/vactory_default:33`) : même
   aperçu, sans « Template non disponible ».

`specs/dynamic-field-block-component.spec.ts` : bloc de contenu
`vactory_block_component` (champ `field_dynamic_block_components`) rempli par la
popin Dynamic Field, template « D47 - Ancre V1 » (`vactory_default:47`, deux
éléments) (Redmine #72623). Réglages du champ remis comme avant et placement du
bloc retiré à la fin (`E2E_DRUSH` ; sans lui, le parcours est sauté).

1. Réglages du champ enregistrés par Field UI, sans erreur, aucun fournisseur
   coché ; puis réglages livrés par le module réappliqués par l'API de config
   (deux fournisseurs décochés, `'0'` avec le schéma), comme sur un site neuf.
2. Nouveau bloc (`/block/add/vactory_block_component`) : champ vide, « Choose
   template ».
3. Popin : onglet Content, le template (fournisseur décoché : la popin les
   propose tous), Next, deux éléments (« Add one more »), « Save template ».
4. Bloc enregistré : données du Dynamic Field en base.
5. Bloc placé dans la région content du thème par défaut : `/user` affiche les
   deux éléments.

`specs/dynamic-field-modal-ckeditor5.spec.ts` : popin Dynamic Field, recherche
d'un template puis champ texte formaté (CKEditor 5) du template « Banner
default » (Redmine #72975). N'enregistre rien.

1. Nouvelle page : le script CKEditor 4 de `vactory_core` n'est plus chargé.
2. Popin, onglet « Banners » : la recherche ne laisse que « Banner default » ;
   choix, Next.
3. L'éditeur CKEditor 5 de la popin se remplit ; global `CKEDITOR` absent ;
   aucune erreur JavaScript.

`specs/dynamic-field-modal-gin-sidebar.spec.ts` : popin « Choose template »
au-dessus de la barre latérale du formulaire de Gin (Redmine #72497). Gin mis en
thème d'administration le temps du test (remis comme avant à la fin). N'enregistre
rien. `E2E_USER=<compte webmaster>` pour le parcours d'un éditeur.

1. Pour 1280×800, 1440×900 et 1920×1080 : nouvelle page, barre latérale de Gin
   ouverte, « Choose template ».
2. La croix de la popin est dans la zone de la barre ; z-index de la popin
   supérieur à celui de la barre ; l'élément au point de la croix est la croix.
3. La croix ferme la popin.

`specs/dynamic-field-wysiwyg.spec.ts` : champs WYSIWYG (CKEditor 5) de la popin
Dynamic Field (Redmine #72975). Trois pages publiées laissées sur l'instance.

1. « D28 - Content with CTA » (`vactory_default:28`) : gras, liste à puces et
   lien (formulaire de lien de CKEditor 5) saisis par la barre d'outils ; page
   enregistrée ; HTML retrouvé en base, dans la page rendue, dans le JSON:API
   lu par le front et dans l'éditeur à la réouverture.
2. « D29 - Content Paragraphs 2 Cols » (`vactory_default:29`, multiple) :
   « Add one more » deux fois, saisie dans chaque éditeur et de nouveau dans le
   premier après les rechargements AJAX ; « Remove » d'un élément, éditeurs
   toujours utilisables ; ordre inversé par les poids ; ordre et contenus
   retrouvés dans la page rendue, le JSON:API et la popin rouverte.
3. « D17 - Contenu libre » (`vactory_default:17`, non multiple) : texte et gras
   saisis dans CKEditor 5 ; page enregistrée ; texte affiché dans la page
   rendue (Redmine #73014).

`specs/core-replacements.spec.ts` : pages qui passent par les fonctions du cœur
remplacées en Drupal 11.4 (Redmine #72292). Contenu créé puis supprimé par
`fixtures/core-replacements-setup.php` et `-cleanup.php` (`drush php:script`).

1. Visiteur : page dont le template Dynamic Field intègre deux vues par
   `vactory_render('views', ...)` : « Recent content » affichée, « Content »
   refusée ; extrait (formateur « Excerpt ») coupé à la phrase ; bloc placé lu
   dans `internal_blocks` de JSON:API.
2. Administrateur : la vue « Content » intégrée est affichée.
3. Lien à usage unique du mail de réinitialisation (rappel de jetons de
   `vactory_decoupled`) échangé contre un jeton (`/oauth/one-time-token`),
   refusé avec un hachage modifié. Le lien et le secret du client restent en
   mémoire.

`specs/social-media-links-block.spec.ts` : bloc « Social Media Links » livré par
le profil (`block.block.socialmedialinks`, module `social_media_links`, Redmine
#72409). Bloc activé par `fixtures/social-media-links-setup.php`, remis comme
avant par `-cleanup.php` (`drush php:script`).

1. Visiteur : bloc rendu dans le thème par défaut, liens des plateformes
   remplies dans l'ordre des poids, préfixe d'URL de la plateforme.
2. Front : `/api/available-social-media` (`vactory_decoupled`) liste les
   plateformes du module.
3. Administrateur : formulaire du bloc enregistré (valeur d'une plateforme,
   « Show name ») ; config stockée conforme au schéma du module (poids
   entiers, `show_name` booléen), page rendue avec la nouvelle valeur.

`specs/dynamic-field-dummy-page.spec.ts` : page factice du formulaire « Generate
page » (`/admin/dyanmic_fields/generate`, `vactory_dynamic_field_dummy`),
template « Banner default » (Redmine #72981).

1. Formulaire : titre, anglais, template coché ; batch lancé, message de succès.
2. En base : les deux images de la page sont des images livrées par le module
   (`generated-media-for-dummy-content-dummy-<n>.jpg`), aucune téléchargée.
3. Page, paragraphes et médias générés supprimés à la fin.

`specs/dynamic-field-templates-local-assets.spec.ts` : liste et aperçus des
templates du champ dynamique sans requête externe (Redmine #72981).

1. Modules de widgets du profil activés s'ils ne le sont pas (`default`,
   `bootstrap`, `froala`, `sliders`, `wysiwyg_templates` de
   `vactory_dynamic_field`) ; ils restent actifs (les styles d'image de
   `vactory_dynamic_field_sliders` restent à sa désinstallation et empêchent de
   le réactiver).
2. Liste des templates (`/vactory/templates/list`), chaque onglet, puis
   l'aperçu (`/vactory/templates/view/<template>`) de chaque template listé,
   page défilée jusqu'en bas (images différées).
3. Toute requête vers un autre domaine que le site est notée et coupée ; le
   test échoue s'il y en a une (liste dans la sortie : page, puis adresse), ou
   si une image de `vactory_placeholder_image()` (SVG en ligne de
   `vactory_core`) ne s'affiche pas, ou si aucune n'est trouvée.

`specs/vactory-icon-icomoon.spec.ts` : icônes Icomoon de `vactory_icon`, de
l'archive envoyée jusqu'à l'icône rendue (Redmine #73021). État préparé par
`fixtures/vactory-icon-setup.php` (module activé, fournisseur Icomoon, deux
archives faites du paquet livré par le module), remis comme avant par
`fixtures/vactory-icon-cleanup.php` (pages et archives du parcours supprimées,
fichiers et réglages des icônes rétablis).

1. Réglages des icônes : envoi de l'archive : succès, fichiers inutiles
   ignorés et nommés.
2. Popin Dynamic Field « Toolbox with tooltip » (`vactory_default:36`) : le
   sélecteur liste les 451 icônes, dessinées par la police envoyée.
3. Icône choisie, page enregistrée : la page (visiteur) rend
   `<i class="icon-pencil">`.
4. Archive avec un chemin `../` : refusée avec un message, aucun fichier écrit,
   les icônes en place restent dans le sélecteur.

`specs/dynamic-field-templates-missing-import-folder.spec.ts` : liste des
templates sur un site sans `sites/default/private` (Redmine #73020).

1. `vactory_page_import` activé s'il ne l'est pas (il reste actif) ;
   `sites/default/private` mis de côté par drush le temps du test, remis en
   place à la fin (ce que la liste a créé est retiré).
2. Liste des templates (`/vactory/templates/list`) puis chaque onglet : 200, et
   au moins un template listé. Avant #73020 : 500 (dossier des pages importées
   absent).

### Champ dynamique : parcours complets (Redmine #73141)

Matrice fonctionnalité → test → manque : `DYNAMIC_FIELD_COVERAGE.md`. Aides
communes : `lib/dynamic-field.ts` (erreurs JS, avertissements PHP à l'écran,
dans les réponses et dans le journal, drush, popin, médiathèque, JSON:API).
Templates de test « E2E all fields » et « E2E listing fields »
(`fixtures/dynamic-field/`), copiés dans les templates volatils par
`fixtures/dynamic-field-setup.php` et retirés par `dynamic-field-cleanup.php` ;
`fixtures/dynamic-field-modules.php` active le temps d'un parcours un module qui
ne l'était pas. Sans `E2E_DRUSH`, ces parcours sont sautés.

- `specs/dynamic-field-all-field-types.spec.ts` : chaque type de champ de la
  popin (texte, compteur, texte formaté, nombre, liste, radios, case et champ
  conditionnel, date, date et heure, couleur, lien, autocomplete nœud et terme,
  groupe avec document, image, champs communs), validation d'un champ requis,
  base, rendu Drupal, JSON:API anonyme, réédition, rapport d'usage ;
  collection JSON:API et référence d'entités.
- `specs/dynamic-field-translation.spec.ts` : traduction française d'une page,
  une valeur par langue en base, au rendu et en JSON:API.
- `specs/dynamic-field-modal-settings.spec.ts` : catégories, recherche, aucun
  template choisi ; réglages « All », templates exclus, liste déroulante ;
  fournisseurs autorisés du champ ; captures des templates.
- `specs/dynamic-field-pending-content.spec.ts` : contenu en attente (case de
  la popin, base, tableau de bord, JSON:API).
- `specs/dynamic-field-paragraph-clipboard.spec.ts` : copier-coller d'un
  paragraphe à champ dynamique entre deux pages.
- `specs/dynamic-field-page-import.spec.ts` : export puis import Excel d'une
  page (`vactory_page_import`).
- `specs/dynamic-field-multi-template-paragraph.spec.ts` : champ à plusieurs
  valeurs (paragraphe multi templates, onglet avec deux templates).

Parcours de Redmine #73160 (templates `e2e_multiple`, `e2e_webform`,
`e2e_node_queue`, `e2e_cross_content`, `e2e_remote_video`,
`e2e_views_filters`, `e2e_views_queue`). `fixtures/dynamic-field-extra.php
-- <setup|restore> <cas>` prépare puis remet le site : langue arabe (`ar`),
fournisseur oEmbed local (`oembed`), vue et file de test (`views`), AMP
(`amp`), contenus croisés (`cross_content`).

- `specs/dynamic-field-webform.spec.ts` : `webform_decoupled`, un webform par
  élément d'un template multiple ; base, rendu, schéma lu par le front,
  réédition.
- `specs/dynamic-field-node-queue.spec.ts` : `node_queue` (pages choisies par
  élément) et contenus croisés (`json_api_cross_content`, pages de même
  étiquette).
- `specs/dynamic-field-remote-video.spec.ts` : `remote_video` sans réseau
  (fournisseur oEmbed local nommé YouTube ; requêtes du navigateur vers les
  fournisseurs de vidéos coupées).
- `specs/dynamic-field-rtl.spec.ts` : traduction arabe, popin et pages de
  droite à gauche, élément ajouté dans la traduction.
- `specs/dynamic-field-edit-live.spec.ts` : édition en direct, marqueurs
  `{LiveMode}` lus par l'éditeur, `POST /api/edit_live_mode`.
- `specs/dynamic-field-amp.spec.ts` : `template.amp.html.twig` rendu sur la
  page AMP (`?amp`).
- `specs/dynamic-field-drag-drop.spec.ts` : glisser-déposer des éléments dans
  la popin (SortableJS), poids, ordre enregistré et repris.
- `specs/dynamic-field-dynamic-views-filters.spec.ts` : `dynamic_views`,
  `entity_queue`, argument saisi, `args_filters`.

Un défaut du profil trouvé par un parcours et pas encore corrigé est un test
attendu en échec (`test.fail`, raison dans la spec) ou une entrée de
`KNOWN_PHP_MESSAGES` : la suite reste verte, et le test passe au rouge quand
le défaut est corrigé.

## Ce que le parcours ne couvre pas

- Le rendu par le front Next (`vactory_next`) : il vérifie la sortie JSON:API
  que le front lit, pas la page du front.
- Les fonctionnalités listées en « Manque » dans `DYNAMIC_FIELD_COVERAGE.md`.
- Les autres thèmes d'administration que celui de l'instance (gin ou claro), et
  les autres navigateurs que Chromium.
