<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="docs/logo/horizon-deployer-recipe-horizontal-negatif.svg">
    <img src="docs/logo/horizon-deployer-recipe-horizontal-couleur.svg" alt="Horizon Deployer Recipe" width="420">
  </picture>
</p>

# horizon-deployer-recipe

Recipes [Deployer](https://deployer.org) pour les projets WordPress Horizon (Bedrock + Sage + Acorn).

Le recipe `horizon-transfer` ajoute quatre tâches pour déplacer la base de données et les
uploads entre environnements, avec confirmations explicites, progression en temps réel et
nettoyage systématique des fichiers temporaires.

## Prérequis

PHP >= 7.4 et Deployer ^7.4 ou ^8.0 (Deployer 8 exige lui-même PHP 8.3). Testé en exécution
réelle sur PHP 8.0, 8.1 et 8.2 avec Deployer 7 ; la compatibilité PHP 7.4 (version 1.6.0)
n'est à ce jour vérifiée que par analyse syntaxique (`php -l` sous PHP 7.4). La
compatibilité Deployer 8 (version 1.8.0) a été vérifiée sur Deployer 8.0.5 avec un hôte
`localhost()` : exécution des commandes, `build:check` et accroche des tâches à `deploy`.

## Installation

Le dépôt n'étant pas sur Packagist, ajouter dans le `composer.json` du projet :

```json
{
    "repositories": [
        {
            "type": "vcs",
            "url": "git@github.com:agence-adeliom/horizon-deployer-recipe.git"
        }
    ]
}
```

Le dépôt est public : aucun token GitHub n'est nécessaire. Puis :

```bash
composer require --dev agence-adeliom/horizon-deployer-recipe
```

Puis dans `deploy.php`, **avec `require_once`** :

```php
<?php

namespace Deployer;

require 'recipe/wordpress.php';
require_once __DIR__ . '/vendor/agence-adeliom/horizon-deployer-recipe/recipe/horizon-transfer.php';
```

> `require_once` est obligatoire. PHP déclare les fonctions d'un fichier inclus dès sa
> compilation : un second `require` provoquerait une erreur fatale de redéclaration
> qu'aucun garde-fou à l'exécution ne peut intercepter.

Le recipe fournit un défaut pour `bin/wp` (WP-CLI distant, téléchargé à la demande dans
`{{deploy_path}}/.dep/wp-cli.phar`). Quand la release contient le WP-CLI du projet
(`wp-cli/wp-cli-bundle` dans `vendor/`), c'est lui qui est lancé (voir
[Quel WP-CLI sur le serveur ?](#quel-wp-cli-sur-le-serveur-)). Pour surcharger `bin/wp`,
redéfinissez-le **après** le `require_once`.

Le recipe modifie le comportement de `dep deploy` aux endroits suivants, chacun désarmable :

- il **vérifie avant tout que le code local est exactement le commit déployé**, les assets
  étant buildés en local (voir [Garde-fou du build local](#garde-fou-du-build-local)) ;
  `set('build_check', false)` le désarme ;
- il **dumpe la base juste avant la bascule du symlink** et ne garde que les 10 derniers
  dumps (voir [Sauvegarde de la base à chaque déploiement](#sauvegarde-de-la-base-à-chaque-déploiement)) ;
  `set('transfer_backup_on_deploy', false)` le désarme ;
- il accroche `wp:update-db` à la fin du déploiement (voir
  [Mise à jour du schéma après déploiement](#mise-à-jour-du-schéma-après-déploiement)) ;
  `set('transfer_update_db', false)` le désarme ;
- pour un projet qui utilise le mu-plugin `adeliom-roles`, il **contrôle les rôles de
  la production avant le déploiement** (`roles:check`) et **affiche l'état de leur
  synchro à la fin** (`roles:status`), voir
  [Contrôle des rôles adeliom-roles](#contrôle-des-rôles-adeliom-roles) ;
  `set('roles_check', false)` les désarme. Sans ce mu-plugin, rien ne change ;
- il **réinjecte le bloc d'authentification HTTP dans chaque nouvelle release**, juste
  avant la bascule du symlink. Seules les préproductions dont l'inventaire porte
  `http_auth: true` sont concernées (voir
  [Authentification HTTP des préproductions](#authentification-http-des-préproductions)).
  Sans cette clé, `false` par défaut, rien ne change.
- sur activation explicite seulement (`assets_build`, `language_update`, `false` par défaut),
  il **builde les assets du thème et les envoie dans la release**, puis **installe et met à
  jour les traductions**, avant la bascule du symlink (voir
  [Build des assets et traductions au déploiement](#build-des-assets-et-traductions-au-déploiement)).
  Sans ces clés, rien ne change, même pour un projet qui a ses propres tâches
  `npm:install-and-build` et `deploy:language`.

Ajoutez à votre `.gitignore` :

```gitignore
/db-*.sql.gz
/uploads-*.tar.gz
/.dep/
```

## Tâches

| Tâche | Sens | Effet |
|---|---|---|
| `dep db:pull <hôte>` | distant → local | Dump `.sql.gz` à la racine du projet, puis propose l'import local et la réécriture d'URLs. Propose de réutiliser un dump récent au lieu d'en refaire un |
| `dep uploads:pull <hôte>` | distant → local | Archive `.tar.gz` à la racine du projet, puis propose l'extraction. `--favicon-only` ne récupère que le favicon, `--minimal` l'essentiel des uploads sans les fichiers lourds. Propose de réutiliser une archive récente |
| `dep db:push <hôte> --from=X` | local\|distant → distant | Sauvegarde la destination, importe, puis propose la réécriture d'URLs |
| `dep uploads:push <hôte> --from=X` | local\|distant → distant | Synchronise, au choix en fusion ou en miroir |
| `dep wp:update-db <hôte>` | — | Met à jour le schéma de base si le cœur déployé l'exige. Accrochée à `deploy:success`, donc lancée d'elle-même en fin de déploiement |
| `dep build:check <hôte>` | — | Vérifie que le commit local est celui que le serveur va cloner, sans modification non commitée dans `{{build_check_paths}}`. Lancée d'elle-même avant `deploy` |
| `dep roles:check <hôte>` | - | Compare les rôles de l'hôte à l'empreinte attendue par le mu-plugin `adeliom-roles`, avant sa première application. Lancée d'elle-même avant `deploy`, après `build:check`, sur la production (type d'environnement lu dans `shared/.env` comme le fait Bedrock, à défaut un hôte protégé). Sans effet sans ce mu-plugin |
| `dep roles:status <hôte>` | - | Affiche `wp adeliom-roles status`. Lancée d'elle-même après `deploy:success`. Sans effet sans ce mu-plugin |
| `dep db:backup <hôte>` | — | Dumpe la base de l'hôte dans `{{transfer_backup_dir}}`, nommée d'après sa release, et ne garde que les `{{transfer_backup_keep}}` derniers dumps. Lancée d'elle-même juste avant `deploy:symlink` |
| `dep http-auth:setup <hôte>` | - | Installe l'authentification HTTP (bloc en tête du `.htaccess`, `.htpasswd` dans `shared/`) sur une préproduction dont l'inventaire porte `http_auth: true`. Refusée sur un hôte que WordPress considère en production. Le bloc est ensuite réinjecté à chaque déploiement, avant `deploy:symlink` |
| `dep http-auth:update <hôte>` | - | Change l'identifiant et le mot de passe d'une authentification HTTP déjà installée. Seul le `.htpasswd` est réécrit |
| `dep http-auth:remove <hôte>` | - | Retire le bloc du `.htaccess` de la release en ligne. Le `.htpasswd` est conservé pour une réactivation |
| `npm:install-and-build` | - | Builde les assets du thème en local, puis les envoie dans la release. Lancée par `dep deploy` avant `deploy:symlink` si `assets_build` vaut `true` |
| `dep deploy:language <hôte>` | - | Installe et met à jour les traductions du cœur, des extensions et de Gravity Forms. Lancée par `dep deploy` avant `deploy:symlink` si `language_update` vaut `true`. À la main, elle agit sur la release en ligne |

Un « environnement » est soit `local`, soit l'alias d'un hôte Deployer.

```bash
# Rapatrier la production en local
dep db:pull production
dep uploads:pull production

# Juste le favicon, pour que les onglets du navigateur ressemblent au site
dep uploads:pull production --favicon-only

# L'essentiel des uploads, sans Gravity Forms, vidéos ni fichiers de plus de 1 Mo
dep uploads:pull production --minimal

# Rafraîchir la préproduction depuis la production
dep db:push staging --from=production
dep uploads:push staging --from=production

# Envoyer sa base locale en préproduction
dep db:push staging --from=local
```

Le sélecteur d'hôte de Deployer (`staging` ci-dessus) désigne la destination. `--from` est
facultatif : il est demandé interactivement s'il est absent. `--to` existe aussi, mais ne
dispense pas du sélecteur : avec plusieurs hôtes dans l'inventaire, Deployer demande
« Select hosts » avant même de lancer la tâche, et échoue en `-n` (« No host selected »).
Mieux vaut donc toujours passer la destination en sélecteur.

La destination d'un push est toujours un environnement distant. Pour rapatrier vers le
local, utilisez les tâches `pull`, qui gèrent en plus l'import et la réécriture d'URLs.

### Réutiliser un dump ou une archive récente

Avant de produire un nouveau dump, `db:pull` regarde s'il en existe déjà un pour cet hôte à
la racine du projet, daté de moins d'une heure, et propose de le réutiliser :

```
♻️  Un dump de « production » datant de 23 min est déjà là : ./db-production-20260910-104217.sql.gz (412M)
 Réutiliser ce fichier au lieu d'en produire un nouveau ? [y/N]
```

La réponse par défaut est « non » : un nouveau dump est produit, comme avant. Un « oui »
saute l'export **et** le transfert, et reprend directement à la proposition d'import.

`uploads:pull` fait de même avec ses `uploads-<hôte>-*.tar.gz`. La question y est plus rare :
la tâche supprime son archive après une extraction réussie, donc il n'en subsiste une que si
l'extraction a été refusée ou si la tâche a été interrompue. C'est précisément pourquoi le
fichier retenu est **vérifié** avant d'être réutilisé (`gzip -t`) : une archive tronquée par
un transfert interrompu est écartée avec un avertissement, et un nouveau transfert est lancé.
Sans ce contrôle, un dump tronqué serait importé sur une base qu'on vient de vider.

La question porte sur un fichier local, et n'exige donc aucune lecture du serveur : elle est
posée avant toute connexion utile, ce qui permet de réextraire une archive déjà téléchargée
même si le serveur est injoignable.

Un fichier d'un autre hôte au nom voisin n'est pas proposé : `db-prod-b-<date>.sql.gz`
appartient à `prod-b`, pas à `prod`. La date dans le nom sert de repère : un fichier renommé
sans elle (`db-prod-b.sql.gz`) n'est pas reconnu.

Le fichier retenu est le plus récent par date de modification, et non par l'horodatage de son
nom, qui ne survit pas à une copie. `set('transfer_reuse_window', 0)` désactive la
proposition ; toute autre valeur est une durée en secondes.

### Garde-fou du build local

Les projets Horizon buildent leurs assets **sur la machine qui déploie**, puis les envoient
dans la release. Si le code local n'est pas celui que le serveur clone, la release part avec
des assets d'un autre code. `build:check`, lancée avant `deploy`, l'empêche :

- le commit local (`git rev-parse HEAD`) doit être celui de la cible du déploiement
  (`{{target}}` : la branche de l'inventaire, ou `--branch`, `--tag`, `--revision`), **lu sur
  le dépôt distant** avec `git ls-remote`. Une branche locale en retard, des commits non
  poussés ou un checkout sur la mauvaise branche bloquent donc le déploiement. Avec la
  stratégie `update_code_strategy` à `local_archive` (Deployer 8), le serveur ne clone rien
  et la release est prise dans le dépôt local : la cible y est alors lue, et n'a pas besoin
  d'être poussée ;
- les dossiers de `{{build_check_paths}}` (le thème `web/app/themes/{{theme}}` par défaut, si
  `theme` est défini) ne doivent contenir aucune modification non commitée. Le reste du dépôt
  n'est pas vérifié : on peut, par exemple, modifier temporairement l'inventaire.

Le contrôle porte sur des commits et non sur des noms de branche : il fonctionne aussi en CI,
où la tête git est détachée.

```php
// deploy.php, après le require_once
set('build_check_paths', ['web/app/themes/{{theme}}', 'resources/assets']);
set('build_check', false);  // projet qui builde sur le serveur
```

### Build des assets et traductions au déploiement

Les projets Horizon buildent les assets du thème sur la machine qui déploie (dans le
conteneur DDEV avec `ddev deployer`), puis les envoient dans la release. Ils mettent aussi
à jour les traductions avant la bascule. Le recipe fournit ces deux tâches, sous les noms
que les projets emploient déjà : `npm:install-and-build` et `deploy:language`.

**Activation explicite.** Les deux tâches ne tournent pendant `dep deploy` que si le
`deploy.php` le demande :

```php
// deploy.php, après le require_once
set('theme', 'adeliom');
set('assets_build', true);     // npm:install-and-build avant deploy:symlink
set('language_update', true);  // deploy:language avant deploy:symlink
```

Sans ces clés, rien ne change. Le recipe n'accroche jamais `npm:install-and-build` ni
`deploy:language` directement : il accroche deux tâches cachées, `deploy:assets-build` et
`deploy:language-update`, qui ne font rien tant que leur clé vaut `false`. Deux raisons :

- Deployer ne dédoublonne pas les accroches. Un `before('deploy:symlink', 'npm:install-and-build')`
  posé par le recipe et un autre posé par le projet lanceraient le build deux fois.
- Un `task('npm:install-and-build', ...)` dans le `deploy.php` remplace seulement le corps de
  la tâche du recipe. Ses accroches restent celles du projet.

Un projet non migré garde donc son build, ses traductions et leur ordre. Seules deux lignes
`task deploy:assets-build` et `task deploy:language-update` apparaissent dans la sortie. Si
une clé est activée alors que le `deploy.php` accroche encore la tâche, le recipe ne la
relance pas et affiche un avertissement.

**Migrer un projet.**

1. Supprimer du `deploy.php` les tâches `npm:install-and-build` et `deploy:language`, et leurs
   accroches (`before('deploy:symlink', 'npm:install-and-build')`,
   `after('npm:install-and-build', 'deploy:language')`, etc.).
2. Ajouter `set('assets_build', true)` et `set('language_update', true)`.
3. Régler les clés `assets_build_*` si la détection ne convient pas (voir plus bas).
4. Vérifier l'ordre avec `dep tree deploy`, puis déployer une préproduction.

**Ordre avant `deploy:symlink`.** `deploy:assets-build`, `deploy:http-auth`,
`deploy:db-backup`, puis `deploy:language-update`. Le build échoue donc avant toute autre
écriture sur le serveur. Les traductions passent après la sauvegarde de la base : l'installeur
de Gravity Forms charge l'extension de la nouvelle release sur la base en ligne.

**Cohérence avec `build:check`.** `build:check`, lancée avant `deploy`, garantit que le code
local est le commit déployé et que le thème n'a pas de modification non commitée. C'est ce qui
rend fiable un build fait en local. Avec `build_check` à `false`, `deploy:assets-build`
l'affiche en avertissement.

#### Ce que fait npm:install-and-build

1. **Thème** : `web/app/themes/{{theme}}`, ou `assets_build_path`. Sans `theme` ni
   `assets_build_path`, ou sans `package.json`, la tâche s'arrête en nommant la clé à régler.
2. **Installation**, d'après le lockfile du thème, sauf si `assets_build_install` est
   définie (`''` : aucune installation) :

   | Lockfile | Commande |
   |---|---|
   | `package-lock.json` | `npm ci --no-audit --no-fund` |
   | `yarn.lock` | `yarn install --frozen-lockfile` |
   | `pnpm-lock.yaml` | `pnpm install --frozen-lockfile` |
   | aucun | `npm install --no-audit --no-fund`, avec un avertissement |

   Plusieurs lockfiles : le premier de cette liste, avec un avertissement.
3. **Build** : premier script présent dans `package.json` parmi `build:production`,
   `production` et `build`, lancé par le gestionnaire du lockfile (`npm run`, `yarn run`,
   `pnpm run`). `assets_build_script` impose un autre script. `''` signifie que le build est
   déjà fait : il est seulement vérifié.
4. **Contrôle du dossier du build**, après le build et avant toute écriture sur le serveur.
   Le dossier est `assets_build_dir` si la clé est définie, sans recherche. Sinon, c'est
   `public/build` s'il existe (Sage 11, Vite). Sinon, c'est le seul de `build`, `dist` et
   `static/app/dist` qui contient un manifeste. Aucun ou plusieurs : la tâche s'arrête et
   demande de régler `assets_build_dir`. Dans tous les cas, le dossier doit exister, ne pas
   être vide et contenir l'un des manifestes de `assets_build_manifests` (`manifest.json`,
   `.vite/manifest.json`, `mix-manifest.json`). Les fichiers de configuration JavaScript
   (`vite.config.*`, `webpack.mix.js`) ne sont pas lus : leurs chemins sont souvent calculés.
5. **Archive** `tar.gz` dans `{{transfer_local_tmp_dir}}`, relue par `tar -tzf` avant l'envoi.
6. **Envoi** par rsync dans le dossier du build de la release, créé par `mkdir -p`, avec le
   compteur de progression des transferts du recipe. Extraction, puis suppression de
   l'archive distante, même si l'extraction échoue.
7. **Droits** 755 sur les dossiers et 644 sur les fichiers (`assets_build_chmod`, `true` par
   défaut). Ces droits ne coûtent presque rien. Ils évitent un build illisible par le serveur
   web quand le poste qui builde a un `umask` restrictif.
8. L'archive locale est supprimée dans tous les cas (`finally`).

Une installation ou un build en échec arrête le déploiement avant la bascule, sans rien
écrire sur le serveur. `assets_build_timeout` (900 s par défaut) borne chaque étape.

**Progression.** Avec un terminal, une ligne se met à jour chaque seconde, comme le compteur
des transferts rsync : nom de l'étape, temps écoulé, puis dernière ligne affichée par l'outil.
Elle est effacée à la fin de l'étape, qui laisse une ligne de bilan (`✓ build en 0:42`).
Chaque mise à jour ramène le curseur en début de ligne : une ligne relayée par Deployer
pendant l'étape la remplace au lieu de s'y accoler.
Pendant l'installation, la ligne compte aussi les dossiers de `node_modules`. La sortie
complète de l'outil va dans un fichier temporaire. Si la commande échoue, ce fichier est
affiché en entier, puis supprimé. Sans terminal (CI, `ssh` sans `-t`) ou avec
`transfer_progress_tty` à `''`, une ligne s'affiche toutes les 15 secondes. Ce qu'on voit
dépend de l'outil, dont la sortie n'est pas un terminal :

- `npm ci` n'affiche rien avant la fin (`added 812 packages in 41s`) : la ligne donne le
  temps écoulé et le nombre de paquets déjà dans `node_modules` ;
- Vite n'a pas de pourcentage. Hors terminal, il n'affiche pas non plus son compteur
  `transforming (N)`. La ligne donne l'étape en cours : `transforming...`,
  `✓ 523 modules transformed.`, `rendering chunks...`, `computing gzip size...` ;
- webpack et Laravel Mix affichent un pourcentage seulement si le script de build le demande
  (`--progress`, `ProgressPlugin`). La ligne reprend alors ce pourcentage
  (`45% building 120/300 modules`). Le recipe n'ajoute aucune option au script.

#### Ce que fait deploy:language

Elle tourne dans `{{release_or_current_path}}` : la nouvelle release pendant un déploiement,
la release en ligne à la main (`dep deploy:language <hôte>`).

- WordPress non installé (premier déploiement sur une base vide) : avertissement, rien d'autre.
- Locales : `language_update_locales` si elle n'est pas vide, sinon la langue active du site
  (`wp language core list --status=active`). `en_US` n'a rien à installer. Un site
  multilingue (Polylang, WPML) déclare ses langues dans `language_update_locales`.
- Commandes : `language core install <locale>`, `language core update`,
  `language plugin install --all <locale>`, `language plugin update --all`, toutes avec
  `--skip-plugins --skip-themes`. Si Gravity Forms est actif, `GFForms::install_translations()`
  récupère ses traductions sur TranslationsPress. Cet appel charge les extensions.
- Chaque commande en échec n'est qu'un avertissement : le déploiement continue, et la release
  garde les traductions déjà présentes.

### Sauvegarde de la base à chaque déploiement

Juste avant `deploy:symlink`, le recipe dumpe la base de l'hôte, la compresse et la range
dans `{{transfer_backup_dir}}` (`{{deploy_path}}/.dep/backups` par défaut) :

```
production-avant-release-48-20261013-101500.sql.gz   ← dump d'un dep deploy
production-release-47-20261013-093000.sql.gz         ← dump d'un dep db:backup manuel
```

- **`avant-release-48`** : la base telle qu'elle était juste avant la mise en ligne de la
  release 48, donc celle que sert la release 47. C'est le dump à restaurer après un
  `dep rollback` vers la 47.
- **`release-47`** : un `dep db:backup` lancé à la main, hors déploiement, porte le numéro
  de la release en ligne.

À ce moment-là, la base est encore celle de la release en ligne : ni les routines de mise
à jour des plugins (qui tournent au premier chargement de la nouvelle release) ni
`wp:update-db` ne sont passées. **Si l'export échoue, le déploiement s'arrête avant la
bascule**, sans conséquence pour le site en ligne. Au tout premier déploiement, sans
WordPress en ligne à dumper, un avertissement est affiché et le déploiement continue.

Après chaque dump, seuls les `{{transfer_backup_keep}}` plus récents (10 par défaut) sont
gardés. La rotation ne concerne que ces dumps nommés d'après une release : les sauvegardes
faites avant un `db:push` ou un `wp:update-db` ne sont jamais supprimées.

```php
// deploy.php, après le require_once
set('transfer_backup_keep', 20);          // 0 : ne jamais supprimer
set('transfer_backup_on_deploy', false);  // ne plus dumper à chaque déploiement
```

Les deux clés se règlent aussi par hôte dans l'inventaire. `dep db:backup <hôte>` reste
utilisable à la main même avec `transfer_backup_on_deploy` à `false`.

Pour restaurer un dump :

```bash
ssh <hôte>
cd <deploy_path>/current
# wp, ou php <deploy_path>/.dep/wp-cli.phar si WP-CLI a été installé par le recipe
gunzip -c ../.dep/backups/production-avant-release-48-20261013-101500.sql.gz | wp db import -
```

### Mise à jour du schéma après déploiement

`wp:update-db` compare la version de schéma enregistrée en base à celle qu'exige le cœur de
WordPress qui vient d'être déployé, et propose la mise à jour quand elles diffèrent — en
pratique au premier déploiement suivant un bump du core.

Elle est accrochée à `deploy:success` par le recipe : rien à ajouter dans `deploy.php`. Un
déploiement où le schéma est déjà à jour affiche une ligne et coûte trois commandes
distantes (deux pour résoudre `bin/wp`, une pour la lecture). Sinon, deux questions :

```
 warning Le schéma de base de « production » doit passer de la version 57155 à 58975.
 Mettre à jour le schéma de base de « production » ? [y/N] y
 Sauvegarder la base avant la mise à jour ? [Y/n]
 info 🛟 Sauvegarde de la base de production avant écrasement...
 info ✅ Success: WordPress database upgraded successfully from db version 57155 to 58975.
```

La sauvegarde va dans `{{transfer_backup_dir}}` et n'est jamais supprimée automatiquement,
comme celles des tâches `push`. Si elle est demandée mais impossible — WordPress inutilisable
sur l'hôte — le schéma est laissé inchangé plutôt que mis à jour sans filet.

**Aucune écriture ne peut avoir lieu sans réponse explicite.** En `-n` la question n'est pas
posée du tout. Et si elle est posée sans que personne ne puisse y répondre — `dep deploy`
lancé par un cron ou un runner CI, sans TTY mais sans `-n` — Symfony retombe sur la réponse
par défaut, qui est « non » précisément pour cette raison. Ne rien faire est sûr : WordPress
déclenche lui-même cette mise à jour à la première visite de wp-admin. La tâche est un
confort, pas une condition de correction, et reste lançable seule :

```bash
dep wp:update-db production
```

Pour la même raison, un échec de la mise à jour **n'échoue pas le déploiement** : la release
est publiée et le site en ligne. Un avertissement rappelle la commande à relancer.

Pour la désarmer sur un projet qui gère ses propres migrations : `set('transfer_update_db',
false)`, **après** le `require_once` comme toute surcharge. La clé se surcharge aussi par
hôte depuis l'inventaire (`transfer_update_db: false`).

Deux limites à connaître :

- **Elle fait résoudre `bin/wp` à chaque déploiement.** Un projet qui n'utilisait le recipe
  que pour `db:pull` verra donc son `dep deploy` chercher WP-CLI sur le serveur — et, avec le
  défaut du recipe, **télécharger `wp-cli.phar`** dans `{{deploy_path}}/.dep/` s'il n'y en a
  ni de global ni de déjà téléchargé. C'est la seule écriture distante que la tâche provoque
  hors mise à jour de schéma ; définir `bin/wp` sur un binaire existant l'évite, comme
  `set('transfer_update_db', false)`.
- **Un déploiement multi-hôtes pose la question par hôte**, et lancerait autant de
  `core update-db` concurrents si les nœuds partagent une base. La tâche n'est
  volontairement pas `once()` — des hôtes de stages distincts ont bien des bases distinctes,
  et Deployer ne sait pas exprimer « une fois par base ». Sur un cluster de nœuds web
  partageant une base, désarmez la clé et lancez `dep wp:update-db <un seul hôte>`.

### Contrôle des rôles adeliom-roles

Le mu-plugin `adeliom-roles` (généré par le skill Adeliom `wordpress-remplacer-ure`, il
remplace User Role Editor) déclare les rôles dans le code et les synchronise au chargement de
WordPress. En production, sa **première application** est conditionnée à une empreinte :
si les rôles de la base ont changé depuis l'audit (clé `expected` de la déclaration), rien
n'est appliqué et la synchro reste en attente. Deux tâches rendent ce contrôle visible au
moment de déployer, au lieu de le laisser découvrir plus tard dans wp-admin.

Le mu-plugin se compose d'un chargeur, `mu-plugins/adeliom-roles.php`, et d'un dossier
`mu-plugins/adeliom-roles/` dont `roles.php` est la déclaration : un **pur fichier de
données** (`return array(...)`, clés `version`, `roles`, `expected`, `extra_roles_ui`,
`default_extra_roles`, `debug_page`). C'est ce fichier que lit le recipe.

**Sans le fichier `adeliom-roles/roles.php` dans le projet, les deux tâches ne font rien** :
aucun appel au serveur, aucune question, aucun affichage (une ligne en `-v`). Seuls les deux
en-têtes `task roles:check` et `task roles:status` de Deployer apparaissent dans la sortie
du déploiement. Le fichier est cherché
dans `web/app/mu-plugins/` (Bedrock) puis `wp-content/mu-plugins/` (WordPress classique),
ou à l'emplacement donné par `roles_check_file`. Un projet resté sur l'ancien mu-plugin d'un
seul fichier (`adeliom-roles.php` sans dossier, moteur 1.x) n'est pas contrôlé :
`roles:check` affiche un avertissement, purement local, qui invite à le migrer vers la
structure en classes.

`roles:check`, avant `deploy` (après `build:check`, avant tout verrou) :

- elle ne contrôle que la **production**, au sens du mu-plugin (`wp_get_environment_type()`,
  que Bedrock déduit de `WP_ENV`) : elle lit `{{deploy_path}}/shared/.env` sur l'hôte, en
  lecture seule, et normalise comme Bedrock puis WordPress : un `WP_ENVIRONMENT_TYPE` non
  vide l'emporte (Bedrock n'infère alors rien de `WP_ENV`), et vaut `production` s'il ne
  fait pas partie de `production`, `staging`, `development`, `local` ; sinon `WP_ENV` s'il
  prend l'une de ces quatre valeurs ; sinon `production`, valeur vide ou non standard
  comprise (Bedrock fait d'un `WP_ENV` vide la production, et `wp_get_environment_type()`
  ramène toute valeur inconnue à `production`). Seul le type `production` est contrôlé. L'alias ne compte pas :
  une `preprod` en `WP_ENV=staging` n'est pas contrôlée, une production nommée `live`
  l'est, et un `WP_ENV=preprod` l'est aussi (WordPress y tourne en production), avec une
  ligne d'information. Si aucune des deux variables n'existe dans le fichier (site non
  Bedrock, fichier absent), repli sur les **hôtes protégés** (`transfer_protected`), avec
  une ligne d'information « contrôlé si cet hôte est la production ». Une variable
  d'environnement du serveur qui surchargerait le `.env` n'est pas vue ;
- elle lit l'état de la synchro sur l'hôte : si l'option `adeliom_roles_state` porte déjà une
  `applied_version`, les rôles ont été synchronisés et l'empreinte n'est plus contrôlée,
  comme dans le mu-plugin. Une ligne d'information, rien d'autre ;
- sinon elle compare les rôles de l'hôte (option `<préfixe>user_roles`) à l'empreinte
  `expected` de `adeliom-roles/roles.php`, lue en local comme un pur fichier de données.
  **Le fichier n'est jamais inclus ni exécuté** : un analyseur de littéraux posé sur
  `token_get_all()` reconstruit la valeur à partir du texte lu. Seule cette forme passe :
  `<?php`, `return`, une valeur, `;`, fin du fichier (espaces et commentaires permis). Une
  valeur est `array(…)` ou `[…]` (éléments `valeur` ou `clé => valeur`, clé chaîne ou
  entier), une chaîne entre apostrophes ou guillemets sans interpolation, un entier
  décimal, `true`, `false` ou `null`. Tout autre jeton (appel de fonction, même
  `'f'(…)`, constante, `new`, heredoc, interpolation, backticks, opérateur…) fait refuser
  le fichier : avertissement, pas de contrôle, le déploiement continue. La déclaration lue
  est ensuite validée avec les règles du moteur (six clés, `version` entier positif,
  `roles`, `expected` avec `roles` et `caps`, `extra_roles_ui` et `debug_page` booléens,
  `default_extra_roles` liste de slugs) : une déclaration invalide, que le mu-plugin
  n'appliquera pas, donne l'avertissement « déclaration invalide, la synchro ne
  s'appliquera pas » avec ses erreurs, jamais « conformes ». La
  déclaration est lue telle qu'au
  commit `HEAD` (`git show HEAD:<fichier>` vers un fichier temporaire), celui que
  `build:check` compare à la cible déployée : une modification non commitée n'y change
  rien. Hors dépôt git ou fichier jamais commité, la copie de travail est lue, avec un
  avertissement. La comparaison est celle du
  mu-plugin : liste triée de tous les rôles, et pour chaque rôle surveillé ses seules caps
  surveillées (une cap absente vaut `null`, `true` et `false` sont comparés strictement) ;
- conforme : une ligne d'information. Écart : la liste des différences, puis
  `Continuer le déploiement ? [y/N]`. Un « non » (ou Entrée) arrête le déploiement avant
  tout verrou. **En `-n`, un avertissement est affiché et le déploiement continue.** Sans
  TTY et sans `-n` (cron, CI), la question reçoit sa réponse par défaut, « non » : le
  déploiement s'arrête ;
- une lecture en échec n'est qu'un avertissement : le mu-plugin refait lui-même ce
  contrôle en production et met la synchro en attente en cas d'écart.

```
 task roles:check
 warning Les rôles de « production » ont changé depuis l'audit : adeliom-roles ne s'appliquera pas et restera en attente.
    - Rôle technicien, cap read : attendu true, hôte absente
    Refaire l'audit et mettre à jour « expected » dans la déclaration, ou vérifier la production avant de déployer.
 Continuer le déploiement ? [y/N]
```

**Les lectures se font en SQL** (`wp config get table_prefix`, puis `wp db query`), sans
charger WordPress. Un `wp option get` chargerait les mu-plugins malgré `--skip-plugins`, et le
mu-plugin appliquerait alors la synchro qu'on cherche justement à contrôler.

`roles:status`, après `deploy:success` (après `wp:update-db`), affiche
`wp adeliom-roles status` si le chargeur du mu-plugin (`mu-plugins/adeliom-roles.php`, à
côté du dossier de la déclaration) est présent dans la release en ligne. Cette
commande tourne **sans** `--skip-plugins` : elle est déclarée par le mu-plugin, qui doit se
charger, et ce chargement applique la synchro si elle est due, comme le ferait la première
visite du site. Un échec n'est qu'un avertissement et n'échoue jamais le déploiement.

Les deux tâches restent lançables à la main :

```bash
dep roles:check production
dep roles:status production
```

### Authentification HTTP des préproductions

Une préproduction protégée par un mu-plugin ou un provider Acorn ne l'est que pour les
requêtes servies par PHP. Les médias, les assets et tout fichier statique restent
accessibles à qui connaît leur URL. Le recipe installe donc une authentification HTTP au
niveau d'Apache, avec des identifiants propres à chaque préproduction. Un bloc balisé va en
tête du `.htaccess`, et les identifiants dans un `.htpasswd` hors de la racine publique.

Pour l'installer :

1. Poser `http_auth: true` sur l'hôte dans `.inventory.yaml`. La clé est désactivée par
   défaut, et se règle hôte par hôte :

   ```yaml
   hosts:
     staging:
       http_auth: true
     recette:
       http_auth: true
       http_auth_user: client
       http_auth_except_paths: ['/.well-known/acme-challenge/', '/wp-json/gf/v2/webhooks/']
   ```

2. Lancer `dep http-auth:setup staging`, puis répondre aux questions.
3. Ranger l'URL, l'identifiant et le mot de passe dans l'entrée Bitwarden de la
   préproduction. Un mot de passe généré n'est affiché qu'une fois.

Le mot de passe n'apparaît jamais dans l'inventaire ni dans le dépôt.

`http-auth:setup` procède dans cet ordre :

- Sans `http_auth: true`, elle indique la clé à poser et s'arrête sans erreur, sans appel
  au serveur.
- Elle refuse un hôte que WordPress considère en production (voir le garde-fou plus bas).
- Elle lit `WP_HOME` dans `shared/.env`. Sans cette variable, elle s'arrête sans rien
  écrire.
- Elle interroge le site sans identifiants, depuis le poste local. Une réponse 401 signale
  une protection déjà en place : avertissement, puis `Installer quand même ? [y/N]`. En
  `-n`, cette question n'est pas posée. Si le `.htaccess` en ligne contient déjà le bloc
  Horizon, la tâche affiche une ligne d'information, sans avertissement ni question. Ce
  bloc sera remplacé, avec les IP à jour. Si le provider HttpLogin de horizon-tools est
  actif, l'avertissement le nomme (voir « Site déjà protégé en PHP »). Derrière le bloc
  Horizon, ce provider actif donne une seconde ligne d'information, toujours sans question.
  La vérification finale ne peut alors pas conclure.
- En `-n`, elle décrit ce qu'elle ferait et s'arrête. Le `.htaccess` décrit est le fichier
  réellement modifié : celui de `shared/` si la release n'en contient qu'un lien.
- Elle demande confirmation, avec « non » pour réponse par défaut.
- Une sonde vérifie qu'Apache applique un `.htaccess` d'authentification. Si elle reçoit
  une redirection, le message invite à vérifier `WP_HOME` dans `shared/.env` (http au lieu
  de https, www manquant).
- Elle demande le mot de passe, sauf si le `.htpasswd` existe déjà.
- Elle refuse un `.htpasswd` existant sans identifiant lisible, et renvoie vers
  `http-auth:update` pour le remplacer. Rien n'est alors écrit.
- Elle écrit le `.htpasswd`, puis le bloc en tête du `.htaccess` de la release en ligne.
  Si ce fichier est un lien vers `shared/`, c'est le fichier de `shared/` qui est modifié.
- Elle vérifie le résultat depuis le poste local : 401 sans identifiants, 200 ou 30x avec.
  En cas d'échec, les fichiers retrouvent leur état d'origine et la tâche échoue. Une
  exception est décrite plus bas (« Vérification depuis une IP autorisée »).
- Elle affiche l'URL, l'identifiant, les IP détectées pour le serveur et, s'il a été
  généré, le mot de passe.

**Mot de passe.** Il est saisi deux fois, en saisie masquée. Après trois saisies qui
diffèrent, la tâche s'arrête. Une saisie vide fait générer un mot de passe de 24
caractères. Il ne contient ni caractère ambigu (`0`, `O`, `1`, `l`…) ni caractère spécial,
pour une saisie facile sur mobile. Symfony supprime les espaces en début et en fin de saisie
masquée, qui ne font donc pas partie du mot de passe. Le hash bcrypt est calculé sur le
poste local, et seul ce hash part vers le serveur. Le mot de passe en clair n'apparaît dans
aucune commande, même en `-vvv`.

**Coût du hash.** Apache vérifie le hash du `.htpasswd` à chaque requête protégée,
fichiers statiques compris. Au coût 12, défaut de PHP 8.4, cette vérification prend
environ 170 ms de calcul par requête. Une page qui charge une centaine d'assets, comme le
back-office WordPress, garde alors des dizaines de connexions ouvertes en même temps. Un
hébergeur qui limite les connexions simultanées par IP (30 chez Infomaniak) répond alors
503. Le recipe hache donc au coût 5, soit environ 1,5 ms par vérification. Ce coût reste
sûr pour un mot de passe aléatoire de 24 caractères, mais pas pour un mot de passe court
saisi à la main. `http_auth_bcrypt_cost` règle ce coût. Un `.htpasswd` écrit avant ce
réglage garde son coût d'origine : `dep http-auth:update <hôte>` le réécrit.

**`.htpasswd` déjà présent.** `setup` le conserve sans poser de question et indique
l'identifiant qu'il contient. Un identifiant différent de `http_auth_user` donne un
avertissement. Faute de connaître le mot de passe, la vérification avec identifiants est
sautée. Pour changer les identifiants, utiliser `http-auth:update`.

**Site déjà protégé en PHP.** Si le site répond déjà 401 (mu-plugin, provider Acorn), la
tâche demande confirmation avant d'installer. L'ancienne protection répond ensuite 401
même avec les bons identifiants, et la vérification finale ne peut pas conclure. La tâche
conserve alors le bloc, puisque la sonde a prouvé qu'Apache l'applique, et affiche un
avertissement. Il reste à tester le site dans un navigateur avec les nouveaux identifiants.
Il faut ensuite retirer l'ancienne protection du projet, par un commit dans son dépôt.
Tant que les deux coexistent, le navigateur demande deux fois des identifiants.

**Provider HttpLogin de horizon-tools.** Le paquet `agence-adeliom/horizon-tools`
enregistre toujours le provider Acorn `HttpLoginServiceProvider`. Celui-ci répond 401
depuis PHP si la constante `ENABLED_HTTP_LOGIN` est vraie. Quand le site répond déjà 401,
`setup` cherche ce provider dans la release en ligne, sans exécuter le code du projet. La
tâche lit la valeur de `ENABLED_HTTP_LOGIN` dans `config/environments/<WP_ENV>.php`, puis
dans `config/application.php`. Le fichier d'environnement l'emporte, comme dans Bedrock.
Sans `WP_ENV`, c'est `production.php`, que Bedrock charge alors. Une valeur `env('NOM')`
est lue dans `shared/.env` et convertie comme le fait `env()` dans Bedrock. Seuls `false`,
`0`, une valeur vide et `null` désactivent le provider. `no`, `off`, `(false)` ou `empty`
le laissent donc actif. Une variable absente prend le défaut littéral placé après `??`,
par exemple `false` dans `env('NOM') ?? false`. Sans défaut, la valeur est inconnue, car
une variable d'environnement du serveur peut aussi la fournir. Si le provider est actif,
l'avertissement le nomme et cite le fichier à modifier. Après l'installation, il faut y
passer `ENABLED_HTTP_LOGIN` à `false`, commiter, puis déployer. Si la valeur n'a pas pu
être lue, l'avertissement générique le signale. À chaque déploiement, `deploy:http-auth`
lit la release déployée. La tâche avertit d'une double authentification tant que le
provider y reste actif, sans jamais faire échouer le déploiement.

**Vérification depuis une IP autorisée.** Le bloc sert sans identifiants les IP détectées
pour le serveur et celles de `http_auth_allow_ips`. Le poste qui lance `dep` peut avoir
l'une de ces IP, par exemple celle du bureau. Le site lui répond alors 200 ou 30x sans
identifiants, ce qui ne prouve rien. Dans ce cas, la tâche conserve le bloc et affiche un
avertissement qui cite ces IP. Il reste à tester le site dans un navigateur depuis un autre
réseau, par exemple le partage de connexion d'un téléphone. Sans autre IP que
`127.0.0.1` et `::1`, la vérification reste stricte.

**Sonde Apache.** L'en-tête `Server` ne dit pas de façon fiable si le serveur honore un
`.htaccess` d'authentification, et les mutualisés la masquent souvent. La tâche le vérifie
donc par l'effet. Elle crée dans la racine publique un dossier `horizon-http-auth-<aléa>/`
qui exige une authentification, puis l'interroge depuis le poste local :

- 401 : Apache applique les directives, l'installation continue ;
- 200 : le `.htaccess` est ignoré (Nginx, ou `AllowOverride` sans `AuthConfig`), refus ;
- 500 : les directives sont refusées (Apache 2.2, module manquant), refus ;
- aucune réponse ou autre code : refus.

Après un 401, la sonde lève l'exigence d'authentification et interroge son `index.php`
depuis le serveur, une fois en IPv4 (`curl -4`) et une fois en IPv6 (`curl -6`). Un
serveur doté des deux familles s'adresse en effet à lui-même par l'une ou par l'autre,
selon le programme. Les adresses affichées sont celles qu'Apache voit pour les requêtes du
site vers lui-même (WP-Cron, santé du site). Le bloc les autorise toutes sans identifiants.
Une famille absente est ignorée. Le dossier de la sonde est supprimé dans tous les cas, et
un refus n'écrit rien d'autre.

Le bloc écrit en tête du `.htaccess` ressemble à ceci :

```apache
# BEGIN Horizon HTTP auth
# Géré par horizon-deployer-recipe (http-auth:setup). Ne pas modifier à la main.
AuthType Basic
AuthName "Accès restreint"
AuthUserFile "/srv/staging/shared/.htpasswd"
<RequireAny>
    Require ip 127.0.0.1 ::1 203.0.113.10 2001:db8::10
    Require expr %{REQUEST_URI} =~ m#^/\.well-known/acme-challenge/#
    Require valid-user
</RequireAny>
# END Horizon HTTP auth
```

Le reste du fichier est conservé octet pour octet, fins de ligne CRLF comprises. Un
`.htaccess` absent est créé avec le seul bloc. Un bloc retouché à la main peut devenir mal
formé (marqueur seul, ordre inversé, bloc en double). Il n'est alors jamais réécrit : la
tâche s'arrête et demande de le corriger.

**Exceptions.** `http_auth_except_paths` liste les préfixes d'URL servis sans
authentification. Le défaut, `/.well-known/acme-challenge/`, laisse passer le
renouvellement des certificats Let's Encrypt. On y ajoute par exemple l'URL d'un webhook
appelé par un service tiers. Chaque préfixe devient une ligne `Require expr`, échappée pour
l'expression régulière. `http_auth_allow_ips` ajoute des IP servies sans authentification.
Une valeur qui casserait le `.htaccess` est refusée avant toute écriture. Sont refusés un
saut de ligne, `#` dans un préfixe, `\` dans le realm et `"` dans le chemin du
`.htpasswd`. Apache répondrait sinon par une erreur 500 sur tout le site.

Chaque élément de `http_auth_allow_ips` est une seule adresse : IPv4, IPv6 ou adresse
partielle (`10.1`), avec un masque éventuel (`/24`). Une liste séparée par des virgules, un
nom d'hôte ou une chaîne vide sont refusés. `http-auth:setup` refuse avant toute question.
Au déploiement, `deploy:http-auth` fait échouer le déploiement avant la bascule.

**IP du serveur.** Le récapitulatif affiche les IP détectées pour le serveur. Les
déploiements reprennent les IP du bloc en ligne, seul endroit où les IP détectées par la
sonde sont conservées. Une IP retirée de `http_auth_allow_ips` garde donc son accès jusqu'au
prochain `dep http-auth:setup`.

**Reverse proxy et Apache en conteneur.** Derrière un reverse proxy (Traefik, Nginx,
frontal d'hébergeur), Apache voit tous les visiteurs avec l'adresse du proxy. Une ligne
`Require ip` qui la contiendrait ouvrirait le site à tout le monde. `http-auth:setup` le
détecte : la sonde est aussi interrogée depuis le poste local, et si le serveur voit ce
poste avec la même adresse que ses propres requêtes, la tâche refuse sans rien écrire. Il
faut alors déclarer le proxy dans l'inventaire :

```yaml
hosts:
  staging:
    http_auth: true
    # Adresse (ou réseau) du proxy telle qu'Apache la voit dans REMOTE_ADDR.
    http_auth_proxy_ips: ['172.18.0.1']
    # Apache dans un conteneur qui monte deploy_path sous /app : chemin du .htpasswd vu
    # par Apache, écrit dans AuthUserFile. Le fichier reste écrit dans http_auth_htpasswd.
    http_auth_htpasswd_web: /app/shared/.htpasswd
    # WP-Cron appelle le site depuis le conteneur, avec une adresse qui peut changer.
    http_auth_except_paths: ['/.well-known/acme-challenge/', '/wp/wp-cron.php']
```

Avec `http_auth_proxy_ips`, les IP autorisées (serveur, `http_auth_allow_ips`) ne sont plus
comparées à `REMOTE_ADDR`, mais au **dernier** élément de `X-Forwarded-For`, celui qu'ajoute
le proxy. Le bloc exige aussi que la requête vienne du proxy :

```apache
Require ip 127.0.0.1 ::1
Require expr "(-R '172.18.0.1') && %{HTTP:X-Forwarded-For} =~ m#(^|,)[ ]*203\.0\.113\.10$#"
```

Un `X-Forwarded-For` forgé par le client reste en tête de la liste et ne passe pas. Une
requête qui ne vient pas du proxy, ou sans cet en-tête, retombe sur les identifiants. La
sonde lit alors les IP du serveur dans `X-Forwarded-For`, et la tâche refuse encore si :

- l'adresse que le serveur voit pour le poste local ne correspond à aucun élément de
  `http_auth_proxy_ips` ;
- le proxy ne transmet pas `X-Forwarded-For` ;
- le poste local et le serveur ont le même `X-Forwarded-For` (même réseau de sortie).

Derrière un proxy, `http_auth_allow_ips` n'admet que des adresses complètes : une
expression régulière ne couvre pas proprement un masque. Un masque nul (`/0`) est refusé
dans `http_auth_proxy_ips`, car Apache le rejette (erreur 500).

Les écritures (`.htpasswd`, bloc, sonde) passent par le compte SSH de l'hôte. Si le site
appartient à l'utilisateur d'Apache après le déploiement, il faut rendre les fichiers à ce
compte autour de `http-auth:setup`, `http-auth:update`, `http-auth:remove` et
`deploy:http-auth`, par des `before()` et `after()` dans le `deploy.php` du projet.

**Garde-fou production.** `http-auth:setup` et `http-auth:update` refusent un hôte que
WordPress considère en production. Le type d'environnement se lit dans `shared/.env`,
comme pour `roles:check`. Un `WP_ENV=preprod` donne donc le type `production` et bloque
aussi : le message invite à déclarer `WP_ENV=staging`. Si ni `WP_ENVIRONMENT_TYPE` ni
`WP_ENV` ne figure dans le fichier, la tâche refuse un hôte protégé (`transfer_protected`).
Ailleurs, elle continue avec une ligne d'information.

**À chaque déploiement.** Un `.htaccess` versionné est remplacé à chaque déploiement par la
version du dépôt, sans le bloc. La tâche cachée `deploy:http-auth` réinjecte donc le bloc
dans la nouvelle release, juste avant `deploy:symlink`. Elle ne pose aucune question, ne
touche pas au `.htpasswd` et ne relance pas la sonde.

- Sans `http_auth: true`, elle ne fait rien, sans appel au serveur.
- En production, elle n'écrit rien et affiche un avertissement. Le déploiement continue.
- Sans `.htpasswd` (installation jamais faite), elle avertit que la release ne sera pas
  protégée, et n'écrit rien.
- Un bloc identique déjà présent n'est pas réécrit.
- Si le provider HttpLogin de horizon-tools est actif dans la release déployée, elle
  avertit d'une double authentification et cite le fichier où passer `ENABLED_HTTP_LOGIN`
  à `false`. Le déploiement qui fait ce changement n'affiche donc plus l'avertissement.
  Cette détection ne fait jamais échouer le déploiement.
- **Un échec de la réinjection fait échouer le déploiement**, avant la bascule. Mettre en
  ligne une préproduction sans protection serait une régression silencieuse.

Si le `.htaccess` de la release est un lien vers `shared/`, la réinjection écrit dans le
fichier en ligne, avant la bascule. Un changement de realm, d'exceptions, de chemin du
`.htpasswd` ou d'IP s'applique alors au site en ligne dès cette étape. Un bloc identique
n'entraîne aucune écriture.

**Changer les identifiants.** `dep http-auth:update staging` remplace l'identifiant et le
mot de passe. Le bloc désigne le `.htpasswd` par son chemin, qui ne change pas : seul le
`.htpasswd` est réécrit, sans sonde.

- Elle refuse sans installation existante (`.htpasswd` ou bloc absent) et renvoie vers
  `http-auth:setup`.
- Elle refuse si l'`AuthUserFile` du bloc diffère de `http_auth_htpasswd_web` (réglage
  modifié depuis l'installation ; il vaut `http_auth_htpasswd` par défaut). Relancer
  `http-auth:setup` aligne le bloc.
- Elle refuse si un `.htpasswd.bak` est présent. Cette copie, laissée par une exécution
  interrompue, est la seule trace des identifiants précédents. Il faut la remettre en place
  ou la supprimer à la main, puis relancer la tâche.
- Elle applique le garde-fou production, comme `setup`.
- En `-n`, elle affiche l'identifiant actuel et s'arrête.
- Elle demande l'identifiant, avec `http_auth_user` pour réponse proposée. Une autre
  réponse rappelle de mettre à jour `.inventory.yaml`. Un identifiant vide ou contenant `:`
  est redemandé, trois fois au plus.
- Elle demande le mot de passe comme `setup`, puis confirmation, avec « non » par défaut.
- Elle copie l'ancien fichier en `.htpasswd.bak`, écrit le nouveau, puis vérifie le site
  avec les nouveaux identifiants (200 ou 30x attendu). En cas d'échec, l'ancien fichier est
  remis en place et la tâche échoue. En cas de succès, la copie est supprimée.
- Le récapitulatif affiche le mot de passe s'il a été généré, avec la consigne de mettre à
  jour l'entrée Bitwarden. Un mot de passe saisi n'est jamais affiché.

**Retirer la protection.** `dep http-auth:remove staging` retire le bloc du `.htaccess` de
la release en ligne. Le fichier reste en place, même vide. Le `.htpasswd` est conservé
pour une réactivation. La tâche demande confirmation et n'écrit rien en `-n`. Elle n'a pas
de garde-fou production, pour qu'une protection posée par erreur reste facile à retirer.
Si `http_auth` vaut encore `true`, le prochain déploiement remettra la protection. Il faut
donc passer la clé à `false` dans l'inventaire.

Limites connues :

- **Nginx** : non pris en charge. La sonde le détecte et la tâche refuse.
- **Mots de passe d'application WordPress** : ils passent eux aussi par l'en-tête
  `Authorization: Basic`, en conflit avec l'authentification HTTP. Une intégration qui en
  dépend doit passer par `http_auth_except_paths` ou `http_auth_allow_ips`.
- **Proxy en frontal** : à déclarer dans `http_auth_proxy_ips` (voir « Reverse proxy et
  Apache en conteneur »). Le refus de `setup` suppose que le poste local et le serveur
  sortent par des adresses différentes.
- **IPv4 et IPv6** : la sonde mesure les deux familles depuis le serveur. Une famille que le
  serveur ne joint pas sur sa propre URL (DNS sans enregistrement, pare-feu) n'est pas
  détectée. Ses IP se déclarent alors dans `http_auth_allow_ips`.
- **Protection existante en PHP** : la tâche ne la retire pas. Ce retrait se fait par un
  commit dans le dépôt du projet. Seul le provider HttpLogin de horizon-tools est reconnu.
  Sa valeur n'est lue que sous les formes `true`, `false` et `env('NOM')`, avec un défaut
  littéral éventuel. Toute autre forme donne l'avertissement générique.
- **Variable d'environnement du serveur** : une variable qui surchargerait `shared/.env`
  n'est pas vue par le garde-fou production.
- **`dep rollback`** : revenir à une release antérieure à `http-auth:setup` remet en ligne
  la préproduction sans protection. Le bloc n'existe en effet que dans les releases
  installées ou déployées depuis. Un `.htaccess` partagé n'est pas concerné. Après un tel
  rollback, relancer `dep http-auth:setup <hôte>`.

## Sûreté

- **Un `pull` ne modifie jamais l'environnement distant**, hormis ses propres fichiers
  temporaires. Toutes les commandes WP-CLI tournent avec `--skip-plugins --skip-themes`,
  ce qui évite qu'une routine de mise à jour de plugin ne se déclenche au passage.
  À savoir : **les mu-plugins échappent à `--skip-plugins`**, WordPress les chargeant
  inconditionnellement. Leur code s'exécute donc malgré tout.
- **Un `push` demande toujours confirmation** de la destination. Si l'hôte est protégé
  (`transfer_protected`, vrai par défaut dès que l'alias ou le stage contient `prod`), il
  faut saisir son alias en clair : un simple `[y/N]` est trop facile à valider par réflexe.
- **La base de destination est dumpée avant tout import**, dans `{{transfer_backup_dir}}`.
  Ce dump est conservé : il survit au nettoyage.
- **Rien n'est vidé tant que l'import n'est pas jouable.** Avant de supprimer les tables, le recipe
  vérifie que la commande `wp db` existe et que les collations du dump sont acceptées par
  la destination. Il importe ensuite une requête inoffensive (`SELECT 1;`) avec la commande
  exacte de l'import réel. Sans ces contrôles, l'échec survient sur une base déjà vide (voir
  [Import et client mysql ancien](#import-et-client-mysql-ancien---binary-mode)).
- **Seules les tables du site sont supprimées avant l'import** (`wp db clean`, préfixe de
  la destination), jamais la base elle-même : les hébergements mutualisés comme OVH
  refusent `DROP DATABASE`, et une base partagée peut contenir d'autres applications.
  Si WordPress n'est pas installé dans la base de destination (base vide, import
  précédent interrompu), `wp db clean` est inutilisable : les tables du préfixe sont
  alors supprimées en SQL, et une base vide est importée directement.
- **Toute écriture volumineuse liée aux uploads est confirmée**, en annonçant le volume :
  la création de l'archive `tar.gz` sur le serveur (`uploads:pull`), et la copie de transit
  sur la machine locale quand `uploads:push` relie deux serveurs distincts. Un refus
  n'écrit rien, la question précédant la création du répertoire de travail. Les tâches de
  base de données ne posent pas cette question : leurs dumps sont d'un autre ordre de
  grandeur.
- **`wp:update-db` n'écrit qu'après une réponse explicite**, et la sauvegarde préalable
  demandée conditionne la mise à jour : si elle échoue, le schéma est laissé inchangé. Un
  échec de la mise à jour n'échoue pas le déploiement, la release étant déjà publiée.
- **Aucune trace en cas d'échec.** Les fichiers temporaires vivent dans un répertoire de
  travail unique par environnement, supprimé en fin de tâche et via `fail()`. Les
  répertoires orphelins d'une exécution interrompue brutalement sont purgés au démarrage
  suivant (au-delà de 24 h).
- **En mode non interactif** (`-n`), aucune écriture n'est effectuée : les tâches `pull`
  conservent le fichier téléchargé, les tâches `push` abandonnent. Seule exception, les
  confirmations d'espace disque ci-dessus : elles passent outre en annonçant le volume,
  puisque bloquer y rendrait `uploads:pull` inutilisable en scripté sans rien protéger de
  durable — l'archive est un fichier de travail, supprimé en fin de tâche.
- **La réponse par défaut d'une question qui écrit est toujours celle qui n'écrit pas.**
  Ce n'est pas une politesse : `-n` n'est pas le seul cas où personne ne peut répondre. Sans
  TTY et sans `-n` — cron, runner CI, `ssh serveur 'dep deploy'` — la question *est* posée,
  Symfony rencontre un EOF sur stdin et retombe silencieusement sur la réponse par défaut.
  Tous les appelants de `transferConfirm()` passent donc « non » en défaut, comme
  `transferConfirmDestination()`, et `wp:update-db` pose deux questions à défauts sûrs
  plutôt qu'un choix unique dont le défaut serait la mise à jour. **Conséquence pratique :
  Entrée ne déclenche jamais une écriture.** Importer un dump dans la base locale, extraire
  une archive d'uploads, écrire un favicon ou réécrire des URLs demandent un « y » explicite.

## Réécriture d'URLs

Après un import, la base contient encore les URLs de la source. La réécriture est proposée
et s'exécute **sur l'environnement qui a reçu la base** (y compris distant), en deux passes :

1. l'URL complète, avec le protocole — `https://prod.tld` → `https://preprod.tld` ;
2. le domaine nu — `prod.tld` → `preprod.tld`.

La seconde passe rattrape ce que la première ne voit pas : `http://`, les URLs
protocol-relative (`//domaine`), celles échappées en JSON dans les blocs Gutenberg
(`https:\/\/domaine`) et les mentions du domaine en clair. L'ordre compte : inverser les
deux passes casserait la première.

> ⚠️ La passe « domaine nu » touche aussi les adresses e-mail du domaine
> (`contact@prod.tld`) et tout chemin de fichier contenant le domaine.

Les tables de logs et de caches de plugins sont exclues par défaut
(`transfer_search_replace_skip_tables`, `*_wf*`) : Wordfence stocke des dizaines de
milliers de chemins de fichiers que la passe « domaine nu » réécrirait inutilement.

Les URLs sont lues par WP-CLI (`config get WP_HOME`, puis `option get home`), et seule la
dernière ligne de la réponse est retenue, à condition d'être une URL `http(s)://`. Avec
`display_errors` actif — le cas sous DDEV — PHP écrit ses avertissements sur stdout : sous
PHP 8.4, la réponse arrive précédée de lignes `Deprecated: …` qu'il ne faut surtout pas
prendre pour l'URL, sans quoi elles seraient écrites devant chaque URL de la base. Si
aucune URL valide n'est trouvée, la réécriture est ignorée avec un avertissement et la
commande à lancer à la main.

### Multisite

Sur un réseau, `WP_HOME` ne désigne qu'**un** site, souvent un sous-site. Le couple
`WP_HOME` source → `WP_HOME` destination réécrirait donc ce seul domaine, vers celui du site
principal de la destination, et laisserait tous les autres sur la source : WordPress refuse
alors de démarrer (« Site … not found »).

Dès que la base importée est un multisite, chaque domaine du réseau reçoit sa propre
correspondance. Les domaines sont lus **en SQL** dans la base reçue (`{prefix}site`,
`{prefix}blogs`, et `{prefix}domain_mapping` si Mercator est présent), parce que WordPress
ne démarre pas tant qu'ils ne sont pas réécrits. Le domaine du réseau de destination est
`DOMAIN_CURRENT_SITE`, lu dans sa configuration. Chaque domaine source est ensuite associé
selon la première règle qui s'applique :

| Règle | Exemple (production → DDEV) |
|---|---|
| domaine du réseau | `webzoom.atrya.net` → `webzoom.ddev.site` |
| sous-domaine du réseau | `atrya.webzoom.atrya.net` → `atrya.webzoom.ddev.site` |
| même `blog_id` sur la destination avant l'import (sauf si c'était un domaine de la source) | blog 5 → le domaine qu'il avait en préprod |
| en local, l'unique hostname DDEV dont le premier libellé figure dans le domaine | `www.newsandco.fr` → `newsandco.webzoom.ddev.site` |
| sinon, question (liste des hostnames DDEV en local, saisie libre en distant) ; ignoré en `-n` | |

La table des correspondances est affichée avant la confirmation. Les passes vont du domaine
le plus long au plus court, et celles des sous-domaines sont omises quand la passe du réseau
les couvre déjà. Si une passe devait réécrire le résultat d'une autre, rien n'est fait et
la réécriture est laissée à la main.

En local, un domaine cible que DDEV ne route pas (absent de `DDEV_HOSTNAME`) est signalé
avec la ligne à ajouter dans `.ddev/config.yaml` : `additional_hostnames` pour un domaine
en `.ddev.site`, `additional_fqdns` sinon. Un sous-site `atrya` du réseau `webzoom`
demande donc `atrya.webzoom` dans `additional_hostnames`.

### Mémoire et grosses bases

`--precise` n'est **pas** activé par défaut. Cette option force WP-CLI à traiter toutes les
colonnes en PHP, ce qui sature la mémoire sur les grosses tables (`wp_gf_entry` et autres
journaux de plugins). Sans elle, WP-CLI n'emploie PHP que pour les colonnes contenant du
sérialisé — et corrige alors correctement les longueurs `s:NN` — et passe par un `REPLACE()`
SQL ailleurs, exécuté par le moteur de base. Pour l'activer malgré tout :

```bash
dep db:pull production --precise
```

Si une passe échoue par saturation mémoire, la base est partiellement réécrite. Relancer la
commande est sans risque : ce qui est déjà remplacé ne correspond plus. Deux leviers :

```php
// exclure la table fautive
set('transfer_search_replace_skip_tables', '*_wf*,*_gf_entry');

// relever la limite mémoire — WP-CLI étant un phar à shebang, WP_CLI_PHP_ARGS est ignoré,
// il faut invoquer PHP explicitement
set('bin/wp_local', 'php -d memory_limit=-1 /usr/local/bin/wp');
```

## Pourquoi « 0 fichier transféré » ?

`uploads:push` simule le transfert avant d'écrire et annonce ce qui va réellement se
passer :

```
🔍 Simulation avant écriture (aucune modification)...
   0 fichier(s) à transférer, 0 à supprimer à la destination.
✅ Rien à faire : la destination est déjà conforme à la source.
   La comparaison porte sur la taille et la date de modification. Pour comparer
   sur le contenu des fichiers : relancer avec --checksum.
```

**La vérification rapide de `rsync` compare la taille et la date de modification, pas le
contenu.** Un fichier modifié à taille et date identiques est donc ignoré — ce qui arrive
avec des fichiers restaurés d'une sauvegarde en préservant leurs dates. `--checksum`
compare le contenu octet par octet ; c'est nettement plus lent (lecture intégrale des deux
côtés) mais insensible aux dates.

```bash
dep uploads:push staging --from=production --checksum
```

La simulation affiche sa propre progression, utile quand `--checksum` doit relire
plusieurs gigaoctets des deux côtés :

```
🔍 Simulation avant écriture (aucune modification, progression ci-dessous)...
   … 400 fichiers analysés sur ~4181
   … 800 fichiers analysés sur ~4181
   ...
   → 1 fichier(s) à transférer, 1 à supprimer à la destination.
```

Le nombre de fichiers annoncé pour la source et la destination peut légitimement différer :
en fusion, les fichiers présents uniquement à la destination sont conservés. Le mode miroir
les supprime, et la simulation en donne le compte avant confirmation.

## « Unknown collation » à l'import

Avant de vider quoi que ce soit, le recipe compare les collations du dump à celles que
la destination accepte. S'il en manque, il refuse et n'a **rien supprimé** :

```
🔎 Contrôle des collations du dump...
Le dump utilise des collations absentes de « local » : utf8mb4_0900_ai_ci.
   Rien n'a été supprimé : l'import aurait échoué en cours de route, sur une
   base déjà vidée. Une collation « utf8mb4_0900_* » vient de MySQL 8, que
   MariaDB n'implémente dans aucune version.
```

Le cas type est une production sous MySQL 8 et un local sous MariaDB — le moteur par
défaut de DDEV. Aucune version de MariaDB n'acceptera ces collations : mettre le local à
jour ne change rien. Deux issues.

**Réécrire les collations à la volée**, quand la table concernée ne porte pas de contenu
éditorial (un cache de plugin, typiquement) :

```bash
dep db:pull production --fix-collations
```

La substitution se fait dans le tube, à charset identique — `utf8mb4_0900_ai_ci` devient
`utf8mb4_unicode_ci` : le fichier de dump n'est pas modifié et reste réimportable ailleurs.
Chaque réécriture est annoncée. À savoir : le filtre porte sur tout le flux, donc une
occurrence du nom de la collation à l'intérieur d'une donnée serait réécrite elle aussi.

**Aligner le moteur local sur la production**, la solution de fond, qui règle aussi les
écarts de `sql_mode` et de fonctions JSON :

```bash
ddev config --database=mysql:8.0 && ddev restart
```

`.ddev/config.yaml` étant versionné, ce choix engage l'équipe : chacun·e devra recréer sa
base locale.

## Import et client mysql ancien (`--binary-mode`)

WP-CLI 3 ajoute toujours `--binary-mode` au client `mysql` lancé par `wp db import`, sans
moyen de le retirer. Cette option n'existe qu'à partir de MySQL 5.6.3. Un serveur dont le
client est plus ancien (MySQL 5.5, même devant un serveur MariaDB récent) répond
`mysql: unknown option '--binary-mode'`. WP-CLI 2 ne l'ajoutait pas à l'import.

Le recipe le détecte avant de supprimer quoi que ce soit, en important `SELECT 1;` par
l'entrée standard avec le même binaire. Il bascule alors sur `wp db query`, qui lance le
même client avec les mêmes identifiants, sans `--binary-mode` :

```
🔎 Contrôle de l'import...
   Le client mysql de « staging » ne connaît pas --binary-mode, que WP-CLI 3 ajoute à `wp db import` : import par `wp db query`.
🗑️  Suppression des tables de staging...
📥 Import du dump...
```

Ce repli est lui aussi sondé avant la suppression. S'il échoue, la tâche s'arrête avec la
sortie du client et **rien n'est supprimé**. Toute autre erreur de la sonde (accès refusé,
base injoignable) arrête la tâche de la même façon, sans repli.

Le recipe ne lit jamais les identifiants de la base. WP-CLI les prend dans `wp-config.php`
et passe le mot de passe au client par la variable `MYSQL_PWD`, absente de toute ligne de
commande et de la sortie `-vvv`. `DB_HOST` (port ou socket), `DB_CHARSET` et le `sql_mode`
compatible WordPress sont appliqués comme pour `wp db import`. Le recipe envoie en tête du
flux les deux réglages que `wp db import` passe d'habitude au client
(`SET unique_checks = 0; SET foreign_key_checks = 0;`). Le tube garde `set -o pipefail`.

La solution de fond reste un client `mysql` à jour sur le serveur.

## Récupérer le seul favicon

Un dossier uploads pèse couramment plusieurs gigaoctets, alors que rendre un onglet de
navigateur conforme au site en réclame quelques dizaines de kilo-octets :

```bash
dep uploads:pull production --favicon-only
```

L'option lit l'attachment désigné par `site_icon` et récupère l'original **avec ses
déclinaisons** — 32×32 pour l'onglet, 180×180 pour Apple, 192×192 pour Android. Ce sont
elles que le navigateur demande, pas l'original : ne rapatrier que ce dernier laisserait
l'onglet vide.

```
🎨 Favicon trouvé dans la base locale :
   2022/06/cropped-favicon.png
   2022/06/cropped-favicon-32x32.png
   2022/06/cropped-favicon-180x180.png
   …
Écrire ces 7 fichier(s) dans ./web/app/uploads ? [Y/n]
```

L'option `site_icon` est lue **dans la base locale d'abord**, avec repli sur la base
distante : c'est la base locale qui sert le site, donc c'est elle qui détermine le fichier
réclamé par le navigateur. Le repli permet d'utiliser l'option avant tout `db:pull`.

Aucune archive n'est créée sur le serveur et le dossier uploads distant n'est pas parcouru.
Un favicon posé hors médiathèque — `favicon.ico` à la racine, option de thème — n'est pas
concerné : il ne vit pas dans les uploads.

⚠️ **Ciblez l'hôte dont provient votre base.** Un identifiant de média ne désigne pas le
même fichier d'un site à l'autre : avec une base importée de `production` et un
`uploads:pull staging --favicon-only`, le fichier attendu n'existe pas à la destination.
Le cas est détecté et signalé plutôt qu'annoncé comme un succès.

## Récupérer l'essentiel des uploads

Pour travailler en local sur un site dont les uploads pèsent plusieurs Go, `--minimal`
rapatrie ce qui sert à afficher le site et laisse de côté ce qui pèse sans servir :

```bash
dep uploads:pull production --minimal
```

Sont écartés par défaut :

- Les dossiers `gravity_forms/` (pièces jointes des formulaires), `ShortpixelBackups/` et
  `backup/` (sauvegardes des optimiseurs d'images), `wc-logs/`, `woocommerce_uploads/`,
  `wpforms/`, `elementor/css/` et `et-cache/`, pris à la racine des uploads.
- Les vidéos et les archives (`mp4`, `mov`, `m4v`, `webm`, `avi`, `zip`, `rar`, `7z`,
  `tar.gz`), quelle que soit leur taille.
- Tout fichier de plus de 1 Mo.

Le plafond vaut fichier par fichier : un original de 6 Mo est écarté, mais ses miniatures
sont copiées. Le site s'affiche donc presque partout, sauf là où le thème appelle la taille
`full` d'une grosse image.

Le favicon est toujours copié, original et déclinaisons, même si un réglage l'exclut.
C'est la même étape que `--favicon-only`, lancée après la copie, sans seconde question.

Une simulation annonce le nombre de fichiers et le volume réellement téléchargé avant de
demander confirmation. Pendant qu'elle parcourt les uploads distants, un compteur de
fichiers analysés se met à jour sur une seule ligne, puis s'efface :

```
📦 Mode minimal. Plafond : 1M par fichier
   Exclus : /gravity_forms/ /ShortpixelBackups/ /backup/ … *.7z *.tar.gz
🔍 Simulation (aucune écriture ; jusqu'à une minute sur un gros site)...
   → 1284 fichier(s) à télécharger, 412,7 Mo
Écrire 1284 fichier(s) (412,7 Mo) dans ./web/app/uploads ? [y/N]
```

La copie passe par `rsync`, sans archive : rien n'est écrit sur le serveur, et relancer
la commande ne télécharge que les nouveaux fichiers. Rien n'est jamais supprimé en local.
Avec `-n`, seule la simulation s'affiche.

Les deux réglages se surchargent dans `deploy.php`, après le `require_once` :

```php
// Plafond plus large, ou '' pour aucun
set('uploads_pull_minimal_max_size', '2M');

// Ajouter un motif aux exclusions par défaut
set('uploads_pull_minimal_exclude', array_merge(get('uploads_pull_minimal_exclude'), ['*.psd']));
```

## Pourquoi « WordPress est inutilisable » ?

Avant tout export, le recipe vérifie que WP-CLI parvient à charger WordPress. En cas
d'échec, il rapporte ce que WP-CLI a répondu, le binaire employé et le répertoire depuis
lequel la commande a tourné :

```
WordPress est inutilisable sur « production » : export impossible.
   WP-CLI : Error: This does not seem to be a WordPress installation.
   WP-CLI : Pass --path=`path/to/wordpress` or run `wp core download`.
   Binaire : wp
   Exécuté depuis : ~/public_html/current
   Piste la plus fréquente : le « path » du wp-cli.yml du projet doit désigner le
   cœur de WordPress — sous Bedrock « web/wp », et non « web ».
```

**Le message ne signifie pas que WordPress est absent** : il signifie que WP-CLI n'a pas
pu le charger. La cause la plus fréquente est un `wp-cli.yml` dont le `path` ne désigne pas
le cœur de WordPress. Sous Bedrock, `wp-config.php` est dans `web/` mais `wp-load.php` est
dans `web/wp` : c'est ce dernier que WP-CLI attend.

```yaml
# wp-cli.yml, à la racine du projet
path: web/wp
```

Ce fichier étant versionné et déployé avec le code, le corriger suppose un déploiement
pour que les tâches distantes en bénéficient. Pour vérifier sans rien déployer :

```bash
dep run 'cd {{current_path}} && {{bin/wp}} core is-installed --no-color; echo "exit=$?"' production
```

Les autres causes possibles, dans l'ordre de fréquence : base de données injoignable depuis
le CLI (identifiants ou socket différents de ceux du web), et `{{bin/wp}}` tournant sous un
PHP incompatible — la ligne « Binaire » indique lequel a été retenu, un `wp` système pouvant
être bien plus ancien que le `bin/php` de l'inventaire.

## Quel WP-CLI sur le serveur ?

Un projet Bedrock peut avoir WP-CLI dans son propre `vendor/`, par exemple quand une
bibliothèque requiert `wp-cli/wp-cli-bundle`. L'autoload Composer du projet, chargé par
`wp-config.php`, sert alors ses classes WP-CLI au `wp-cli.phar` en cours d'exécution, et les
deux versions se mélangent. Avec un phar 2.10 et un vendor 3.0.1, `wp search-replace`
s'arrête ainsi sur :

```
Fatal error: Uncaught Error: Call to undefined method Search_Replace_Command::json_encode_strip_quotes()
```

`bin/wp` lance donc le WP-CLI du projet quand le répertoire d'où il est appelé contient
`vendor/wp-cli/wp-cli/php/boot-fs.php` et `vendor/wp-cli/wp-cli-bundle`. Sinon, il lance le
binaire du serveur, comme avant (phar du recipe, `wp` du PATH, phar téléchargé). Toutes les
commandes WP-CLI du recipe tournent à la racine d'une release, et chaque release est donc
servie par son propre WP-CLI. Pendant `dep deploy`, la sauvegarde d'avant bascule tourne
dans la release en ligne, et `wp:update-db` dans la nouvelle.

Le choix se fait à chaque exécution, dans le shell : la commande commence par
`sh -c 'if [ -f vendor/wp-cli/wp-cli/php/boot-fs.php ] && …' wp`. Deployer garde en effet la
valeur de `bin/wp` une fois calculée, et elle doit rester juste d'une release à l'autre.
`transfer_wp_php_args` s'applique aux deux binaires PHP. Le paquet `wp-cli/wp-cli` seul ne
suffit pas, car il ne contient aucune commande.

Pour toujours lancer le binaire du serveur :

```php
set('transfer_wp_prefer_project', false);
```

## Configuration

Surchargeable depuis `deploy.php` ou l'inventaire, **après** le `require_once`.

| Clé | Défaut | Rôle |
|---|---|---|
| `uploads_path` | `web/app/uploads` | Dossier uploads, relatif à la racine du projet et d'une release. Pour un WordPress classique : `wp-content/uploads` |
| `transfer_local_env` | `[]` | Variables d'environnement des commandes WP-CLI locales, à poser hôte par hôte. Voir [Plusieurs sites locaux sur un même code](#plusieurs-sites-locaux-sur-un-même-code) |
| `transfer_local_uploads_path` | `''` (soit `uploads_path`) | Dossier local des uploads pour un hôte, relatif à la racine du projet. Le dossier distant reste `uploads_path` |
| `transfer_tmp_dir` | `{{deploy_path}}/.dep/transfer` | Répertoires de travail distants |
| `transfer_local_tmp_dir` | `<racine projet>/.dep/transfer` | Répertoire de travail local |
| `transfer_backup_dir` | `{{deploy_path}}/.dep/backups` | Sauvegardes conservées |
| `build_check` | `true` | Lance `build:check` avant `deploy`. À `false`, la tâche ne fait rien, même lancée à la main |
| `build_check_paths` | `['web/app/themes/{{theme}}']` si `theme` est défini, sinon `[]` | Dossiers sans modification non commitée exigée au déploiement |
| `transfer_backup_on_deploy` | `true` | Dumpe la base juste avant `deploy:symlink`. À `false`, `dep db:backup` reste utilisable à la main |
| `transfer_backup_keep` | `10` | Nombre de dumps `db:backup` conservés par hôte, les plus anciens étant supprimés. `0` pour ne jamais en supprimer |
| `transfer_protected` | alias ou stage contenant `prod` | Exige la saisie de l'alias pour écraser l'hôte |
| `transfer_reuse_window` | `3600` | Fenêtre, en secondes, pendant laquelle un dump ou une archive déjà présent à la racine est proposé à la réutilisation. `0` pour ne jamais le proposer |
| `roles_check` | `true` | Lance `roles:check` avant `deploy` et `roles:status` après `deploy:success`. À `false`, les deux tâches ne font rien, même lancées à la main. Sans effet pour un projet sans mu-plugin `adeliom-roles` |
| `roles_check_file` | `web/app/mu-plugins/adeliom-roles/roles.php`, ou `wp-content/mu-plugins/adeliom-roles/roles.php` s'il est le seul présent | Déclaration `roles.php` du mu-plugin `adeliom-roles`, relative à la racine du projet. Le chargeur testé par `roles:status` dans la release en ligne s'en déduit (`adeliom-roles.php` à côté du dossier) |
| `http_auth` | `false` | Active l'authentification HTTP de l'hôte : `http-auth:setup` et la réinjection du bloc à chaque déploiement. À poser dans l'inventaire, hôte par hôte. Sans effet sur un hôte que WordPress considère en production |
| `http_auth_user` | `adeliom` | Identifiant écrit dans le `.htpasswd` par `http-auth:setup`, et réponse proposée par `http-auth:update` |
| `http_auth_realm` | `Accès restreint` | Texte affiché par le navigateur dans la fenêtre d'identification (`AuthName`). Sans `\` ni saut de ligne |
| `http_auth_htaccess` | `web/.htaccess` | `.htaccess` qui reçoit le bloc, relatif à la release. Pour un WordPress classique : `.htaccess` |
| `http_auth_htpasswd` | `{{deploy_path}}/shared/.htpasswd` | `.htpasswd` sur le serveur, hors de la racine publique |
| `http_auth_bcrypt_cost` | `5` | Coût bcrypt du hash écrit dans le `.htpasswd` par `http-auth:setup` et `http-auth:update`, de 4 à 31. Apache le vérifie à chaque requête protégée (voir « Coût du hash ») |
| `http_auth_htpasswd_web` | `{{http_auth_htpasswd}}` | Chemin du même `.htpasswd` tel qu'Apache le voit, écrit dans `AuthUserFile`. Diffère quand Apache tourne dans un conteneur (`/app/shared/.htpasswd`) |
| `http_auth_except_paths` | `['/.well-known/acme-challenge/']` | Préfixes d'URL servis sans authentification (renouvellement Let's Encrypt, webhooks). Sans `#` ni saut de ligne |
| `http_auth_allow_ips` | `[]` | IP servies sans authentification, en plus de `127.0.0.1`, `::1` et des IP détectées pour le serveur. Une adresse ou un réseau par élément (`203.0.113.10`, `10.1`, `198.51.100.0/24`). Derrière un proxy, adresses complètes seulement |
| `http_auth_proxy_ips` | `[]` | Adresses ou réseaux du reverse proxy placé devant Apache, tels qu'Apache les voit dans `REMOTE_ADDR`. Les IP autorisées sont alors comparées au dernier élément de `X-Forwarded-For` |
| `assets_build` | `false` | Lance `npm:install-and-build` avant `deploy:symlink`. Inerte si le `deploy.php` accroche déjà cette tâche (avertissement) |
| `assets_build_path` | `web/app/themes/{{theme}}` si `theme` est défini | Dossier du thème qui contient `package.json`, relatif à la racine du projet. Sans `theme` ni cette clé, la tâche échoue en le disant |
| `assets_build_install` | non définie : d'après le lockfile | Commande d'installation des dépendances, lancée dans le thème. `''` : aucune installation |
| `assets_build_script` | non définie : `build:production`, puis `production`, puis `build` | Script de `package.json` lancé par le gestionnaire de paquets. `''` : build déjà fait, seulement vérifié |
| `assets_build_dir` | non définie : `public/build`, sinon le seul de `build`, `dist`, `static/app/dist` à porter un manifeste | Dossier du build, relatif au thème. Définie, aucune recherche n'est faite |
| `assets_build_manifests` | `manifest.json`, `.vite/manifest.json`, `mix-manifest.json` | Le dossier du build doit contenir l'un d'eux. `[]` : aucun exigé, le dossier doit seulement être non vide |
| `assets_build_timeout` | `900` | Délai maximal de l'installation, puis du build, en secondes |
| `assets_build_chmod` | `true` | Droits 755 sur les dossiers et 644 sur les fichiers du build extrait dans la release |
| `language_update` | `false` | Lance `deploy:language` avant `deploy:symlink`, après la sauvegarde de la base. Inerte si le `deploy.php` accroche déjà cette tâche (avertissement) |
| `language_update_locales` | `[]` : langue active du site, lue par WP-CLI | Locales à installer (`['fr_FR', 'de_DE']`). `en_US` est ignorée |
| `transfer_update_db` | `true` | Accroche `wp:update-db` à `deploy:success`. À `false`, la tâche ne fait rien, même lancée à la main |
| `transfer_wp_prefer_project` | `true` | `bin/wp` lance le WP-CLI du projet (`vendor/wp-cli/wp-cli-bundle`) quand la release d'où il est appelé en contient un, le binaire du serveur sinon. À `false`, toujours le binaire du serveur (voir « Quel WP-CLI sur le serveur ? ») |
| `transfer_wp_php_args` | `-d 'error_reporting=E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED'` | Options PHP du `wp-cli.phar` installé par le recipe et du WP-CLI du projet : masque par défaut les notices de dépréciation qu'une bibliothèque ancienne émet à chaque appel WP-CLI sous PHP 8+. `''` pour garder la configuration PHP du serveur. Sans effet quand `wp` est trouvé dans le PATH |
| `transfer_progress_tty` | `/dev/tty` | Terminal où s'affichent les compteurs sur une seule ligne des transferts rsync, des simulations et du build des assets lancés depuis cette machine, ainsi que des exports SQL et de la création d'archives, serveur compris. Sans terminal (CI, ssh sans `-t`) ou à `''`, la progression s'affiche en lignes, tous les 10 % (toutes les 15 s pour le build des assets, toutes les 5 s pour les exports et archives) |
| `uploads_pull_minimal_max_size` | `1M` | Plafond de taille par fichier de `uploads:pull --minimal`, au format de `rsync --max-size` (`500K`, `1M`, `1.5M`). `''` pour aucun plafond |
| `uploads_pull_minimal_exclude` | dossiers de Gravity Forms, des optimiseurs d'images, de WooCommerce, de WPForms et des caches de constructeurs, vidéos et archives | Motifs `rsync --exclude` écartés par `uploads:pull --minimal`. Un `/` initial ancre le motif à la racine des uploads. Le favicon est copié même s'il correspond |
| `transfer_search_replace_skip_tables` | `*_wf*` | Tables exclues du search-replace (jokers acceptés) |
| `bin/wp_local` | premier `wp` du PATH connaissant `wp db` | WP-CLI local. Un projet qui requiert `wp-cli/wp-cli` (le framework seul, sans les commandes) obtient un proxy dans `vendor/bin` prioritaire dans le PATH : il est écarté au profit d'un phar complet |
| `bin/wp` | WP-CLI du projet s'il est dans la release, sinon phar du recipe, `wp` du PATH ou phar téléchargé à la demande | WP-CLI distant. Choisi à chaque exécution selon le répertoire courant |
| `transfer_local_prefix` | `ddev exec ` | Préfixe des commandes suggérées, tapées depuis l'hôte. `ddev exec` accepte un chemin absolu de binaire, ce que `ddev` refuse |

Options de ligne de commande : `--from`, `--to`, `--strategy=merge|mirror`, `--checksum`, `--precise`,
`--favicon-only`, `--minimal`, `--fix-collations`.

Exemple d'inventaire retirant la protection d'un hôte de recette :

```yaml
hosts:
  preprod:
    deploy_path: /var/www/preprod
    transfer_protected: false
```

### Plusieurs sites locaux sur un même code

Quand un même code sert plusieurs sites (deux marques, par exemple), chaque hôte peut
déclarer le site local qui lui correspond :

```yaml
hosts:
  marque-a:staging:
    deploy_path: /var/www/marque-a
    # Aucune clé : site local par défaut (celui du .env).

  marque-b:staging:
    deploy_path: /var/www/marque-b
    transfer_local_env:
      WP_ENV: marque-b
      WP_HOME: https://marque-b.ddev.site
      WP_SITEURL: https://marque-b.ddev.site/wp
      DB_NAME: marque_b
    transfer_local_uploads_path: web/app/uploads-marque-b
```

`dep db:pull marque-b:staging` remplit alors la base `marque_b` et réécrit les URLs vers
`https://marque-b.ddev.site`. `uploads:pull` (avec `--minimal` et `--favicon-only`) écrit dans
`web/app/uploads-marque-b`. Dans l'autre sens, `dep db:push marque-b:staging --from=local` et
`uploads:push` partent de ce même site local. Un transfert entre deux hôtes distants ignore
ces clés, et un hôte qui ne les déclare pas garde le site local par défaut.

**Côté projet, il faut :**

- Une configuration qui laisse les variables d'environnement l'emporter sur le `.env`, y
  compris en ligne de commande. C'est le cas de Bedrock (`Dotenv::createImmutable()`). Un
  `DATABASE_URL` dans le `.env` l'emporte en revanche sur `DB_NAME`.
- Une base par site, jamais une base partagée entre deux préfixes : l'export contient toute la
  base, donc les tables des deux sites.
- Des variables transmises jusqu'à WP-CLI. Si `dep` tourne hors du conteneur avec
  `bin/wp_local` à `ddev exec wp`, elles n'y entrent pas et la tâche s'arrête.
- Une base déjà créée, que le recipe ne crée jamais. Sous DDEV, une fois par base :

  ```bash
  ddev mysql -uroot -proot -e "CREATE DATABASE marque_b; GRANT ALL ON marque_b.* TO 'db'@'%';"
  ```

- Un dossier d'uploads ignoré par git. Il est créé au premier pull. Un `uploads:push` depuis
  un dossier absent échoue sans rien modifier.

**Contrôle avant écriture.** Avec `transfer_local_env`, `db:pull` affiche la base et l'URL que
WP-CLI lit réellement avant de proposer l'import, et `db:push` avant d'exporter le site local.
Si une valeur déclarée (`DB_NAME`, `DB_HOST`, `DB_PREFIX`, `WP_HOME`, `DOMAIN_CURRENT_SITE`)
diffère de la valeur lue, ou si la base ne répond pas, la tâche s'arrête sans toucher à aucune
base.

Déclarer toujours `DB_NAME`, `WP_HOME` et `transfer_local_uploads_path` (au besoin avec le
dossier par défaut, si le partage est voulu) : un avertissement signale chaque oubli. Pour un
multisite, ajouter `DOMAIN_CURRENT_SITE`. Dès qu'un hôte déclare `transfer_local_env`, `db:pull`
et `db:push` annoncent aussi la base visée pour les hôtes qui ne le déclarent pas.

Les valeurs apparaissent dans les commandes proposées et avec `-vvv` : ne pas y mettre de mot
de passe. Elles sont prises telles quelles, les `{{placeholders}}` de Deployer sont refusés.

### Commandes avant / après import

`db:pull` et `db:push` peuvent lancer des commandes WP-CLI du projet sur la destination, juste avant l'import et juste après la réécriture d'URLs :

```php
// deploy.php, après le require_once du recipe
set('transfer_before_import', ['acorn encryption:snapshot']);
set('transfer_after_import', ['acorn encryption:restore']);
```

Ces commandes tournent avec les plugins et le thème chargés (pas de `--skip-plugins` / `--skip-themes`). Avant l'import, un échec annule le transfert sans rien modifier ; après, c'est un simple avertissement. Les hooks « avant » sont ignorés si WordPress n'est pas encore installé sur la destination.

Exemple ci-dessus : projets Horizon utilisant le champ « Texte chiffré » avec une clé différente par environnement (les valeurs locales sont conservées après un pull).

## Détails d'implémentation

- **Détection du même serveur.** Quand la source et la destination partagent la même
  chaîne de connexion, aucun transfert réseau n'a lieu : le dump est lu directement, et les
  uploads sont synchronisés par un `rsync` local exécuté sur le serveur. Entre deux
  serveurs distincts, le transit passe par la machine locale : `uploads:push` y copie
  d'abord la source (après confirmation du volume), simule ensuite la synchronisation
  entre cette copie et la destination, puis demande la confirmation de la destination.
  Un refus à cette étape supprime la copie locale sans rien écrire à la destination.
- **Progression.** La barre de Deployer s'appuie sur le compteur `to-chk` de `rsync`, que
  celui-ci n'émet qu'à la toute fin pour un fichier unique. Le recipe utilise donc
  `--info=progress2`, convertit les `\r` en lignes et n'en affiche qu'une par palier de
  10 %. Le pourcentage de `rsync` compte aussi les fichiers qu'il ne copie pas (déjà à
  jour, ou écartés par `--minimal`) : le recipe le recalcule d'après le volume annoncé par
  la simulation, ainsi que le temps restant. Les opérations longues sans sortie (export SQL, `tar`) affichent la taille du
  fichier en cours d'écriture et le temps écoulé, sur une seule ligne mise à jour chaque
  seconde. Pour un fichier écrit sur un serveur, une seconde session SSH lit cette taille.
  Sans terminal, ou si cette session ne s'ouvre pas, une ligne s'affiche toutes les
  5 secondes.
- **Symlinks.** Côté distant, `current` pointe vers la release et `uploads` (shared dir)
  vers `shared/`. `find` et `du` ne descendent pas dans un symlink passé en point de
  départ et renverraient 0 : le chemin réel est résolu explicitement.
- **`deploy_path` en `~/…`.** Deployer accepte un chemin relatif au HOME parce qu'il ne
  quote pas ses `cd`. Le recipe, lui, protège tous ses chemins par `escapeshellarg()`, et
  un `~` entre quotes simples n'est pas expansé par le shell : il est donc résolu contre le
  `$HOME` de l'hôte, une fois par environnement. Sans cela, le recipe créerait un
  répertoire littéralement nommé `~` et ne trouverait pas le dossier uploads.
- **Codes de sortie.** Les commandes longues tournent en tâche de fond avec propagation
  via `wait`, et les pipes utilisent `set -o pipefail` — sans quoi un `gunzip` en échec
  laisserait WP-CLI annoncer un import réussi sur un flux vide.
- **Point d'accroche de `db:backup`.** `deploy:symlink` (avant), parce que c'est le dernier
  moment où la base est celle de la release en ligne. La tâche ne pose aucune question, le
  verrou tenu ne pose donc pas le problème de `wp:update-db`. Le numéro de release vient du
  lien `{{deploy_path}}/release`, que `deploy:symlink` renomme ensuite en `current` : il
  est lu sur le serveur plutôt que via `{{release_name}}`, dont la valeur hors de la tâche
  `deploy:release` serait celle de la release suivante.
- **Point d'accroche de `wp:update-db`.** `deploy:success` et non `deploy:symlink`, bien que
  les deux voient le même symlink déjà basculé : la question ne doit pas être posée tant que
  le verrou de déploiement est tenu, sinon un `Ctrl-C` dessus laisse le projet verrouillé.
  `deploy:success` clôt `deploy:publish`, après `deploy:unlock`. C'est aussi une tâche cachée
  que personne ne lance à la main, contrairement à `deploy:unlock` qu'on invoque justement
  pour débloquer un déploiement interrompu. Un déploiement en échec n'y passe pas non plus :
  il sort par `fail('deploy', 'deploy:failed')`, une branche qui ne traverse jamais
  `deploy:success`. Attention en revanche à ne pas s'appuyer sur l'idée que `deploy:failed`
  serait vide — c'est vrai du `recipe/common.php` nu, mais la plupart des projets y
  accrochent `deploy:unlock` et des actions de récupération.
- **Ordre des accroches avant `deploy:symlink`.** `deploy:assets-build`, `deploy:http-auth`,
  `deploy:db-backup`, puis `deploy:language-update`. Le build, long et local, échoue avant
  toute écriture sur le serveur. Les traductions chargent Gravity Forms sur la base en ligne :
  elles passent après la sauvegarde.
- **Ordre des accroches avant `deploy`.** Deployer empile les `before()` en tête de liste :
  `roles:check` est donc déclarée avant `build:check` pour passer après elle. De même,
  avant `deploy:symlink`, `deploy:http-auth` est déclarée après `deploy:db-backup` et passe
  donc avant elle.
- **Mot de passe HTTP hors des commandes.** Le hash bcrypt du `.htpasswd` est calculé en
  local, et seul ce hash est envoyé au serveur. Les vérifications avec identifiants tournent
  en local : `curl` les lit dans un fichier de configuration temporaire en droits `600`,
  supprimé après l'appel. Aucune commande, même affichée en `-vvv`, ne contient le mot de
  passe en clair.
- **Production selon `WP_ENV`, pas selon l'alias.** `roles:check` lit le type
  d'environnement dans `shared/.env` de l'hôte et le normalise comme Bedrock puis
  `wp_get_environment_type()` (valeur vide ou non standard = `production`), et ne retombe
  sur `transfer_protected` que si ni `WP_ENVIRONMENT_TYPE` ni `WP_ENV` n'y figurent.
- **Déclaration lue comme des données, jamais exécutée.** `adeliom-roles/roles.php` n'est
  ni inclus ni évalué : sa valeur est reconstruite par un analyseur de littéraux sur
  `token_get_all()`, qui refuse tout ce qui n'est pas tableau, chaîne sans interpolation,
  entier, `true`, `false` ou `null`. Aucun code du projet ne s'exécute dans Deployer.
- **Présence de `wp adeliom-roles`.** `roles:status` teste la présence du chargeur du mu-plugin dans la
  release en ligne, et non `wp cli cmd-dump` : cette commande tourne avant le chargement de
  WordPress et ne voit jamais une commande déclarée par un mu-plugin.
- **État du nettoyage.** Deployer exécute chaque tâche dans un processus distinct : une
  tâche `fail()` ne voit pas les variables statiques de la tâche qui a échoué. La liste des
  répertoires à nettoyer est donc persistée dans `<racine projet>/.dep/transfer-state.json`.

## Tests

```bash
composer install
php tests/run.php              # toute la suite unitaire
php tests/run.php rsync roles  # seulement tests/unit/rsync.test.php et roles.test.php
```

Toutes les fonctions et tâches du recipe ont des tests unitaires, rangés par domaine dans
`tests/unit/` : rôles, réécriture d'URLs, multisite, base et collations, rsync, sauvegardes, état et
répertoires de travail, environnements et questions, `build:check`, WP-CLI, uploads, authentification HTTP, build des assets, traductions, déclarations
(options, défauts, points d'accroche) et scénarios des quatre tâches de transfert. Ils chargent le vrai
Deployer et le recipe entier ; seules les commandes shell sont interceptées et vérifiées comme chaînes,
et exécutées pour de vrai quand c'est local et sans risque (rsync 3, gzip, grep, git entre dossiers
temporaires). `tests/COUVERTURE.md` donne la correspondance fonction par fonction, et ce qui ne se
vérifie qu'en intégration.

La suite tourne dans GitHub Actions à chaque push sur `main` et à chaque pull request : PHP 7.4 à 8.4
avec Deployer 7, PHP 8.3 et 8.4 avec Deployer 8.

## Tests d'intégration

```bash
tests/integration/run.sh                      # Deployer 7 (PHP 8.2)
DEPLOYER_VERSION=8 tests/integration/run.sh   # Deployer 8 (PHP 8.3)
tests/integration/run.sh db-push roles        # seulement certains scénarios
```

Prérequis : Docker et `docker compose`. La suite lance un vrai `dep` contre de vrais hôtes SSH :
un conteneur « local » (projet Bedrock minimal qui installe ce recipe par un dépôt Composer
`path`), deux serveurs SSH portant cinq hôtes (dont `production`, protégé, et deux hôtes sur le
même compte pour le cas « même serveur »), et MariaDB. WordPress est installé partout avec des
URLs différentes, dont deux réseaux multisite. Chaque scénario de `tests/integration/scenarios/`
vérifie l'effet réel (bases, URLs réécrites, uploads, sauvegardes, fichiers temporaires, codes de
sortie). Les clés SSH sont générées au démarrage et l'environnement est détruit à la fin
(`--keep` pour le garder). GitHub Actions lance la suite sous Deployer 7 et 8
(`.github/workflows/integration.yml`) à chaque push sur `main` et à chaque pull request.

## Licence

MIT
