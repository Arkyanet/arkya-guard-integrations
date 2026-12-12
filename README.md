# Modules Arkya Guard pour hébergeurs

Modules pour revendre les IP protégées d'[Arkya Guard](https://arkya.gg/arkya-guard/hebergeurs) depuis ton panneau ou ta facturation. Ils parlent uniquement à l'API publique `/v1/guard` avec une clé `agk_` créée dans l'espace hébergeur d'Arkya. La clé reste côté serveur, elle n'est jamais envoyée au navigateur.

| Module | Pour | Archive de la release |
| --- | --- | --- |
| `pterodactyl/` | Pterodactyl 1.11+ avec Blueprint | `ipguard.blueprint` |
| `pelican/` | Pelican v1 | `arkya-guard-pelican.zip` |
| `whmcs/` | WHMCS, module serveur | `arkya-guard-whmcs.zip` |
| `php-client/` | Bibliothèque PHP commune, déjà embarquée dans chaque module | |

## Télécharger

Prends les archives de la [dernière release](https://github.com/Arkyanet/arkya-guard-integrations/releases/latest). Chaque archive contient sa propre copie de la bibliothèque : aucun Composer n'est nécessaire sur ton panneau ou ton WHMCS.

## Installer

Le guide complet, avec les portées de clé à cocher pour chaque module, est dans la documentation : [Modules Pterodactyl, Pelican et WHMCS](https://docs.arkya.gg/guides/guard-hebergeur-modules). Le `README.md` de chaque dossier donne le détail de son module.

Pense à ajouter l'adresse de ton panneau ou de ton WHMCS aux origines autorisées de ta marque blanche : sans elle, la page Protection ne s'affiche pas en cadre.

## Formules

`BASIC` (IP seule, sans protection, 3 To inclus), `STANDARD` (3 To inclus) et `PRO` (10 To inclus), à 2,50 €, 14,99 € et 24,99 € par IP et par mois avant remise.

## Développer

PHP 8.1 ou plus récent, avec `ext-curl` et `ext-json`.

```sh
cd php-client
composer install
vendor/bin/phpunit
```

Même chose dans `pterodactyl/`, `pelican/` et `whmcs/`. La bibliothèque de chaque module est une copie de `php-client/src/` ; `./build.sh` la recopie et le test `LibInSyncTest` de chaque module vérifie qu'elle est à jour.

Ce dépôt est une copie publique, mise à jour automatiquement : les demandes de fusion ne sont pas reprises telles quelles. Pour signaler un problème, ouvre une issue ou écris au support depuis ton espace client.
