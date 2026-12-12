# Plugin Pelican : IP protégées

Plugin pour le panneau Pelican v1 : l'hébergeur relie son compte par une clé API `agk_`, choisit un profil de jeu par allocation, et ses clients voient une page « Protection » sur leur serveur (graphes et attaques du portail de marque blanche, dans un cadre).

## Compatibilité

- Pelican `1.0.0-rc.4` et toute version `1.x` (`panel_version` `^1.0.0-rc.4`). Un `^1.0` simple rendrait le plugin incompatible avec les versions candidates : Pelican compare `1.0.0-rc.4` à `1.0.0` et la refuse.
- API des plugins `1`, panneaux `admin` et `server`.
- PHP : celui du panneau (8.4 pour `1.0.0-rc.4`). Le code du plugin reste compatible PHP 8.2.
- Aucune dépendance Composer : la bibliothèque commune est embarquée dans `lib/`.

## Installation

Le dossier doit s'appeler `arkya-guard` dans `plugins/` (identifiant du plugin).

Par l'interface (Admin, Plugins, Importer) :

```sh
cd integrations/pelican
zip -r ../arkya-guard-pelican.zip plugin.json README.md config database lang lib resources src
```

À la main :

```sh
rsync -a --exclude vendor --exclude tests --exclude 'composer.*' --exclude phpunit.xml integrations/pelican/ /var/www/pelican/plugins/arkya-guard/
php artisan p:plugin:install arkya-guard
```

L'installation crée la table `arkya_guard_settings` (clé API chiffrée par la clé de l'application). `php artisan p:plugin:uninstall arkya-guard` la supprime avec la clé.

## Réglages (Admin, Avancé, IP protégées)

Réservés aux administrateurs racine.

- **Clé API** : clé `agk_` de l'espace hébergeur avec les portées `guard.ips:read` (liste des IP), `guard.ips:write` (profils de port) et `guard.whitelabel:read` (liens signés). À l'enregistrement et par « Tester la connexion », le plugin lit les portées de la clé (`GET key`, sans secret) puis la liste des IP. Les portées manquantes sont affichées. Une clé refusée n'est pas gardée ; API injoignable : gardée avec un avertissement. Stockée chiffrée, jamais renvoyée au navigateur (le champ montre `agk_…` et les 4 derniers caractères).
- **Clé refusée** : dès qu'un appel reçoit `guard.keyInvalid` ou `guard.keyRequired` (clé révoquée, tournée ou expirée), plus aucun appel n'est fait avec cette clé ; les pages Protection affichent « indisponible » et la page admin le signale. Une seule relecture de la liste est tentée au plus tous les quarts d’heure et lève le blocage si la clé est de nouveau acceptée (401 passager) ; enregistrer une clé, ou un « Tester la connexion » réussi, le lève aussi. Cela évite que l'API bloque l'adresse du panneau pour trop de clés invalides.
- **Vider le cache des liens** : à utiliser après « Révoquer tous les liens » dans l'espace hébergeur ; les pages Protection demandent alors de nouveaux liens.
- « Retirer la clé » masque la page Protection partout.
- **Allocations sur une IP protégée** : toute allocation dont l'IP est une IP louée du compte (hors IP restituées). Le profil de jeu (`generic`, `minecraft-java`, `fivem`, `novalife` ou aucun) écrit la ligne du port de l'allocation par `PUT ips/:id/ports` :
  - lecture et écriture sous un verrou du cache de Laravel par IP (60 s, au-delà du pire cas lecture puis écriture avec délais et attente sur 429 ; attente 5 s ; sinon « Un autre changement est en cours… ») ; le verrou ne protège pas d'un changement fait au même moment depuis l'espace hébergeur ;
  - la ligne du port est toujours `both` (TCP et UDP) ; une plage qui contient le port est coupée autour de lui, les autres ports gardent leur profil et leur protocole ;
  - la nouvelle ligne est fusionnée avec les lignes voisines `both` du même profil (pas de fragmentation après des allers-retours) ; rien n'est envoyé si la table ne change pas ;
  - « Aucun » retire le port, qui repasse par le filtrage générique de l'IP.

Variable facultative : `ARKYA_GUARD_API_URL` (défaut `https://api.arkya.gg`).

## Page « Protection » (panneau serveur)

- Visible si une allocation du serveur est sur une IP louée **avec un port déclaré** (une ligne de la table couvre le port), si l'utilisateur a la permission `allocation.read` et si le serveur n'est pas bloqué comme les autres pages serveur de Pelican (suspendu, en installation, en restauration, en transfert, nœud en maintenance).
- Cadre vers un lien signé neuf (`POST links`, port de l'allocation, durée 1 h), mis en cache 50 min par serveur, IP et port ; allocation principale d'abord parmi celles dont le port est déclaré, boutons pour les autres.
- Le cadre ne transmet pas de `Referer` (`referrerpolicy="no-referrer"`). Le portail n'accepte d'être affiché en cadre que depuis les origines déclarées dans la marque blanche du compte hébergeur (champ `embedOrigins`) : y ajouter l'adresse du panneau, par exemple `https://panel.example.net`.
- En cas d'erreur de l'API : « Protection indisponible pour le moment. », sans détail. Un lien refusé est gardé en échec 3 min (pas de nouvel appel à chaque affichage) ; une IP restituée fait relire la liste.
- Le rendu n'attend jamais un `Retry-After` : un 429 donne « indisponible » tout de suite.
- Aucune action de facturation, aucun nom de marque dans la page.

La liste des IP est gardée 5 min (relue au plus une fois par minute en cas d'échec, dernière liste connue gardée 24 h, jamais réutilisée pour appeler l'API après un refus de la clé) dans le cache de Laravel, par clé.

## Limites

- Graphes par IP en 5a ; un lien limité à un port montre l'IP avec la table du port.
- Correspondance par l'IP de l'allocation seulement, pas par l'alias : des allocations liées sur `0.0.0.0` ou une IP privée avec l'alias public ne sont pas reconnues.
- Sans « Vider le cache des liens », un lien révoqué peut rester affiché (page « lien expiré » du portail) jusqu'à 50 min.

## Tests

```sh
cd integrations/pelican
composer install
vendor/bin/phpunit
docker run --rm -v "$PWD/..":/app -w /app/pelican php:8.2-cli vendor/bin/phpunit
```

`LibInSyncTest` échoue si `lib/` diffère de `php-client/src/` : lancer `integrations/build.sh`.
