---
title: Les projets
icon: heroicon-o-folder
order: 55
---

# Les projets

Un projet regroupe des [tâches projet](#modal-tma.taches) : il a un **titre**, une **application destinataire**, une
**fourchette** en jours, des **participants** et autant de tâches qu'il en faut. Toutes ses tâches vont à cette
application. Des [tickets de TMA](#modal-tma.tickets) de cette application peuvent aussi y être rangés (voir plus bas).

## Chez le Support

**Support › Projets › Nouveau** : le titre, l'application, une description, la fourchette et les participants
(facultatifs). On peut aussi en créer un au moment de créer une tâche, avec le **+** du champ **Projet**.

**Modifier le projet** s'ouvre dans un volet glissant, depuis la liste, la fiche du projet ou une de ses tâches. Voir
[Fourchette et participants](#modal-tma.projets.fourchette).

La fiche d'un projet montre son application, ses tâches terminées, sa fourchette, son **temps passé** et ses
participants, puis deux onglets : **Tâches** (une ligne ouvre la tâche ; **Nouvelle tâche** en crée une dans ce
projet) et **Tickets** (voir plus bas). Ce qu'on change part aussi chez le client. Un projet sans tâche ni ticket peut
être supprimé.

## Les tickets d'un projet

Un ticket de TMA entre dans un projet :

- créé depuis l'une de ses tâches (**Créer un ticket** sur la fiche de la tâche) ;
- créé depuis le projet : onglet **Tickets**, **Nouveau ticket** (pour qui peut faire une demande, des deux côtés) ;
- ou associé ensuite par le Support : onglet **Tickets**, **Associer des tickets** (voir plus bas).

Un ticket rangé dans un projet **reste un ticket de TMA** : son temps compte dans la TMA (le forfait), pas dans le
temps du projet. L'onglet en donne le temps de chacun et le total. La fiche du ticket cite son **Projet**.

### Associer des tickets

La fenêtre montre, dans une table, les tickets de l'application du projet qui n'y sont pas encore, quel que soit leur
état, le plus récemment actif d'abord. On coche ceux à ranger dans le projet (la case de l'en-tête coche toute la
page), puis **Associer**. Un ticket coché qui était dans un autre projet en change.

- **Recherche** : par numéro ou par titre.
- **Filtres** (le bouton au-dessus de la table) :
  - **Projet** : d'office *Sans projet* ; *Dans un autre projet* montre ceux qu'on peut déplacer, *Avec ou sans
    projet* les montre tous.
  - **État**, **Demandeur**, **Contact au Support**, **Priorité** : un ou plusieurs.
  - **Créé à partir du** / **Créé jusqu'au** : par exemple, les tickets du mois.
  - **Avec du temps passé** : ceux où du temps a été saisi.
- **Colonnes** : numéro, titre, état, demandeur, projet actuel, temps passé, dernière activité ; priorité, contact
  au Support et date de création s'ajoutent par le bouton des colonnes.

Quand tous les tickets de l'application sont déjà dans le projet, la table le dit et la fenêtre n'a pas de bouton
**Associer**.

### Retirer un ticket du projet

L'icône **Retirer du projet** d'une ligne (ou la sélection de plusieurs lignes) l'en sort : il reste un ticket de TMA,
sans projet. Associer et retirer se font chez le Support seulement, avec le droit de modifier les projets ; le client
l'apprend aussitôt.

## La liste des projets

Chaque projet sur une ligne : à gauche son titre (un lien vers sa fiche), le début de sa description et ses
participants ; au milieu sa fourchette, son temps passé (en rouge au-delà de la fourchette) et ses tâches terminées ;
à droite ses **tâches en cours**, chacune un lien vers sa fiche. Le nombre de tâches en cours (et « et N autres » s'il
y en a beaucoup) mène à la liste des tâches du projet en cours.

## Dans l'application cliente

Un projet arrive dès sa création, même avant sa première tâche publiée, en lecture, avec sa fourchette et ses
participants : **Support › Projets**. Ce que le Support y change suit, et un projet supprimé disparaît aussi.
L'onglet **Tickets** y est en lecture ; un correspondant du Support y crée une demande rangée dans le projet
(**Nouveau ticket**).

## Sur le tableau de bord

L'onglet **Projets** du premier tableau (à côté de **Tickets**) montre les projets pas terminés où vous participez :
nommé participant, ou destinataire d'une de leurs tâches. Pour chacun : sa fourchette, son temps passé, ses tâches en
cours. Le petit nombre sur l'onglet : les tâches en cours de vos projets.

## Le temps d'un projet

Le temps d'un projet est la **somme du temps de ses tâches**, au total et par mois, en jours
(« 1,43 j », une journée de 7 heures). C'est sur lui que s'appuiera la facturation par projet. Ses tickets de TMA n'y
entrent pas : leur temps est celui de la TMA. Le **suivi des temps** du tableau de bord les montre à part, sous le
projet, quand on l'affiche **par projet** (voir [Les tâches projet](#modal-tma.taches)). Voir
[Le temps passé](#modal-tma.temps).

## La liste des tâches

**Support › Tâches projet** range les tâches par projet ; le filtre **Projet** n'en montre qu'un.

## En détail

- [Fourchette et participants](#modal-tma.projets.fourchette)
