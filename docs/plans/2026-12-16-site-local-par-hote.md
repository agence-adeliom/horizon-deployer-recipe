# Un site local par hôte : plan d'implémentation

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**But :** permettre à chaque hôte de déclarer le site local (base, URL, uploads) que visent `db:pull`, `db:push`, `uploads:pull` et `uploads:push`.

**Architecture :** chaque tâche de transfert fixe l'hôte de référence du site local. `transferWpBin(null)` et une nouvelle fonction de chemin d'uploads en tirent les variables et le dossier. Un contrôle lit la base et l'URL réelles avant toute écriture.

**Pile :** PHP 7.4+, Deployer 7.4+ et 8, WP-CLI, harnais `tests/unit/bootstrap.php`, Docker pour l'intégration.

**Spec :** `docs/specs/2026-12-16-site-local-par-hote.md`

## Contraintes globales

- Sans `transfer_local_env` ni `transfer_local_uploads_path` : mêmes commandes, questions, messages et ordre qu'en 1.14.0. Aucun cas unitaire existant n'est modifié.
- Tout reste dans `recipe/horizon-transfer.php`, namespace `Deployer`, fonctions `transfer*`, syntaxe PHP 7.4 (ni `match`, ni arguments nommés).
- Jamais de `run()` / `runLocally()` avec un tableau d'options : `transferRun()`, `transferWpRun()`.
- Configuration d'un hôte lue dans son contexte (`on()` ou `transferResolve()`).
- La base locale n'est jamais créée par le recipe.
- Dépôt public : fixtures fictives (`marque-a`, `marque-b`), aucun nom de client.
- Messages en français, point médian si une personne est nommée. Commits en français (`feat:`, `fix:`, `docs:`, `test:`).
- Ni tag ni push sans accord explicite.

## Points de vigilance

1. `db:push --to=marque-b:staging` lancé avec un autre hôte courant : les réglages de `marque-b` s'appliquent (tâche 3).
2. Valeur avec espace, apostrophe ou `{{` : transmise telle quelle ou refusée, jamais interprétée (tâche 1).
3. `DATABASE_URL` dans le `.env` l'emporte sur `DB_NAME` : arrêt, base intacte (tâche 2).
4. Deux transferts dans le même processus : le second, sans clé, n'hérite pas des variables du premier (tâche 1).
5. `uploads:push --strategy=mirror` avec un dossier local absent : échec, rien de supprimé sur le distant (tâche 4).

---

### Tâche 1 : réglages, hôte de référence et injection

**Fichiers :** `recipe/horizon-transfer.php` (réglages après `uploads_path`, fonctions avant `transferWpBin()`), `tests/run.php`, nouveau `tests/unit/site-local.test.php`, `tests/COUVERTURE.md`.

**Interfaces produites :**
- `transferLocalSite(?Host $host = null, bool $set = false): ?Host` : hôte de référence du processus, lu ou fixé.
- `transferUseLocalSite(?Host $host): void` : fixe la référence (`null` l'efface).
- `transferLocalEnv(): array` : `array<string, string>` validé, `[]` sans référence.
- `transferLocalEnvPrefix(): string` : `"env NOM='valeur' ... "` ou `''`.
- `transferWpBin(null)` : `transferLocalEnvPrefix() . '{{bin/wp_local}}'`.

- [ ] **Étape 1 : écrire les cas qui échouent**
  - Sans clé, et sans hôte de référence : `transferWpBin(null) === '{{bin/wp_local}}'`.
  - Avec `['WP_ENV' => 'marque-b', 'DB_NAME' => 'marque_b']` : `"env WP_ENV='marque-b' DB_NAME='marque_b' {{bin/wp_local}}"`.
  - `transferWpBin($hote)` reste `'{{bin/wp}}'`.
  - Valeur `l'été $HOME` : exécution réelle (`Shell::$reel`) de `env ... sh -c 'printf %s "$X"'`, valeur identique.
  - `true` donne `'true'`, `false` donne `'false'`, `3306` donne `'3306'`.
  - `\InvalidArgumentException` pour : nom `DB-NAME`, `1X`, `'A B'`, clé numérique, valeur `null` ou tableau, valeur contenant `{{`, réglage qui n'est pas un tableau.
  - `transferUseLocalSite($b)` puis `transferUseLocalSite($a)` sans clé : préfixe vide.
- [ ] **Étape 2 :** `php tests/run.php site-local` : échec, fonctions absentes.
- [ ] **Étape 3 :** ajouter `set('transfer_local_env', [])`, `set('transfer_local_uploads_path', '')` et les fonctions. `tests/run.php` appelle `transferUseLocalSite(null)` avant chaque cas, si la fonction existe (recipe antérieur chargé par `HORIZON_TESTS_RECIPE`).
- [ ] **Étape 4 :** `php tests/run.php` : 0 échec.
- [ ] **Étape 5 :** commit `feat: variables d'environnement locales par hôte`.

### Tâche 2 : contrôle du site local

**Fichiers :** `recipe/horizon-transfer.php` (après `transferSiteUrl()`), `tests/unit/site-local.test.php`, `tests/COUVERTURE.md`.

**Interfaces :** consomme la tâche 1. Produit `transferCheckLocalSite(): void`, qui lève `\RuntimeException` et ne fait rien si `transferLocalEnv()` est vide.

- [ ] **Étape 1 : écrire les cas qui échouent**
  - Sans variables : aucune commande, aucune sortie.
  - `DB_NAME` et `WP_HOME` conformes : la sortie contient les deux valeurs lues ; `https://b.test/` et `https://b.test` sont égales.
  - `DB_NAME` déclaré `marque_b`, lu `db` : exception citant les deux noms et `DATABASE_URL` comme cause possible ; `aucuneCommande('/db (clean|import|query)/')`.
  - `WP_HOME` différent, ou valeur déclarée illisible (commande en échec) : exception.
  - `SELECT 1` en échec : exception avec la sortie de WP-CLI, « rien n'a été modifié », et, si `transfer_local_prefix` commence par `ddev`, la commande `ddev mysql -uroot -proot -e "CREATE DATABASE marque_b; GRANT ALL ON marque_b.* TO 'db'@'%';"`. Pas de commande proposée si le nom sort de `[A-Za-z0-9_]+`.
  - `DB_NAME` non déclaré : avertissement nommant la base lue, pas d'exception.
- [ ] **Étape 2 :** `php tests/run.php site-local` : échec.
- [ ] **Étape 3 :** implémenter. Lectures par `wp config get <NOM> --skip-plugins --skip-themes` et `transferWpLastLine()` ; sonde par `wp db query 'SELECT 1' --skip-plugins --skip-themes`.
- [ ] **Étape 4 :** `php tests/run.php` : 0 échec.
- [ ] **Étape 5 :** commit `feat: contrôle de la base et de l'URL locales avant écriture`.

### Tâche 3 : `db:pull` et `db:push`

**Fichiers :** `recipe/horizon-transfer.php` (les deux tâches, les suggestions `wp search-replace` de `transferSearchReplace()`), `tests/unit/site-local.test.php`.

**Interfaces :** consomme `transferUseLocalSite()`, `transferLocalEnvPrefix()`, `transferCheckLocalSite()`.

- [ ] **Étape 1 : écrire les cas qui échouent** (sur le modèle de `tachesBoite()`)
  - `db:pull` avec variables : toutes les commandes locales contenant ` db `, ` config get `, `search-replace` ou un hook d'import portent `DB_NAME='marque_b'` ; réécriture vers le `WP_HOME` local de la marque ; l'import manuel proposé devient `gunzip -c ... | ddev exec env ... wp db import -`.
  - `db:pull`, base lue différente : exception, ni `db clean` ni `db import`, dump encore présent.
  - `db:push --from=local --to=marque-b` avec `marque-a` comme hôte courant : export local avec `DB_NAME='marque_b'`.
  - `db:push` depuis le local, base lue différente : exception avant toute question, aucun export.
  - `db:push` entre deux hôtes distants avec variables : aucune commande ne contient `env DB_NAME`.
- [ ] **Étape 2 :** `php tests/run.php site-local` : échec.
- [ ] **Étape 3 :** `db:pull` : `transferUseLocalSite($from)` après `transferResetState()`, contrôle juste avant la question d'import. `db:push` : `transferUseLocalSite($from === null ? $to : null)` après `transferSelectEnvs()`, contrôle aussitôt après si `$from === null`. `command -v {{bin/wp_local}}` ne change pas.
- [ ] **Étape 4 :** `php tests/run.php` : 0 échec.
- [ ] **Étape 5 :** commit `feat: db:pull et db:push visent le site local de l'hôte`.

### Tâche 4 : uploads

**Fichiers :** `recipe/horizon-transfer.php` (`transferUploadsPath()`, `uploads:pull`, `uploads:push`), `tests/unit/site-local.test.php`, `tests/COUVERTURE.md`.

**Interfaces produites :** `transferLocalUploads(): string`, chemin relatif : `transfer_local_uploads_path` de l'hôte de référence, sinon `get('uploads_path')`. `\InvalidArgumentException` si absolu ou si un segment vaut `..`.

- [ ] **Étape 1 : écrire les cas qui échouent**
  - Sans clé : `get('uploads_path')`. Avec : `web/app/uploads-marque-b`. `/tmp/x` et `web/../../x` refusés.
  - `uploads:pull` complet, `--minimal` et `--favicon-only` : le distant utilise `web/app/uploads`, l'écriture locale et les messages `web/app/uploads-marque-b`. Le favicon est lu avec les variables de l'hôte.
  - Extraction réelle d'une archive `tar -C uploads .` dans un dossier absent : fichiers présents dans `uploads-marque-b`, rien dans `uploads`.
  - `uploads:push` depuis le local : source `uploads-marque-b`, destination inchangée.
  - `uploads:push --strategy=mirror`, dossier local absent : exception, aucun `rsync`, aucun `mkdir` local.
- [ ] **Étape 2 :** `php tests/run.php site-local` : échec.
- [ ] **Étape 3 :** implémenter ; `transferUseLocalSite()` comme en tâche 3 dans les deux tâches.
- [ ] **Étape 4 :** `php tests/run.php` : 0 échec.
- [ ] **Étape 5 :** commit `feat: dossier local des uploads par hôte`.

### Tâche 5 : réutilisation limitée au bon hôte

**Fichiers :** `recipe/horizon-transfer.php` (`transferReuseLocalArchive()`), `tests/unit/etat.test.php` (ajout d'un cas seulement).

La signature reste `transferReuseLocalArchive(string $pattern, string $subject): ?string` : après `glob()`, écarter un fichier si la partie couverte par l'`*` du motif correspond à `^.+-\d{8}-\d{6}$`. Les autres noms restent proposés (`uploads-prod-1.tar.gz`, dump renommé).

- [ ] **Étape 1 :** cas qui échoue : avec `db-prod-b-20261216-120000.sql.gz` seul, le motif `db-prod-*.sql.gz` ne propose rien ; avec `db-prod-20261216-110000.sql.gz` en plus, c'est lui qui est proposé, même plus ancien. Même vérification pour `uploads-prod-*.tar.gz`. `db-prod-20261216-110000-copie.sql.gz` reste proposé.
- [ ] **Étape 2 :** `php tests/run.php etat` : échec.
- [ ] **Étape 3 :** implémenter le filtre.
- [ ] **Étape 4 :** `php tests/run.php` : 0 échec.
- [ ] **Étape 5 :** commit `fix: ne plus proposer le dump d'un autre hôte au nom voisin`.

### Tâche 6 : preuve de non-régression et intégration

**Fichiers :** nouveau `tests/integration/scenarios/90-site-local.sh`, `tests/integration/docker/db-init.sql`, `tests/integration/project/deploy.php`. Script de comparaison hors dépôt.

- [ ] **Étape 1 :** comparer 1.14.0 (`git show v1.14.0:recipe/horizon-transfer.php`, via `HORIZON_TESTS_RECIPE`) et la branche : pour chaque cas de `taches`, `uploads`, `search-replace` et `multisite`, écrire le journal `Shell::$appels` et la sortie, en neutralisant dates, identifiants aléatoires et dossiers temporaires. `diff` vide attendu.
- [ ] **Étape 2 :** scénario à deux bases locales : `db:pull` d'un hôte avec clés remplit la seconde base et laisse la première intacte ; `DB_NAME` inexistant : échec, première base intacte ; `uploads:pull` écrit dans le second dossier seulement ; `db:push` depuis le local envoie la seconde base.
- [ ] **Étape 3 :** `tests/integration/run.sh`, puis `DEPLOYER_VERSION=8 tests/integration/run.sh` : tous les scénarios passent.
- [ ] **Étape 4 :** commit `test: deux sites locaux en intégration`.

### Tâche 7 : documentation et version

**Fichiers :** `README.md` (tableau « Configuration », section « Plusieurs sites locaux sur un même code » avec l'exemple de la spec, la création de la base sous DDEV, la condition sur la configuration Bedrock et la mise en garde sur les mots de passe), `CLAUDE.md` (invariants : hôte de référence, injection unique, contrôle avant écriture, réutilisation limitée au bon hôte), `HORIZON_TRANSFER_RECIPE` à `1.15.0`.

- [ ] **Étape 1 :** vérifier la commande de création de base dans un projet DDEV jetable.
- [ ] **Étape 2 :** rédiger, passer la version à `1.15.0`.
- [ ] **Étape 3 :** `php -l recipe/horizon-transfer.php`, `php tests/run.php`, `composer validate` (par Docker si Composer est absent) : aucun échec.
- [ ] **Étape 4 :** commit `docs: plusieurs sites locaux sur un même code (1.15.0)`. Demander l'accord avant push, PR et tag.
