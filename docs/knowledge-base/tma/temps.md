---
title: Le temps passé
icon: heroicon-o-clock
order: 50
---

# Le temps passé

Le temps se saisit **chez le Support seulement**, sur un ticket ou une tâche projet. Les applications
clientes en voient le total, et le détail par mois.

Partout (fiches, tableau de bord, courriels, bilans), il s'affiche dans une seule unité, avec deux décimales au plus :

- le temps d'un **ticket**, d'une **tâche** ou d'une **saisie** s'adapte à sa durée : en **jours** dès une journée
  (« 1,5 j »), en **heures** en dessous (« 2,5 h »), en **minutes** jusqu'à 30 minutes (« 30 min ») ;
- une **somme** (un projet, la TMA, le total d'un mois) est en **jours** : « 2,55 j », « 0,5 j »
  (`time.display_unit` la passe en heures, `hours`, ou en minutes, `minutes`).

Une journée vaut 7 heures (réglable : `time.day_minutes`).

## Le bloc « Temps passé »

Dans le volet de droite de la fiche, un seul bloc : les **totaux** en tête (« Cette tâche : 6,02 h · Tout le projet :
1,71 j », « Ce ticket : 2 h », « 2 h (non facturable) »), puis, chez le Support, **une ligne par saisie** : qui, le jour
(jour/mois), la durée, et les icônes **Modifier** et **Supprimer** ; dessous, en petit, le message ou la note sur lequel
porte le temps.

- Chez le Support, il vient **en tête** du volet.
- Pour qui n'a pas le droit de saisir du temps, et dans l'application cliente, il est **en lecture** : les totaux
  seuls, en bas du volet. Un membre du Support y a le même bloc que chez le Support, lu chez lui : le détail, **Saisir
  du temps**, modifier, supprimer (voir [Les membres du Support](#modal-tma.agents)).

## Saisir du temps

Dans ce bloc : **Saisir du temps** :

- les **raccourcis** (10 min, 15 min, 20 min, 30 min, 45 min, 1 h, 2 h, 3 h, ½ j, 1 j) remplissent la durée d'un
  clic (½ j donne 3 h 30) ;
- **Le** : le jour de l'intervention ; c'est lui qui range le temps dans son mois ;
- **Durée** : des **jours**, des **heures** et des **minutes** (« 2 j 2 h 5 min », chacun facultatif) ; le total
  s'affiche dessous (« Soit 2,3 j », « Soit 2,5 h » ; une journée vaut 7 heures, réglable) ;
- **Sur** : un message ou une note de la fiche ; sur une tâche projet, aussi **un nouveau message** ;
- **Ce qui a été fait** (tâche projet, pour un nouveau message) : écrit dans l'historique de la tâche, avec le temps.

Facturable ou non, c'est une option du ticket ou de la tâche, pas de chaque saisie : la fenêtre le rappelle quand la
fiche est [non facturable](#modal-tma.temps.facturable).

Le temps ne porte pas lui-même de texte : ce qui a été fait se lit dans le message ou la note sur lequel il porte. Sur
un ticket, où un message va toujours avec un passage, on n'écrit rien avec le temps : pour le dire, écrivez d'abord une
note, puis rattachez-y le temps. Sans message ni note choisis, il porte sur la fiche entière.

Une intervention = une ligne. Un ticket ouvert de janvier à mars a donc son temps réparti sur chacun de ces mois.

Le temps se saisit aussi sur un ticket terminé : on reporte souvent une intervention après coup.

## Ma journée (Support)

Chez le Support, **Support › Ma journée** montre une journée de travail, pour saisir son temps au fil de la journée sans
ouvrir chaque fiche :

- en haut, le **jour** : ‹ et › pour la veille et le lendemain, **Aujourd'hui**, ou l'icône du calendrier, qui l'ouvre
  aussitôt : un clic sur un jour le montre (pas de jour à venir) ;
- la liste : les **tickets de TMA et les tâches projet ouverts ce jour-là**, que ce soit votre tour ou non (la colonne
  « En attente de » le dit), ceux **clos, annulés ou terminés le jour même**, et ceux où **vous avez saisi du temps**
  ce jour-là, quel que soit leur état ; un clic sur une ligne ouvre sa fiche. Une tâche créée après coup y est dès son
  **début** : donnez-lui la date où le travail a commencé, et vous la retrouvez ces jours-là ;
- sur chaque ligne : **Ce jour** (votre temps ce jour-là) et **Total** (le temps de tous, depuis le début) ;
- **Temps** ouvre la fenêtre de saisie, la même que sur la fiche (raccourcis 10 min… ½ j, 1 j ; jours, heures,
  minutes ; message ou note), réglée sur le jour montré ;
- sous le titre, **Non facturable** si le ticket ou la tâche a cette [option](#modal-tma.temps.facturable) ;
- l'**œil barré** masque une ligne qui ne vous intéresse pas, **le temps de la session** (jusqu'à la déconnexion) ;
  « N masquées » les montre pour les réafficher. Une ligne masquée revient d'elle-même les jours où vous y avez saisi du
  temps ;
- les **filtres**, gardés d'une visite à l'autre (jusqu'à la déconnexion) : l'**application** cliente (EDM…) ; l'**état
  des tickets** et l'**état des tâches**, qui ne trient chacun que les leurs (choisir un état de ticket laisse toutes les
  tâches) ; et, de date à date, la **création** (le jour où la fiche a été créée, pas le début de la tâche) et la
  **dernière activité** (message, changement d'état, temps saisi). Une seule des deux dates suffit ;
- en bas : **le total du jour** (en heures) et, à côté, **celui du mois** du jour montré, avec leur part non facturable
  s'il y en a une : « 5 h (dont 1 h non facturable) ».

Les totaux du bas et la colonne « Ce jour » ne comptent que **votre** temps ; « Total », celui de tout le Support. Les
totaux du bas suivent les filtres : ils ne comptent que les tickets et les tâches gardés.

## Modifier ou supprimer

Tant qu'une saisie n'est pas **rattachée à une facture**, elle se modifie et se supprime. Une fois rattachée, elle
est **verrouillée** (mention « Facturée » dans la liste), quel que soit l'état de la facture : il faut d'abord défaire le
rattachement.

## Depuis un assistant IA

La commande `tma:log` saisit du temps sur un message ou une note existants, ou sur la fiche entière ; sur une tâche
projet, aussi sur un message qu'elle écrit (ce qui a été fait).
Voir [Les commandes](#modal-tma.commandes).

## En détail

- [Saisir une durée](#modal-tma.temps.saisie)
- [L'option « Non facturable »](#modal-tma.temps.facturable)
