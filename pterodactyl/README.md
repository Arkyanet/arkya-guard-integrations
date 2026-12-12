# Extension Blueprint pour Pterodactyl

Extension [Blueprint](https://blueprint.zip) (identifiant `ipguard`) pour un hébergeur qui loue des IP protégées Arkya Guard.

- **Réglages (administration)** : clé API `agk_` chiffrée par le chiffrement de Laravel dans la table `settings` du panneau, test de connexion, liste des allocations dont l'IP ou l'alias est une IP protégée du compte, profil de jeu par allocation. Enregistrer un profil remplace seulement la ligne du port de l'allocation dans la table des ports de l'IP (`PUT ips/:id/ports`) ; les autres lignes sont renvoyées telles quelles. Un port compris dans une plage déclarée (par exemple `27000-27010`) n'est pas modifiable d'ici : la plage se change dans l'espace hébergeur.
- **Onglet « Protection » (client final)** : visible seulement sur un serveur dont une allocation est une IP protégée, et seulement pour un utilisateur qui a la permission `allocation.read` sur ce serveur. Il affiche en cadre le tableau de bord de marque blanche par un lien signé (`POST links`, port de l'allocation, validité 1 h, réutilisé 50 min par serveur). Aucune action de facturation, aucune clé dans le navigateur : le panneau appelle l'API, le navigateur ne reçoit que le lien signé.
- La protection et les graphes sont par IP ; le lien limité au port de l'allocation montre l'IP avec la table de ce port.

## Compatibilité

- Cible : Blueprint `beta-2026-08` (dernière version stable au 28/11/2026, faite pour Pterodactyl 1.15.x).
- Pterodactyl 1.11.x : Blueprint n'y est plus officiellement pris en charge depuis `beta-2026-01` (« may still work on v1.11.11 »). Le code n'emploie que des classes présentes en 1.11 et en 1.15 (`AuthenticateServerAccess`, `Permission::ACTION_ALLOCATION_READ`, `ServerContentBlock`, `ServerContext`) ; un panneau 1.11 garde l'avertissement de version de Blueprint à l'installation.
- PHP 8.1 ou plus (8.2 pour Pterodactyl 1.12 et plus).

## Installation

1. Dans l'espace hébergeur, créer une clé API avec les portées `guard.ips:read`, `guard.ips:write` et `guard.whitelabel:read`.
2. Dans la marque blanche, ajouter l'origine du panneau (par exemple `https://panel.example.net`) aux origines autorisées à intégrer le portail, sinon le navigateur refuse le cadre.
3. Construire le paquet puis l'installer :

   ```sh
   ../build.sh
   zip -r ipguard.blueprint conf.yml admin app components private routes
   cp ipguard.blueprint /var/www/pterodactyl/
   cd /var/www/pterodactyl && blueprint -i ipguard
   ```

4. Ouvrir « Admin → Extensions → Arkya Guard », coller la clé, « Tester la connexion », puis choisir un profil par allocation.

Blueprint copie `private/` (la bibliothèque commune dans `private/lib/` et le script `remove.sh`) dans `.blueprint/extensions/ipguard/private/`, chargée par `app/Services/Gateway.php` ; `app/` est lié dans `app/BlueprintFramework/Extensions/ipguard` (espace de noms `Pterodactyl\BlueprintFramework\Extensions\ipguard`), les routes client sous `/api/client/extensions/ipguard/servers/{server}/protection`. Le drapeau `ignorePlaceholders` garde les fichiers tels quels à l'installation.

- Langue : celle du compte Pterodactyl si elle n'est pas `en` (valeur par défaut de tous les comptes), sinon celle du navigateur (`fr` ou `en`).
- URL de l'API : variable d'environnement `IPGUARD_API_URL` (`.env` du panneau), par défaut `https://api.arkya.gg`. Seules `https://hôte[:port]` et `http://127.0.0.1` / `http://localhost` sont acceptées ; toute autre valeur revient à la production. Rien dans la base du panneau ne peut changer l'hôte qui reçoit la clé. Avec un cache de configuration (`php artisan config:cache`), Laravel ne relit plus `.env` : vider ce cache après avoir posé la variable.
- Clé refusée (401) : l'extension cesse tout appel, l'onglet est masqué, et la clé est relue au plus une fois tous les quarts d'heure jusqu'à l'enregistrement d'une nouvelle clé ou un test réussi. Un échec de lien est gardé 3 minutes ; une réponse 429 n'est jamais attendue pendant l'affichage (« indisponible »).
- Seuls les ports déclarés comptent : l'onglet n'apparaît que si une allocation du serveur a un port couvert par la table des ports de l'IP ; la page encadre d'abord l'allocation principale si elle est déclarée, sinon la première déclarée, et le client peut choisir parmi les autres.
- Enregistrer un profil prend un verrou de cache de 60 s par IP (attente 5 s) autour de la relecture et de la réécriture ; sinon « réessaie dans un instant ».
- L'enregistrement de la clé et « Tester la connexion » lisent les portées de la clé (`GET key`) et disent celles qui manquent. « Vider le cache des liens » force des liens neufs (après « Révoquer tous les liens » dans l'espace hébergeur).
- Désinstallation (`blueprint -remove ipguard`) : `private/remove.sh` supprime les réglages `ipguard::*` de la table `settings`.

## Tests

```sh
composer install
vendor/bin/phpunit
docker run --rm -v "$PWD/..":/app -w /app/pterodactyl php:8.1-cli vendor/bin/phpunit
```

`LibInSyncTest` échoue si `private/lib/` diffère de `../php-client/src` (relancer `../build.sh`). La publication (Blueprint, dépôts publics) est faite par l'utilisateur.
