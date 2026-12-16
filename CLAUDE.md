# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Nature du dépôt

Bibliothèque Composer d'un seul fichier : `recipe/horizon-transfer.php`, un recipe [Deployer](https://deployer.org) 7.4+ et 8 pour les projets WordPress Horizon (Bedrock + Sage + Acorn). Il ajoute quatre tâches — `db:pull`, `uploads:pull`, `db:push`, `uploads:push` — qui déplacent base de données et uploads entre environnements (`uploads:pull --minimal` : rsync direct sans les fichiers lourds ni les dossiers listés dans `uploads_pull_minimal_exclude`, favicon toujours compris), plus des tâches greffées sur `dep deploy` : `build:check` et `roles:check` avant `deploy`, `db:backup` avant `deploy:symlink`, `wp:update-db` et `roles:status` à `deploy:success`. Les deux tâches `roles:*` ne servent qu'aux projets dotés du mu-plugin `adeliom-roles` et sont inertes ailleurs. Trois tâches manuelles gèrent l'authentification HTTP Apache des préproductions (bloc `.htaccess` + `.htpasswd`) : `http-auth:setup`, `http-auth:update` et `http-auth:remove`. La tâche cachée `deploy:http-auth` réinjecte le bloc avant `deploy:symlink`. `http-auth:setup` et `deploy:http-auth` sont inertes sans `http_auth: true` dans l'inventaire de l'hôte.

Pas de `vendor/` requis pour lire ou modifier le code : aucune dépendance n'est utilisée à l'exécution en dehors de Deployer lui-même, qui fournit l'environnement d'exécution. Pas de linter configuré. Les tests, eux, chargent le vrai Deployer (`composer install` d'abord). Toutes les fonctions et tâches du recipe ont des tests unitaires (`tests/unit/`, lancés par `php tests/run.php`), exécutés par GitHub Actions (`.github/workflows/tests.yml`) à chaque push sur `main` et à chaque PR, sur PHP 7.4 à 8.4 avec Deployer 7 et sur PHP 8.3 et 8.4 avec Deployer 8. `tests/COUVERTURE.md` indique, fonction par fonction, le fichier qui la couvre et ce qui ne se vérifie qu'en intégration.

## Commandes

```bash
php -l recipe/horizon-transfer.php
composer install                     # Deployer, requis par les tests
php tests/run.php                    # tests unitaires (tests/unit/*.test.php)
php tests/run.php rsync roles        # seulement tests/unit/rsync.test.php et roles.test.php
composer validate
```

Les tests unitaires chargent `recipe/common.php` de Deployer puis le recipe entier, comme un `deploy.php` ; seuls le client SSH et l'exécuteur local sont remplacés par l'enregistreur `Shell` de `tests/unit/bootstrap.php`. Un cas (`cas()`) déclare ses hôtes (`hote()`, `hoteLocal()` pour un hôte `localhost()`), pose les réponses aux commandes (`Shell::quand(motif, réponse)`), fournit options et réponses aux questions (`entree()`), puis vérifie les commandes envoyées (`uneCommande()`, `aucuneCommande()`) et la sortie (`sortie()`). Chaque cas a un hôte courant et une racine de projet (`DEPLOYER_ROOT`) neufs. `Shell::$reel = true` exécute pour de vrai, avec bash, les commandes sans réponse posée : à réserver aux dossiers temporaires (`dossierTemporaire()`). Les cas qui demandent rsync 3 ou git sont sautés sans eux. Un bug connu du recipe se marque `casBug()` : signalé sans faire échouer la suite, qui échoue en revanche dès qu'il ne se reproduit plus. Toute nouvelle fonction ou tâche ajoute ses cas dans le fichier de son domaine et sa ligne dans `tests/COUVERTURE.md`. `HORIZON_TESTS_VENDOR` désigne un autre `vendor/` (autre version de Deployer), `HORIZON_TESTS_RECIPE` une copie modifiée du recipe (vérifier qu'une mutation casse la suite). Les fixtures sont fictives (dépôt public : aucune donnée de client).

Le reste de la validation se fait **depuis un projet Horizon consommateur** : y déclarer le dépôt en `repositories` (type `path` vers ce clone pendant le développement), puis exécuter les tâches (`dep db:push <hôte> --from=…`). Les scripts les plus fragiles (lecture de la progression `rsync`, propagation des codes de sortie, résolution des symlinks) sont exécutés pour de vrai par les tests unitaires, mais en local seulement : leur comportement au travers de SSH ne s'observe que là.

Ajouter `-n` pour le mode non interactif (aucune écriture n'est alors effectuée) et `-vvv` pour voir les commandes shell générées.

## Versionnage

Composer résout ce paquet **par tags git** (dépôt public, mais hors Packagist). Toute modification publiée implique donc :

1. bumper `HORIZON_TRANSFER_RECIPE` (`recipe/horizon-transfer.php`), qui sert de marqueur de version testable depuis un `deploy.php` ;
2. créer le tag git correspondant.

Sans tag, un `composer update` chez le consommateur ne voit rien.

Commits en français, format conventionnel (`feat:`, `docs:`).

## Architecture

### Un fichier, des fonctions globales, `require_once` obligatoire

Tout vit dans le namespace `Deployer` sous forme de fonctions globales préfixées `transfer*`. Il n'y a pas d'autoloading : le consommateur fait un `require_once` du chemin dans `vendor/`. Le `require_once` n'est pas une précaution de style — PHP déclare les fonctions d'un fichier inclus **dès sa compilation**, donc un second `require` est une erreur fatale de redéclaration qu'aucun garde-fou à l'exécution (`if (defined(…)) return;`) ne peut intercepter. C'est aussi la raison pour laquelle il ne faut jamais ajouter de garde runtime au début du fichier : il donnerait une fausse impression de sûreté.

Corollaire : les `set()` de ce fichier sont des **défauts**. Le consommateur surcharge en redéfinissant après le `require_once`.

### L'abstraction centrale : `?Host $env`, où `null` signifie « local »

Toutes les fonctions de plomberie prennent un `?Host` et se comportent de façon identique en local et en distant :

| Fonction | Rôle |
|---|---|
| `transferRun` | `runLocally()` si `null`, sinon `run()` dans `on($env, …)` |
| `transferWpRun` | idem mais dans `within('{{current_path}}')` côté distant, pour que WP-CLI trouve le site |
| `transferTest` | test shell renvoyant un booléen |
| `transferResolve` | résout les `{{placeholders}}` **dans le contexte de l'hôte visé** |
| `transferSize`, `transferRunWatched`, `transferRsync` | opérations concrètes bâties sur les précédentes |

**Jamais d'appel direct à `run()` / `runLocally()` avec un tableau d'options** : Deployer 8 a remplacé ce tableau par des paramètres nommés (`$cwd` en second argument, d'où une TypeError), et les paramètres nommés sont inutilisables ici (PHP 7.4). Tout passe par `transferExec()`, qui prend les options au format Deployer 7 (`timeout`, `real_time_output`), détecte l'API par réflexion (`transferLegacyRunApi()`) et appelle Deployer 8 en positionnel. Une nouvelle option doit y être traduite, faute de quoi elle est refusée. Un `runLocally()` sans options reste compatible tel quel.

**Règle à respecter systématiquement :** toute lecture de configuration ou résolution de placeholder concernant un environnement doit passer par `transferResolve($env, …)` ou un bloc `on($env, …)`. Hors contexte, `{{bin/wp}}` serait résolu contre l'hôte *courant* — non seulement faux, mais générateur d'un appel SSH parasite, sa valeur étant calculée par une closure qui teste la présence du binaire.

`transferResolveEnv()` n'utilise volontairement pas `host()`, qui *crée* un hôte pour un alias inconnu : une faute de frappe passerait inaperçue et la tâche tournerait dans le vide.

### Un site local par hôte : `transfer_local_env` et `transfer_local_uploads_path`

`null` désigne le local, mais pas lequel. Quand un code sert plusieurs sites, chaque hôte déclare le sien. Invariants :

- **Sans ces clés, rien ne change** : ni commande, ni sortie.
- **Hôte de référence.** Chaque tâche de transfert appelle `transferUseLocalSite()` au début : la source d'un pull, la destination d'un push depuis le local (`--to` compris, d'où un paramètre et pas `currentHost()`), `null` entre deux hôtes distants. Les réglages y sont lus et validés une fois. Une nouvelle tâche qui touche au local doit l'appeler aussi.
- **Injection en un seul point** : `transferWpBin(null)` préfixe `env NOM='valeur' …`. Ne jamais écrire `{{bin/wp_local}}` ailleurs, sauf pour chercher le binaire (`command -v`). `env` et non une affectation nue, que `ddev exec` n'accepte pas. Dossier des uploads : `transferLocalUploads()`, jamais `get('uploads_path')` pour le local.
- **Contrôle avant écriture** : `transferCheckLocalSite()` compare `DB_NAME` et `WP_HOME` lus par WP-CLI aux valeurs déclarées, puis sonde la base. Écart ou base muette : exception. Appelé avant la question d'import de `db:pull`, et avant tout export de `db:push` depuis le local (sinon la base d'un site partirait sur le serveur d'un autre). Le recipe ne crée jamais de base.
- **Un `uploads:push` ne crée jamais le dossier local** : vide, en miroir, il viderait le distant.
- **Réutilisation** : `transferReuseLocalArchive()` écarte `db-prod-b-<date>` pour l'hôte `prod`.

### État de nettoyage persisté sur disque

Deployer exécute chaque tâche dans un **processus distinct**. Une tâche enregistrée via `fail()` ne voit donc aucune variable statique de la tâche qui a échoué. La liste des répertoires de travail à supprimer est pour cette raison écrite dans `<racine projet>/.dep/transfer-state.json` (`transferRegisterWorkdir` / `transferReadState` / `transferResetState`), ce qui permet aussi de nettoyer un hôte source absent du sélecteur.

Chaque tâche commence par `transferResetState()` et se termine par `invoke('transfer:cleanup')`, plus un `fail('<tâche>', 'transfer:cleanup')` en fin de fichier. Toute nouvelle tâche créant un répertoire de travail doit suivre ce triptyque. `wp:update-db` n'en crée aucun et n'y est donc volontairement pas soumise.

### Les points d'accroche dans le flux de déploiement

Ce fichier modifie `dep deploy` aux endroits suivants, chacun avec son garde-fou (`set(…, true)`) et un test d'existence de la tâche cible avant de poser le hook :

- `before('deploy', 'build:check')` (`build_check`) : les assets sont buildés sur la machine qui déploie, donc le commit local (`git rev-parse HEAD`) doit être celui que le serveur clonera pour `{{target}}`, lu sur le dépôt distant (`git ls-remote {{repository}}`, tag annoté déréférencé via `^{}`), et `{{build_check_paths}}` doit être propre. Comparer des commits et non des noms de branche couvre les commits non poussés, les branches locales en retard et les têtes détachées de CI. Seuls les chemins listés sont vérifiés, pour tolérer une modification temporaire de l'inventaire.
- `before('deploy:symlink', 'deploy:db-backup')` (`transfer_backup_on_deploy`) : dump de la base nommé d'après la release (`<alias>-avant-release-<N>-<date>.sql.gz`), puis rotation à `transfer_backup_keep` dumps. Dernier moment où la base est celle de la release en ligne ; aucune question n'est posée, donc tenir le verrou ne pose pas de problème. Un échec d'export **doit** faire échouer le déploiement (avant la bascule, donc sans dommage) ; un échec de rotation non. Le numéro vient du lien `{{deploy_path}}/release` lu sur le serveur, pas de `{{release_name}}` (qui, réévalué hors de `deploy:release`, donnerait la release suivante). `deploy:db-backup` est la variante cachée qui lit le réglage ; `db:backup` l'ignore, pour rester lançable à la main.
- `before('deploy:symlink', 'deploy:http-auth')` (`http_auth`, faux par défaut et posé hôte par hôte dans l'inventaire), détaillé dans « Authentification HTTP ». Déclarée **après** `deploy:db-backup`, elle s'exécute **avant** elle, les `before()` s'empilant en tête.
- `before('deploy:symlink', 'deploy:assets-build')` (`assets_build`, faux par défaut), déclarée en dernier donc lancée en premier, et `before('deploy:symlink', 'deploy:language-update')` (`language_update`, faux par défaut), déclarée en premier donc lancée en dernier, après la sauvegarde (l'installeur de Gravity Forms charge l'extension sur la base en ligne). Détaillées dans la section Build des assets et traductions ci-dessous.
- `after('deploy:success', 'wp:update-db')` (`transfer_update_db`), détaillé ci-dessous.
- `before('deploy', 'roles:check')` et `after('deploy:success', 'roles:status')` (`roles_check`), détaillés dans « Rôles adeliom-roles ». Les `before()` s'empilent en tête (`array_unshift` dans `Task::addBefore()`) : `roles:check` est donc déclarée **avant** `build:check` pour s'exécuter après elle.

La rotation (`transferRotateBackups`) ne touche que les fichiers `<alias>-*release-*.sql.gz` : les dumps d'avant import (`db:push`, `wp:update-db`) ne sont jamais supprimés.

Le point d'accroche n'est pas interchangeable. `deploy:symlink` et `deploy:success` voient tous deux le symlink déjà basculé, mais la tâche pose une question : accrochée avant `deploy:unlock`, elle ferait attendre le verrou de déploiement, et un `Ctrl-C` sur la question laisserait le projet verrouillé. `deploy:unlock` lui-même est exclu pour une autre raison — c'est la commande qu'on lance à la main pour débloquer un déploiement interrompu, et une question sur la base y serait hors de propos. `deploy:success` clôt `deploy:publish`, est `->hidden()`, et n'est jamais atteinte par un déploiement en échec — celui-ci sort par `fail('deploy', 'deploy:failed')`, branche qui ne traverse pas `deploy:success`. Ne pas justifier cela par « `deploy:failed` est une tâche vide » : c'est vrai du `recipe/common.php` nu, mais la plupart des projets Horizon y accrochent `deploy:unlock` et de vraies actions de récupération — raison pour laquelle un échec de `wp:update-db` est rattrapé par un `try/catch` plutôt que propagé.

### Build des assets et traductions : `npm:install-and-build` et `deploy:language`

Les projets Horizon définissent déjà ces deux tâches dans leur `deploy.php`, sous ces noms, et les accrochent eux-mêmes. Vérifié dans les sources de Deployer 7.5 et 8.0 : un `task()` sur un nom existant garde le même objet `Task` et ne remplace que son corps (accroches, `hidden`, description conservés) ; `Task::addBefore()` ne dédoublonne pas, donc deux `before()` vers la même tâche la lancent deux fois. D'où les invariants :

- **Ne jamais accrocher `npm:install-and-build` ni `deploy:language` directement.** Le recipe accroche les tâches cachées `deploy:assets-build` et `deploy:language-update`, qui rendent la main sans rien faire ni afficher tant que leur clé vaut faux, puis appellent la tâche par `invoke()` (qui ne déclenche pas les accroches de la tâche invoquée).
- **Clé activée + accroche du projet = rien relancé.** `transferDeployHook()` parcourt l'arbre de `deploy` (avant, après, groupes) en lecture seule (pas `ScriptManager::getTasks()`, qui modifie les sélecteurs) ; si la tâche y est accrochée, avertissement et retour.
- **Aucune écriture sur le serveur avant le contrôle du build** (`assetsBuildDir()` : dossier présent, non vide, manifeste de `assets_build_manifests`). Pas de lecture des configs JavaScript (`vite.config.*`, `webpack.mix.js`) : décision du 10/12/2026, trop fragile. Thème : `{{theme}}` (ou `assets_build_path`), sans détection. `assets_build_install`, `assets_build_script` et `assets_build_dir` ne sont volontairement pas définies par le recipe : `has()` faux = détection, `''` a un sens (aucune installation, build déjà fait).
- **Étapes longues** (`assetsBuildStepScript()`) : commande en tâche de fond, sortie complète dans un fichier temporaire relu par `tail` (jamais de pipe sur la sortie de l'outil), ligne d'état sur le descripteur 3 de `transferProgressTtyOpen()`, code de sortie par `wait`. En échec, le journal est affiché en entier par `assetsBuildStep()`, puis supprimé dans un `finally`. Hors terminal, les outils (Vite, npm) n'émettent pas leur progression animée : la ligne montre l'étape, le temps et le nombre de dossiers de `node_modules`.
- **`deploy:language` : jamais d'échec du déploiement.** Lectures et commandes de langue avec `--skip-plugins --skip-themes` ; seul `GFForms::install_translations()` charge les extensions (après `plugin is-active gravityforms`). Locales : `language_update_locales`, sinon `wp language core list --status=active`.

### Rôles adeliom-roles : `roles:check` et `roles:status`

Le mu-plugin `adeliom-roles` (skill Adeliom `wordpress-remplacer-ure`) synchronise des rôles déclarés dans le code au chargement de WordPress. Il se compose d'un chargeur `mu-plugins/adeliom-roles.php` et d'un dossier `mu-plugins/adeliom-roles/` dont `roles.php` est la déclaration, pur fichier de données (`return array(...)`). En production, sa **première application seulement** est conditionnée à une empreinte (`expected`) : écart ⇒ synchro en attente. `roles:check` refait ce contrôle avant le déploiement ; `roles:status` affiche `wp adeliom-roles status` après.

Invariants :

- **Sans mu-plugin, rien.** `rolesCheckLocalFile()` (purement local) rend `null` si `roles_check` est faux ou si `{{roles_check_file}}` (défaut : `web/app/mu-plugins/adeliom-roles/roles.php`, ou `wp-content/…` s'il est le seul présent) n'existe pas dans le projet : aucune commande distante, aucune question, une ligne en `-v` au plus. Tout nouveau code des deux tâches doit rester derrière ce test. Seule exception, locale : `rolesCheckWarnLegacy()` avertit si l'ancien mu-plugin d'un seul fichier (moteur 1.x) est là à la place du dossier.
- **Lectures en SQL, jamais `wp option get`.** `--skip-plugins` ne retient pas les mu-plugins (vérifié : un `wp option get … --skip-plugins` applique la synchro). `rolesCheckHostRoles()` lit donc le préfixe par `wp config get table_prefix` puis les options `<préfixe>user_roles` et `adeliom_roles_state` par `transferDbRows()`, en `HEX()` pour échapper à l'échappement du client mysql. Désérialisation avec `allowed_classes => false`.
- **Même règle que le mu-plugin.** `applied_version` non vide ⇒ une ligne d'info, pas de comparaison. Sinon `rolesCheckDiff()` reproduit `Fingerprint::snapshot()` + `Fingerprint::diff()` du moteur 2.x : tous les rôles triés, caps surveillées seulement, cap absente = `null`, comparaison stricte. À garder alignée sur le moteur.
- **Déclaration jamais exécutée.** `roles.php` n'est **jamais** passé à `require`, `include` ou `eval` : `rolesCheckParseData()` / `rolesCheckParseValue()` / `rolesCheckUnquote()` reconstruisent la valeur à partir des jetons (`token_get_all()`) du texte lu une seule fois (pas de fenêtre entre contrôle et lecture). Grammaire : `<?php`, `return`, une valeur, `;`, fin ; valeur = `array(…)` ou `[…]` (clés chaîne ou entier, virgule finale permise), `T_CONSTANT_ENCAPSED_STRING` (échappements de PHP), entier décimal avec `-` éventuel, `true`/`false`/`null` ; espaces et commentaires ignorés. Tout autre jeton lève une exception : avertissement, pas de contrôle. Chaîne : préfixe binaire `b` ignoré, `\u{…}` vide, non fermé ou au-delà de U+10FFFF refusé (comme PHP et le lecteur du skill). La valeur lue est ensuite validée par `rolesCheckDeclarationErrors()` (règles de `Declaration` du moteur, à garder alignées) : déclaration invalide ⇒ `\DomainException`, avertissement « déclaration invalide, la synchro ne s'appliquera pas », jamais « conformes ». Une simple liste blanche de jetons suivie d'un `require` ne suffit pas (`'f'(…)`, `[…][0](…)`, `('f')(…)` n'utilisent que des chaînes et des parenthèses) : ne jamais y revenir.
- **Production au sens de WordPress, pas de l'alias.** `transferHostEnvironmentValues()` lit `WP_ENV`, `WP_ENVIRONMENT_TYPE` et `WP_HOME` dans `{{deploy_path}}/shared/.env` sur l'hôte (`grep`, lecture seule, première occurrence, valeur vide conservée ; fonction commune avec les tâches http-auth, qui en tirent l'URL du site) ; `transferEnvironmentType()`, fonction pure, normalise comme Bedrock puis `wp_get_environment_type()` : un `WP_ENVIRONMENT_TYPE` non vide l'emporte et vaut `production` s'il n'est pas valide (`production|staging|development|local`) ; sinon `WP_ENV` s'il est valide, sinon `production` (valeur vide ou non standard comprise : `WP_ENV=preprod` tourne en production pour WordPress et est contrôlé, avec une ligne d'information). Contrôle si le type est `production`, rien sinon (une `preprod` en `WP_ENV=staging` n'est pas contrôlée, une production peut s'appeler `live`). `null` (« introuvable ») seulement si aucune des deux variables n'existe dans le fichier (site non Bedrock, fichier absent) : repli sur `transferIsProtected()`, avec une ligne d'information « si cet hôte est la production ». Cette lecture reste derrière `rolesCheckLocalFile()` : sans mu-plugin, aucun appel au serveur.
- **Déclaration lue au commit `HEAD`** (`rolesCheckCommittedCopy()` : `git show HEAD:./roles.php` vers un fichier temporaire, supprimé après la lecture), celui que `build:check` compare à la cible déployée. Hors dépôt git ou fichier non commité : copie de travail, avec un avertissement.
- **Écart** : en interactif `askConfirmation('Continuer le déploiement ?', false)`, un « non » lève `error()` avant tout verrou ; en `-n`, avertissement et poursuite (décision du 09/11/2026). Sans TTY et sans `-n`, le défaut « non » arrête le déploiement. Une lecture en échec n'est qu'un avertissement.
- **`roles:status`** tourne sans `--skip-plugins` (la commande est déclarée par le mu-plugin ; son chargement applique la synchro si elle est due, comme la première requête). Présence du chargeur testée par `[ -f <dossier de roles_check_file>.php ]` (`rolesCheckLoaderPath()`, soit `mu-plugins/adeliom-roles.php`) dans la release, pas par `transferWpHasCommand()` : `wp cli cmd-dump` tourne avant le chargement de WordPress et ne voit jamais une commande de mu-plugin. `try/catch` et `|| echo` : jamais d'échec du déploiement.

### Authentification HTTP : `http-auth:*` et `deploy:http-auth`

Un bloc balisé protège chaque préproduction, en tête du `.htaccess` de la release (`http_auth_htaccess`). Ses marqueurs sont `# BEGIN Horizon HTTP auth` et `# END Horizon HTTP auth`. Les identifiants vivent dans un `.htpasswd` hors de la racine publique (`http_auth_htpasswd`). Aucune de ces tâches ne crée de répertoire de travail. Comme `wp:update-db`, elles ne suivent donc pas le triptyque de nettoyage.

Invariants :

- **Sans `http_auth`, rien.** `http-auth:setup` affiche la clé à poser, sans aucune commande distante. `deploy:http-auth` rend la main sans rien afficher ni appeler le serveur. `http-auth:update` et `http-auth:remove` partent de l'installation existante et ignorent le réglage `http_auth`.
- **Garde-fou production partagé avec `roles:check`.** `transferHostEnvironmentValues()` et `transferEnvironmentType()` sont communes. Elles s'appelaient `rolesCheckHostEnvironmentValues()` et `rolesCheckEnvironmentType()`, et la première lit aussi `WP_HOME`. `transferHostEnvironmentValues()` délègue à `transferHostEnvValues()`, qui lit n'importe quelle liste de variables de `shared/.env` par `grep`. `httpAuthProductionRefusal()`, fonction pure, refuse le type `production`, `WP_ENV=preprod` compris. Si le type est introuvable, elle refuse un hôte `transferIsProtected()`. `httpAuthGuard()` applique ce refus par `error()` pour `setup` et `update`. En production, `deploy:http-auth` avertit sans rien écrire et laisse le déploiement continuer. `remove` n'a pas de garde-fou.
- **Le mot de passe en clair n'entre dans aucune commande**, locale ou distante (`-vvv` les affiche). Le hash bcrypt est calculé en local (`httpAuthHtpasswdLine()`). Les fichiers partent en base64 (`httpAuthWriteFile()`). `httpAuthHttpStatus()` refuse des identifiants pour un hôte distant (`\LogicException`). En local, elle les passe à `curl -K` par un fichier `tempnam()` en `0600`, supprimé dans un `finally`. Symfony rogne la saisie masquée : les espaces de début et de fin sont perdus.
- **La sonde se nettoie seule.** `httpAuthProbe()` crée `horizon-http-auth-<12 hex>` sous la racine publique. Elle contrôle ce nom par regex avant le `rm -rf`. Elle supprime le dossier dans un `finally`, qui ne masque ni le résultat ni l'exception en cours. Codes : 401 = Apache applique le bloc, 200 = ignoré, 500 = refusé, autre = injoignable. Après un 401, le `.htaccess` de la sonde passe à `Require all granted`. Sinon, une authentification héritée d'un parent répondrait 401 à la place de l'`index.php`. Les IP du serveur sont ensuite lues par deux `curl` lancés depuis le serveur, `-4` puis `-6` : un serveur doté des deux familles s'adresse à lui-même par l'une ou l'autre selon le programme. Chaque sortie passe `FILTER_VALIDATE_IP`, une famille absente est ignorée, les doublons sont retirés. Le résultat porte `ips` (liste, vide si rien).
- **Reverse proxy : jamais son adresse en `Require ip`.** Derrière un proxy, Apache voit tous les visiteurs avec l'adresse du proxy. `httpAuthProbe()` fait donc afficher à son `index.php` (`httpAuthProbeIndex()`) `REMOTE_ADDR` puis le **dernier** élément de `X-Forwarded-For`, lus par `httpAuthProbeSeen()`, et interroge aussi cet `index.php` depuis le poste local (`local`). Sans `http_auth_proxy_ips`, les IP du serveur sont les `REMOTE_ADDR` ; avec, ce sont les `X-Forwarded-For`. `httpAuthProxyRefusal()`, fonction pure, refuse avant toute écriture si le poste local et le serveur ont le même `REMOTE_ADDR` sans proxy déclaré, si le poste ne passe par aucun proxy déclaré (`httpAuthIpMatches()`, adresse ou réseau « /longueur »), sans `X-Forwarded-For`, ou avec le même `X-Forwarded-For` que le serveur. Sans vue du poste local, pas de refus. Avec un proxy, `httpAuthBlock()` ne met que `127.0.0.1 ::1` en `Require ip`, et une ligne `Require expr "(-R '<proxy>' || …) && %{HTTP:X-Forwarded-For} =~ m#(^|,)[ ]*<ip>$#"` par IP autorisée : le dernier élément est celui qu'ajoute le proxy, un en-tête forgé par le client reste en tête (vérifié sur Apache 2.4.71 et derrière Traefik avec `forwardedHeaders.insecure=true`, qui conserve l'en-tête du client et ajoute la vraie IP en dernier). Seules des adresses complètes sont alors admises parmi les IP autorisées ; un masque nul est refusé dans `http_auth_proxy_ips` (Apache rejette `-R '0.0.0.0/0'` : 500). `httpAuthBlockIps()` relit aussi ces lignes, pour que `deploy:http-auth` reprenne les IP du serveur.
- **`AuthUserFile` = chemin vu par le serveur web.** `http_auth_htpasswd_web` (défaut `{{http_auth_htpasswd}}`) est écrit dans le bloc ; le fichier reste écrit à `http_auth_htpasswd`, sur l'hôte. Apache en conteneur (deploy_path monté sous `/app`) ne lit pas le chemin de l'hôte. `http-auth:update` compare l'`AuthUserFile` du bloc à `http_auth_htpasswd_web`.
- **Bloc mal formé = jamais réécrit.** `httpAuthSplitBlock()` lève `\UnexpectedValueException` (marqueur seul, ordre inversé, deux blocs). Le reste du fichier est conservé octet pour octet (CRLF, absence de saut final). Un bloc identique n'est pas réécrit.
- **Valeurs contrôlées avant écriture** (`httpAuthBlock()`) : saut de ligne partout, `#` dans un préfixe, `\` dans le realm, `"` dans le chemin. Un `.htaccess` invalide donne une 500 sur tout le site. Chaque IP est contrôlée à part (IPv4, IPv6, forme partielle d'Apache, masque éventuel) : une liste à virgules, un nom d'hôte ou une chaîne vide lèvent `\InvalidArgumentException`. `setup` contrôle les valeurs de l'inventaire avant toute question. `deploy:http-auth` transforme le refus en `error()`, avant la bascule.
- **`curl -q` en premier argument** dans `httpAuthHttpStatus()` : le `~/.curlrc` de l'utilisateur·rice (un `-L`, un `--fail`) fausserait les codes.
- **`setup` remet tout en état en cas d'échec**, à partir de la première écriture. Le `.htaccess` d'origine est réécrit, ou supprimé s'il a été créé. Le `.htpasswd` est supprimé s'il a été créé par cette exécution. Un `.htpasswd` existant n'est jamais touché par `setup`. Site déjà protégé (401 avant l'installation, puis 401 avec les identifiants) : bloc conservé et avertissement. La sonde a en effet prouvé qu'Apache applique le bloc. Un 401 dû au bloc Horizon déjà présent dans le `.htaccess` en ligne ne compte pas comme une autre protection. Il donne une ligne d'information, sans question « Installer quand même ? ». La vérification reste stricte, sauf si `httpAuthLegacyProvider()` trouve le provider HttpLogin actif ou illisible derrière le bloc (relance pour mettre les IP à jour) : une seconde ligne d'information le nomme, et la vérification avec identifiants devient non concluante. Autre cas non concluant : un 200 ou un 30x sans identifiants alors que le bloc autorise d'autres IP que `127.0.0.1` et `::1` (IP du serveur, `http_auth_allow_ips`). Le poste qui lance `dep` peut en faire partie : bloc conservé, avertissement qui cite ces IP et demande un test depuis un autre réseau. Sinon, la vérification reste stricte.
- **`update` ne réécrit que le `.htpasswd`**, après copie en `.htpasswd.bak`. En cas d'échec de la vérification ou d'exception, la copie est remise en place. La tâche refuse avant toute question si `.htpasswd.bak` existe déjà, seule trace des anciens identifiants. Elle refuse aussi si l'`AuthUserFile` du bloc diffère de `http_auth_htpasswd_web`.
- **La réinjection fait échouer le déploiement**, avant la bascule : mettre en ligne une préproduction sans protection serait une régression silencieuse. Bloc de la release mal formé : `error()`. Bloc de `{{current_path}}` mal formé : avertissement, IP non reprise.
- **Les IP du serveur n'existent que dans le bloc en ligne.** `deploy:http-auth` ne relance pas la sonde. Elle relit les IP du bloc de `{{current_path}}` (`httpAuthBlockIps()`) et y ajoute `http_auth_allow_ips`. Une IP retirée de l'inventaire reste donc autorisée jusqu'au prochain `http-auth:setup`.
- **`dep rollback` vers une release antérieure à `setup` remet en ligne une préproduction sans protection.** Le bloc n'existe que dans les releases installées ou déployées depuis. Un `.htaccess` partagé n'est pas concerné. Remède documenté dans le README : relancer `dep http-auth:setup <hôte>` après le rollback.
- **`.htaccess` partagé.** `httpAuthHtaccessPath()` résout le chemin par `readlink -f`. Le repli `cd && pwd -P` couvre le `readlink -f` de BSD, qui ne rend rien pour un fichier absent. Le `.htaccess` de la release peut être un lien vers `shared/`. `deploy:http-auth` écrit alors dans le fichier en ligne, avant la bascule. Un changement de realm, d'exceptions, de chemin du `.htpasswd` ou d'IP s'y applique aussitôt. Bloc identique : rien n'est écrit.
- **Provider HttpLogin de horizon-tools : détection en lecture seule, alignée sur Bedrock.** `httpAuthLegacyProvider()` n'exécute jamais le code du projet, ni par PHP ni par WP-CLI. Une seule commande teste la présence de `vendor/agence-adeliom/horizon-tools/src/Providers/HttpLoginServiceProvider.php` dans la release. `setup` lit `{{current_path}}`, la release en ligne. `deploy:http-auth` lit `{{release_path}}`, le code déployé : le déploiement qui passe `ENABLED_HTTP_LOGIN` à `false` n'avertit plus. La commande lit ensuite par `grep -F` les lignes `ENABLED_HTTP_LOGIN` de `config/environments/<WP_ENV>.php` et de `config/application.php`. Le fichier d'environnement l'emporte. `WP_ENV` absent ou vide vaut `production`, comme dans Bedrock. `httpAuthLegacyDefinition()`, fonction pure, reconnaît `Config::define()` et `define()` avec `true`, `false` ou `env('NOM')`. Toute autre forme vaut `unknown`. La variable de `env()` se lit dans `shared/.env` par `transferHostEnvValues()`. `httpAuthLegacyEnvState()` la convertit comme `Env\env()` d'oscarotero/env 2.1 (`true`, `false` et `null` en casse libre, chaînes de chiffres en entier), puis applique la vérité de PHP, celle du provider. Seuls `false`, `null`, `''` et un entier nul désactivent. `no`, `off`, `(false)` et `empty` sont donc actifs. `Env\env()` ne prend qu'un argument, un second est donc ignoré. Valeur nulle : défaut littéral de `??`, sinon `unknown` pour une variable absente (le serveur peut la fournir). Une ligne qui cite `'ENABLED_HTTP_LOGIN'` sans définition complète (dans un `if`, sur plusieurs lignes) vaut `unknown`. Toute erreur de lecture rend `null` : la détection enrichit un message et ne fait jamais échouer `setup` ni un déploiement. `setup` ne la lance que si le site répond déjà 401 hors bloc Horizon. `deploy:http-auth` la lance après la réinjection, dans un `try/catch`.
- **En `-n`, `setup` décrit le `.htaccess` réellement écrit** (`httpAuthHtaccessPath()`) : pour un `.htaccess` partagé, c'est le fichier de `shared/`.
- **Droits conservés** (`httpAuthFileMode()`, `stat -c` puis `stat -f`) pour un fichier réécrit. Un fichier créé reçoit `644`.
- **`http_auth_password_asker`** est une clé réservée aux tests, absente par défaut. C'est une `\Closure` qui rend la fonction de saisie masquée, `askHiddenResponse()` refusant un flux sans TTY. `httpAuthPasswordAsker()` ignore toute autre valeur : une chaîne de l'inventaire (`system`) n'est jamais appelée.

### Le défaut d'une question qui écrit ne peut pas être l'écriture

`input()->isInteractive()` ne vaut faux qu'avec `-n` ou `-q`. Un `dep deploy` lancé sans TTY mais **sans** `-n` — cron, runner CI, `ssh serveur 'dep deploy'` — pose donc bel et bien la question, puis Symfony rencontre un EOF sur stdin et retombe **silencieusement** sur la réponse par défaut (`QuestionHelper::ask()`, `catch MissingInputException`).

Le rattraper après la question est impossible : les tâches tournent dans un worker, les questions sont proxifiées vers le master (`Deployer::proxyCallToMaster`), et c'est l'entrée du *master* que Symfony bascule en non interactive — dans un autre processus. Un `input()->isInteractive()` posé après la question voit toujours « vrai » côté worker.

C'est la raison de fond du `false` exigé de **tous** les appelants de `transferConfirm()`, et du `false` de `transferConfirmDestination()`, et la raison pour laquelle `wp:update-db` pose deux questions `askConfirmation` à défauts sûrs au lieu d'un `askChoice` dont le défaut aurait été la mise à jour.

### Contraintes `rsync` encodées dans le code

- `rsync` n'accepte **qu'une seule extrémité distante**. `transferRsyncCommand()` décide donc *où* exécuter la commande : en local pour un sens local↔distant, sur le serveur lui-même quand source et destination partagent la même `connectionString()` (`transferSameServer()`), et refuse le cas deux-serveurs-distincts — que les tâches gèrent en passant par un staging local.
- Un hôte déclaré via `localhost()` est une extrémité **locale** pour `rsync` (`transferIsLocalEndpoint()`) : pas de `ssh`, pas de préfixe `hôte:`.
- La barre de progression de Deployer est inutilisable ici (elle lit le compteur `to-chk`, que `rsync` n'émet qu'à la fin pour un fichier unique). Le recipe utilise `--info=progress2` et lit la sortie avec `read -r -d $'\r'` — **jamais** via un pipe vers `awk`/`tr`, qui bufferisent par blocs et ne restitueraient la progression qu'à la fin.
- Deployer relaie la sortie des tâches ligne par ligne (le master ajoute un saut de ligne à chaque morceau) : une ligne ne se réécrit jamais par cette voie. Les compteurs sur une ligne (`transferRsync`, `transferRsyncPreview`) écrivent donc sur `{{transfer_progress_tty}}` (défaut `/dev/tty`), ouvert sur le descripteur 3 par `transferProgressTtyOpen()` dans un `if` (jamais d'échec sous `set -e`). Sans terminal, retour aux lignes. Les hôtes de test le désactivent (`''`) pour une sortie identique dans un terminal ou en CI.
- `--outbuf=L` n'existe qu'à partir de rsync 3.1 et n'est ajouté qu'après détection (`transferRsyncLineBuffered()`) ; il ne convient qu'aux sorties en lignes, pas à la progression séparée par `\r`.

### Robustesse des scripts shell générés

Les heredocs et commandes assemblés dans le code obéissent à quatre règles, chacune corrigeant un faux succès observé :

- `set -o pipefail` sur tout pipe (`gunzip -c … | wp db import -` annoncerait sinon un import réussi sur un flux vide) ;
- `set -e` dans la simulation `rsync`, sans quoi un `rsync` en échec renvoie « 0 fichier à transférer » ;
- tâche de fond + `wait $pid` dans `transferRunWatched()`, pour propager le code de sortie d'une commande longue dont on surveille la taille du fichier de sortie.

- `curl -fsS` et jamais `curl -o` seul : sans `-f`, curl écrit la page d'erreur HTTP dans le fichier de destination et rend 0. Le `test -f {{deploy_path}}/.dep/wp-cli.phar` de `transferWpServerBin()` (closure `bin/wp`) accepterait alors définitivement un phar de 14 octets contenant « 404: Not Found ».

- `bin/wp` choisit son WP-CLI **à chaque exécution, dans le shell** (`transferWpPreferProject()`) : `sh -c 'if [ -f vendor/wp-cli/wp-cli/php/boot-fs.php ] && [ -d vendor/wp-cli/wp-cli-bundle ]; then exec <php> <boot-fs> "$@"; fi; exec <binaire du serveur> "$@"' wp`. Le vendor testé est celui du répertoire courant, celui que charge `wp-config.php`, et pas `{{release_or_current_path}}` (qui vaut la nouvelle release pendant `deploy:db-backup`, lancée dans `{{current_path}}`). Un choix fait en PHP serait figé par le cache de Deployer (valeur d'une closure `set()` gardée par hôte, d'une tâche à l'autre) et vaudrait pour toutes les releases. Raison d'être : le phar et un WP-CLI dans le vendor du projet se mélangent, l'autoload Composer du projet étant prioritaire (phar 2.10 + vendor 3.0.1 : Fatal error dans `wp search-replace`). Le bundle est exigé : `wp-cli/wp-cli` seul n'a aucune commande. `transfer_wp_prefer_project` à `false` rend le binaire du serveur (`transferWpServerBin()`) tel quel.

- `gzip -t` avant de réutiliser un dump ou une archive déjà présent en local (`transferReuseLocalArchive()`) : un transfert interrompu laisse un `.gz` tronqué, que la suppression des tables précédant l'import rendrait catastrophique — base vidée, puis import en échec.

Les chemins passent toujours par `escapeshellarg()`.

### Sûreté fonctionnelle

Ces invariants sont le contrat du recipe ; ne pas les affaiblir sans demande explicite.

- **Aucune lecture n'exécute de code de plugin** : toutes les commandes WP-CLI de lecture portent `--skip-plugins --skip-themes`, pour qu'aucune routine de mise à jour ne se déclenche au passage.
- **Un `pull` ne modifie jamais le distant**, hormis ses propres fichiers temporaires.
- **Un `push` exige une confirmation de la destination** (`transferConfirmDestination()`), et la saisie de l'alias en clair si l'hôte est protégé (`transfer_protected`, vrai par défaut dès que l'alias ou le stage contient `prod`).
- **La base de destination est dumpée avant tout import** dans `{{transfer_backup_dir}}`, et cette sauvegarde survit au nettoyage.
- **Jamais de suppression de tables avant d'avoir prouvé que l'import passe.** `transferDbImportMode()` importe `SELECT 1;` par stdin avec la commande exacte de l'import (même binaire, même répertoire, `wp db import - --skip-plugins --skip-themes`), avant `transferDbDropTables()`. WP-CLI 3 ajoute toujours `--binary-mode` au client mysql de `wp db import` (impossible à retirer), option inconnue avant MySQL 5.6.3 : si la sortie le montre (`transferDbBinaryModeUnsupported()`), repli sur `wp db query` par stdin (même client, mêmes identifiants passés par `MYSQL_PWD`, même `DB_HOST`, `DB_CHARSET` et `sql_mode`, sans `--binary-mode` ; `SET unique_checks = 0; SET foreign_key_checks = 0;` envoyés en tête du flux), sondé à son tour. Repli en échec ou autre erreur : `\RuntimeException`, rien de supprimé. Le recipe ne lit jamais les identifiants de la base. Dans les tests, `Shell::$defauts` fait réussir la sonde sauf règle contraire du cas.
- **On ne supprime que les tables, jamais la base** : avant un import, `wp db clean` (tables du préfixe de la destination) et non `wp db reset`, dont le `DROP DATABASE` est refusé par les hébergements mutualisés (OVH) et emporterait les autres applications d'une base partagée. `wp db clean` chargeant WordPress, il échoue sur une base où WordPress n'est pas installé (base vide, import interrompu) : `transferDbDropTables()` liste alors les tables du préfixe par `information_schema` et les supprime par `wp db query`, sans préfixe par défaut (préfixe illisible = exception, rien de supprimé).
- **Mode non interactif (`-n`) = aucune écriture.** `transferConfirm()` se fie uniquement à `input()->isInteractive()` : tester `stream_isatty(STDIN)` casserait le mode interactif sous `ddev php`, qui n'alloue pas de TTY.

### Réécriture d'URLs en deux passes

`transferSearchReplaceSteps()` produit d'abord l'URL complète avec protocole, puis le domaine nu. **L'ordre compte** : inverser casserait la première passe. La passe « domaine nu » rattrape `http://`, les URLs protocol-relative, l'échappement JSON des blocs Gutenberg (`https:\/\/`) — mais touche aussi les adresses e-mail du domaine, d'où l'exclusion par défaut des tables de logs et caches de plugins (`transfer_search_replace_skip_tables`, `*_wf*`).

Le search-replace s'exécute **sur l'environnement qui a reçu la base**, distant compris.

### Multisite : un domaine par site

Sur un réseau, `WP_HOME` ne désigne qu'un site : `transferSearchReplace()` bascule donc sur `transferMultisiteSearchReplaceSteps()` dès que la base **reçue** est un multisite. Deux invariants :

- **Les domaines se lisent en SQL** (`transferDbRows()` → `wp db query`, lignes marquées `+dep|`), jamais via `wp site list` : WordPress ne démarre pas tant que `{prefix}site.domain` diffère de `DOMAIN_CURRENT_SITE`, ce qui est l'état même d'une base fraîchement importée.
- **Les sites de la source sont lus sur la destination après l'import**, pas sur la source : c'est la base à réécrire, dump réutilisé compris. Seuls les sites de la destination *avant* import (corrélation par `blog_id`) sont lus en amont par les tâches et passés en argument. Cette corrélation est écartée quand le domaine trouvé est un domaine de la source : la base écrasée était alors une copie jamais réécrite.

En local, la corrélation et la vérification du routage s'appuient sur `DDEV_HOSTNAME`, disponible parce que `dep` tourne dans le conteneur ; hors DDEV, la variable est vide et ces étapes sont simplement sautées.

### Symlinks côté distant

`find` et `du` ne descendent pas dans un symlink passé en point de départ et renverraient 0. Il y a deux symlinks à traverser (`current` → release, uploads shared_dir → `shared/`), donc `transferUploadsPath()` résout explicitement le chemin réel (`readlink -f`, repli `cd && pwd -P`).

## Tests d'intégration

`tests/integration/run.sh` (Docker requis ; `DEPLOYER_VERSION=8` pour Deployer 8) lance un vrai `dep` depuis un conteneur « local » contre deux serveurs SSH et MariaDB, avec WordPress installé partout. Un scénario par fonctionnalité dans `tests/integration/scenarios/`, outils communs dans `tests/integration/lib/common.sh` (`reset_all`, `dep_run '<réponses>' …`, assertions). Les réponses aux questions passent par stdin, comme un `dep` sans TTY. Un bug avéré du recipe se marque par `skip_bug` (scénario « ignoré », non bloquant) tant qu'il n'est pas corrigé. Options : `--keep`, `--reuse`, `--recipe <dossier>` (tester une copie modifiée du recipe). Workflow : `.github/workflows/integration.yml`.

## Documentation

`README.md` est la référence utilisateur et fait partie du livrable : toute nouvelle option, tâche ou clé de configuration doit y être reflétée (tableaux « Tâches » et « Configuration »).
