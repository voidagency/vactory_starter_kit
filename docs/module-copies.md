# Module du profil remplacé par une copie du projet

Le rapport d'état (`/admin/reports/status`, `drush rq`) affiche l'avertissement **« Profile modules replaced by a copy »** quand un module installé porte le nom machine d'un module du profil mais est chargé depuis un autre dossier, en général `modules/custom/` du projet (Redmine #71845).

## Pourquoi c'est un problème

À nom machine égal, Drupal charge la copie du projet et ignore le module du profil. La copie ne reçoit plus rien des mises à jour du profil : ni correctifs, ni correctifs de sécurité, ni update hooks (`drush updb` n'exécute que ceux de la copie). Rien d'autre ne le signale.

Le nom machine est celui du fichier `<nom>.info.yml`, pas celui du dossier : un dossier `projet_locator/` qui contient `vactory_locator.info.yml` est une copie de `vactory_locator`.

## Que faire

Avec l'équipe du projet, pour chaque module listé, comparer la copie au module du profil de la version installée (`diff -r modules/custom/<nom> <profil>/modules/.../<nom>`), puis choisir :

1. **Supprimer la copie** et revenir au module du profil. Les modifications propres au projet vont dans un patch du profil déclaré dans le `composer.json` du projet, ou dans un module du projet sous un autre nom (hooks, surcharges de services, gabarits du thème). Après la suppression : `drush cr`, puis `drush updb` pour passer les update hooks du profil que la copie n'avait pas.
2. **Garder la copie en la renommant** (nom machine propre au projet, par exemple `<projet>_locator`) pour qu'elle ne remplace plus le module du profil. Le renommage est un nouveau module : sa config, ses tables et ses types d'entité sont à reprendre, et désinstaller l'ancien nom supprime ce qu'il possède ; à préparer avec l'équipe, sur une copie de la base. Les correctifs du profil sont ensuite à reporter à la main.

Une copie identique au module du profil se supprime simplement.

## Vérifier

`drush rq` ou le rapport d'état n'affiche plus la ligne, et `drush php:eval 'echo \Drupal::service("extension.list.module")->getPath("<nom>");'` donne le chemin du module dans le profil.
