# Pile locale par instance : `scripts/stack/stack`

Une commande monte une pile complète et isolée, sous un nom : un arbre de travail du profil sur une branche, un site Drupal avec sa base et son Mailpit, en option le front Next et son Redis. Plusieurs personnes ou agents travaillent ainsi en même temps, chacun sur son instance, sans toucher au site local habituel.

Sous le capot : ddev (Docker). La commande le masque ; `ddev` reste utilisable directement sur le projet `vsk-<nom>`.

## Prérequis

- ddev (1.24 ou plus), Docker (OrbStack ou Docker Desktop), git, curl, python3, openssl.
- Un projet Drupal installé par composer qui utilise le profil (`vendor/` présent), avec sa config ddev (`.ddev/config.yaml`) : il sert de modèle, il n'est jamais modifié.
- Pour `--front` : le dépôt du front Next (yarn workspaces, application `apps/starter` par défaut). Ses `node_modules` locaux ne servent pas : la base de référence installe ceux de Linux.
- Mesures (Mac M1 Pro, OrbStack, VM Docker de 9 Go) : sans front, 150 à 350 Mo de Docker par instance ; le front Next monte à 2,3–2,7 Go pendant ses compilations. Disque réel : environ 1,2 Go par instance avec front (copies APFS ; `du` en affiche 1,6 Go). Compter deux ou trois instances avec front à la fois sur une VM Docker de 9 Go, une dizaine sans front.

## Première fois

```sh
alias stack="$PWD/scripts/stack/stack"   # depuis le dépôt du profil, ou ajouter scripts/stack au PATH
stack init        # demande les chemins du projet Drupal et du front ; écrit ~/.config/vactory/stack.env
stack doctor      # vérifie les prérequis
stack baseline    # base de référence (une fois, puis à chaque changement important de 3.x)
```

`~/.config/vactory/stack.env` est hors dépôt : il contient les emplacements locaux (`VACTORY_DRUPAL_SRC`, `VACTORY_FRONT_SRC`, `VACTORY_STACKS_DIR`, par défaut `~/dev/.vactory-stacks`). Une variable d'environnement du même nom l'emporte sur le fichier.

`stack baseline` installe le profil de `origin/3.x` dans un site jetable (`drush site-install vactory_starter_kit`, langues ar et fr ajoutées, comme la CI), en garde le volume de base de données (copié par chaque instance en 2 à 3 s) et un dump, puis installe une fois les `node_modules` Linux du front dans un volume Docker partagé. Durée mesurée : 4 min 10 s pour la base, 2 min 20 s pour le front. Options :

- `--from-dump <fichier.sql.gz>` : part d'un dump au lieu d'une installation (puis `drush updb`). Le dump doit venir d'un site propre, pas d'un site en cours de test.
- `--no-front` : base seulement. `--front-only` : refait seulement le front (après un `yarn.lock` modifié).
- Node du front (Redmine #72978) : version du `.nvmrc` de `VACTORY_FRONT_SRC` (image `node:<version>-bookworm-slim`), sinon `node:22.23.5-bookworm-slim` ; `VACTORY_STACK_NODE_IMAGE` force une image. Si l'image n'a pas yarn (Node 26 officiel), la pile construit une fois une petite image locale `vsk-node:<tag>-yarn`, avec la version de yarn du `packageManager` du front. L'image retenue est notée dans `_baseline/manifest.json` (`front.node_image`) et reprise par les instances.
- L'installation du front se fait dans un dossier et un volume temporaires (`vsk-front-node-modules.new`) : le front de référence n'est remplacé qu'après un `yarn install` réussi ; un échec le laisse tel quel.
- Le front n'est construit que depuis un vrai dépôt du front : `VACTORY_FRONT_SRC` doit être un dossier avec `package.json` et `apps/<VACTORY_FRONT_APP>/package.json` (ni vide, ni `/`, ni le dossier personnel). Sinon `--front-only` et `up --front` sont refusés avant toute copie ou suppression, et `stack baseline` aussi tant que `VACTORY_FRONT_SRC` est renseigné mais invalide (le corriger ou lancer avec `--no-front`). Sans `VACTORY_FRONT_SRC`, `stack baseline` fait la base seule.

Le fichier `_baseline/manifest.json` dit d'où vient la base (date, mode, commit du profil, commit du front).

Durées mesurées de `stack up` : environ 1 min 30 jusqu'au site Drupal prêt, 1 min 50 avec le front (première page compilée) ; relancé sur une instance existante : 20 s à 1 min 10.

## Tous les jours

```sh
stack up a                         # branche stack/a créée depuis origin/3.x
stack up b --branch feat/123-x     # branche existante (locale ou sur origin), sinon créée depuis origin/3.x
stack up c --ref 1a2b3c4           # commit précis, arbre détaché
stack up d --profile ~/dev/mon-arbre   # arbre du profil existant (jamais supprimé par stack)
stack up a --front                 # avec le front Next et Redis
stack up a --no-oauth              # sans clés ni clients OAuth (comptes de test créés)
stack up a --no-cache              # caches de rendu, de page et de page dynamique coupés, Twig debug (débogage)
stack up a --keycloak              # branchée sur le Keycloak de test partagé (voir « Keycloak de test »)

stack ls                           # instances, état, branche, adresses
stack info a [--json]              # détail ; --json : le contenu de stack.json
stack url a [front|mail]
stack drush a status               # lignes non coupées (COLUMNS=1000 ; STACK_DRUSH_COLUMNS pour changer)
stack exec a ls web/sites
stack uli a [utilisateur]          # lien de connexion (stack_editor par défaut)
stack test a modules/vactory_decoupled/tests/src/Kernel/MenusEndpointTest.php
stack test a --testsuite unit
stack phpcs a modules/vactory_decoupled/src
stack snapshot a avant-essai && stack restore a avant-essai   # base et fichiers du site ; 5 à 25 s mesurés
stack snapshot a --list
stack snapshot a --rm avant-essai
stack logs a [web|db|front|redis]
stack smoke a [--enable-all] [--compare <rapport.json>]   # chaque cron, commande Drush, rapport d'état (voir plus bas)
stack stop a && stack start a
stack rm a [--keep-branch] [--force] [--yes]
stack rm --all --yes               # toutes les instances (dossiers internes _baseline, _build ignorés) ; une instance en échec n'arrête pas les autres, bilan et code de sortie non nul à la fin
```

Un nom fait de 1 à 20 caractères parmi `a-z`, `0-9` et `-`, sans `-` au début ni à la fin. Noms réservés aux ressources partagées, refusés : `baseline`, `front`, `yarn-cache`, `base`, `build`, `locks`. `stack up` sur une instance existante la redémarre et remet à niveau sa config (idempotent), réglage des caches compris (voir « Caches ») ; il ne change pas son code : `--branch`, `--ref` ou `--profile` différents de ceux de la création sont refusés (recréer l'instance), les mêmes sont acceptés.

Le code du profil est celui de l'arbre `<instance>/profile`, monté dans le site : une modification y est visible tout de suite (`stack drush a cr` si besoin). On y commit et on y pousse comme dans tout arbre git. Le hook `pre-commit` y tourne comme dans le dépôt principal : le `vendor/` d'un arbre d'instance est un point de montage vide, le hook prend alors celui du dépôt principal (`git rev-parse --git-common-dir`), qui doit avoir son `composer install` (Redmine #72411). Jamais `--no-verify`. `stack phpcs` vérifie le même style dans le conteneur, avec le `vendor/` du site.

`stack test` lance PHPUnit dans l'instance. Un chemin est relatif au profil (ou absolu dans l'arbre du profil, ou en `profiles/contrib/vactory_starter_kit/…`) ; `stack test` et `stack phpcs` le normalisent (`.`, `..`, `//`) et refusent tout chemin qui sort du profil, lien symbolique compris. Les tests Functional (`tests/Functional` et `tests/src/Functional`, les deux dispositions existent dans le profil) et la suite `existing-site-functional` sont refusés : ils installent et désinstallent des modules sur le site et y laissent du contenu. La vérification se fait sur le chemin normalisé, sans tenir compte de la casse. Un dossier qui en contient est refusé aussi : viser `tests/src/Unit`, `Kernel` ou `ExistingSite`. Les options de PHPUnit passent telles quelles (`--filter`, `--log-junit <fichier>`…) ; un rapport écrit sous `/var/www/html/` se retrouve dans `<instance>/drupal/`.

`stack rm` supprime le projet ddev (conteneurs, base), le front, l'arbre du profil et le dossier de l'instance. La branche créée par `stack up` est supprimée si elle n'a pas de nouveau commit ; sinon elle est gardée et la commande le dit. `rm` refuse un arbre avec des modifications non commitées (`--force` pour les perdre). Il ne touche jamais un chemin donné par `--profile`.

## Caches : comme en CI par défaut

Une instance a les réglages de cache de la CI (Redmine #72453) : caches de rendu, de page et de page dynamique actifs, Twig sans debug, sans `development.services.yml`. Le `settings.local.php` du projet source, copié avec le site, coupe souvent le cache de rendu et active Twig debug ; `settings.stack.php` l'emporte. Un test ExistingSite qui dépend du cache se comporte donc comme en CI : un défaut de cacheabilité (contexte ou tag manquant) le fait échouer en local aussi. Exemple : `BannerRenderTest::testBannerTemplatePrintsTitle` avant le correctif de #72446, vert sur une pile au cache coupé, rouge en CI et sur une pile par défaut.

Pour déboguer un gabarit ou isoler un défaut de cache : `stack up <nom> --no-cache` (relancé sur une instance existante, il suffit). Les trois caches passent sur `cache.backend.null`, Twig en debug (`sites/default/services.stack.no-cache.yml` de l'instance). `stack up <nom>` sans l'option remet les réglages de la CI. Chaque `up` vide les caches (`drush cr`). L'état est dans `stack.json` (`"cache": true` ou `false`) et dans le résumé de `up`.

## Smoke : chaque point d'entrée du profil lancé une fois

`stack smoke` fait tourner le site comme en production, sans lire le code (Redmine #71778). Les défauts qui échappent aux tests unitaires (un cron qui échoue, une commande Drush introuvable, une définition de champ jamais installée) sortent là.

```sh
stack up r --ref 3.3.0-rc7 --no-oauth        # instance sur la version à vérifier
stack smoke r --enable-all                   # tous les modules du profil activés (17 min mesurées), snapshot avant
stack smoke r --compare <rapport précédent>  # seules les nouveautés font échouer (code 1)
```

Ce que fait la passe :
1. `--enable-all` : active, un par un, les modules du profil qui ne le sont pas, sauf ceux de `scripts/stack/lib/smoke-exclude.txt` (chacun avec sa raison). Un module qui ne s'installe pas est un problème.
2. Updates et définitions d'entités en attente.
3. Chaque job Ultimate Cron d'un module du profil, lancé une fois ; une entrée de journal en erreur est un problème.
4. Rapport d'état : chaque ligne en erreur.
5. Commandes Drush déclarées par les modules actifs (`@command`, `CLI\Command`) : chacune doit être listée par `drush list`.
6. Journal : erreurs PHP pendant la passe.

Le rapport JSON est dans `<instance>/smoke-<date>.json` (ou `--report`). Chaque problème est une ligne « contrôle | sujet | message » : deux rapports se comparent ligne à ligne. Un snapshot `avant-smoke-<date>` est pris avant (sauf `--no-snapshot`) : `stack restore <nom> <étiquette>` remet l'instance comme avant.

Limites : le code et les dépendances composer sont ceux de l'instance (pas de passage d'une version à l'autre par composer) ; les lignes propres à l'environnement local (memcache, clés d'API absentes) se neutralisent avec `--compare`.

## Ce que monte `stack up`

1. Arbre de travail du profil : `<instance>/profile`.
2. Copie du projet Drupal : `<instance>/drupal`, en clones APFS (copie à l'écriture : quasi pas de place disque) ; `rsync` ailleurs. Sans `.git`, sans `.ddev`, sans fichiers ni fichiers privés. Un `settings.stack.php` ajouté en fin de `settings.php` règle la base, les hôtes, le front et les caches de l'instance (refait à chaque `up`).
3. Projet ddev `vsk-<nom>` (même PHP, base et serveur web que le projet source) : `https://vsk-<nom>.ddev.site`, sans port fixe sur la machine.
   Les fichiers privés (`sites/default/private`, sous la racine web) ne sont pas servis par nginx : `.ddev/nginx/stack-private-files.conf` refuse `/sites/*/private/` (403), Drupal les sert sous `/system/files/` avec son contrôle d'accès. Après chaque démarrage, `up` le vérifie avec un fichier témoin et s'arrête s'il répond autre chose que 403 ou 404 (Redmine #73205). Avec `apache-fpm`, c'est le `.htaccess` écrit par Drupal dans le dossier privé qui protège.
4. Base : copie du volume de référence (2 à 3 s), puis `drush updb` et `drush cr`.
5. Mails envoyés au Mailpit de l'instance (`https://vsk-<nom>.ddev.site:8026`) : transport SMTP `localhost:1025` dans symfony_mailer.
6. Comptes `stack_user` (authentifié) et `stack_editor` (administrateur), aussi avec `--no-oauth` (`stack uli`, parcours e2e). Sauf `--no-oauth` : clés de signature OAuth propres à l'instance ; deux clients, celui du front et un client administrateur ; la route de connexion retirée des routes protégées par captcha de l'instance, pour se connecter en local. Avec simple_oauth 5 (Drupal 10), les rôles d'un client sont donnés à tous ses jetons, quel que soit l'utilisateur : aucun pour le front, `administrator` pour l'autre. Avec simple_oauth 6 (Drupal 11), ce sont ses scopes par défaut, limités aux rôles de l'utilisateur du jeton : la pile crée un scope par rôle, comme la mise à jour d'un site venu de simple_oauth 5 (`simple_oauth_update_8604`, ouverts aux grants utilisateur par `vactory_decoupled`) ; le front a le scope `administrator` (aucun si le site a un scope `administrator` qui n'est pas celui du rôle), comme un site qui permet l'aperçu des brouillons par le front (`stack_editor` voit les révisions brouillon, `stack_user` n'a que ses droits) ; l'autre client a `stack_administrator` (rôle `administrator`, tous les grants). Un site dont le client du front n'a aucun scope ne donne par le front que les droits d'un utilisateur authentifié, même à un éditeur. Chaque client accepte tous les grants du site, comme en simple_oauth 5. Le grant `client_credentials` agit en `stack_editor` sur le client administrateur (utilisateur par défaut du client) ; le client du front n'en a pas.
7. Avec `--front` : le front Next dans un conteneur du projet (Node de la base de référence, voir plus haut ; `node_modules` Linux partagés en lecture seule), sur `http://front.vsk-<nom>.ddev.site:<port>` (port libre à partir de 4100), et un Redis à lui. Son `.env.local` reprend les clés du `.env` et du `.env.local` du front source et remplace celles de l'instance : adresses de Drupal et du front, Redis, préfixe Redis `vsk-<nom>:`, client OAuth du front, secrets NextAuth et cache, `NODE_TLS_REJECT_UNAUTHORIZED=0` et `DRUPAL_PROXY_TLS_INSECURE=true` (le relais `/api/proxy` accepte le certificat local de Drupal), Sentry vidé. Drupal appelle ce front quand son cache est vidé (`BASE_FRONTEND_URL`).
8. `<instance>/stack.json` : nom, dates, branche et commit, chemins, adresses, port du front, Mailpit, projet ddev, chemin des secrets. Lisible par un outil.

## Fichiers

```
~/.config/vactory/stack.env        emplacements locaux (hors dépôt)
~/dev/.vactory-stacks/
  _baseline/                       base de référence : snapshot/, db.sql.gz, manifest.json, front/
  _keycloak/admin.env              compte admin du Keycloak partagé (600)
  <nom>/
    stack.json                     description de l'instance
    secrets.env                    secrets (600) : clients OAuth, mots de passe des comptes, secrets du front, sel du site (STACK_HASH_SALT, propre à l'instance), Keycloak (STACK_KC_*)
    keycloak/                      jetons écrits par « stack keycloak token » (600)
    keys/                          clés de signature OAuth
    profile/                       arbre de travail du profil
    drupal/                        copie du site (dont .ddev/)
    front/                         copie du front (avec --front)
    logs/up.log                    journal de création
```

Volumes Docker : `vsk-baseline-db` et `vsk-front-node-modules` (référence), `vsk-<nom>-mariadb` (base de l'instance), `vsk-<nom>-snap-<étiquette>` (snapshots ; les fichiers du site, `files` et `private`, sont copiés dans `<instance>/snapshots/<étiquette>/`) ; `stack rm` supprime ceux de l'instance : ses volumes portent l'étiquette `com.vactory.stack.instance=<nom>` (les volumes partagés portent `com.vactory.stack=baseline` ou `front`, jamais supprimés par `rm`). Un snapshot pris avant cette version n'a pas de copie des fichiers : `restore` le dit et ne remet que la base.

Les secrets ne sont jamais affichés. Pour un mot de passe : l'ouvrir dans `secrets.env`, ou préférer `stack uli`.

## Travailler à plusieurs en parallèle

- **Une instance par personne, par agent et par branche.** Nom court et parlant : ticket ou initiales (`71475`, `hb-menus`, `agent-2`).
- **Jamais l'instance d'un autre**, ni le site local habituel pour des tests qui changent la base.
- Chaque instance a son site, sa base, son Mailpit, ses comptes, son front et son Redis : rien n'est partagé à part le routeur ddev et la base de référence (lue seulement).
- Deux `stack up` de noms différents peuvent tourner en même temps (verrous sur git, les ports et la base de référence). `up` copie la base et le front de référence sous le verrou de `stack baseline` : une `stack baseline` (ou `--front-only`) lancée pendant un `up` attend la fin de la copie, et un `up` attend la fin d'une `baseline` en cours ; une source de copie disparue arrête `up` au lieu de donner une copie incomplète. Ordre de prise des verrous, sans interblocage : instance → baseline → git → ports → ddev-start ; le verrou `keycloak` (démarrage du Keycloak partagé) est pris seul. Les `ddev start` passent un par un (verrou, voir Dépannage) : mesuré le 24/11 avec cinq `up` lancés presque ensemble, `ddev start` en 60 s pour le premier, 95 s pour le suivant, 220 s pour le cinquième ; `up` complet en 2 min 40 à 3 min 10 pour deux instances lancées à 2 s d'écart.
- Chaque nom nouveau coupe tous les sites ddev de 2 à 4 s (recréation du routeur) : cinq coupures mesurées pour cinq noms nouveaux, aucune pour les commandes suivantes.
- `stack <commande> --help` affiche l'aide.

### Agent automatisé

1. `stack up <nom> --branch <sa-branche> [--front]` ; lire `~/dev/.vactory-stacks/<nom>/stack.json` pour les adresses et les chemins.
2. Travailler et committer dans `profile` de l'instance (l'arbre git de sa branche).
3. Tests et vérifications de bout en bout dans l'instance : `stack test`, `stack phpcs`, `stack drush`, l'adresse Drupal et celle du front. Pas de suite Functional.
4. Aucun secret dans les sorties, journaux, commentaires de PR ou de ticket : ni `secrets.env`, ni `.env*`, ni clé, ni cookie. Se connecter avec `stack uli`, ou lire le mot de passe dans un script sans l'afficher.
5. À la fin : pousser sa branche, puis `stack rm <nom> --yes`.

Consigne à donner à un agent :

> Monte ta propre instance : `scripts/stack/stack up <nom> --branch <branche> [--front]` (nom : 1 à 20 caractères a-z, 0-9, -, ni `baseline` ni `front`). Lis `~/dev/.vactory-stacks/<nom>/stack.json` pour les adresses et les chemins. Travaille et committe dans le dossier `profile` de ton instance. Lance tes tests avec `stack test <nom> <chemin>` (pas de tests `tests/Functional`), ton phpcs avec `stack phpcs <nom> <chemins>`, tes vérifications avec `stack drush <nom> …` et les adresses de ton instance. N'utilise jamais une autre instance ni le site local habituel. N'affiche jamais le contenu de `secrets.env`, des `.env*`, d'une clé ou d'un cookie. À la fin, pousse ta branche puis `stack rm <nom> --yes`.

## Keycloak de test : `--keycloak`

Désactivé par défaut. `stack up <nom> --keycloak` (sur une instance neuve ou existante) branche l'instance sur un Keycloak de test **partagé** par toutes les instances (Redmine #71573). Il sert à la connexion SSO (`vactory_sso`, `oauth_login_oauth2`), à `vactory_keycloak`, à l'authentification par jeton de `vactory_decoupled` (`X-Auth-Provider: keycloak`) et aux tests du groupe `vactory_auth_characterization` (`KeycloakBearerCharacterizationTest`, `KeycloakLoginCharacterizationTest`), ignorés (`skipped`) sans lui.

```sh
stack up a --keycloak                  # démarre Keycloak s'il ne tourne pas, inscrit l'instance
stack keycloak status                  # état, adresses, mémoire, instances inscrites
stack keycloak token a [verified|unverified]   # jeton d'accès écrit dans <instance>/keycloak/<compte>.token (600), jamais affiché
stack keycloak down && stack keycloak up       # realm neuf ; les instances qui ont Keycloak sont réinscrites
```

**Le Keycloak.** Un seul conteneur, `vsk-keycloak`, image figée `quay.io/keycloak/keycloak:26.8.2` (`VACTORY_STACK_KEYCLOAK_IMAGE` pour une autre), en mode dev sur `127.0.0.1:8080` (`VACTORY_STACK_KEYCLOAK_PORT`). Realm `vactory-test` importé au démarrage depuis `scripts/stack/templates/keycloak-realm.json` (profil utilisateur avec l'attribut `phone`, sans client ni compte). Base jetable, dans le conteneur : `stack keycloak down` le supprime, `stack keycloak up` repart d'un realm neuf et réinscrit les instances qui ont `--keycloak`, avec les mêmes secrets et les mêmes identifiants de comptes (claim `sub` fixe : un compte du site déjà relié à un compte de test le reste ; `vactory_decoupled` refuse un autre identifiant pour un compte déjà relié). Un conteneur arrêté (redémarrage de Docker) est recréé au démarrage suivant : realm neuf aussi. Après un realm neuf, les clés de signature changent : le site les recharge seul au premier jeton inconnu, au plus une fois par minute (`vactory_decoupled`) ; `stack drush <nom> cr` pour ne pas attendre. Compte admin généré une fois dans `~/dev/.vactory-stacks/_keycloak/admin.env` (600). Le port pris (un autre Keycloak, celui d'un montage à la main) arrête la commande.

**Par instance**, dans le realm :
- client confidentiel `vsk-<nom>` : connexion du site, adresses de retour `https://vsk-<nom>.ddev.site/*` (`/mo_callback`, `/mo_login` et leurs préfixes de langue, retour de `vactory_keycloak`) et `http://localhost/*` (le site vu de son conteneur, pour les tests ExistingSite) ;
- client public `vsk-<nom>.api` : jeton par mot de passe (tests de l'API, `stack keycloak token`) ;
- comptes `<nom>-verified` (e-mail vérifié) et `<nom>-unverified` (e-mail non vérifié), e-mails `<nom>.verified@example.com` et `<nom>.unverified@example.com`, prénom, nom et téléphone (pour la correspondance des champs de `vactory_sso`).

Secrets générés une fois (secret du client, mots de passe des deux comptes), rangés dans `secrets.env` de l'instance (`STACK_KC_*`), jamais affichés. Deux instances ont chacune leurs clients et leurs comptes : un jeton d'une instance est refusé par l'autre (`KEYCLOAK_AUDIENCE`). `stack rm` retire les clients et les comptes de l'instance (rien à faire si Keycloak est arrêté : il repart neuf).

**Réglages de l'instance** (`settings.stack.php`, lus dans `secrets.env` à chaque requête) :
- `KEYCLOAK_ISSUER` : `http://localhost:8080/realms/vactory-test`, adresse publique, celle du navigateur et de l'émetteur des jetons ;
- `KEYCLOAK_JWKS_URI` : `http://host.docker.internal:8080/realms/vactory-test/protocol/openid-connect/certs`, adresse vue du conteneur web ;
- `KEYCLOAK_AUDIENCE` : `vsk-<nom>.api` (client des jetons de test ; pas de ligne « Keycloak: audience » au rapport d'état) ;
- `vactory_test_keycloak` : réglages des tests ExistingSite (`KeycloakBrowserTrait`) ;
- client SSO de `vactory_sso` (`oauth_login_oauth2.settings`), écrit dans la config par `stack up` quand `oauth_login_oauth2` est actif : client `vsk-<nom>` (secret chiffré avec la clé privée du site, comme le module le lit ; une surcharge dans `settings.php` ne marcherait pas), autorisation sur l'adresse publique, jeton et userinfo sur l'adresse du conteneur, retour `/mo_login`. Module activé après la création : relancer `stack up <nom>`.

**Adresses.** Le navigateur parle à `http://localhost:8080` ; le site, depuis son conteneur, à `http://host.docker.internal:8080`. Keycloak garde `localhost:8080` comme émetteur pour les deux (`KC_HOSTNAME`, `KC_HOSTNAME_BACKCHANNEL_DYNAMIC`).

**Tests.**
```sh
stack drush a pm:install vactory_keycloak -y   # si besoin
stack test a modules/vactory_decoupled/tests/src/ExistingSite/KeycloakBearerCharacterizationTest.php
stack test a modules/vactory_keycloak/tests/src/ExistingSite
stack keycloak token a verified && curl -sk -H "Authorization: Bearer $(cat ~/dev/.vactory-stacks/a/keycloak/verified.token)" -H 'X-Auth-Provider: keycloak' "$(stack url a)/user/login_status?_format=json"   # 1
```
La connexion navigateur (SSO de `vactory_sso`) se rejoue avec Playwright : page de connexion du site, lien « Login with Keycloak » (`/moLogin`), formulaire de Keycloak sur `localhost:8080`, retour sur le site.

**Mémoire.** Garde-mémoire : quand `stack up --keycloak` ou `stack keycloak up` doit démarrer Keycloak, le seuil de mémoire libre est augmenté de `VACTORY_STACK_KEYCLOAK_MB` (600 Mo par défaut) ; le conteneur est limité à 1 Go (`VACTORY_STACK_KEYCLOAK_LIMIT`). `stack keycloak status` affiche sa mémoire. Mesuré le 23/12 (OrbStack, VM Docker de 9 Go) : 575 Mo au démarrage, 627 Mo après les connexions de deux instances ; démarrage du conteneur en 15 à 20 s ; `stack up <nom> --keycloak` complet en 1 min 45 (Keycloak compris), 1 min 15 quand il tourne déjà.

**Limites.**
- `vactory_keycloak` (social_auth) n'a qu'une adresse de serveur, pour le navigateur et pour le site : ses tests passent par l'adresse du conteneur et réécrivent les pages de Keycloak (`KeycloakBrowserTrait`) ; une connexion `vactory_keycloak` dans un vrai navigateur n'est pas branchée.
- Le front (`--front`) n'est pas branché sur Keycloak (next-auth).
- Pas de HTTPS ni de Keycloak exposé hors de la machine (`127.0.0.1`).
- Un Keycloak monté à la main ailleurs reste utilisable : `scripts/stack/keycloak-test-settings <instance> <dossier-du-keycloak>` écrit `settings.stack.local.php`, lu après les réglages de `--keycloak`.

## Dépannage

- **`stack up` échoue :** la fin du journal s'affiche (`<instance>/logs/up.log`) et l'instance à moitié créée est supprimée. Une création tuée (`kill -9`, machine éteinte) laisse une instance « incomplète » : `stack rm <nom> --yes`.
- **Front sans réponse :** `stack logs <nom> front`. La première page compile plusieurs dizaines de secondes.
- **`yarn.lock` du front changé :** `stack baseline --front-only` (instances avec front arrêtées).
- **Base trop ancienne** (3.x a beaucoup avancé) : `stack baseline`. Les instances existantes gardent leur base.
- **Suites lourdes en parallèle :** mesuré le 24/11 (VM Docker de 9 Go, partagée avec d'autres instances) : une suite ExistingSite sur un site où presque tous les modules du profil sont activés fait monter le conteneur web à 2,4–3,5 Go (PHPUnit sans limite de mémoire, sorties de dépréciation par milliers). Deux à la fois : une suite tuée (exit 137), puis panique du noyau de la VM OrbStack (récupération mémoire) qui a arrêté tous les conteneurs de la machine et laissé les données d'OrbStack non montables. Une seule suite lourde à la fois, et surveiller `docker stats`. `stack up` et `stack test` lisent la mémoire disponible de la VM Docker (`MemAvailable`, dans un conteneur jetable de l'image Redis) et refusent de démarrer sous 3 Go (`VACTORY_STACK_MIN_FREE_MB` pour changer le seuil, `VACTORY_STACK_SKIP_MEMORY_CHECK=1` pour passer outre).
- **Mémoire de Docker pleine :** `stack stop` sur les instances inutilisées, ou plus de mémoire pour la VM Docker.
- **Routeur ddev :** le premier démarrage d'une instance sous un nom nouveau recrée le routeur ddev partagé : tous les sites ddev de la machine sont coupés environ 4 s (mesuré). Les `ddev start` des instances passent un par un (verrou) : deux démarrages simultanés recréent le routeur en même temps et l'un échoue. Réutiliser les mêmes noms limite ces coupures.
- **`stack drush`, `exec` ou `test` dans une boucle `while read` :** ces commandes passent l'entrée standard au conteneur (`ddev exec`) et vident le reste de la boucle ; ajouter `< /dev/null` (constaté avec une file d'essais qui s'arrêtait après le premier).
- **Projet ddev à la main :** `cd ~/dev/.vactory-stacks/<nom>/drupal && ddev …`.

## Limites

- La base de référence est une installation du profil (ou un dump fourni), pas les contenus d'un projet. Les fichiers (`sites/default/files`) partent de ceux de la base de référence.
- Le front tourne en mode dev (`next dev`) : la première visite de chaque page compile.
- Le projet Drupal source fixe le code de Drupal et des modules contrib (son `vendor/`) ; seul le profil change d'une instance à l'autre. Une branche qui change `composer.json` demande un projet source à jour.
- `stack up` et `stack baseline` confrontent d'abord le `vendor/` du projet source aux contraintes `require` du `composer.json` du profil monté (Redmine #72198). `drupal/simple_oauth` hors contrainte (par exemple une source en simple_oauth 5, Drupal 10, pour une branche en simple_oauth 6, Drupal 11) arrête la commande avant toute copie, avec le paquet, la contrainte et la version installée ; sinon l'échec arrivait pendant `drush updb`. Les autres écarts (3.x souvent en avance sur la source entre deux releases) sont affichés sans bloquer ; détail dans le journal de l'instance. Source attendue pour 3.x : vactory8 `develop` (Drupal 11), avec son `composer install` à jour. Contrôle fait par `php` sur l'hôte (`stack doctor` le dit s'il manque).
- Pas de Solr ni de Memcache dans l'instance. Keycloak : partagé, avec `--keycloak` (voir « Keycloak de test »).
