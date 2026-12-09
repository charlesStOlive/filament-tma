---
title: Les adresses des applications
icon: heroicon-o-globe-alt
order: 20
---

# Les adresses des applications

Les deux applications s'appellent l'une l'autre : chacune doit connaître l'**adresse** de l'autre, **telle qu'on la
joint depuis l'autre**.

| Adresse | Où on la renseigne | Qui l'appelle |
| --- | --- | --- |
| celle de l'application cliente | chez le Support : **Applications clientes › Adresse** | le Support |
| celle du Support | dans l'application cliente : `TMA_MASTER_URL` (donnée par **Configuration de l'application**) | l'application cliente |

Une adresse est la racine du site (`https://desapp.example`), sans `/admin` : le module y ajoute lui-même
`/api/tma/v1/…`.

## Les adresses des panneaux

Pour les liens qu'on ouvre dans un navigateur, il faut aussi l'adresse du **panneau**, telle que le navigateur la joint :

| Panneau | Où on la renseigne | À quoi elle sert |
| --- | --- | --- |
| celui de l'application cliente | chez le Support : **Applications clientes › Adresse du panneau** | **Copier le lien chez EDM**, **Ouvrir chez EDM** (voir [Les tickets](#modal-tma.tickets)) |
| celui du Support | dans l'application cliente : `TMA_MASTER_PANEL_URL` | les liens d'un [membre du Support](#modal-tma.agents) vers le Support |

Vide, c'est l'adresse suivie de `/admin` : en production, il n'y a en général rien à remplir.

## En production

Les adresses publiques, en `https://`.

## En développement (Sail, Docker)

Chaque application tourne dans son propre conteneur : `localhost` y désigne le conteneur lui-même, **pas** l'autre
application. Il faut :

- un **réseau Docker commun** aux deux (déclaré dans les deux `compose.yaml`) ;
- l'adresse du **conteneur** de l'autre application sur ce réseau, par exemple `http://filbreeze.test` ou
  `http://laravel.test` selon son nom de service ou son alias.

Le navigateur, lui, ne connaît pas ces adresses : l'**adresse du panneau** est alors celle de la machine, par exemple
`http://localhost:8090/admin`.

Le bouton **Tester** de la fiche vérifie l'adresse de l'application cliente ; si l'application cliente n'arrive pas
au Support, la transmission d'un ticket le dira.
