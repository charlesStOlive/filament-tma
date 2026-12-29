# Espace EXT : les clients sans application

Spécification du 29/12/2026, validée le même jour. **Lots 1 à 4 codés** : droits
étanches (filament-permission-manager, `Support\IsolatedPanels`), point de vue (`Support\Viewpoint`), clients hébergés et
panel `/ext`, notifications, invitation et aide. Restent la bascule entre les deux formules et `ext.notilac.fr`.

## Le but

Un client qui n'a pas sa propre application se connecte à Filbreeze, dans un panel à part (`/ext`). Il y retrouve ce
qu'il aurait dans une application cliente : ses tickets, ses projets, son tableau de bord. Il ne voit que son
client, et jamais l'administration.

Règle de départ : **un seul code pour les deux cas**. Une évolution du TMA arrive en même temps dans les applications
clientes et dans EXT.

## Décisions prises

| Sujet | Décision |
| --- | --- |
| Droits | EXT et interne ne se mélangent pas, sauf pour le Super Admin |
| Joker `panels.*` | supprimé : chaque panel se donne un par un |
| Possibilités du client | celles d'une application cliente, ni plus ni moins |
| Visibilité | tous les tickets de son client, avec les filtres habituels (en attente de moi, actifs, tous) |
| Utilisateur EXT | un seul client ; le lien se fait dans l'administration de Filbreeze |
| Présentation | celle de l'administration, à l'adresse `/ext` ; `ext.notilac.fr` dans un second temps |
| Clients déjà branchés (Desapp, macobois) | pas d'accès EXT |
| Super Admin dans `/ext` | choisit un client, voit ce qu'il voit, en lecture seule |
| Comptes | créés sur la fiche du client, invitation et double authentification par courriel |
| Numéros des tickets | un préfixe par client (`ABC-0001`) |
| Changement de formule | un outil fait passer un client d'EXT vers une application, et l'inverse |

## Ce que voit et fait un utilisateur EXT

| | Peut | Ne peut pas |
| --- | --- | --- |
| Tickets | créer, transmettre, répondre à son tour, confirmer, écrire des notes, relancer | forcer une clôture, voir les brouillons du Support |
| Projets et tâches | voir ce qui est publié, commenter, écrire des notes, répondre aux questions | créer ou modifier un projet ou une tâche, voir une tâche en brouillon |
| Temps | voir les totaux par mois, ticket et projet, la fourchette, la mention « Non facturable » | voir le détail des saisies, saisir du temps |
| Le reste | son profil, ses notifications | « Ma journée », les applications clientes, tout autre client |

Dans l'autre sens, le Support ne voit pas les brouillons du client tant qu'ils ne sont pas transmis, comme aujourd'hui
avec une application cliente. Une note privée reste réservée à son auteur.

## 1. Les droits (`filament-permission-manager`)

**Panel étanche.** La configuration déclare les panels étanches et les seules permissions qu'on peut y donner :

```php
'isolated_panels' => [
    'ext' => ['tma.ticket.viewany', 'tma.ticket.view', 'tma.ticket.create', 'tma.ticket.correspond', /* … */],
],
```

Sans cette clé (Desapp, macobois), rien ne change.

**Trois barrières :**

1. *À l'enregistrement.* Un rôle est interne ou EXT, choisi à sa création. Un rôle EXT n'accepte que les permissions de
   la liste, sans joker. Un utilisateur a des rôles d'un seul type. L'écran ne propose que ce qui est possible, et
   l'enregistrement le vérifie aussi.
2. *À la lecture.* Un utilisateur EXT n'obtient jamais une permission hors de la liste, même si la base contient un
   mélange (import, commande, erreur). C'est la barrière qui compte le plus.
3. *À l'entrée.* Un utilisateur EXT n'entre que dans `/ext`, un interne jamais dans `/ext`. Un compte EXT n'a pas de
   jeton d'API.

`permissions:audit` signale tout mélange.

**Super Admin.** Il entre dans `/ext`, choisit un client et voit ce que ce client voit, **en lecture seule** : sinon ses
réponses passeraient pour celles du client.

**Fin de `panels.*`.** Une migration donne à chaque rôle qui l'a les panels existants, un par un (sauf EXT), puis supprime
le joker. Il ne compte plus dans la vérification et disparaît de l'écran des rôles et de l'aide. Cela touche toutes les
applications. Dans la base de dev de Filbreeze, aucun rôle ne l'utilise ; à vérifier en production.

## 2. Un seul code : le point de vue (`filament-tma`)

Aujourd'hui, le plugin pose partout une seule question : « suis-je dans le maître ? » (environ 130 endroits, 55 fichiers).
Elle en mélange deux, qui se séparent avec EXT :

- **Où sont les données ?** Dans Filbreeze : c'est lui qui fait autorité, sans appel à une autre application.
- **Qui regarde ?** Le Support ou un client. C'est ce qui décide des écrans, des actions, des filtres et des mots.

On ajoute donc un *point de vue* : Support ou client, et lequel. Une application cliente a toujours le point de vue du
client ; dans Filbreeze, il dépend de l'utilisateur. Chaque endroit est repris un par un avec la bonne question. Les
écrans, widgets et mouvements restent les mêmes classes : **pas de copie pour EXT**.

En pratique (`Support\Viewpoint`) : les écrans et les mots suivent `Viewpoint` ; le workflow suit son `Context`, qui prend le
point de vue de son utilisateur ; le stockage, l'envoi et l'API gardent `Tma::isMaster()`.

**Notifications.** Le Support et les personnes d'un client hébergé ont leur compte dans la même application : `Notifier`
prend le point de vue de chaque destinataire (`Viewpoint::as()`, `enter()`), qui que soit l'auteur, pour les mots, le ton et
le lien. Ce qu'une application cliente découvre en se synchronisant (tâche modifiée, temps saisi, question retirée) est dit
au client hébergé par `NotifyFollowers`. Un brouillon ne se dit qu'à son côté ; un compte fermé ne reçoit rien.

**Client hébergé.** La fiche « Application cliente » gagne un type : *application* (comme aujourd'hui) ou *hébergé*. Un
client hébergé a un identifiant, une société du CRM et un préfixe de numéro (`ABC-0001`), mais ni adresse, ni jeton, ni
synchronisation.

**Cloisonnement.** Pour un utilisateur EXT, le filtre par client est posé sur les modèles (tickets, projets, tâches,
messages, fichiers, temps), pas écran par écran : un nouvel écran est protégé d'office. Sans client rattaché, il ne voit
rien. Point d'attention : la numérotation doit ignorer ce filtre, sinon deux clients auraient les mêmes numéros.

Dans le code :

| Quoi | Où |
| --- | --- |
| Quel client, quels comptes (lus une fois par requête) | `Support\HostedClients`, tables `tma_instances` (`is_hosted`, `ticket_prefix`) et `tma_hosted_users` |
| Le filtre de lecture, et le refus d'écrire hors de son client | `Models\Concerns\BelongsToClient`, `Models\Scopes\ClientScope` |
| Le panel, et l'administrateur qui regarde en lecture seule | `Support\HostedPanel`, `Viewpoint::mayWrite()` |
| La création des comptes | `Support\HostedAccounts` : toujours un compte neuf, jamais un compte existant |
| Les réglages | `filament-tma.hosted` (`panel`, `role`) |

Le filtre s'applique dès qu'un utilisateur est connecté. La file, le planificateur et les commandes voient tout : ce qui
agit pour un client sans session doit filtrer lui-même. Un nouveau modèle rattaché à un client prend `BelongsToClient`.

**Notifications.** Les mêmes que chez un client (cloche, courriels, bilans), avec des liens vers `/ext`. Le lien dépend du
destinataire, pas de la page d'où part l'envoi.

## 3. Le panel et les comptes (`filbreeze`)

- `ExtPanelProvider` : le plugin TMA, le profil, le tableau de bord. Rien d'autre n'y est enregistré (ni CRM, ni Qonto,
  ni IA).
- Les comptes se créent sur la fiche du client hébergé, onglet « Utilisateurs EXT » : nom, e-mail, rôle EXT, invitation
  par courriel pour choisir son mot de passe. Désactiver un compte lui ferme l'accès sans effacer ses messages. L'invitation
  (`HostedInvitation`) part à la création du compte, ou par « Envoyer l'invitation » ; son lien expire comme celui du mot de
  passe oublié (60 minutes).
- Double authentification obligatoire dans `/ext`, par courriel d'office ; l'administrateur qui regarde l'a aussi.
- On n'entre que par les panels : filbreeze ferme les routes de connexion de Fortify (`Fortify::ignoreRoutes()`), qui
  ouvraient une session sans la double authentification.
- L'aide : seulement les pages du TMA utiles à un client (`Help::CLIENT_PAGES`), pas le centre d'aide.
- Le rôle EXT créé par une migration : `forceFill(['panel' => 'ext'])`, car `Role::create()` ignore en silence une colonne
  ajoutée dans le même processus.
- L'adresse du panel est réglable (`EXT_DOMAIN`), pour passer à `ext.notilac.fr` sans reprendre le code.

## 4. Passer d'une formule à l'autre

Le client garde **le même identifiant** dans les deux formules : les tickets gardent leur numéro et leur historique.

| | EXT → application | Application → EXT |
| --- | --- | --- |
| 1 | installer l'application avec l'identifiant du client | récupérer les brouillons restés dans l'application |
| 2 | y créer les comptes, reliés aux anciens par l'e-mail | créer les comptes EXT, reliés par l'e-mail |
| 3 | envoyer tickets, tâches, projets, fichiers, puis les brouillons | passer la fiche en « hébergé », révoquer les jetons |
| 4 | passer la fiche en « application », fermer les comptes EXT | fermer le TMA dans l'application |

L'envoi existe déjà (`tma:resync`). Restent à écrire les brouillons, la correspondance des personnes et la bascule. L'outil
a un essai à blanc, qui liste les personnes sans correspondance, et ne supprime rien dans l'ancienne formule.

## Ordre des lots

| Lot | Contenu | Visible ? |
| --- | --- | --- |
| 1 | Droits étanches, fin de `panels.*` | écran des rôles |
| 2 | Le point de vue dans le TMA | non : tout doit marcher comme avant |
| 3 | Client hébergé, cloisonnement, panel `/ext`, comptes | oui, pour un client de test |
| 4 | Notifications, invitation, aide | ouverture possible à un vrai client |
| 5 | Outil de changement de formule | commande |
| 6 | `ext.notilac.fr` et son accueil | plus tard |

## Comment on vérifie

- **Lot 2** : les tests TMA existants passent sans changer ce qu'ils attendent. `ViewpointTest` (filbreeze) refuse un écran
  qui demanderait `Tma::isMaster()` au lieu de `Viewpoint`.
- **Lot 3** : `HostedClientTest` (filbreeze) tient la parité, l'étanchéité, la lecture seule et l'aide.
- **Lot 4** : `HostedNotificationsTest` (filbreeze).
- **Parité** : un même scénario (créer, transmettre, répondre, confirmer, noter) se joue dans une application cliente et
  dans EXT, et doit donner les mêmes actions et le même résultat. C'est ce qui garantit qu'une évolution arrive des deux
  côtés.
- **Étanchéité** : avec deux clients hébergés, l'un n'atteint rien de l'autre, par les listes, les adresses directes, les
  fichiers, la recherche et les requêtes fabriquées.
- **Droits** : un mélange écrit directement en base ne donne aucun accès de plus.
