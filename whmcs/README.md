# Module serveur WHMCS Arkya Guard

Module de provisionnement WHMCS pour revendre des IP protégées Arkya Guard. Il parle uniquement à l'API publique `/v1/guard` avec une clé `agk_` gardée côté serveur WHMCS : la clé n'est jamais envoyée au navigateur. La bibliothèque PHP est embarquée dans `lib/`, sans Composer sur l'instance WHMCS.

PHP 8.1 ou plus récent, avec `ext-curl` et `ext-json`.

## Installation

1. Copie `modules/servers/arkyaguard/` dans le dossier `modules/servers/` de WHMCS.
2. Dans l'espace hébergeur, crée une clé API avec les portées `guard.ips:read`, `guard.ips:write`, `guard.stats:read` et `guard.whitelabel:read`.
3. Dans WHMCS, **Configuration > Système > Serveurs** : ajoute un serveur de type « Arkya Guard ».
   - Nom d'hôte : vide (API par défaut `https://api.arkya.gg`) ; un nom d'hôte sans schéma est appelé en HTTPS ; un schéma autre que `https://` est refusé (la clé ne part jamais en clair).
   - Mot de passe : la clé `agk_…` (le champ « hash d'accès » sert de repli).
   - « Tester la connexion » lit la liste des IP du compte.
4. Dans la marque blanche de l'espace hébergeur, ajoute l'origine de ton WHMCS (par exemple `https://clients.example.net`) aux origines autorisées : sans elle, le tableau de bord ne s'affiche pas en cadre.
5. Crée un produit avec le module « Arkya Guard » et règle ses options.

## Options du produit

| N° | Option | Valeurs |
| --- | --- | --- |
| 1 | Formule | `BASIC` (IP seule, sans protection Arkya Guard, 3 To inclus), `STANDARD` (3 To inclus) ou `PRO` (10 To inclus) |
| 2 | Tunnel | identifiant du tunnel ; vide : le seul tunnel du compte |
| 3 | Profil par défaut | `generic`, `minecraft-java`, `fivem`, `novalife` |
| 4 | Port par défaut | 1 à 65535, ou vide (aucun port déclaré, tableau de bord de l'IP entière) |
| 5 | Protocole du port | `tcp`, `udp`, `both` |
| 6 | Au-delà du volume inclus | `throttle` (20 Mbit/s) ou `overage` (1 € par 100 Go) |

Le lien service ↔ IP est gardé par service, quel que soit le produit, dans la table `mod_arkyaguard_services` (créée par le module à son premier appel, avec `mod_arkyaguard_settings`). Un changement de produit ne le perd donc pas. Pour l'affichage, le module écrit aussi l'identifiant dans un champ personnalisé `arkya_ip_id` du produit, réservé à l'administration (invisible du client), et le crée s'il manque. Ce champ n'est qu'un affichage : le module ne le relit jamais, seule la table fait foi. L'adresse est écrite dans le champ « IP dédiée » du service.

Chaque installation WHMCS reçoit un identifiant (UUID créé une fois, gardé dans `mod_arkyaguard_settings`) ajouté à l'étiquette des IP qu'elle commande. **Si tu clones une base WHMCS (préproduction)**, le clone garde les liens et l'identifiant de la production et agirait sur ses IP. Sur le clone, avant tout cron ou toute action :

1. vide les tables `mod_arkyaguard_services` et `mod_arkyaguard_settings` (`TRUNCATE`) ;
2. de préférence, remplace la clé du serveur par une clé d'un autre compte hébergeur.

Une fois les tables vidées, le clone ne connaît plus aucune IP : suspendre, réactiver ou changer de produit répond « aucune IP liée », résilier ne restitue rien (l'étiquette porte l'identifiant de la production, que le clone n'a plus) et le cron d'usage n'appelle rien. Le champ `arkya_ip_id` copié depuis la production est ignoré.

## Actions

| Action WHMCS | Effet |
| --- | --- |
| Créer | commande une IP (nom : domaine du service, sinon `service-<n°>` ; étiquette : client et `service #<n°>`) |
| Suspendre | met l'IP en pause : adresse gardée et facturée, plus servie |
| Réactiver | reprend l'IP en pause |
| Résilier | restitue l'IP (quarantaine de 30 jours avant toute réattribution) |
| Changer de produit | applique la formule et le choix au-delà du volume du nouveau produit |
| Mise à jour de l'usage (cron quotidien) | écrit le volume du mois (entrant et sortant) dans `bwusage` et le volume inclus dans `bwlimit`, en Mo (1 Mo = 10⁶ octets) ; applique aussi les pauses et reprises en attente |

Chaque action peut être rejouée sans risque :
- « Créer » sur un service qui a déjà une IP vivante ne commande rien ; si une commande précédente a abouti sans être enregistrée dans WHMCS, l'IP est retrouvée par son nom et son étiquette.
- « Suspendre » une IP déjà en pause, « Réactiver » une IP active : rien ne change, l'action réussit.
- « Résilier » une IP déjà restituée réussit.

Une seconde création lancée pendant qu'une autre tourne pour le même service est refusée (« déjà en cours », verrou de 2 minutes).

Une erreur de l'API est rendue à l'administrateur WHMCS en clair, suivie de son code stable (`guard.hostingLimit`, `guard.formulaTooFast`…), dans la langue de l'administrateur connecté (sinon celle du système).

Une IP suspendue par le service de protection (solde négatif, abus, compte suspendu) ne peut pas être mise en pause ni reprise. « Suspendre » et « Réactiver » réussissent quand même côté WHMCS et la pause (ou la reprise) est retenue : le cron d'usage l'applique dès que la suspension est levée. La restitution n'est refusée que pour une suspension pour abus.

Le cron d'usage espace ses appels (environ 300 par minute, la moitié de la limite de lecture d'une clé), attend le délai `Retry-After` de l'API quand la limite est atteinte (60 s au plus, nouvel essai du même service), s'arrête au bout de 15 minutes et reprend au service suivant au passage d'après. Il renvoie une erreur (visible dans le journal du cron) tant que des services n'ont pas été mis à jour.

Unités : WHMCS affiche la bande passante en divisant par 1024 ; 1,5 To (1 500 000 Mo) y apparaît donc comme environ 1 465 Go, alors que le tableau de bord affiche 1,5 To. Pour refacturer le dépassement, raisonne en Mo de WHMCS.

Tous les appels sont écrits dans le journal des modules de WHMCS, clé et liens signés masqués.

## Espace client

L'onglet du service montre l'IP, son état (protégée, attaque en cours, limitée, suspendue, mise en service) et le tableau de bord de ta marque blanche en cadre, par un lien signé valable 1 h (réutilisé 50 min par session). L'état est gardé 60 s par service et la page n'attend jamais l'API en cas de limite : elle affiche « indisponible ». Le lien est limité au port par défaut quand il est déclaré sur l'IP. Aucune donnée de l'API n'est montrée en cas d'erreur, seulement « indisponible pour le moment ».

L'onglet du service côté administration montre l'IP, le tunnel, la formule, l'état avec sa raison et un lien vers le tableau de bord de l'IP entière.

## Tests

```sh
cd integrations/whmcs
composer install
vendor/bin/phpunit
docker run --rm -v "$PWD/..":/app -w /app/whmcs php:8.1-cli vendor/bin/phpunit
```

`tests/bootstrap.php` simule `logModuleCall` et `WHMCS\Database\Capsule` (tables en mémoire) ; l'API est simulée par un transport. `LibInSyncTest` échoue si `lib/` diffère de `integrations/php-client/src/` : lancer `integrations/build.sh`.
