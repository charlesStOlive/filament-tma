---
title: Les tâches projet
icon: heroicon-o-clipboard-document-list
order: 60
---

# Les tâches projet

Une tâche projet est un travail planifié (une évolution, un chantier), distinct d'une demande de maintenance. Elle
est créée **par le Support**, dans un [projet](#modal-tma.projets), pour l'**application cliente** de ce projet.

## Le cycle d'une tâche

| État | Ce qu'il veut dire |
| --- | --- |
| Brouillon | en attente de sa publication programmée, **invisible** de l'application cliente |
| En cours | publiée : l'application cliente la voit et peut y participer |
| Terminée | le travail est achevé |
| Annulée | abandonnée, avec son historique |

**Publier** fait passer la tâche de Brouillon à En cours et l'envoie à l'application cliente. On peut aussi
programmer la publication (**Publication programmée**) : elle partira toute seule à cette date.

**Rouvrir** remet une tâche terminée ou annulée En cours, chez le client aussi, avec un motif facultatif. C'est
réservé au Support (le droit « Rouvrir » des tâches), dans le Support ou, pour un membre du Support, depuis
l'application du client.

## Chez le Support

**Support › Tâches projet › Nouveau** : le projet (qui donne l'application), le titre, début et échéance prévue
(tous deux facultatifs), date de publication éventuelle, description et pièces jointes. Sans date de publication, la
tâche part chez le client dès l'enregistrement ; avec une date, à l'heure dite (voir
[Publier une tâche](#modal-tma.taches.publication)). Puis **Terminer** ou **Annuler**, et le temps passé dans le volet
de droite (voir [Le temps passé](#modal-tma.temps)).

En tête de l'historique, la tâche se lit comme un premier message : son auteur, l'heure de sa publication, sa
description.

Un message sur une tâche est **pour information**. Pour attendre une réponse du client, **Poser une question**, à côté
d'**Envoyer le message** (voir [Poser une question au client](#modal-tma.taches.questions)).

Le Support **modifie** une tâche (titre, description, dates, projet,
[option « Non facturable »](#modal-tma.temps.facturable)) à tout moment, même terminée : **⋮ › Modifier**. L'échéance,
facultative, n'apparaît (à la création comme à la modification) qu'avec **Tout afficher** ; cachée, elle ne change pas.
Une tâche publiée ne change plus d'application : son projet se choisit parmi ceux de la même application.

## La liste

Une ligne par tâche, rangée par projet : à gauche le numéro, le titre et le début de la description ; au milieu
l'état et la date qui compte (publication prévue, échéance prévue, **en retard** en rouge une fois l'échéance
dépassée, jour de la fin ou de l'annulation), et chez le Support l'application ; à droite le temps passé et la
dernière activité. Sur un téléphone, les blocs s'empilent. **Trier par** classe par numéro, titre, échéance ou
dernière activité.

## Supprimer une tâche

**Chez le Support seulement**, avec le droit de supprimer, quel que soit l'état de la tâche : l'icône **corbeille**
de sa ligne, **⋮ › Supprimer** sur sa fiche, ou plusieurs à la fois (cochez-les, puis **Actions groupées ›
Supprimer**). Une fenêtre prévient de tout ce qui part avec elle :

- ses **messages**, ses **notes** et son **temps saisi** ;
- si elle est publiée, sa copie **chez le client**, qui disparaît aussi ;
- les tickets ouverts depuis elle restent, sans lien.

La suppression ne se défait pas. Une tâche dont du temps est déjà rattaché à une facture ne se supprime pas. Son
numéro n'est jamais redonné.

## Dans l'application cliente

Les tâches publiées pour l'application apparaissent dans **Support › Tâches projet**, rangées par projet. On y
participe par l'[historique](#modal-tma.chronologie) : messages (dans **Nouveau message**, sous l'historique), notes,
images, réponses. Une tâche **terminée** se commente encore ; une tâche **annulée** n'accepte plus que des notes. On
ne crée pas de tâche et on ne change pas son état, sauf un membre du Support, qui y travaille au nom du Support
(Terminer, Annuler, Rouvrir). Y écrire demande les droits des tâches (`tma.task.comment`, `tma.task.note`).

Une **question du Support** attend votre réponse : **Répondre**, sous elle (voir
[Poser une question au client](#modal-tma.taches.questions)).

## Le volet de la tâche

À droite, l'onglet **Tâche** :

- **Suivi** : son état et son **projet** (un clic ouvre le projet) ;
- **Calendrier** : début, échéance prévue, fin, publication ;
- **Tickets** : ceux ouverts à partir d'elle ;
- **Temps passé** : celui de la tâche et de tout le projet. Chez le Support, il vient **en tête**, avec le détail des
  saisies et **Saisir du temps** ; dans l'application cliente, il ferme le volet, en lecture.

Le calendrier (et, chez le Support, l'application) ne s'affiche qu'**à la demande** : l'icône en forme d'œil, en tête de
la fiche (**Tout afficher** au survol), le montre ; l'œil barré (**Masquer le détail**) le cache. Le choix vous suit
d'une page à l'autre. L'onglet **Notes** les montre toutes.

## Un ticket à partir d'une tâche

**Créer un ticket**, en tête de la fiche, ouvre un ticket de TMA qui reprend le titre, la description et
l'application de la tâche ; on les ajuste avant d'enregistrer. Le ticket suit ensuite son propre cycle (voir
[Les tickets](#modal-tma.tickets)) et reste lié à la tâche : la fiche du ticket la cite, le volet de la tâche liste
ses tickets. Il entre aussi dans le projet de la tâche (onglet **Tickets** de la fiche du projet, voir
[Les projets](#modal-tma.projets)).

## Sur le tableau de bord

- Les **projets** où vous participez, avec leurs tâches en cours : l'onglet **Projets** du premier tableau (voir
  [Les projets](#modal-tma.projets)).
- **Suivi des temps** : le temps passé sur un mois (le mois en cours d'abord). Une ligne pour la **TMA** (chez le
  Support, une par application cliente), puis une par **projet**, en **jours** ; sous chacune, en petit, ses tickets
  ou ses tâches et leur temps du mois, en heures, en jours ou en minutes selon leur durée (les cinq premiers ; un clic
  sur « et N autres » montre les autres, « Masquer » les replie). Pour un projet, en plus, son
  temps cumulé (en jours) et sa fourchette (en rouge au-delà). Les flèches passent au mois précédent (s'il y a du temps
  avant) et au suivant (jusqu'au mois en cours) ; le nom du mois ramène au mois en cours. Les tickets rangés dans un
  projet restent dans la ligne de la TMA ; le projet ne compte que ses tâches, et le dit s'il a des tickets :
  « Portail parrain (hors tickets de TMA) ».
- Le bouton **Par projet** montre les 5 derniers projets où du temps a été passé, sur leurs tâches ou leurs tickets
  (le plus récent d'abord, sans la ligne de la TMA), avec tout leur temps, quel que soit le mois, **tickets compris**,
  et leur fourchette (en rouge quand ce total la dépasse). Sous chacun, d'abord ses tickets de TMA sur une ligne, sans
  mois : « TMA (DES-0012 Export, DES-0015 Relance) · 3 h » ; puis une ligne par mois, du plus ancien au plus récent :
  ses tâches (le numéro et le début du titre ; au survol, le titre entier et le temps de la tâche ce mois-là) et le
  temps du mois, par exemple « Octobre 2026 (T-0001 Maquettes, T-0002 Export) · 5 h » ; au-delà de cinq tickets ou
  tâches, « et N autres » les montre tous. Au-delà de six mois, les plus anciens sont réunis sous les tickets
  (« 3 mois plus tôt »). **Par mois** revient au mois.
- Un ticket ou une tâche [non facturable](#modal-tma.temps.facturable) le dit à côté de son nom, et chaque somme donne sa
  part non facturable : « dont 2 h non facturable ».
- Le bouton **Copier** (le presse-papiers, à droite) met le tableau montré dans le presse-papiers, **en HTML** (collé
  dans un courriel ou un document, il reste un tableau ; ailleurs, c'est son code) ou **en Markdown** (le code). Par
  mois, la copie reprend tous les tickets et les tâches de chaque ligne, pas seulement les cinq premiers ; par projet,
  la ligne des tickets et tous les mois, avec les titres entiers.

Le suivi des temps montre **tous** les temps, quels que soient les destinataires : il ne s'affiche qu'avec le droit
« Voir le suivi des temps (tableau de bord) » (`tma.task.time-report`). Chez le Support, les temps sont ceux des
saisies ; chez le client, les totaux que le Support lui envoie.

## En détail

- [Les projets](#modal-tma.projets)
- [Publier une tâche](#modal-tma.taches.publication)
- [Poser une question au client](#modal-tma.taches.questions)
- [Début et échéance d'une tâche](#modal-tma.taches.periode)
