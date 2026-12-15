---
status: accepted
---
# Les fichiers temporaires ne sont jamais nettoyés

Le profil livre `system.file:temporary_maximum_age: 0` : le cron de Drupal ne supprime aucun fichier temporaire. C'est voulu. Les images insérées dans un CKEditor des Dynamic Fields restaient des fichiers temporaires (le HTML vit dans le JSON `widget_data`, que le module `editor` du core ne lit pas) et devaient rester disponibles sans enregistrement dans `file_usage`.

## Mise à jour du 2026-12-15 (PR #955, Redmine #71224)
Les images des Dynamic Fields n'ont plus besoin de ce réglage. À l'enregistrement d'une entité, `vactory_dynamic_field` lit les `data-entity-uuid` du `widget_data`, rend les fichiers permanents et enregistre leur usage `editor`, comme le core pour un champ texte formaté ; l'update `vactory_dynamic_field_update_9503` fait de même pour le contenu existant (toutes révisions, toutes langues). Deux canaries sur des projets pilotes l'ont validé.

Le réglage reste à 0 : la décision vaut toujours pour les autres fichiers temporaires que le profil laisse vivre sans usage, que ce changement ne couvre pas :
- images insérées par CKEditor dans un `text_format` d'un formulaire de config (réglages de `vactory_announcements`, `vactory_notifications`, `vactory_otp`, `vactory_quiz_certificat`…) ou d'un champ qui n'est pas un champ texte du core (`vactory_quiz`, `vactory_video_ask`) : le module `editor` ne suit que les champs texte formaté des entités ;
- images d'un Dynamic Field référencées par leur seul `src`, sans `data-entity-uuid` (HTML collé, contenu importé) : sans uuid, pas d'usage ;
- copies anciennes de `vactory_dynamic_field` dans les projets, sans ce suivi.

Revenir à la valeur par défaut de Drupal (6 h) suppose de traiter ou d'écarter chacun de ces cas d'abord.

## Consequences
- Un projet qui revient à la valeur par défaut ne perd plus les images de ses Dynamic Fields (enregistrés depuis la 3.4.1, ou repris par 9503), mais peut perdre les fichiers des cas ci-dessus au cron suivant.
- Les fichiers temporaires abandonnés (envoyés puis jamais enregistrés) s'accumulent dans `files/`.
- Les images des Dynamic Fields apparaissent dans le rapport d'usage des fichiers. Supprimer le contenu ou la révision libère leur usage ; le fichier reste permanent, comme pour un champ texte formaté du core (`file.settings:make_unused_managed_files_temporary` à `false`).
