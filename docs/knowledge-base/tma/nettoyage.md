---
title: Le nettoyage
icon: heroicon-o-trash
order: 120
---

# Le nettoyage

La commande `tma:cleanup` supprime **définitivement**, après 90 jours (réglable) :

- les tickets et les tâches supprimés, avec leur historique, leur temps et leurs fichiers ;
- les messages supprimés ;
- les fichiers dont le ticket ou le message n'existe plus ;
- les fichiers envoyés mais jamais rattachés à un message.

Elle ne touche **jamais** à ce qui a du temps rattaché à une facture. `--dry-run` montre ce qu'elle ferait sans rien
supprimer : à lancer d'abord. Chaque passage est inscrit dans les journaux de l'application. Elle ne tourne
d'elle-même (chaque dimanche à 3 h) que si l'application est réglée pour.
