# Couverture des tests

Deux suites complémentaires :

- **Unitaires** (`tests/unit/`, `php tests/run.php`) : le vrai Deployer (7 ou 8) charge `recipe/common.php` puis le recipe entier, comme un `deploy.php`. Seuls le client SSH et l'exécuteur local sont remplacés par un enregistreur (`Shell`, dans `tests/unit/bootstrap.php`) : chaque commande que le recipe enverrait est vérifiée comme chaîne, avec son hôte, son répertoire et ses options. Quand c'est local et sans risque, elle est exécutée pour de vrai par bash entre dossiers temporaires (rsync 3, gzip, git, tar, find, liens symboliques). Les questions reçoivent des réponses scriptées, y compris la fin d'entrée d'un `dep` sans TTY.
- **Intégration** (`tests/integration/`, `tests/integration/run.sh`) : vrai `dep` (Deployer 7 et 8) lancé depuis un conteneur « local » contre deux serveurs SSH (cinq hôtes, dont `production` protégée et deux hôtes sur le même compte) et MariaDB 10.11, WordPress installé partout avec des URLs différentes, deux réseaux multisite. Colonne « Intégration » : scénario de `tests/integration/scenarios/` qui le vérifie par son effet réel. Aucun scénario n'est ignoré : les bugs trouvés sont corrigés (voir « Bugs corrigés »).

## Résumé

- 135 fonctions dans `recipe/horizon-transfer.php` : les 135 ont des tests unitaires. Pour 53 d'entre elles, une partie du comportement ne se voit qu'en intégration : SSH, WP-CLI et MariaDB réels, questions proxifiées entre worker et master. La colonne « Reste à l'intégration » le détaille.
- 19 tâches, 7 réglages calculés (closures), les 7 réglages `http_auth*` et les réglages `assets_build*` et `language_update*` : tous sont couverts en unitaire. Les quatre tâches de transfert y sont testées entières, avec un hôte `localhost()` seulement (sans SSH).
- Authentification HTTP (26 fonctions `httpAuth*`, `http-auth:setup`, `http-auth:update`, `http-auth:remove`, `deploy:http-auth`) : aucun scénario d'intégration pour l'instant. Les serveurs de test n'ont pas de serveur web, et le scénario `90-http-auth` demande d'y ajouter Apache.
- 45 mutations représentatives du recipe, réparties sur les 14 fichiers d'avant l'authentification HTTP, font toutes échouer la suite. 11 mutations du build des assets et des traductions (accroche directe, activation, manifeste, code de sortie, archive gardée, ordre des scripts, échec de traduction fatal, garde contre la double exécution, une seule mise à jour de la ligne d'état, ligne d'état sans retour en colonne 0, libellé figé) font aussi échouer la suite. Le fichier `http-auth` a été vérifié pendant son écriture par des mutations ponctuelles (sonde, remise en état, droits, échappement curl), non comptées ici.
- Bugs exposés, marqués `casBug()` (signalés sans faire échouer la suite, qui échoue s'ils disparaissent) : voir « Bugs connus » en fin de document.

## Fonctions

| Fonction | Unitaire | Reste à l'intégration | Intégration |
|---|---|---|---|
| `transferProjectRoot` | `environnements` | | Tous (indirect) |
| `transferAliases` | `environnements` | | `30-db-push` (environnement inconnu) |
| `transferResolveEnv` | `environnements` | | `30-db-push` (alias inconnu, `local` refusé en destination) |
| `transferEnvLabel` | `environnements` | | Tous (messages vérifiés) |
| `transferSameServer` | `environnements` | | `30-db-push`, `40-uploads-push` (staging et recette sur le même compte) |
| `transferIsLocalEndpoint` | `environnements` | | `10-db-pull`, `30-db-push`, `40-uploads-push` (local ↔ distant) |
| `transferLegacyRunApi` | `execution` | | Tous, sous Deployer 7 et 8 (matrice) |
| `transferExec` | `execution` | Paramètres positionnels réellement acceptés par `run()` de Deployer 8 sur SSH | Tous, sous Deployer 7 et 8 (matrice) |
| `transferRun` | `execution` | Exécution SSH réelle | Tous |
| `transferWpRun` | `execution` | `cd {{current_path}}` réel, pipes et `pipefail` sur le serveur | Tous |
| `transferTest` | `execution` | | `40-uploads-push`, `60-roles` (`roles:status`) |
| `transferLocalSite`, `transferUseLocalSite`, `transferValidateLocalEnv`, `transferLocalEnv`, `transferLocalEnvPrefix` | `site-local` (échappement vérifié par bash) | Variables qui l'emportent réellement sur le `.env` | `90-site-local` |
| `transferWpBin` | `wp-cli`, `site-local` | | Tous |
| `transferWpServerBin` | `wp-cli` (phar, PATH, téléchargement) | Téléchargement réel du phar | Tous (WP-CLI dans le PATH) |
| `transferWpPreferProject` | `wp-cli` (exécution réelle : valeur calculée une fois, WP-CLI du projet ou phar selon la release, framework sans bundle, entrée standard et code de sortie transmis) | `boot-fs.php` d'un vrai WP-CLI de projet sur un serveur | Non couvert (pas de WP-CLI dans le vendor des projets de test) |
| `transferWpLastLine` | `wp-cli` | | `10-db-pull`, `30-db-push` (URLs lues) |
| `transferWpIsInstalled` | `wp-cli` | Sortie réelle de WP-CLI | `30-db-push`, `50-deploy` |
| `transferWpHasCommand` | `wp-cli` | `wp cli cmd-dump` réel, WP-CLI amputé de ses commandes | `10-db-pull`, `30-db-push` (WP-CLI complet seulement) |
| `transferWpMissingDiagnosis` | `wp-cli` | | non couvert (le premier déploiement s'arrête avant, faute de release en ligne) |
| `transferResolve` | `execution` | | `30-db-push` (commandes affichées résolues sur l'hôte) |
| `transferResolvePath` | `execution` | `$HOME` réel d'un `deploy_path` en `~/` | Tous (chemins absolus seulement, pas de `~/`) |
| `transferSize` | `execution` | | `20-uploads-pull`, `40-uploads-push` (indirect) |
| `transferTryLocally` | `execution` | | Tous (`bin/wp_local`) |
| `transferRunWatched` | `execution` (exécution réelle du code de sortie) | Affichage en temps réel au travers de SSH | `10-db-pull`, `30-db-push`, `50-deploy` (export, sauvegardes) |
| `transferWatchStart`, `transferWatchCommand`, `transferWatchScript` | `execution` (terminal simulé par un fichier, `ssh` simulé par un script) | Seconde session SSH, vrai terminal | Non couvert (pas de terminal) |
| `transferSshOptions` | `execution`, `rsync` | - | `20-uploads-pull` |
| `transferRsyncRunHost` | `rsync` | | `40-uploads-push` (même serveur), `41` (transit local) |
| `transferRsyncLineBuffered` | `rsync` | `rsync --help` d'un serveur réel | `40-uploads-push` (rsync 3.2 réel) |
| `transferRsyncCommand` | `rsync` | Options `-e` interprétées par rsync et ssh | `10`, `20`, `30`, `40` (vrai ssh `-e`) , `41` (deux serveurs, en deux rsync) |
| `transferRsyncPreview` | `rsync` (rsync 3 réel en local ; volume lu avec `--stats`) | Sens `<` d'un vrai push vers un serveur | `40-uploads-push` (comptes exacts, push `<`, `--checksum`, miroir), `41` (simulation depuis la copie locale) |
| `transferRsync` | `rsync` (rsync 3 réel en local) | Progression au travers de SSH | `10`, `20`, `30`, `40` (fichiers réellement transférés) |
| `transferStateFile` | `etat` | | Tous (`transfer-state.json` absent en fin de tâche) |
| `transferReadState` | `etat` | | `30-db-push` (nettoyage après échec) |
| `transferResetState` | `etat` | | Tous |
| `transferRegisterWorkdir` | `etat` | | `30-db-push`, `40-uploads-push` |
| `transferWorkdir` | `etat` (purge réelle en local) | Création et purge sur le serveur | `10`, `20`, `30`, `40` (aucun répertoire résiduel, local et distant) |
| `transferConfirm` | `environnements` | Question posée par le worker et proxifiée vers le master | `10`, `20`, `30` (réponses par stdin, Entrée, `-n`, EOF) |
| `transferConfirmDiskUsage` | `environnements` | Idem | `20-uploads-pull` (oui, non, `-n`), `41` (transit refusé) |
| `transferReuseLocalArchive` | `etat` (gzip -t réel, hôte au nom voisin) | | `10-db-pull` (réutilisé, tronqué, fenêtre 0), `20-uploads-pull`, `70-collations` |
| `transferChoice` | `environnements` | Idem `transferConfirm` | `40-uploads-push` (stratégie), `31` (`Select hosts`) |
| `transferIsProtected` | `environnements` | | `30`, `40` (production), `61` (repli) |
| `transferConfirmDestination` | `environnements` | Idem `transferConfirm` | `30-db-push`, `40-uploads-push` (saisie fausse, alias, `-n`, EOF) |
| `transferSelectEnvs` | `environnements` | Sélecteur d'hôtes de la ligne de commande | `30-db-push` (sélecteur = destination, `--from` exigé en `-n`), `31` (sélecteur requis, comme le dit le README) |
| `transferAskUploadsStrategy` | `environnements` | | `40-uploads-push` (question, option, option invalide) |
| `transferSiteUrl` | `wp-cli` | `WP_HOME` et option `home` réels | `10`, `30` (`WP_HOME` réel) |
| `transferLocalConfigValue`, `transferHasLocalSites`, `transferCheckLocalSite`, `transferCreateDatabaseHint` | `site-local` (base ou URL inattendue, illisible, base absente, hors DDEV) | Base réellement absente | `90-site-local` |
| `transferSearchReplaceSteps` | `search-replace` | | `10-db-pull`, `30-db-push` (deux passes, https → http) |
| `transferDbRows` | `search-replace` | Requête réelle par `wp db query` | `60-roles`, `80-multisite` |
| `transferMultisiteSites` | `multisite` | Tables `site`, `blogs`, `domain_mapping` réelles | `80-multisite` (sans `domain_mapping`) |
| `transferMultisiteBase` | `multisite` | `DOMAIN_CURRENT_SITE` réel | `80-multisite` |
| `transferIsDomain` | `multisite` | | `80-multisite` (saisie libre) |
| `transferDdevHostnames` | `multisite` | | Non couvert (hors DDEV) |
| `transferDdevRoutes` | `multisite` | | Non couvert (hors DDEV) |
| `transferMultisiteTarget` | `multisite` | | `80-multisite` (réseau, sous-domaine, blog avant import, saisie libre ; pas le choix local) |
| `transferMultisiteSearchReplaceSteps` | `multisite` | | `80-multisite` |
| `transferSearchReplace` | `search-replace` | | `10`, `30`, `80` |
| `transferSearchReplaceRun` | `search-replace` | `wp search-replace` réel (sérialisé, mémoire) | `10-db-pull` (sérialisé, JSON, e-mail, `*_wf*` exclue), `30` (refus) |
| `transferDbExport` | `base` | Export réel | `10`, `30` |
| `transferDbBackup` | `sauvegardes` | Export réel conservé | `30-db-push`, `50-deploy` (contenu du dump vérifié) |
| `transferBackupRelease` | `sauvegardes` (liens réels en local) | Liens `release` et `current` pendant un vrai `dep deploy` | `50-deploy` (avant-release et release) |
| `transferRotateBackups` | `sauvegardes` (fichiers réels en local) | | `50-deploy` (`transfer_backup_keep` = 2, dumps d'avant import gardés) |
| `transferBackupWithRelease` | `sauvegardes` | | `50-deploy`, `51-deploy-premier` (aucune release : avertissement) |
| `transferSupportedCollations` | `base` | `SHOW COLLATION` d'un vrai MariaDB ou MySQL | `70-collations` (MariaDB 10.11) |
| `transferDumpCollations` | `base` (gunzip, grep et sed réels) | | `70-collations` |
| `transferCollationCharsets` | `base` | | `70-collations` (indirect) |
| `transferCollationFallback` | `base` | | `70-collations` (`utf8mb4_0900_ai_ci` → `utf8mb4_unicode_ci`) |
| `transferImportHooks` | `base` | Commandes du projet réelles | `30-db-push` (avant, après, échec qui annule) |
| `transferDbDropTables` | `base` (installé, base vide, tables restantes, préfixe illisible) | `DROP TABLE` réel sur une base partielle | |
| `transferDbImportProbe` | `base` (sonde réussie, en échec, commande en échec) | Client mysql réel | Indirect (`10`, `30` : sonde réussie) |
| `transferDbBinaryModeUnsupported` | `base` | Message d'un vrai client mysql 5.5 | Non couvert (MariaDB 10.11 connaît `--binary-mode`) |
| `transferDbImportMode` | `base` (import, repli sondé, repli impossible, autre cause : rien de supprimé ; repli réel par `wp db query`) | WP-CLI 3 face à un vrai client mysql 5.5 | Non couvert (client récent sur les serveurs de test) |
| `transferDbImport` | `base` (pipefail réel, sonde d'import avant la suppression) | `wp db clean` et import réels, `--fix-collations` sur un vrai dump MySQL 8 | `10`, `30`, `70` (refus sans rien supprimer, `--fix-collations`) |
| `transferFaviconFiles` | `uploads` | Métadonnées réelles | `20-uploads-pull` |
| `transferPullFavicon` | `uploads` | rsync réel depuis le serveur | `20-uploads-pull` (base locale, repli distant, fichier absent, refus) |
| `transferMinimalRsyncOptions` | `uploads` | | Non couvert |
| `transferPullMinimal` | `uploads` (rsync 3 réel en local : exclusions, plafond, volume annoncé) | rsync réel depuis le serveur, au travers de SSH | Non couvert |
| `transferHumanBytes` | `rsync` | | Non couvert |
| `transferProgressTtyOpen`, `transferProgressTtyClose` | `rsync` (terminal simulé par un fichier, terminal absent) | Vrai terminal sous `ddev` | Non couvert (pas de terminal) |
| `transferLocalUploads`, `transferWarnDefaultUploads` | `site-local` (extraction réelle dans un dossier absent) | | `90-site-local` |
| `transferUploadsPath` | `uploads` (liens réels en local) | `readlink -f` absent (repli `pwd -P`) | `20`, `40` (liens `current` et `shared` réels ; pas le repli `pwd -P`) |
| `transferFile` | `rsync` | Deux serveurs distincts | `30-db-push` (même serveur, serveurs distincts) |
| `transferDbSchemaVersions` | `wp-cli` | `wp eval` réel | `50-deploy` |
| `buildCheckRemoteCommit` | `build-check` (vrais dépôts git) | | `50-deploy` (branche, tag annoté, tag absent) |
| `buildCheckLocalCommit` | `build-check` (vrais dépôts git) | | Non couvert (`local_archive`) |
| `rolesCheckLocalFile` | `roles` | | `60-roles` (sans mu-plugin : aucune commande distante) |
| `rolesCheckLoaderPath` | `roles` | | `60-roles` (chargeur absent de la release) |
| `rolesCheckWarnLegacy` | `roles` | | `60-roles` |
| `rolesCheckParseData` | `roles` | | `60-roles` (déclaration exécutable refusée, non exécutée) |
| `rolesCheckParseValue` | `roles` (par `rolesCheckParseData`) | | `60-roles` (indirect) |
| `rolesCheckUnquote` | `roles` | | `60-roles` (indirect) |
| `rolesCheckDeclarationErrors` | `roles` | | `60-roles` (déclaration invalide) |
| `rolesCheckExpected` | `roles` | | `60-roles` |
| `rolesCheckCommittedCopy` | `roles` (vrai dépôt git) | | `60-roles` (HEAD, fichier jamais commité) |
| `transferHostEnvironmentValues` | `roles` (grep et sed réels, `WP_HOME` compris), `http-auth` (indirect) | `shared/.env` sur le serveur | `61-roles-environnements` (13 variantes de `shared/.env`) |
| `transferHostEnvValues` | `roles` (par `transferHostEnvironmentValues`), `http-auth` (variable de `env()` lue pour de vrai, lecture en échec) | `shared/.env` sur le serveur | `61-roles-environnements` (indirect) |
| `transferEnvironmentType` | `roles`, `http-auth` (par `httpAuthProductionRefusal`) | | `61-roles-environnements` |
| `rolesCheckHostRoles` | `roles` | Options sérialisées réelles en `HEX()` | `60-roles` (vraies options sérialisées) |
| `rolesCheckDiff` | `roles` | | `60-roles` (rôle en trop, cap retirée) |
| `httpAuthBlock` | `http-auth` (IP contrôlées une à une ; derrière un proxy : `Require expr` sur le dernier `X-Forwarded-For`, adresse partielle et masque nul refusés) | Bloc interprété par un vrai Apache 2.4 (`RequireAny`, `Require expr`, `-R`). Vérifié à la main le 30/11/2026 sur Apache 2.4.71 : en-tête forgé en tête refusé, proxy en adresse ou en réseau | Non couvert (pas encore de scénario `90-http-auth`) |
| `httpAuthSplitBlock` | `http-auth` (par `httpAuthRemoveBlock`, `httpAuthInsertBlock`, `httpAuthBlockIps` et les tâches) | | Non couvert (pas encore de scénario `90-http-auth`) |
| `httpAuthRemoveBlock` | `http-auth` | | Non couvert (pas encore de scénario `90-http-auth`) |
| `httpAuthInsertBlock` | `http-auth` (CRLF, sans saut final) | | Non couvert (pas encore de scénario `90-http-auth`) |
| `httpAuthBlockIps` | `http-auth` (`Require ip`, et lignes `X-Forwarded-For` derrière un proxy) | | Non couvert (pas encore de scénario `90-http-auth`) |
| `httpAuthGeneratePassword` | `http-auth` | | Non couvert (pas encore de scénario `90-http-auth`) |
| `httpAuthAskPassword` | `http-auth` (saisie scriptée) | Saisie masquée réelle, proxifiée vers le master et rognée par Symfony | Non couvert (pas encore de scénario `90-http-auth`) |
| `httpAuthValidUser` | `http-auth` | | Non couvert (pas encore de scénario `90-http-auth`) |
| `httpAuthHtpasswdLine` | `http-auth` (`password_verify()`) | Hash accepté par un vrai Apache (`mod_authn_file`) | Non couvert (pas encore de scénario `90-http-auth`) |
| `httpAuthHtpasswdUser` | `http-auth` | | Non couvert (pas encore de scénario `90-http-auth`) |
| `httpAuthProductionRefusal` | `http-auth` | | Non couvert (pas encore de scénario `90-http-auth`) |
| `httpAuthGuard` | `http-auth` | `shared/.env` sur le serveur | Non couvert (pas encore de scénario `90-http-auth`) |
| `httpAuthHtaccessPath` | `http-auth` (liens réels en local, `~/`) | `readlink -f` et repli `pwd -P` sur le serveur | Non couvert (pas encore de scénario `90-http-auth`) |
| `httpAuthReadFile` | `http-auth` (aller-retour réel en local) | `base64` du serveur au travers de SSH | Non couvert (pas encore de scénario `90-http-auth`) |
| `httpAuthWriteFile` | `http-auth` (aller-retour réel en local) | Écriture, `chmod` et `mv` sur le serveur | Non couvert (pas encore de scénario `90-http-auth`) |
| `httpAuthHttpStatus` | `http-auth` (curl simulé, `-q` en tête, fichier `-K` réel) | Vraie réponse HTTP d'un site protégé | Non couvert (pas encore de scénario `90-http-auth`) |
| `httpAuthProbe` | `http-auth` (fichiers réels en local, curl simulés ; IPv4 et IPv6, famille absente, sortie qui n'est pas une IP, doublon ; derrière un proxy : IP lues dans `X-Forwarded-For`, vue du poste local) | Vrai Apache (401), serveur qui ignore le `.htaccess` (200), directives refusées (500), IP vues pour le serveur en IPv4 et en IPv6, `X-Forwarded-For` d'un vrai proxy | Non couvert (pas encore de scénario `90-http-auth`) |
| `httpAuthProbeIndex` | `http-auth` (exécuté pour de vrai par PHP : en-tête forgé, sans en-tête) | | Non couvert (pas encore de scénario `90-http-auth`) |
| `httpAuthProbeSeen` | `http-auth` (deux lignes, CRLF, valeur qui n'est pas une IP, sortie vide) | | Non couvert (pas encore de scénario `90-http-auth`) |
| `httpAuthProxyRefusal` | `http-auth` (proxy non déclaré, mal déclaré, sans `X-Forwarded-For`, même réseau, sans vue du poste local) | | Non couvert (pas encore de scénario `90-http-auth`) |
| `httpAuthIpMatches` | `http-auth` (adresse exacte, réseaux IPv4 et IPv6, formes non reconnues) | | Non couvert (pas encore de scénario `90-http-auth`) |
| `httpAuthLegacyDefinition` | `http-auth` (formes reconnues, commentaires, autres constantes, définition incomplète ou sur plusieurs lignes, dernière définition) | | Non couvert (pas encore de scénario `90-http-auth`) |
| `httpAuthLegacyEnvState` | `http-auth` (conversions d'oscarotero/env 2.1, `no`, `off`, `(false)` et `empty` actifs, défaut littéral après `??`) | | Non couvert (pas encore de scénario `90-http-auth`) |
| `httpAuthLegacyProvider` | `http-auth` (fichiers réels en local : paquet absent, ordre application puis environnement, `WP_ENV` absent ou vide (`production.php`) ou invalide, `env()` ; racine `{{release_path}}`, lecture en échec simulée) | Release d'un vrai projet Horizon au travers de SSH | Non couvert (pas encore de scénario `90-http-auth`) |
| `httpAuthFileMode` | `http-auth` (par les tâches : droits conservés) | `stat` GNU ou BSD du serveur | Non couvert (pas encore de scénario `90-http-auth`) |
| `httpAuthPasswordAsker` | `http-auth` | | Non couvert (pas encore de scénario `90-http-auth`) |
| `transferDeployHook` | `assets` (arbre réel de `recipe/common.php`, deploy.php types chargés dans un autre processus) | | Non couvert |
| `assetsBuildTheme` | `assets` (sans `theme`, sans `package.json`, chemin qui remonte) | | Non couvert |
| `assetsBuildCheckRelative` | `assets` | | Non couvert |
| `assetsBuildPackageManager` | `assets` (npm, yarn, pnpm, aucun, plusieurs) | | Non couvert |
| `assetsBuildInstallCommand` | `assets` (par lockfile, surcharge, surcharge vide) | Vrais `npm ci`, `yarn` et `pnpm` | Non couvert |
| `assetsBuildScript` | `assets` (ordre de priorité, aucun script, JSON invalide, surcharge) | | Non couvert |
| `assetsBuildManifest` | `assets` | | Non couvert |
| `assetsBuildDir` | `assets` (public/build, repli, aucun ou plusieurs candidats, vide, sans manifeste, clé explicite) | | Non couvert |
| `assetsBuildStepScript` | `assets` | | Non couvert |
| `assetsBuildStep` | `assets` (exécution réelle : terminal simulé par un fichier, au moins 3 mises à jour par étape avec le bon libellé, couleurs et retours chariot retirés, pourcentage repris, compteur de paquets, échec avec sortie complète, sans terminal ; vrai `dep` sous pseudo-terminal (`script`) : mises à jour relayées par le maître de Deployer sans ligne accolée) | Vrais Vite, webpack et npm ; vrai terminal sous `ddev deployer` | Non couvert |
| `assetsBuildRun` | `assets` (exécution réelle avec un faux npm : archive vérifiée et supprimée, envoi et extraction simulés, droits ; build en échec et build sans manifeste sans aucune commande distante ; build déjà fait) | Envoi rsync et extraction sur un vrai serveur | Non couvert |
| `languageUpdateIsLocale` | `traductions` | | Non couvert |
| `languageUpdateLocales` | `traductions` (détection, lignes parasites, `en_US`, clé) | `wp language core list` réel | Non couvert |
| `languageUpdateCommands` | `traductions` | | Non couvert |
| `languageUpdateRun` | `traductions` (release, Gravity Forms, échec d'une commande, WordPress non installé, langue illisible) | Téléchargements réels depuis wordpress.org et TranslationsPress | Non couvert |

## Tâches et réglages calculés

| Élément | Unitaire | Reste à l'intégration | Intégration |
|---|---|---|---|
| `db:pull` | `taches` (hôte `localhost()`) | SSH, WP-CLI et base réels | `10-db-pull`, `70-collations` |
| `uploads:pull` (et `--favicon-only`, `--minimal`) | `taches` (hôte `localhost()`) | Idem, extraction réelle | `20-uploads-pull` |
| `db:push` | `taches` (hôte `localhost()`) | Deux serveurs distincts, base réelle | `30-db-push`, `80-multisite`, `31` (forme documentée) |
| `uploads:push` | `taches` (rsync réel vers un hôte `localhost()`) | Deux serveurs distincts (transit local) | `40-uploads-push`, `41` (deux serveurs distincts) |
| `transfer:cleanup` | `etat` (suppression réelle en local) | | `10`, `20`, `30`, `40` (après succès et après échec) |
| `build:check` | `build-check` (vrais dépôts git) | Avant un vrai `dep deploy` | `50-deploy` |
| `db:backup`, `deploy:db-backup` | `sauvegardes` | Avant `deploy:symlink` d'un vrai déploiement | `50-deploy`, `51-deploy-premier` (aucune release : avertissement) |
| `wp:update-db` | `wp-cli` | Après `deploy:success` d'un vrai déploiement | `50-deploy` (oui, non, `-n`, EOF, manuel, désarmée) |
| `roles:check` | `roles` | | `60-roles`, `61-roles-environnements` |
| `roles:status` | `roles` | Commande du mu-plugin réelle | `60-roles` (`up_to_date`, `pending`, invalide, chargeur absent) |
| `http-auth:setup` | `http-auth` (fichiers réels en local, curl simulés ; provider HttpLogin actif ou illisible, chemin réel du `.htaccess` en `-n`) | Sonde, `curl` et Apache réels ; question proxifiée vers le master | Non couvert (pas encore de scénario `90-http-auth`) |
| `http-auth:update` | `http-auth` (fichiers réels en local, curl simulés) | Idem, nouveaux identifiants vérifiés par un vrai Apache | Non couvert (pas encore de scénario `90-http-auth`) |
| `http-auth:remove` | `http-auth` (fichiers réels en local) | Site réellement déprotégé | Non couvert (pas encore de scénario `90-http-auth`) |
| `deploy:http-auth` | `http-auth` (fichiers réels en local ; avertissement de double authentification lu dans la release déployée, détection en échec) | Avant `deploy:symlink` d'un vrai déploiement, `.htaccess` versionné ou partagé | Non couvert (pas encore de scénario `90-http-auth`) |
| `http_auth`, `http_auth_user`, `http_auth_realm`, `http_auth_htaccess`, `http_auth_htpasswd`, `http_auth_bcrypt_cost`, `http_auth_except_paths`, `http_auth_allow_ips` | `http-auth` (défauts, surcharges par hôte) | | Non couvert (pas encore de scénario `90-http-auth`) |
| `npm:install-and-build`, `deploy:assets-build` | `assets` (inerte par défaut, invocation sur activation, `build_check` désactivé signalé, accroche du projet respectée) | Dans un vrai `dep deploy` | Non couvert |
| `deploy:language`, `deploy:language-update` | `traductions`, `assets` (accroche du projet respectée) | Idem | Non couvert |
| `assets_build*`, `language_update*` | `declarations` (défauts, clés de détection non définies) | | Non couvert |
| Points d'accroche et `fail()` | `declarations` | Ordre d'exécution réel dans `dep deploy` | `60-roles` (ordre réel dans `dep deploy`), `30` (`fail()`) |
| Options, défauts, marqueur de version | `declarations` | | Indirect (`--strategy`, `--checksum`, `--fix-collations`, `--favicon-only`, `--from`, `--to` ; `--minimal` non couvert) |
| `bin/wp_local`, `bin/wp`, `transfer_wp_prefer_project` | `wp-cli` | Téléchargement réel du phar | Tous (WP-CLI dans le PATH ; pas de téléchargement du phar) |
| `transfer_protected`, `transfer_local_tmp_dir` | `environnements`, `declarations` | | `30`, `40`, `61` |
| `build_check_paths`, `roles_check_file` | `build-check`, `roles` | | `50-deploy`, `60-roles` (valeurs par défaut) |

## Bugs corrigés

Trouvés par les tests et corrigés en 1.9.0. Leurs tests sont devenus des cas ordinaires.

1. **Deployer 8 : `Host::connectionOptionsArray()` n'existe plus.** Deployer 8 l'a renommée `connectionOptions()`. `transferRsyncCommand()` l'appelait dès qu'une extrémité était distante : sous Deployer 8, `db:pull`, `uploads:pull` (y compris `--favicon-only`), `db:push` et `uploads:push` vers ou depuis un serveur SSH s'arrêtaient sur « Call to undefined method ». Le recipe appelle désormais la méthode disponible. Tests : `rsync` (deux cas) et `uploads` (un cas).
2. **Multisite en local : défaut d'`askChoice()` invalide.** `transferMultisiteTarget()` passait une liste indexée et, comme défaut, la valeur « (laisser tel quel) » au lieu de sa clé : Deployer levait « Default choice is not available », et un `db:pull` interactif d'un multisite sous DDEV s'arrêtait après l'import dès qu'un domaine n'avait pas de correspondance unique parmi les hostnames DDEV. Les choix sont désormais indexés par leur valeur. Test : `multisite`.
3. **`uploads:push` entre deux serveurs distincts était inutilisable.** La simulation lançait un rsync direct entre les deux serveurs, avant la branche de transit par le local, et échouait sur « rsync direct impossible entre deux serveurs distincts ». Désormais, la copie de transit vers le local (après confirmation du volume) précède la simulation, faite entre cette copie et la destination ; la confirmation de la destination vient ensuite, et un refus supprime la copie locale. Scénario : `41-uploads-push-serveurs-distincts`.
4. **Le tout premier déploiement échouait.** `deploy:db-backup` lançait WP-CLI dans `{{current_path}}`, qui n'existe pas avant la première bascule. Sans release en ligne, la sauvegarde est maintenant sautée avec un avertissement, comme l'annonçait le README. Scénario : `51-deploy-premier`.
5. **Documentation des push.** `dep db:push --from=X --to=Y` sans sélecteur fait poser « Select hosts » par Deployer, et échoue en `-n`. Le README, l'en-tête du recipe et les descriptions des tâches donnent désormais la forme `dep db:push <hôte> --from=X`. Scénario : `31-push-sans-selecteur`.
6. **`roles:check` ne lisait pas `shared/.env` avec un `deploy_path` en `~/`** (corrigé en 1.9.1, trouvé sur une vraie préprod). Le chemin était mis entre apostrophes sans développer `~`, donc le fichier n'était jamais trouvé : « WP_ENV introuvable », puis repli sur `transfer_protected`. Le chemin passe désormais par `transferResolvePath()`. Test : `roles` (« deploy_path en « ~/ » »), qui échoue sur la 1.9.0.
