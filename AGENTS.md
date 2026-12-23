# Règles pour contribuer au profil

Ce fichier s'adresse à toute personne ou tout agent qui modifie le profil `vactory_starter_kit`. Il complète [RELEASING.md](RELEASING.md) (changelog, numéro de version, release) et le [modèle de PR](.github/pull_request_template.md), sans les répéter.

## Le contexte qui change tout
- **Le dépôt est public.** Rien de sensible dans le code, les commits, les PR ni le changelog : pas de secret, pas de nom de client, pas d'infrastructure, pas de détail d'exploitation pour un correctif de sécurité. Le détail va dans le ticket Redmine.
- **Une cinquantaine de projets clients consomment le profil**, chacun en version figée, avec leur config par Features, leurs thèmes, leurs fronts Next et leur code. Un changement du profil leur arrive sans qu'ils l'aient lu. Le contrat est la **surface publique** : ce qu'un projet peut appeler, surcharger ou lire (voir « API publique » dans RELEASING.md, et ci-dessous).

## Surface publique
Routes et chemins, contrôles d'accès, fournisseurs d'authentification, permissions, services (identifiants), hooks et événements, plugins (identifiants), commandes Drush, config installée et son schéma, update hooks, templates Twig et leurs variables, réponses lues par un front (JSON:API, routeur découplé, menus, endpoints de `vactory_decoupled`), contraintes composer et patches.

Changer le **comportement** d'un de ces points (même signature, résultat différent) est un changement de comportement, même si aucune signature ne bouge.

## Chaque PR
1. **Un ticket Redmine**, cité dans le titre : `type: #ticket - sujet`.
2. **Des tests, vus en échec sans le correctif.** Donner la sortie dans la PR. Choisir le niveau le plus bas qui prouve la chose : Unit, Kernel, puis ExistingSite.
3. **Tester le chemin réel.** Passer par ce qui tourne en production (le `hook_cron`, la route, la commande Drush) plutôt que de rejouer la logique dans le test. Exemple : le test de la fermeture des sondages rejouait la file lui-même, alors que le cron qui devait la traiter échouait (Redmine #71773).
4. **Comportement existant** :
   - inchangé : le dire ;
   - changé : d'abord un **test de caractérisation**, qui fige le comportement actuel, puis la PR qui le change. Le changement d'attendu du test est visible à la relecture ;
   - changé pour un point public : **déprécier avant de retirer**. L'ancien comportement reste et signale son usage (avertissement de dépréciation, journal), la version de retrait est annoncée. Lignes dans « Changements de comportement » ou « Dépréciations » du changelog, et dans « Mise à jour des projets » si un projet doit agir.
5. **Impact sur le parc**, si un comportement public change : chercher les usages dans les dépôts des projets (branche de prod : code custom, templates surchargés, fronts) et dire dans la PR qui est touché. Dire aussi quel parcours critique (`.vactory/critical-paths.yml` des projets) couvre le changement, ou proposer de l'ajouter aux modèles de vactory8 et de vactory_next (voir « Parcours critiques » dans RELEASING.md).
6. **Modules sensibles** (authentification, accès, sécurité) : tests de mutation quand l'outil sera en place (Redmine #71766), sinon dire pourquoi les tests suffisent.
7. **Hors périmètre** : un défaut vu en passant est corrigé, ou suivi dans un ticket cité. Jamais « à suivre » sans ticket.

## Garde-fous (tests de `vactory_core`)
Ils échouent en CI ; ne pas les contourner, corriger la cause :
- `NoSecretsInProfileTest` : pas de secret dans le profil ; dans sa config livrée (`config/install`, `config/optional`), une clé nommée comme un secret (`secret`, `password`, `token`, `api_key`…, seuls ou en fin de nom après `_`) reste vide ; clés de ce nom sans secret dans `modules/vactory_core/tests/fixtures/`, chacune avec son ticket ;
- `ComposerPatchesTest` : les patches du profil s'appliquent ;
- `ShippedConfigSchemaTest` (PR #1019) : la config livrée suit son schéma ; les clés sans schéma connues sont listées dans `modules/vactory_core/tests/fixtures/`, chacune avec son ticket ;
- `DrushCommandDeclarationTest` (PR #1024) : commandes Drush déclarées dans `src/Drush/Commands`, pas par le tag `drush.command` d'un `*.services.yml` ni dans un `drush.services.yml` (Redmine #71774) ; `DrushCommandDiscoveryTest` : Drush découvre et peut construire chaque commande du profil, noms et alias figés.
- `TwigComponentsFallbackTest` (Redmine #72462) : un gabarit du profil n'intègre pas `@twigComponents/…` (composants du seul thème `vactory`) sans repli livré par le profil, qui doit exister : `["@twigComponents/…", "@vactory_core/components/article.twig"]` (carte commune) ou un gabarit du module.
- `RemovedCoreClassesTest` (Redmine #72350) : aucune classe retirée du cœur supporté (par exemple `ContainerAwareEventDispatcher`, retirée en 11.4) n'est citée dans le code du profil.
- `TestFilesInCiSuitesTest` (Redmine #72278) : tout `*Test.php` est dans un dossier lancé par la CI (`tests/src/Unit`, `Kernel`, `ExistingSite`, `ExistingSiteJavascript`, `tests/Functional` d'un module ou sous-module) ; les cas connus sont dans `modules/vactory_core/tests/fixtures/`, chacun avec son ticket.
- `SeparateProcessesAttributeTest` (Redmine #73040) : toute classe de test des dossiers `tests/src/Kernel`, `Functional` et `FunctionalJavascript` porte `#[RunTestsInSeparateProcesses]` (déprécié sans en Drupal 11.3, exception en Drupal 12).
- `TwigMacroCallsTest` (Redmine #73054) : tout appel de macro d'un gabarit du profil (`_self.…` ou macro importée d'un gabarit du même module) passe les arguments sans valeur par défaut, pas plus d'arguments que la macro n'en déclare, et le nom exact de la macro ; Twig 3.29 déprécie le reste, Twig 4 le refuse. Un argument facultatif se déclare avec une valeur par défaut (`level = null`).
- `JqueryRemovedApiTest` (Redmine #73174) : aucun script du profil n'appelle une fonction retirée de jQuery 4 (`$.trim()`, `$.isArray()`, `$.type()`…), ni sur `$`/`jQuery` ni sur un alias de jQuery en code minifié (`r.type(` dans `!function(r){…}(jQuery)`) ; fichiers tiers non chargés listés dans `modules/vactory_core/tests/fixtures/`, chacun avec son ticket.
- `InfoConfigureRouteTest` (PR #1152) : la clé `configure` de chaque `.info.yml` du profil vise une route déclarée (`*.routing.yml` du profil ou du cœur, route contrib listée dans le test, ou module à `route_callbacks`) ; sinon `drush en` échoue après l'installation. Cas connus dans `modules/vactory_core/tests/fixtures/`, chacun avec son ticket.
- `InfoVersionStringTest` (Redmine #73036) : la clé `version` de chaque `.info.yml` du profil est une chaîne (`version: '1.0'`) ; un nombre YAML est déprécié en Drupal 11.4 et refusé en Drupal 13.
- `TwigDeprecatedCallablesTest` (Redmine #73148) : aucun gabarit du profil n'utilise un filtre, une fonction ou un test Twig déprécié (par exemple `spaceless`, retiré en Twig 4) ; Twig le signale à l'analyse du gabarit.
- `RawSqlTablePrefixTest` (Redmine #72857) : dans une requête SQL écrite à la main, les tables sont entre accolades (`{node_field_data}`), sinon le préfixe de la base ne s'applique pas ; l'erreur ne se voit que sous MySQL (sous SQLite, la table d'un test est trouvée sans préfixe).
- `LibraryCoreDependenciesTest` (Redmine #72975) : une librairie d'un `*.libraries.yml` du profil dont un fichier JS déclaré utilise `Drupal`, `drupalSettings`, `jQuery`/`$(` ou `once(` déclare `core/drupal`, `core/drupalSettings`, `core/jquery` ou `core/once`, directement ou par ses dépendances (profil, cœur, contrib) ; à partir de Drupal 11.5 l'ordre des librairies ne suit plus que les dépendances. Cas connus dans `modules/vactory_core/tests/fixtures/`, chacun avec son ticket.
- `ResourceConfigInstallDependencyTest` (Redmine #72742) : une config `jsonapi_extras.jsonapi_resource_config.*` de `config/install` ne dépend que de modules (ou de configs de modules) qui sont des dépendances, directes ou transitives, du module qui la livre ; sinon elle va dans `config/optional`. Sans cela, l'installation dépend de l'ordre des modules, qu'une version contrib peut changer (flag 5.3.0 a cassé `drush si`).
- `CssRelativeUrlTest` (Redmine #72726) : chaque `url()` relatif d'une CSS du profil vise un fichier existant (sinon 404 sur chaque page qui charge la CSS), résolu depuis `profiles/contrib/vactory_starter_kit` dans le site, donc vers le cœur aussi ; chemins absolus (`/…`), `data:` et URL à schéma non vérifiés, sauf un `url()` absolu vers `/themes/…` (CSS ou SCSS), refusé s'il ne vise pas un fichier livré par le profil (thème d'un projet, Redmine #72860) ; bibliothèques tierces copiées telles quelles exclues dans le test. Cas connus dans `modules/vactory_core/tests/fixtures/`, chacun avec son ticket.
- `DisplayPluginsExistTest` (Redmine #71163) : les formulaires et affichages livrés (`core.entity_form_display.*`, `core.entity_view_display.*`) citent des widgets et des formateurs déclarés dans le code (cœur, modules, profils), pour tous les modules du profil, activés ou non.
- `InfoDuplicateEntriesTest` (Redmine #73057) : aucune extension listée deux fois dans `install`, `dependencies`, `test_dependencies` ou `themes` d'un `.info.yml` du profil.
- `CompileTimeDeprecationsTest` (Redmine #73166) : aucun fichier PHP du profil ne lève de dépréciation à la compilation (`php -l` ; par exemple un paramètre optionnel avant un obligatoire).
- `ComposerInstallPathCollisionTest` (Redmine #73012) : deux paquets Drupal du lock du profil ne s'installent pas dans le même dossier (un projet drupal.org et son fork : l'un écrase l'autre, retirer l'un efface le code de l'autre).

- `TemplateSettingsKeysTest` (`vactory_dynamic_field`, Redmine #72854) : les `settings.yml` des templates du champ dynamique n'utilisent que les clés lues par la popin et la sortie JSON:API (`label`, `options`, `extra_fields`…) ; une clé mal écrite était ignorée sans erreur. Les `options` sont des propriétés d'élément de formulaire (`#…`).
- `RequirementsHooksTest` (Redmine #73149) : tout `hook_requirements()` (ou `hook_requirements_alter()`) d'un `.install`, `.module` ou `.profile` du profil porte `#[LegacyRequirementsHook]` et a son pendant dans une classe de hook du module (`src/Hook`, `#[Hook('runtime_requirements')]` ou `#[Hook('update_requirements')]`) : sans l'attribut, dépréciation en Drupal 11.3 et hook plus lu en Drupal 13.
- `RepositoryFilesInTestsTest` (Redmine #73256) : un test du profil qui lit un chemin `export-ignore` de `.gitattributes` (`scripts/stack`, `scripts/ci`…, absents du paquet composer) le passe à `$this->requireRepositoryPath()` de `RequiresRepositoryFilesTrait`, qui saute le test dans un projet et le lance dans le dépôt.
Un nouveau défaut qui peut revenir sur tout le profil (une classe de bug, pas un cas) mérite son garde-fou ici.

## Lancer les tests en local
- Pile isolée par branche : [docs/dev-stack.md](docs/dev-stack.md) (`stack up`, `stack test <instance> <chemin>`, `stack phpcs`).
- Style : coder (Drupal, DrupalPractice), vérifié par le hook `pre-commit` et en CI, avec la même version de `drupal/coder` (celle du lock du profil, alignée sur la CI : Redmine #72269). Le standard Drupal de coder 8.3.31 inclut des règles Slevomat (`??` au lieu d'un ternaire `isset`…). Porte qualité Sonar : complexité cognitive d'une fonction ≤ 15.
- Merger dans un worktree : le hook `post-merge` ne lance `composer install` que dans le dépôt principal, avec un `vendor/` réel, et seulement si `composer.lock` a changé (Redmine #72700). Un worktree dont `vendor/` est un lien vers celui du dépôt principal peut donc merger sans risque.

## Avant de revenir sur un choix
Lire l'ADR correspondant dans [docs/adr/](docs/adr/README.md). Une décision difficile à défaire, surprenante et issue d'un vrai arbitrage s'écrit en ADR dans la PR qui l'applique.
