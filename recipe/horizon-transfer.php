<?php

/*
|--------------------------------------------------------------------------
| Transfert de données entre environnements (base de données & uploads)
|--------------------------------------------------------------------------
|
| Un « environnement » est soit `local` (la machine courante), soit l'alias d'un
| hôte Deployer. Tout passe par la configuration Deployer : ce recipe est
| réutilisable tel quel d'un projet à l'autre.
|
|   dep db:pull       <hôte>                  distant → local
|   dep uploads:pull  <hôte>                  distant → local
|                     [--favicon-only|--minimal]
|   dep db:push       <hôte> --from=X         local|distant → distant
|   dep uploads:push  <hôte> --from=X         local|distant → distant
|
| --from / --to sont facultatifs : ils sont demandés interactivement si absents.
| La destination d'un push est toujours un environnement distant ; pour rapatrier
| vers le local, ce sont les tâches pull, qui gèrent en plus l'import et la
| réécriture d'URLs en local.
|
| Sûreté :
|  - un pull ne modifie JAMAIS le distant, hormis ses propres fichiers temporaires ;
|  - toutes les commandes WP-CLI tournent avec --skip-plugins --skip-themes, ce qui
|    évite qu'une routine de mise à jour de plugin ne se déclenche au passage.
|    Attention : les mu-plugins échappent à --skip-plugins, WordPress les chargeant
|    inconditionnellement ;
|  - un push demande toujours confirmation de la destination, et exige la saisie de
|    l'alias en clair quand l'hôte est protégé ({{transfer_protected}}, vrai par
|    défaut si l'alias ou le stage contient « prod ») ;
|  - avant tout import, la base de la destination est dumpée et CONSERVÉE dans
|    {{transfer_backup_dir}} ;
|  - aucune table n'est supprimée avant qu'un import de test (SELECT 1) ait réussi
|    avec la commande de l'import réel (repli sur `wp db query` pour un client mysql
|    qui ne connaît pas --binary-mode) ;
|  - chaque `dep deploy` vérifie d'abord que le code local, d'où sont buildés les
|    assets, est exactement le commit déployé (build:check) ;
|  - pour un projet doté du mu-plugin adeliom-roles seulement, chaque `dep deploy`
|    vers la production (type d'environnement lu dans shared/.env comme le fait
|    Bedrock, à défaut un hôte protégé) contrôle les rôles avant leur première
|    synchro (roles:check), puis affiche l'état de la synchro (roles:status) ;
|  - chaque `dep deploy` dumpe la base juste avant la bascule du symlink, dans le
|    même dossier, en ne gardant que les {{transfer_backup_keep}} derniers dumps de
|    déploiement (`dep db:backup <hôte>` pour en faire un à la main) ;
|  - sur activation seulement (assets_build, language_update), chaque `dep deploy`
|    builde les assets du thème en local et les envoie dans la release
|    (npm:install-and-build), puis met à jour les traductions (deploy:language), avant
|    la bascule. Ces deux tâches ne sont jamais accrochées directement : un projet qui
|    les définit et les accroche lui-même garde son comportement ;
|  - tous les fichiers temporaires vivent dans un répertoire de travail unique par
|    environnement, supprimé en fin de tâche et via fail() en cas d'échec.
|
*/

namespace Deployer;

use Deployer\Host\Host;
use Deployer\Host\Localhost;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

// À inclure avec require_once. Aucun garde runtime ne peut protéger d'un double
// `require` : PHP déclare les fonctions d'un fichier inclus dès sa compilation,
// donc la redéclaration est fatale avant même qu'un `if (defined(...)) return;`
// n'ait pu s'exécuter. La constante ci-dessous sert donc de marqueur de version,
// utile pour tester la présence du recipe depuis un deploy.php.
define('HORIZON_TRANSFER_RECIPE', '1.16.2');

/*
|--------------------------------------------------------------------------
| Configuration
|--------------------------------------------------------------------------
|
| Toutes ces valeurs sont surchargeables depuis le deploy.php du projet ou
| depuis l'inventaire, à condition de le faire APRÈS le require de ce fichier.
|
*/

// Répertoires de travail temporaires (supprimés en fin de tâche).
set('transfer_tmp_dir', '{{deploy_path}}/.dep/transfer');
set('transfer_local_tmp_dir', static fn(): string => transferProjectRoot() . '/.dep/transfer');

// Sauvegardes de base conservées. Celles d'avant import (db:push, wp:update-db) ne sont
// jamais nettoyées ; seules celles de db:backup sont tournées, cf. transfer_backup_keep.
set('transfer_backup_dir', '{{deploy_path}}/.dep/backups');

// Chemin du dossier uploads, relatif à la racine du projet comme à celle d'une
// release. Valeur par défaut Bedrock ; pour un WordPress classique :
// set('uploads_path', 'wp-content/uploads');
set('uploads_path', 'web/app/uploads');

// Site local correspondant à un hôte, quand un même code sert plusieurs sites. À poser
// hôte par hôte dans l'inventaire ; sans ces clés, rien ne change.
//   transfer_local_env : variables d'environnement passées aux commandes WP-CLI locales
//   (WP_ENV, WP_HOME, WP_SITEURL, DB_NAME…). Elles l'emportent sur le .env de Bedrock.
//   transfer_local_uploads_path : dossier local des uploads, relatif à la racine du
//   projet. Vide = uploads_path, qui reste dans tous les cas le dossier distant.
set('transfer_local_env', []);
set('transfer_local_uploads_path', '');

// Terminal où s'affichent les compteurs sur une seule ligne (simulations et transferts
// rsync lancés depuis cette machine, exports SQL et archives). Deployer relaie la sortie des tâches ligne par
// ligne et ne sait pas réécrire une ligne en place : le compteur écrit donc directement
// sur le terminal. Sans terminal (CI, ssh sans -t), ou à '', retour aux lignes.
set('transfer_progress_tty', '/dev/tty');

// uploads:pull --minimal : l'essentiel des uploads, sans ce qui pèse et ne sert pas en
// local. Le plafond (format de rsync --max-size : 500K, 1M, 1.5M ; vide = aucun) vaut
// fichier par fichier : un original trop lourd est écarté, ses miniatures restent.
// Les motifs sont ceux de rsync --exclude ; un « / » initial les ancre à la racine des
// uploads. Pour en ajouter : set('uploads_pull_minimal_exclude', array_merge(get('uploads_pull_minimal_exclude'), ['*.psd']));
set('uploads_pull_minimal_max_size', '1M');
set('uploads_pull_minimal_exclude', [
    '/gravity_forms/',
    '/ShortpixelBackups/',
    '/backup/',
    '/wc-logs/',
    '/woocommerce_uploads/',
    '/wpforms/',
    '/elementor/css/',
    '/et-cache/',
    '*.mp4',
    '*.mov',
    '*.m4v',
    '*.webm',
    '*.avi',
    '*.zip',
    '*.rar',
    '*.7z',
    '*.tar.gz',
]);

// WP-CLI local. Les tâches s'exécutent dans le conteneur DDEV, où `wp` est dans le PATH.
//
// Le PATH ne suffit pourtant pas à désigner un binaire utilisable : un projet qui
// requiert « wp-cli/wp-cli » obtient le framework SANS aucune commande (ni `db`, ni
// `search-replace`, ni `core` — elles vivent dans « wp-cli/wp-cli-bundle »), et
// Composer en place un proxy dans vendor/bin, prioritaire dans le PATH, qui masque
// le phar complet fourni par ddev. On retient donc le premier candidat qui connaît
// réellement `wp db`, ce qui préfère naturellement ce phar sans coder son chemin en
// dur — le recipe reste utilisable hors ddev.
set('bin/wp_local', static function (): string {
    $candidates = [];

    foreach (explode("\n", (string) transferTryLocally('which -a wp 2>/dev/null || command -v wp 2>/dev/null')) as $line) {
        if (($line = trim($line)) !== '' && !in_array($line, $candidates, true)) {
            $candidates[] = $line;
        }
    }

    foreach ($candidates as $index => $candidate) {
        if (!transferWpHasCommand(null, 'db', $candidate)) {
            continue;
        }

        if ($index > 0) {
            warning(sprintf(
                'WP-CLI local : %s ignoré (installé sans ses paquets de commandes), %s retenu.',
                $candidates[0],
                $candidate,
            ));
        }

        return $candidate;
    }

    // Aucun candidat exploitable : on garde le comportement historique et on laisse
    // l'erreur se produire là où elle sera diagnostiquée.
    return 'wp';
});

// Préfixe utilisé uniquement dans les commandes suggérées à l'utilisateur·rice, qui
// seront tapées depuis l'hôte et non depuis le conteneur. `ddev exec` et non
// `ddev` : le binaire retenu ci-dessus peut être un chemin absolu, que `ddev`
// n'accepte pas comme sous-commande. Le stdin est transmis dans les deux cas, ce
// qui laisse les pipes `gunzip -c … | …` fonctionner depuis l'hôte.
set('transfer_local_prefix', 'ddev exec ');

// Tables exclues du search-replace. Les tables de logs et de caches de plugins
// (Wordfence en tête) stockent des chemins de fichiers et du trafic, jamais du
// contenu éditorial : la passe « domaine nu » y réécrirait des chemins système par
// centaines de milliers de lignes. Les jokers sont supportés par WP-CLI.
// Chaîne vide pour ne rien exclure.
set('transfer_search_replace_skip_tables', '*_wf*');

// Un hôte protégé exige la saisie de son alias pour être écrasé. Surchargeable
// par hôte dans l'inventaire : `transfer_protected: false`.
set('transfer_protected', static function (): bool {
    return strpos(currentHost()->getAlias(), 'prod') !== false || strpos((string) get('stage', ''), 'prod') !== false;
});

// Fenêtre pendant laquelle un dump ou une archive déjà présent à la racine est
// proposé à la réutilisation, en secondes. 0 pour ne jamais le proposer.
set('transfer_reuse_window', 3600);

// Branche « wp:update-db » sur la fin du déploiement. À passer à false pour un
// projet qui gère lui-même les migrations de schéma ; la tâche reste lançable à la
// main : `dep wp:update-db production`.
set('transfer_update_db', true);

// Commandes WP-CLI lancées sur la DESTINATION d'un db:pull / db:push, juste avant
// l'import et juste après la réécriture d'URLs. Arguments seuls, sans le binaire :
//   set('transfer_before_import', ['acorn encryption:snapshot']);
//   set('transfer_after_import', ['acorn encryption:restore']);
// Contrairement aux autres appels du recipe, elles tournent SANS --skip-plugins ni
// --skip-themes : elles servent justement à appeler le code du projet. Avant l'import,
// un échec annule le transfert (rien n'a encore été modifié) ; après, il n'est
// qu'un avertissement. Vides par défaut.
set('transfer_before_import', []);
set('transfer_after_import', []);

// Dump de la base à chaque déploiement, juste avant la bascule du symlink. À passer à
// false pour s'en passer ; `dep db:backup <hôte>` reste lançable à la main.
set('transfer_backup_on_deploy', true);

// Garde-fou du build local (build:check, avant `deploy`) : les assets étant buildés sur
// la machine qui déploie puis envoyés, le code local doit être le commit déployé. À
// passer à false pour un projet qui builde sur le serveur.
set('build_check', true);

// Dossiers qui ne doivent contenir aucune modification non commitée au moment du
// déploiement : ceux d'où sont buildés les assets. Le thème par défaut, si `theme` est
// défini ; liste vide pour ne vérifier que le commit.
set('build_check_paths', static fn(): array => has('theme') ? ['web/app/themes/{{theme}}'] : []);

// Nombre de dumps db:backup conservés par hôte, les plus anciens étant supprimés après
// chaque nouveau dump. 0 pour ne jamais en supprimer.
set('transfer_backup_keep', 10);

// Authentification HTTP des préproductions (http-auth:setup, http-auth:update,
// http-auth:remove et la réinjection au déploiement) : bloc balisé en tête du .htaccess,
// identifiants dans un .htpasswd hors de la racine publique. À activer hôte par hôte dans
// l'inventaire (http_auth: true) ; refusée sur un hôte que WordPress considère en production.
set('http_auth', false);

// Identifiant écrit dans le .htpasswd par http-auth:setup, et proposé par http-auth:update.
set('http_auth_user', 'adeliom');

// Texte affiché par le navigateur dans la fenêtre d'identification (AuthName).
set('http_auth_realm', 'Accès restreint');

// .htaccess qui reçoit le bloc, relatif à la release.
set('http_auth_htaccess', 'web/.htaccess');

// .htpasswd sur le serveur, hors de la racine publique.
set('http_auth_htpasswd', '{{deploy_path}}/shared/.htpasswd');

// Coût bcrypt du hash écrit dans le .htpasswd (4 à 31). Apache vérifie ce hash à CHAQUE
// requête protégée, fichiers statiques compris : au coût 12 par défaut de PHP 8.4, environ
// 170 ms par fichier, assez pour saturer une page qui charge une centaine d'assets. Le coût 5
// (environ 1,5 ms) reste sûr pour un mot de passe aléatoire de 24 caractères.
set('http_auth_bcrypt_cost', 5);

// Chemin du même .htpasswd tel que le serveur web le voit, écrit dans AuthUserFile. Diffère de
// http_auth_htpasswd quand Apache tourne dans un conteneur (deploy_path monté sous /app, par
// exemple : '/app/shared/.htpasswd'). Le fichier reste écrit à l'emplacement http_auth_htpasswd.
set('http_auth_htpasswd_web', '{{http_auth_htpasswd}}');

// Préfixes d'URL servis sans authentification (renouvellement Let's Encrypt, webhooks…).
set('http_auth_except_paths', ['/.well-known/acme-challenge/']);

// IP servies sans authentification, en plus de 127.0.0.1, ::1 et de l'IP détectée pour le
// serveur (requêtes du site vers lui-même).
set('http_auth_allow_ips', []);

// Adresses (ou réseaux) du reverse proxy placé devant Apache (Traefik, Nginx…), telles
// qu'Apache les voit dans REMOTE_ADDR. Derrière un proxy, Apache voit tous les visiteurs avec
// l'adresse du proxy : les IP autorisées (serveur, http_auth_allow_ips) sont alors comparées au
// dernier élément de X-Forwarded-For, celui qu'ajoute le proxy, et jamais à REMOTE_ADDR.
set('http_auth_proxy_ips', []);

// Options PHP passées au wp-cli.phar installé par le recipe. Par défaut, masque les
// notices de dépréciation : sous PHP 8+, une bibliothèque ancienne du projet en émet à
// chaque appel WP-CLI, avant même que WordPress ne règle error_reporting, et noie la
// sortie du déploiement sans rien demander de faire à ce moment-là. Les erreurs et
// avertissements restent affichés. '' pour garder la configuration PHP du serveur.
set('transfer_wp_php_args', "-d 'error_reporting=E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED'");

// Contrôle des rôles du mu-plugin adeliom-roles : roles:check avant `deploy` (production
// seulement, au sens de WordPress : type d'environnement lu dans shared/.env comme le fait
// Bedrock, à défaut hôte protégé), roles:status après. Sans ce mu-plugin dans le projet, les
// deux tâches ne font rien, sans aucun appel au serveur. À passer à false pour s'en passer.
set('roles_check', true);

// Déclaration du mu-plugin adeliom-roles (roles.php, pur fichier de données, à côté du
// chargeur adeliom-roles.php), relative à la racine du projet (ou absolue) : celle de
// Bedrock par défaut, celle d'un WordPress classique si elle est la seule présente.
set('roles_check_file', static function (): string {
    foreach (['web/app/mu-plugins/adeliom-roles/roles.php', 'wp-content/mu-plugins/adeliom-roles/roles.php'] as $path) {
        if (is_file(transferProjectRoot() . '/' . $path)) {
            return $path;
        }
    }

    return 'web/app/mu-plugins/adeliom-roles/roles.php';
});

// Préférer le WP-CLI du projet (vendor/wp-cli/wp-cli-bundle) quand le répertoire d'où
// WP-CLI est lancé en contient un. Sans cela, le phar (ou le `wp` du serveur) et le
// vendor du projet se mélangent : l'autoload Composer de Bedrock, chargé par
// wp-config.php, est prioritaire et sert les classes WP-CLI pas encore chargées par le
// phar (phar 2.10 + vendor 3.0.1 : Fatal error dans `wp search-replace`). À false pour
// toujours lancer le binaire ci-dessous.
set('transfer_wp_prefer_project', true);

// WP-CLI distant, installé à la demande s'il n'est pas disponible. Défini ici pour
// que le recipe soit autonome ; un projet qui définit son propre `bin/wp` après le
// require de ce fichier garde la main.
set('bin/wp', function () {
    $bin = transferWpServerBin();

    if (!get('transfer_wp_prefer_project')) {
        return $bin;
    }

    return transferWpPreferProject(parse('{{bin/php}} {{transfer_wp_php_args}}'), parse($bin));
});

option('favicon-only', null, InputOption::VALUE_NONE, 'uploads:pull : ne récupère que le favicon du site (site_icon) au lieu de tous les uploads');
option('minimal', null, InputOption::VALUE_NONE, 'uploads:pull : ne récupère que l\'essentiel des uploads (exclusions et plafond de taille), favicon compris');
option('fix-collations', null, InputOption::VALUE_NONE, 'db:pull / db:push : réécrit les collations du dump absentes de la destination au lieu d\'échouer');
option('from', null, InputOption::VALUE_REQUIRED, 'Environnement source : local ou alias d\'hôte');
option('to', null, InputOption::VALUE_REQUIRED, 'Environnement de destination : alias d\'hôte');
option('strategy', null, InputOption::VALUE_REQUIRED, 'uploads:push : merge (fusion) ou mirror (miroir, supprime à la destination)');
option('checksum', null, InputOption::VALUE_NONE, 'uploads:push : compare les fichiers sur leur contenu et non sur taille + date (lent)');
option('precise', null, InputOption::VALUE_NONE, 'search-replace : force le traitement PHP de toutes les colonnes (plus lent, gourmand en mémoire)');

/*
|--------------------------------------------------------------------------
| Environnements
|--------------------------------------------------------------------------
*/

/**
 * Racine locale du projet. rsync n'hérite pas du répertoire de travail de
 * Deployer contrairement à runLocally() : on manipule donc toujours des chemins
 * locaux absolus.
 */
function transferProjectRoot(): string
{
    if ($root = getenv('DEPLOYER_ROOT')) {
        return $root;
    }

    return defined('DEPLOYER_DEPLOY_FILE') ? dirname(DEPLOYER_DEPLOY_FILE) : (string) getcwd();
}

/**
 * @return string[] alias de tous les hôtes déclarés
 */
function transferAliases(): array
{
    return array_keys(Deployer::get()->hosts->all());
}

/**
 * Résout un nom d'environnement. Retourne null pour `local`.
 *
 * On n'utilise pas host() qui CRÉE un hôte quand l'alias est inconnu : une faute
 * de frappe passerait alors inaperçue et la tâche s'exécuterait dans le vide.
 */
function transferResolveEnv(string $name, bool $allowLocal): ?Host
{
    if ($name === 'local') {
        if (!$allowLocal) {
            throw new \RuntimeException('« local » n\'est pas une destination valide : utiliser db:pull / uploads:pull.');
        }

        return null;
    }

    $hosts = Deployer::get()->hosts;

    if (!$hosts->has($name)) {
        throw new \RuntimeException(sprintf(
            'Environnement « %s » inconnu. Disponibles : %s.',
            $name,
            implode(', ', array_merge(['local'], transferAliases())),
        ));
    }

    return $hosts->get($name);
}

function transferEnvLabel(?Host $env): string
{
    return $env === null ? 'local' : $env->getAlias();
}

/**
 * Deux hôtes sur la même machine et le même compte : le transfert réseau est
 * inutile, les fichiers sont déjà visibles de part et d'autre.
 */
function transferSameServer(?Host $a, ?Host $b): bool
{
    return $a !== null && $b !== null && $a->connectionString() === $b->connectionString();
}

/**
 * Un hôte déclaré via localhost() s'exécute sur la machine courante, comme le fait
 * déjà run() : pour rsync, son extrémité est un simple chemin, sans ssh ni préfixe
 * « hôte: ».
 */
function transferIsLocalEndpoint(?Host $env): bool
{
    return $env === null || $env instanceof Localhost;
}

/*
|--------------------------------------------------------------------------
| Exécution indifférenciée local / distant
|--------------------------------------------------------------------------
*/

/**
 * Vrai sous Deployer 7, dont run() et runLocally() prennent un tableau d'options en
 * second argument. Deployer 8 l'a remplacé par des paramètres nommés ($cwd en second) :
 * lui passer le tableau serait une TypeError.
 */
function transferLegacyRunApi(): bool
{
    static $legacy = null;

    if ($legacy === null) {
        $parameters = (new \ReflectionFunction('Deployer\run'))->getParameters();
        $legacy = isset($parameters[1]) && $parameters[1]->getName() === 'options';
    }

    return $legacy;
}

/**
 * run() (ou runLocally() si $local) avec les options du recipe, exprimées dans le
 * format Deployer 7 (`timeout`, `real_time_output`) et traduites pour Deployer 8.
 * Les paramètres nommés n'existant qu'à partir de PHP 8.0, Deployer 8 est appelé en
 * positionnel. Une option inconnue est refusée plutôt qu'ignorée en silence.
 */
function transferExec(bool $local, string $command, array $options = []): string
{
    if (transferLegacyRunApi()) {
        return $local ? runLocally($command, $options) : run($command, $options);
    }

    $unknown = array_diff(array_keys($options), ['timeout', 'real_time_output']);

    if ($unknown !== []) {
        throw new \InvalidArgumentException('Option(s) non prise(s) en charge sous Deployer 8 : ' . implode(', ', $unknown));
    }

    $timeout = $options['timeout'] ?? null;
    $forceOutput = (bool) ($options['real_time_output'] ?? false);

    if ($local) {
        // runLocally() n'a plus de délai par défaut sous Deployer 8 : on garde celui de
        // Deployer 7, pour qu'une commande bloquée ne fige pas la tâche indéfiniment.
        // runLocally($command, $cwd, $timeout, $idleTimeout, $secrets, $env, $forceOutput)
        return runLocally($command, null, $timeout ?? (int) get('default_timeout', 300), null, null, null, $forceOutput);
    }

    // run($command, $cwd, $env, $secrets, $nothrow, $forceOutput, $timeout)
    return run($command, null, null, null, false, $forceOutput, $timeout);
}

/**
 * Exécute une commande sur un environnement, local ou distant.
 */
function transferRun(?Host $env, string $command, array $options = []): string
{
    if ($env === null) {
        return transferExec(true, $command, $options);
    }

    $output = '';

    on($env, static function () use ($command, $options, &$output): void {
        $output = transferExec(false, $command, $options);
    });

    return $output;
}

/**
 * Comme transferRun(), mais depuis la racine de l'installation WordPress pour que
 * WP-CLI trouve le site. run() encadre la commande de parenthèses après le `cd` :
 * les pipes et les `set -o pipefail` restent donc corrects.
 */
function transferWpRun(?Host $env, string $command, array $options = []): string
{
    if ($env === null) {
        return transferExec(true, $command, $options);
    }

    $output = '';

    on($env, static function () use ($command, $options, &$output): void {
        within('{{current_path}}', static function () use ($command, $options, &$output): void {
            $output = transferExec(false, $command, $options);
        });
    });

    return $output;
}

function transferTest(?Host $env, string $command): bool
{
    return trim(transferWpRun($env, "if $command; then echo +true; fi")) === '+true';
}

/**
 * Site local visé par la tâche en cours : lu, ou remplacé si $site est fourni.
 *
 * Une variable statique suffit : elle ne sert qu'à l'intérieur d'une tâche, donc d'un
 * processus. Chaque tâche de transfert la fixe au début, ce qui efface celle d'avant.
 *
 * @return array{host: string, env: array<string, string>, uploads: string}
 */
function transferLocalSite(?array $site = null): array
{
    static $current = ['host' => '', 'env' => [], 'uploads' => ''];

    if ($site !== null) {
        $current = $site;
    }

    return $current;
}

/**
 * Fixe le site local de la tâche d'après l'hôte distant concerné : la source d'un pull,
 * la destination d'un push, qui n'est pas forcément l'hôte courant (--to). null : site
 * local par défaut.
 */
function transferUseLocalSite(?Host $host): void
{
    $site = ['host' => '', 'env' => [], 'uploads' => ''];

    if ($host !== null) {
        on($host, static function () use ($host, &$site): void {
            $site = [
                'host' => $host->getAlias(),
                'env' => transferValidateLocalEnv(get('transfer_local_env', [])),
                'uploads' => trim((string) get('transfer_local_uploads_path', '')),
            ];
        });
    }

    transferLocalSite($site);
}

/**
 * Contrôle et convertit {{transfer_local_env}}. Fonction pure.
 *
 * Une valeur contenant « {{ » est refusée : Deployer la remplacerait dans la commande,
 * selon l'hôte courant.
 *
 * @param mixed $values
 * @return array<string, string>
 */
function transferValidateLocalEnv($values): array
{
    if (!is_array($values)) {
        throw new \InvalidArgumentException('transfer_local_env doit être une liste de variables « NOM: valeur ».');
    }

    $env = [];

    foreach ($values as $name => $value) {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', (string) $name) !== 1) {
            throw new \InvalidArgumentException(sprintf('transfer_local_env : nom de variable invalide « %s ».', $name));
        }

        if (is_bool($value)) {
            $value = $value ? 'true' : 'false';
        }

        if (!is_scalar($value) || strpos((string) $value, '{{') !== false) {
            throw new \InvalidArgumentException(sprintf(
                'transfer_local_env : valeur invalide pour « %s » (texte ou nombre attendu, sans « {{ »).',
                $name,
            ));
        }

        $env[$name] = (string) $value;
    }

    return $env;
}

/**
 * @return array<string, string>
 */
function transferLocalEnv(): array
{
    return transferLocalSite()['env'];
}

/**
 * Préfixe des commandes WP-CLI locales : « env NOM='valeur' … », ou vide. `env` et non
 * une affectation nue, que `ddev exec` prendrait pour le nom de la commande.
 */
function transferLocalEnvPrefix(): string
{
    $env = transferLocalEnv();

    if ($env === []) {
        return '';
    }

    $prefix = 'env ';

    foreach ($env as $name => $value) {
        $prefix .= $name . '=' . escapeshellarg($value) . ' ';
    }

    return $prefix;
}

function transferWpBin(?Host $env): string
{
    return $env === null ? transferLocalEnvPrefix() . '{{bin/wp_local}}' : '{{bin/wp}}';
}

/**
 * WP-CLI du serveur, sans tenir compte du projet : phar du recipe s'il existe, sinon
 * `wp` du PATH, sinon téléchargement du phar. À appeler dans le contexte de l'hôte
 * (closure `bin/wp`). Rend une commande avec ses {{placeholders}}.
 */
function transferWpServerBin(): string
{
    if (test('[ -f {{deploy_path}}/.dep/wp-cli.phar ]')) {
        return '{{bin/php}} {{transfer_wp_php_args}} {{deploy_path}}/.dep/wp-cli.phar';
    }

    if (commandExist('wp')) {
        return 'wp';
    }

    warning('WP-CLI introuvable. Installation dans "{{deploy_path}}/.dep/wp-cli.phar".');

    // -fsS et non -o seul : sans -f, curl écrit la page d'erreur HTTP DANS le fichier
    // et rend malgré tout 0. Le `test -f` de la première branche accepterait alors
    // pour toujours un wp-cli.phar de quelques octets contenant « 404: Not Found », et
    // tout appel WP-CLI casserait sur une erreur PHP — y compris ceux de db:pull.
    run('curl -fsS -o {{deploy_path}}/.dep/wp-cli.phar https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar');

    return '{{bin/php}} {{transfer_wp_php_args}} {{deploy_path}}/.dep/wp-cli.phar';
}

/**
 * Commande WP-CLI qui choisit, À CHAQUE EXÉCUTION, le WP-CLI du projet s'il est dans le
 * répertoire courant, et $fallback sinon. Fonction pure.
 *
 * Le choix se fait dans le shell et non en PHP, pour deux raisons :
 *
 *  - Deployer garde la valeur de `bin/wp` une fois calculée (par hôte, et d'une tâche à
 *    l'autre). Un choix figé au premier appel vaudrait pour toutes les releases : pendant
 *    `dep deploy`, deploy:db-backup lance WP-CLI dans la release en ligne et wp:update-db
 *    dans la nouvelle, dont les vendor peuvent différer ;
 *  - c'est le vendor du répertoire courant que charge wp-config.php (Bedrock : wp-cli.yml
 *    à la racine du projet). {{release_or_current_path}} ne le désigne pas toujours : avant
 *    `deploy:symlink`, il vaut la nouvelle release alors que deploy:db-backup tourne dans
 *    {{current_path}}.
 *
 * Toutes les commandes WP-CLI du recipe tournent à la racine d'une release
 * (transferWpRun() : within('{{current_path}}')). Ailleurs (dossier personnel, autre
 * dossier), pas de vendor : $fallback, comme avant.
 *
 * Le paquet wp-cli/wp-cli-bundle est exigé en plus de boot-fs.php : wp-cli/wp-cli seul est
 * le framework sans aucune commande (ni `db`, ni `search-replace`).
 *
 * Les valeurs sont résolues avant l'appel ($php contient des apostrophes) : le script est
 * échappé d'un bloc. `exec` garde l'entrée standard (imports par pipe) et le code de sortie.
 *
 * @param string $php      PHP et ses options (`{{bin/php}} {{transfer_wp_php_args}}` résolu)
 * @param string $fallback WP-CLI à lancer hors projet (résolu)
 */
function transferWpPreferProject(string $php, string $fallback): string
{
    $boot = 'vendor/wp-cli/wp-cli/php/boot-fs.php';

    $script = sprintf(
        'if [ -f %1$s ] && [ -d vendor/wp-cli/wp-cli-bundle ]; then exec %2$s %1$s "$@"; fi; exec %3$s "$@"',
        $boot,
        trim($php),
        trim($fallback),
    );

    return 'sh -c ' . escapeshellarg($script) . ' wp';
}

/**
 * Réponse d'une commande WP-CLI de lecture mono-ligne : la dernière ligne non vide.
 *
 * PHP écrit ses avertissements sur stdout dès que display_errors est actif — c'est le
 * cas sous DDEV — et WP-CLI ne les en sépare pas. Sous PHP 8.4, la moindre lecture
 * arrive donc précédée de lignes « Deprecated: … » émises par WP-CLI lui-même ou par
 * le code du projet. Un trim() les garde : c'est ainsi qu'un db:pull a pris tout ce
 * bloc pour l'URL locale et l'a écrit devant chaque URL de la base. Le code de sortie
 * ne protège de rien, les dépréciations n'en changent pas.
 */
function transferWpLastLine(string $output): string
{
    $lines = array_filter(array_map('trim', preg_split('/\R/', $output)), 'strlen');

    return $lines === [] ? '' : end($lines);
}

/**
 * Vérifie qu'une installation WordPress est exploitable, en CONSERVANT ce que
 * WP-CLI répond quand elle ne l'est pas.
 *
 * Le stderr est capturé au lieu d'être jeté dans /dev/null : sans lui, n'importe
 * quelle défaillance se réduisait à un « WordPress n'est pas installé » trompeur,
 * alors que WordPress est le plus souvent bel et bien installé. Les causes
 * réellement rencontrées sont ailleurs — un `path` de wp-cli.yml qui ne désigne
 * pas le cœur de WordPress (sous Bedrock « web/wp », pas « web »), une base
 * injoignable depuis le CLI, ou un {{bin/wp}} incompatible.
 *
 * @return array{0: bool, 1: string} [installé, sortie de WP-CLI]
 */
function transferWpIsInstalled(?Host $env): array
{
    // --no-color : sinon le message d'erreur arrive truffé de codes ANSI.
    $command = transferWpBin($env) . ' core is-installed --skip-plugins --skip-themes --no-color';

    // On se fie à un marqueur et non au code de sortie : un exit non nul ferait
    // lever run() par Deployer avant qu'on ait pu lire l'explication de WP-CLI.
    $output = transferWpRun($env, "if $command 2>&1; then echo '+dep-installed'; fi");

    return [
        strpos($output, '+dep-installed') !== false,
        trim(str_replace('+dep-installed', '', $output)),
    ];
}

/**
 * Vérifie qu'une commande WP-CLI est réellement enregistrée sur un environnement.
 *
 * Tester l'existence du binaire (`command -v wp`) ne dit rien de ses capacités :
 * « wp-cli/wp-cli » installé seul ne connaît aucune commande. Pire, l'échec est
 * silencieux quand la base est vide — WP-CLI charge WordPress pour chercher la
 * commande ailleurs, `wp_not_installed()` déclenche une redirection, et le processus
 * se termine avec le code de sortie 0. Autrement dit `wp db clean` rend la main sans
 * rien faire ET sans erreur, juste avant un import.
 *
 * `cli cmd-dump` interroge le registre et ne dépend pas de l'état de la base.
 */
function transferWpHasCommand(?Host $env, string $command, ?string $bin = null): bool
{
    $bin ??= transferWpBin($env);

    $count = trim(transferWpRun($env, sprintf(
        '%s cli cmd-dump --skip-plugins --skip-themes 2>/dev/null | grep -c %s || true',
        $bin,
        escapeshellarg(sprintf('"name":"%s"', $command)),
    )));

    return (int) $count > 0;
}

/**
 * Diagnostic exploitable quand WordPress n'est pas utilisable sur un environnement.
 *
 * C'est presque toujours la configuration du projet qui est en cause, pas le
 * recipe : sans le message de WP-CLI, le binaire employé et le répertoire
 * d'exécution, l'utilisateur·rice n'a aucune prise sur l'erreur.
 */
function transferWpMissingDiagnosis(?Host $env, string $wpOutput): string
{
    $lines = [];

    foreach (explode("\n", $wpOutput) as $line) {
        if (trim($line) !== '') {
            $lines[] = '   WP-CLI : ' . trim($line);
        }
    }

    $lines[] = '   Binaire : ' . transferResolve($env, transferWpBin($env));
    $lines[] = '   Exécuté depuis : ' . ($env === null
        ? transferProjectRoot()
        : transferResolvePath($env, '{{current_path}}'));
    $lines[] = '   Piste la plus fréquente : le « path » du wp-cli.yml du projet doit désigner le';
    $lines[] = '   cœur de WordPress — sous Bedrock « web/wp », et non « web ».';

    return implode("\n", $lines);
}

/**
 * Résout les {{placeholders}} dans le contexte d'un environnement donné.
 *
 * Indispensable pour afficher une commande contenant {{bin/wp}} : hors du contexte
 * de son hôte, ce placeholder serait résolu contre l'hôte courant — ce qui, en
 * plus d'être faux, déclencherait un appel distant parasite puisque sa valeur est
 * calculée par une closure qui teste la présence du binaire.
 */
function transferResolve(?Host $env, string $value): string
{
    if ($env === null) {
        return parse($value);
    }

    $resolved = '';

    on($env, static function () use ($value, &$resolved): void {
        $resolved = parse($value);
    });

    return $resolved;
}

/**
 * Comme transferResolve(), mais rend le chemin exploitable ENTRE QUOTES.
 *
 * Deployer tolère un `deploy_path` relatif au HOME (« ~/public_html ») parce qu'il
 * ne quote pas ses `cd`. Ici, tout chemin passe par escapeshellarg() — et un « ~ »
 * entre quotes simples n'est pas expansé par le shell. Sans cette résolution, le
 * recipe crée un répertoire *littéralement* nommé « ~ », y range les sauvegardes
 * tout en annonçant un autre emplacement, et ne trouve plus le dossier uploads.
 *
 * Le HOME est lu une fois par environnement. Les formes « ~utilisateur/… » ne sont
 * pas traitées : Deployer ne les produit pas.
 */
function transferResolvePath(?Host $env, string $value): string
{
    $path = transferResolve($env, $value);

    if ($path !== '~' && strpos($path, '~/') !== 0) {
        return $path;
    }

    static $homes = [];
    $key = transferEnvLabel($env);

    if (!array_key_exists($key, $homes)) {
        $homes[$key] = trim(transferRun($env, 'printf %s "$HOME"'));
    }

    return $homes[$key] === '' ? $path : $homes[$key] . substr($path, 1);
}

/**
 * Taille lisible d'un fichier ou d'un dossier, sur n'importe quel environnement.
 */
function transferSize(?Host $env, string $path, bool $summarize = false): string
{
    return trim(transferRun($env, sprintf('du -h%s %s | cut -f1', $summarize ? 's' : '', escapeshellarg($path))));
}

/**
 * Commande locale purement informative : ne doit jamais faire échouer la tâche.
 */
function transferTryLocally(string $command): ?string
{
    try {
        return trim(runLocally($command)) ?: null;
    } catch (\Throwable $e) {
        return null;
    }
}

/**
 * Options de connexion SSH calculées par Deployer pour un hôte.
 * Deployer 8 a renommé connectionOptionsArray() en connectionOptions().
 *
 * @return string[]
 */
function transferSshOptions(Host $host): array
{
    return method_exists($host, 'connectionOptions')
        ? $host->connectionOptions()
        : $host->connectionOptionsArray();
}

/**
 * Script sh qui réécrit chaque seconde, sur une seule ligne, la taille d'un fichier en
 * cours d'écriture et le temps écoulé.
 *
 * Il tourne jusqu'à ce qu'on l'arrête. Sur un serveur, la fermeture de la connexion
 * fait échouer printf, d'où le `|| exit 0`. $timeout borne sa durée dans tous les cas.
 * Chaque mise à jour ramène le curseur en colonne 0 : une ligne relayée par Deployer
 * remplace alors le compteur au lieu de s'y accoler.
 */
function transferWatchScript(string $watchedFile, string $label, int $timeout): string
{
    return strtr(
        <<<'SH'
        dep_start=$(date +%s)
        dep_s=0
        while [ "$dep_s" -lt :TIMEOUT: ]; do
            sleep 1
            dep_s=$(( $(date +%s) - dep_start ))
            dep_size=$(du -h :FILE: 2>/dev/null | cut -f1)
            printf '\r      … %s %s (%d:%02d)\033[K\r' :LABEL: "${dep_size:-0}" "$((dep_s / 60))" "$((dep_s % 60))" || exit 0
        done
        SH,
        [
            ':TIMEOUT:' => (string) $timeout,
            ':FILE:' => escapeshellarg($watchedFile),
            ':LABEL:' => escapeshellarg($label),
        ],
    );
}

/**
 * Commande (tableau pour proc_open) qui exécute un script sh sur l'environnement visé,
 * à côté de la commande suivie par Deployer.
 *
 * BatchMode : aucune question ne doit s'afficher pendant l'opération. ControlMaster=no
 * réutilise la connexion partagée de Deployer sans jamais en devenir le maître : arrêter
 * le suivi ne peut donc pas couper la commande suivie. Ces options passent en premier,
 * ssh retenant la première valeur rencontrée.
 *
 * @return string[]
 */
function transferWatchCommand(?Host $env, string $script): array
{
    if (transferIsLocalEndpoint($env)) {
        return ['sh', '-c', $script];
    }

    // Pas d'escapeshellarg() : selon la locale, il retire les caractères non ASCII (« … »).
    $remote = "sh -c '" . str_replace("'", "'\\''", $script) . "'";

    if ($env->has('become') && !empty($env->get('become'))) {
        $remote = 'sudo -n -H -u ' . escapeshellarg((string) $env->get('become')) . ' ' . $remote;
    }

    return array_merge(
        ['ssh', '-o', 'BatchMode=yes', '-o', 'ConnectTimeout=5', '-o', 'ControlMaster=no'],
        transferSshOptions($env),
        [$env->connectionString(), $remote],
    );
}

/**
 * Démarre l'affichage de la taille du fichier sur {{transfer_progress_tty}}, et renvoie
 * la fonction qui l'arrête et efface la ligne. Renvoie null sans terminal, ou si la
 * connexion de suivi ne passe pas : l'appelant·e revient alors aux lignes.
 *
 * La commande suivie tourne souvent sur un serveur, qui ne voit pas ce terminal, et
 * Deployer ne relaie sa sortie que ligne par ligne. Un processus local distinct écrit
 * donc directement sur le terminal. Il est purement décoratif : rien de ce qui lui
 * arrive ne change le résultat de la commande suivie.
 */
function transferWatchStart(?Host $env, string $watchedFile, string $label, int $timeout): ?\Closure
{
    $path = trim((string) get('transfer_progress_tty'));
    $tty = $path === '' ? false : @fopen($path, 'w');

    if ($tty === false) {
        return null;
    }

    $start = static function (string $script, $output) use ($env) {
        $null = ['file', '/dev/null', 'w'];

        return @proc_open(
            transferWatchCommand($env, $script),
            [['file', '/dev/null', 'r'], $output ?? $null, $null],
            $pipes,
            transferProjectRoot(),
        );
    };

    if (!transferIsLocalEndpoint($env)) {
        $probe = $start('exit 0', null);

        if (!is_resource($probe) || proc_close($probe) !== 0) {
            fclose($tty);

            return null;
        }
    }

    $process = $start(transferWatchScript($watchedFile, $label, $timeout), $tty);

    if (!is_resource($process)) {
        fclose($tty);

        return null;
    }

    return static function () use ($process, $tty): void {
        proc_terminate($process);
        proc_close($process);
        fwrite($tty, "\r\033[K");
        fclose($tty);
    };
}

/**
 * Lance une commande longue sans sortie et affiche la taille du fichier en cours
 * d'écriture : sur une seule ligne, chaque seconde, avec un terminal
 * (transferWatchStart()), sinon une ligne toutes les 5 secondes.
 *
 * Le code de sortie est propagé dans les deux cas (`wait` pour la tâche de fond), ce qui
 * évite qu'un export raté passe pour un succès.
 */
function transferRunWatched(?Host $env, string $command, string $watchedFile, string $label, int $timeout = 7200): void
{
    $options = ['timeout' => $timeout, 'real_time_output' => true];
    $stop = transferWatchStart($env, $watchedFile, $label, $timeout);

    if ($stop !== null) {
        try {
            // Sans parenthèses : within() en ajoute, et bash lirait « (( » comme un calcul.
            transferWpRun($env, $command, $options);
        } finally {
            $stop();
        }

        return;
    }

    $script = strtr(
        <<<'SH'
        ( :COMMAND: ) &
        dep_pid=$!
        while kill -0 $dep_pid 2>/dev/null; do
            sleep 5
            if [ -f :FILE: ]; then
                echo "   … :LABEL: $(du -h :FILE: | cut -f1)"
            fi
        done
        wait $dep_pid
        SH,
        [
            ':COMMAND:' => $command,
            ':FILE:' => escapeshellarg($watchedFile),
            ':LABEL:' => $label,
        ],
    );

    transferWpRun($env, $script, $options);
}

/**
 * rsync entre deux environnements, avec progression en pourcentage.
 *
 * rsync n'accepte qu'une seule extrémité distante : on exécute donc la commande là
 * où il faut — en local pour un sens local↔distant, sur le serveur lui-même quand
 * les deux hôtes le partagent.
 *
 * On n'utilise ni download()/upload() ni la barre de progression de Deployer :
 * celle-ci se base sur le compteur `to-chk` de rsync, que rsync n'émet qu'à la
 * toute fin pour un fichier unique (la barre saute de 0 à 100 %). La progression
 * native de rsync sépare par ailleurs ses mises à jour par des \r que Deployer
 * n'interprète pas : on les convertit en lignes et on n'en garde qu'une par palier
 * de 10 %.
 */
function transferRsyncRunHost(?Host $from, ?Host $to): ?Host
{
    return !transferIsLocalEndpoint($from) && !transferIsLocalEndpoint($to) ? $from : null;
}

/**
 * Force rsync à vider sa sortie ligne à ligne.
 *
 * Hors terminal, rsync bufferise par blocs de 4 Ko : une progression faite de lignes
 * courtes n'apparaîtrait que par paquets de ~160. --outbuf n'existe qu'à partir de
 * rsync 3.1, d'où la détection — une option inconnue ferait échouer la commande.
 *
 * À n'utiliser QUE pour une sortie en lignes : la progression de transfert est
 * séparée par des \r, que le mode ligne ne viderait jamais.
 *
 * @return string[]
 */
function transferRsyncLineBuffered(?Host $env): array
{
    static $supported = [];
    $key = transferEnvLabel($env);

    if (!array_key_exists($key, $supported)) {
        $supported[$key] = transferTest($env, 'rsync --help 2>&1 | grep -q -- --outbuf');
    }

    return $supported[$key] ? ['--outbuf=L'] : [];
}

function transferRsyncCommand(?Host $from, string $fromPath, ?Host $to, string $toPath, array $options): array
{
    $runOn = null;
    $sshHost = null;
    $source = $fromPath;
    $destination = $toPath;
    $fromIsLocal = transferIsLocalEndpoint($from);
    $toIsLocal = transferIsLocalEndpoint($to);

    if (!$fromIsLocal && !$toIsLocal) {
        if (!transferSameServer($from, $to)) {
            throw new \RuntimeException('rsync direct impossible entre deux serveurs distincts : passer par le local.');
        }

        // Même machine : rsync tourne là-bas, avec deux chemins locaux.
        $runOn = $from;
    } elseif (!$fromIsLocal) {
        $sshHost = $from;
        $source = $from->connectionString() . ':' . $fromPath;
    } elseif (!$toIsLocal) {
        $sshHost = $to;
        $destination = $to->connectionString() . ':' . $toPath;
    }

    if ($sshHost !== null) {
        // rsync retire les quotes en découpant la valeur de -e : les options de
        // connexion calculées par Deployer sont réutilisables telles quelles.
        $options[] = '-e';
        $options[] = 'ssh ' . implode(' ', transferSshOptions($sshHost));
    }

    $command = 'rsync ' . implode(' ', array_map('escapeshellarg', $options))
        . ' ' . escapeshellarg($source) . ' ' . escapeshellarg($destination);

    return [$runOn, $command];
}

/**
 * Fragment shell qui ouvre le terminal de {{transfer_progress_tty}} sur le
 * descripteur 3 et pose dep_tty=1, ou laisse dep_tty vide (réglage vide, pas de
 * terminal : CI, ssh sans -t, script exécuté sur un serveur).
 *
 * L'échec d'ouverture est testé dans un `if`, pour ne pas déclencher `set -e`.
 * Le chemin est lu ici, en local : seul un script lancé sur cette machine voit le
 * terminal de qui lance `dep`. Sur un serveur, /dev/tty ne s'ouvre pas.
 */
function transferProgressTtyOpen(): string
{
    $tty = trim((string) get('transfer_progress_tty'));

    if ($tty === '') {
        return 'dep_tty=';
    }

    return sprintf('dep_tty=; if { exec 3>%s; } 2>/dev/null; then dep_tty=1; fi', escapeshellarg($tty));
}

/** Fragment shell qui efface la ligne du compteur et referme le terminal. */
function transferProgressTtyClose(): string
{
    return 'if [ -n "$dep_tty" ]; then printf \'\r\033[K\' >&3; exec 3>&-; fi';
}

/**
 * Simule un rsync et compte ce qu'il ferait réellement, sans rien écrire.
 *
 * Sert à répondre AVANT d'agir à la question « pourquoi rien n'a été copié ? » :
 * la vérification rapide de rsync compare la taille et la date de modification,
 * pas le contenu. Un fichier modifié à taille et date identiques serait donc
 * ignoré — d'où l'option --checksum pour comparer sur le contenu.
 *
 * Avec --stats parmi les options, le bilan de rsync donne aussi le volume à transférer
 * (« Total transferred file size »), lu dans la même passe : sur un gros arbre
 * distant, une seconde simulation doublerait le temps de listage. La clé « bytes »
 * n'existe qu'avec --stats, et vaut null si ce bilan est illisible (rsync qui ne
 * l'émet pas).
 *
 * $showProgress à faux : rien n'est affiché en direct (ni paliers, ni bilan brut),
 * l'appelant présente lui-même le résultat. uploads:pull --minimal s'en sert pour
 * n'afficher qu'une ligne.
 *
 * @return array{transfer: int, delete: int, bytes?: ?int}
 */
function transferRsyncPreview(
    ?Host $from,
    string $fromPath,
    ?Host $to,
    string $toPath,
    array $extraOptions = [],
    int $totalFiles = 0,
    bool $showProgress = true
): array {
    // -ii (double) et non -i : avec -i simple, rsync n'émet AUCUNE ligne pour les
    // fichiers inchangés, il n'y aurait donc rien à compter pour jauger l'avancement.
    // Doublé, il sort une ligne par fichier examiné : « .f » inchangé, « *deleting » à
    // supprimer, et pour un transfert le premier caractère donne le SENS, relativement
    // à la machine qui exécute rsync : « > » reçu (pull), « < » envoyé (push). Compter
    // « > » seul rendait donc 0 sur tout push, et uploads:push concluait « rien à
    // faire » avant même de synchroniser quoi que ce soit.
    $options = array_merge(
        ['-a', '--dry-run', '-ii'],
        transferRsyncLineBuffered(transferRsyncRunHost($from, $to)),
        $extraOptions,
    );
    [$runOn, $command] = transferRsyncCommand($from, $fromPath, $to, $toPath, $options);

    // Un palier tous les 10 % du nombre de fichiers source, à défaut tous les 500.
    $step = $totalFiles > 0 ? max(1, (int) floor($totalFiles / 10)) : 500;
    $suffix = $totalFiles > 0 ? sprintf(' sur ~%d', $totalFiles) : '';

    // Avec un terminal, un compteur sur une ligne (voir transferProgressTtyOpen()).
    // Sans terminal, les paliers en lignes si $showProgress, rien sinon.
    $lines = $showProgress
        ? <<<'SH'
                elif [ "$dep_n" -ge "$dep_next" ]; then
                    dep_next=$((dep_n + :STEP:))
                    printf '   … %d fichiers analysés:SUFFIX:\n' "$dep_n"
        SH
        : '';
    $progress = <<<'SH'
                if [ -n "$dep_tty" ]; then
                    if [ $((dep_n % 50)) -eq 0 ]; then
                        printf '\r      … %d fichiers analysés:SUFFIX:' "$dep_n" >&3
                    fi
        :LINES:
                fi
        SH;
    $progress = strtr($progress, [':LINES:' => $lines]);
    $ttyOpen = transferProgressTtyOpen();
    $ttyClose = transferProgressTtyClose();

    // `set -e` est indispensable : sans lui, un rsync en échec renverrait
    // silencieusement « 0 fichier à transférer ».
    $script = strtr(
        <<<'SH'
        set -e
        set -o pipefail
        :RSYNC: | {
            dep_n=0
            dep_t=0
            dep_d=0
            dep_s=
            dep_next=:STEP:
        :TTY_OPEN:
            while IFS= read -r dep_line; do
                dep_n=$((dep_n + 1))
                case $dep_line in
                    '<'*|'>'*) dep_t=$((dep_t + 1)) ;;
                    '*deleting'*) dep_d=$((dep_d + 1)) ;;
                    'Total transferred file size:'*) dep_s=$(printf '%s' "$dep_line" | tr -cd '0-9') ;;
                esac
        :PROGRESS:
            done
        :TTY_CLOSE:
            printf '   → %d fichier(s) à transférer, %d à supprimer à la destination.\n' "$dep_t" "$dep_d"
            if [ -n "${dep_s:-}" ]; then
                printf '   → %s octet(s) à transférer.\n' "$dep_s"
            fi
        }
        SH,
        [
            ':TTY_OPEN:' => $ttyOpen,
            ':PROGRESS:' => $progress,
            ':TTY_CLOSE:' => $ttyClose,
        ],
    );
    $script = strtr($script, [
        ':RSYNC:' => $command,
        ':STEP:' => (string) $step,
        ':SUFFIX:' => $suffix,
    ]);

    $output = transferRun($runOn, $script, ['timeout' => 14400, 'real_time_output' => $showProgress]);

    // La dernière ligne porte le bilan, et sert à la fois d'affichage et de résultat.
    if (!preg_match('/(\d+) fichier\(s\) à transférer, (\d+) à supprimer/', $output, $matches)) {
        throw new \RuntimeException('Impossible de lire le bilan de la simulation rsync.');
    }

    $result = [
        'transfer' => (int) $matches[1],
        'delete' => (int) $matches[2],
    ];

    if (in_array('--stats', $extraOptions, true)) {
        $result['bytes'] = preg_match('/(\d+) octet\(s\) à transférer\./', $output, $bytes) ? (int) $bytes[1] : null;
    }

    return $result;
}

/**
 * Taille lisible, en unités binaires et notation française : 512 o, 10 Ko, 4,2 Mo.
 */
function transferHumanBytes(int $bytes): string
{
    $units = ['o', 'Ko', 'Mo', 'Go', 'To'];
    $value = (float) $bytes;
    $unit = 0;

    while ($value >= 1024 && $unit < count($units) - 1) {
        $value /= 1024;
        $unit++;
    }

    $number = $unit === 0 ? (string) $bytes : number_format($value, 1, ',', ' ');

    return preg_replace('/,0$/', '', $number) . ' ' . $units[$unit];
}

/**
 * Lance rsync en affichant sa progression.
 *
 * Le pourcentage de --info=progress2 porte sur TOUS les fichiers de la source, y compris
 * ceux que rsync ne copie pas (déjà à jour, écartés par --max-size) : 10 Mo à copier sur
 * 100 finissent à 10 %. $totalBytes, le volume réellement à copier (« bytes » de
 * transferRsyncPreview()), sert donc de base au calcul :
 * - un volume : pourcentage calculé ici ;
 * - 0 : tout est à copier, le pourcentage de rsync est juste ;
 * - null : inconnu. Celui de rsync ne sert que pour un fichier seul ; pour un dossier
 *   (slash final), aucun pourcentage n'est affiché.
 *
 * Le temps restant est toujours calculé ici : à la fin de chaque fichier, rsync écrit à
 * sa place le temps écoulé, seul visible quand les fichiers sont petits.
 */
function transferRsync(
    ?Host $from,
    string $fromPath,
    ?Host $to,
    string $toPath,
    array $extraOptions = [],
    ?int $totalBytes = null
): void {
    if ($totalBytes === null && substr($fromPath, -1) !== '/') {
        $totalBytes = 0;
    }

    // --no-inc-recursive : rsync connaît la taille totale dès le départ, sans quoi
    // le pourcentage serait faux tant que le parcours des fichiers n'est pas fini.
    $options = array_merge(['-a', '--no-inc-recursive', '--info=progress2', '--human-readable', '--stats'], $extraOptions);
    [$runOn, $rsync] = transferRsyncCommand($from, $fromPath, $to, $toPath, $options);

    // rsync sépare ses mises à jour de progression par des \r. On les lit avec une
    // boucle `read -d`, et surtout pas via un pipe vers awk ou tr : ceux-ci lisent
    // leur entrée par blocs, ce qui ne restituait toute la progression qu'à la fin
    // du transfert (mesuré). `read` consomme l'entrée octet par octet, donc chaque
    // palier s'affiche à l'instant où rsync l'émet.
    $script = strtr(
        <<<'SH'
        set -o pipefail
        :RSYNC: | {
            dep_last=-100
            dep_total=:TOTAL:
            dep_start=$SECONDS
        :TTY_OPEN:
            while IFS= read -r -d $'\r' dep_line; do
                set -- $dep_line
                dep_pct=${2%\%}
                case $dep_pct in (*[!0-9]*|'') continue;; esac
                dep_time=$((SECONDS - dep_start))
                dep_known=$dep_total
                if [ "${dep_total:-0}" -gt 0 ]; then
                    # 325.44M → 325440000 : --human-readable compte en milliers. L'écriture
                    # dépend de la version de rsync (300.00K en 3.5.0, 300KB en 3.5.2) : le
                    # « B » est retiré, les décimales sont ramenées à trois, soit des
                    # millièmes d'unité.
                    dep_done=${1%B}
                    case $dep_done in
                        *[Kk]) dep_mult=1 ;;
                        *M) dep_mult=1000 ;;
                        *G) dep_mult=1000000 ;;
                        *T) dep_mult=1000000000 ;;
                        *) dep_mult=0 ;;
                    esac
                    if [ "$dep_mult" -gt 0 ]; then
                        dep_done=${dep_done%?}
                        case $dep_done in
                            *[.,]*) dep_dec=${dep_done#*[.,]}000 ;;
                            *) dep_dec=000 ;;
                        esac
                        dep_done=${dep_done%%[.,]*}${dep_dec:0:3}
                    else
                        dep_done=${dep_done//[.,]/}
                        dep_mult=1
                    fi
                    case $dep_done in
                        # Écriture inconnue : la quantité telle quelle, sans pourcentage.
                        *[!0-9]*|'') dep_known= ;;
                        *)
                            dep_pct=$((10#$dep_done * dep_mult * 100 / dep_total))
                            if [ "$dep_pct" -gt 100 ]; then dep_pct=100; fi
                            ;;
                    esac
                fi
                if [ -z "$dep_known" ]; then
                    # Volume inconnu : ni pourcentage ni temps restant. Sans terminal,
                    # un palier toutes les 30 secondes.
                    dep_step=$((dep_time / 3))
                    printf -v dep_text '%s transférés (%s, en %d:%02d:%02d)' "$1" "$3" \
                        $((dep_time / 3600)) $((dep_time % 3600 / 60)) $((dep_time % 60))
                else
                    dep_step=$dep_pct
                    printf -v dep_text '%d%% transférés (%s, %s' "$dep_pct" "$1" "$3"
                    if [ "$dep_pct" -gt 0 ] && [ "$dep_time" -gt 0 ]; then
                        dep_left=$((dep_time * (100 - dep_pct) / dep_pct))
                        printf -v dep_text '%s, reste %d:%02d:%02d' "$dep_text" \
                            $((dep_left / 3600)) $((dep_left % 3600 / 60)) $((dep_left % 60))
                    fi
                    dep_text="$dep_text)"
                fi
                if [ -n "$dep_tty" ]; then
                    printf '\r      … %s\033[K' "$dep_text" >&3
                elif [ "$dep_step" -ge "$((dep_last + 10))" ]; then
                    dep_last=$dep_step
                    printf '   … %s\n' "$dep_text"
                fi
            done
        :TTY_CLOSE:
            # Ce qui suit le dernier \r porte le bilan --stats de rsync. Il lève
            # l'ambiguïté d'un transfert à 0 % : rsync n'envoie que ce qui diffère,
            # donc « 0 fichier » signifie que la destination était déjà à jour, et
            # non qu'il ne s'est rien passé.
            printf '%s\n' "$dep_line" \
                | grep -E '^(Number of regular files transferred|Total transferred file size)' \
                | sed -e 's/^Number of regular files transferred: /   bilan : /' \
                      -e 's/^Total transferred file size: /   volume transféré : /' \
                      -e 's/^   bilan : /   fichiers transférés : /' \
                      -e 's/ bytes$/ octets/' || true
        }
        SH,
        [
            ':RSYNC:' => $rsync,
            ':TOTAL:' => $totalBytes === null ? '' : (string) $totalBytes,
            ':TTY_OPEN:' => transferProgressTtyOpen(),
            ':TTY_CLOSE:' => transferProgressTtyClose(),
        ],
    );

    transferRun($runOn, $script, ['timeout' => 14400, 'real_time_output' => true]);
}

/*
|--------------------------------------------------------------------------
| Répertoires de travail et nettoyage
|--------------------------------------------------------------------------
*/

/**
 * Fichier d'état listant les répertoires temporaires créés, tous environnements
 * confondus (un push en implique jusqu'à trois : source, local, destination).
 *
 * L'état est persisté sur le disque local et non dans une variable statique :
 * Deployer exécute chaque tâche dans un processus distinct, donc une tâche
 * enregistrée via fail() ne verrait rien de ce que la tâche en échec a mis en
 * mémoire. C'est aussi ce qui permet de nettoyer un hôte source qui n'était pas
 * dans le sélecteur.
 */
function transferStateFile(): string
{
    return transferProjectRoot() . '/.dep/transfer-state.json';
}

/**
 * @return array<int, array{env: ?string, workdir: string}>
 */
function transferReadState(): array
{
    $file = transferStateFile();

    if (!is_file($file)) {
        return [];
    }

    $data = json_decode((string) file_get_contents($file), true);

    return is_array($data) ? $data : [];
}

function transferResetState(): void
{
    $file = transferStateFile();

    if (is_file($file)) {
        unlink($file);
    }
}

function transferRegisterWorkdir(?Host $env, string $workdir): void
{
    $entries = transferReadState();
    $entries[] = ['env' => ($env !== null ? $env->getAlias() : null), 'workdir' => $workdir];

    $file = transferStateFile();

    if (!is_dir(dirname($file))) {
        mkdir(dirname($file), 0775, true);
    }

    file_put_contents($file, (string) json_encode($entries, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
}

/**
 * Crée (une seule fois par environnement) un répertoire de travail unique, et
 * purge au passage les orphelins d'une exécution interrompue brutalement (Ctrl+C,
 * coupure SSH). Le filtre sur le nom garantit qu'on ne supprime que nos propres
 * dossiers horodatés.
 */
function transferWorkdir(?Host $env): string
{
    foreach (transferReadState() as $entry) {
        if ($entry['env'] === ($env !== null ? $env->getAlias() : null)) {
            return $entry['workdir'];
        }
    }

    $base = $env === null
        ? get('transfer_local_tmp_dir')
        : transferResolvePath($env, '{{transfer_tmp_dir}}');

    $workdir = $base . '/' . date('Ymd-His') . '-' . substr(md5(uniqid('', true)), 0, 6);

    transferRun($env, 'mkdir -p ' . escapeshellarg($workdir));
    transferRun($env, sprintf(
        'find %s -mindepth 1 -maxdepth 1 -type d -name "20*-*-*" -mtime +1 -exec rm -rf {} + 2>/dev/null || true',
        escapeshellarg($base),
    ));

    transferRegisterWorkdir($env, $workdir);
    info(sprintf('Répertoire temporaire (%s) : <comment>%s</comment>', transferEnvLabel($env), $workdir));

    return $workdir;
}

/**
 * Supprime tous les répertoires de travail créés, sur tous les environnements.
 */
task('transfer:cleanup', static function (): void {
    $hosts = Deployer::get()->hosts;

    foreach (transferReadState() as $entry) {
        $alias = $entry['env'] ?? null;

        if ($alias !== null && !$hosts->has($alias)) {
            warning(sprintf('Hôte « %s » introuvable : %s n\'a pas été nettoyé.', $alias, $entry['workdir']));

            continue;
        }

        $env = $alias === null ? null : $hosts->get($alias);

        info(sprintf(
            '🧹 Nettoyage du répertoire temporaire (%s) : <comment>%s</comment>',
            transferEnvLabel($env),
            $entry['workdir'],
        ));
        transferRun($env, 'rm -rf ' . escapeshellarg($entry['workdir']));
        // Retire le dossier parent s'il est vide : aucune trace résiduelle.
        transferRun($env, 'rmdir ' . escapeshellarg(dirname($entry['workdir'])) . ' 2>/dev/null || true');
    }

    transferResetState();
})->hidden();

/*
|--------------------------------------------------------------------------
| Questions et garde-fous
|--------------------------------------------------------------------------
*/

/**
 * Demande confirmation avant une action qui modifie un environnement.
 *
 * On se fie uniquement à Deployer pour détecter l'interactivité : `ddev php`
 * n'alloue pas de TTY, donc tester stream_isatty(STDIN) ferait sauter la question
 * alors qu'on est bien en interactif. Pour sauter l'étape : `dep ... -n`.
 *
 * $default vaut toujours false chez les appelants : sans TTY et sans -n, Symfony
 * retombe silencieusement sur la réponse par défaut, et un true ferait donc écrire
 * sans décision. Voir CLAUDE.md, « Le défaut d'une question qui écrit ».
 */
function transferConfirm(string $question, bool $default): bool
{
    if (!input()->isInteractive()) {
        warning('Mode non interactif (-n) : question ignorée, réponse « non ».');

        return false;
    }

    return askConfirmation($question, $default);
}

/**
 * Demande confirmation avant une écriture de travail volumineuse — une archive, un
 * staging — dont le seul enjeu est l'espace disque : le site n'est pas touché et le
 * fichier est supprimé en fin de tâche.
 *
 * Le mode non interactif ne vaut PAS refus ici, contrairement à transferConfirm() :
 * bloquer rendrait les tâches inutilisables en scripté sans rien protéger de
 * durable. Les écritures qui modifient réellement un environnement — import, rsync
 * vers une destination — restent, elles, refusées en -n.
 */
function transferConfirmDiskUsage(string $question, string $size): bool
{
    if (!input()->isInteractive()) {
        warning(sprintf('Mode non interactif : poursuite sans confirmation (%s à écrire).', $size));

        return true;
    }

    return askConfirmation($question, true);
}

/**
 * Propose de réutiliser une archive déjà présente à la racine du projet plutôt que
 * d'en produire une nouvelle.
 *
 * Le tri porte sur la date de MODIFICATION et non sur l'horodatage du nom, qui ne
 * survit pas à une copie. La réponse par défaut est « non » : produire une archive
 * neuve est le comportement historique, et le seul qui ne dépende pas d'un fichier
 * dont on ignore la provenance.
 *
 * @return ?string Chemin à réutiliser, ou null pour en produire une nouvelle.
 */
function transferReuseLocalArchive(string $pattern, string $subject): ?string
{
    $window = (int) get('transfer_reuse_window');

    if ($window <= 0 || !input()->isInteractive()) {
        return null;
    }

    $candidates = glob(transferProjectRoot() . '/' . $pattern) ?: [];

    // « db-prod-* » trouve aussi « db-prod-b-<date> », fichier de l'hôte « prod-b » : un
    // texte suivi de la date, là où le nom devrait commencer par elle.
    [$before, $after] = explode('*', $pattern, 2);
    $candidates = array_values(array_filter($candidates, static function (string $path) use ($before, $after): bool {
        $middle = substr(basename($path), strlen($before), -strlen($after));

        return preg_match('/^.+-\d{8}-\d{6}/', $middle) !== 1;
    }));

    if ($candidates === []) {
        return null;
    }

    // Le plus récent suffit : si lui est hors fenêtre, les autres le sont aussi.
    usort($candidates, static fn(string $a, string $b): int => filemtime($b) <=> filemtime($a));
    $path = $candidates[0];
    $age = time() - filemtime($path);

    if ($age > $window) {
        return null;
    }

    // $subject est un groupe nominal complet — « Un dump de « production » » — et la
    // question reste neutre : « ce fichier » s'accorde avec un dump comme une archive.
    info(sprintf(
        '♻️  %s datant de %s est déjà là : <comment>./%s</comment> (%s)',
        $subject,
        $age < 3600
            ? sprintf('%d min', max(1, (int) round($age / 60)))
            : sprintf('%dh%02d', intdiv($age, 3600), intdiv($age % 3600, 60)),
        basename($path),
        transferSize(null, $path),
    ));

    if (!askConfirmation('Réutiliser ce fichier au lieu d\'en produire un nouveau ?', false)) {
        return null;
    }

    // `gzip -t` décompresse sans rien écrire et détecte la troncature, le trailer CRC
    // manquant. Un transfert interrompu laisse précisément un fichier de ce genre, qui
    // viderait la base locale avant de faire échouer l'import. Vaut aussi pour un
    // .tar.gz : c'est la couche gzip qui est testée.
    $intact = trim(transferRun(
        null,
        sprintf('if gzip -t %s 2>/dev/null; then echo +intact; fi', escapeshellarg($path)),
        ['timeout' => 1800],
    )) === '+intact';

    if (!$intact) {
        warning('Ce fichier est incomplet ou corrompu : il est ignoré, un nouveau va être produit.');

        return null;
    }

    return $path;
}

/**
 * Normalise le retour d'askChoice(), qui renvoie un tableau en sortie « quiet ».
 */
function transferChoice(string $question, array $choices, ?string $default = null): string
{
    $answer = askChoice($question, $choices, $default);

    return (string) (is_array($answer) ? array_key_first($answer) : $answer);
}

function transferIsProtected(Host $host): bool
{
    $protected = false;

    on($host, static function () use (&$protected): void {
        $protected = (bool) get('transfer_protected');
    });

    return $protected;
}

/**
 * Confirmation d'écrasement d'un environnement de destination. Un hôte protégé
 * exige la saisie de son alias : un [y/N] est trop facile à valider par réflexe.
 */
function transferConfirmDestination(Host $to): bool
{
    $alias = $to->getAlias();

    if (!input()->isInteractive()) {
        warning(sprintf('Mode non interactif : aucune écriture sur « %s ». Abandon.', $alias));

        return false;
    }

    if (!transferIsProtected($to)) {
        return askConfirmation(sprintf('Écraser les données de « %s » ?', $alias), false);
    }

    warning(sprintf('« %s » est un environnement PROTÉGÉ. Ses données vont être ÉCRASÉES.', $alias));
    $typed = ask(sprintf('Saisir « %s » pour confirmer (ou Entrée pour annuler) :', $alias));

    if (trim((string) $typed) !== $alias) {
        warning('Saisie incorrecte.');

        return false;
    }

    return true;
}

/**
 * Détermine les environnements source et destination : options --from / --to si
 * fournies, sinon question interactive.
 *
 * @return array{0: ?Host, 1: Host}
 */
function transferSelectEnvs(string $what): array
{
    $aliases = transferAliases();

    if ($aliases === []) {
        throw new \RuntimeException('Aucun hôte déclaré : rien à cibler.');
    }

    $toName = input()->getOption('to');
    $to = null;

    if ($toName !== null) {
        $to = transferResolveEnv((string) $toName, false);
    } else {
        // Pas de --to : le sélecteur d'hôte de Deployer fait office de destination.
        // C'est aussi ce qui répond à sa question « Select hosts » quand la commande
        // est lancée sans sélecteur.
        $selected = selectedHosts();

        if (count($selected) === 1) {
            $to = $selected[0];
            info(sprintf('Destination : <comment>%s</comment> (hôte sélectionné)', $to->getAlias()));
        } elseif (!input()->isInteractive()) {
            throw new \RuntimeException('--to est obligatoire en mode non interactif, ou passer un seul hôte en sélecteur.');
        } else {
            $to = transferResolveEnv(
                transferChoice(sprintf('Destination pour %s ?', $what), array_combine($aliases, $aliases)),
                false,
            );
        }
    }

    if ($to === null) {
        throw new \RuntimeException('La destination doit être un environnement distant.');
    }

    $fromName = input()->getOption('from');

    if ($fromName === null) {
        if (!input()->isInteractive()) {
            throw new \RuntimeException('--from est obligatoire en mode non interactif.');
        }

        $choices = array_values(array_diff(array_merge(['local'], $aliases), [$to->getAlias()]));
        $fromName = transferChoice(sprintf('Source pour %s ?', $what), array_combine($choices, $choices));
    }

    if ((string) $fromName === $to->getAlias()) {
        throw new \RuntimeException('La source et la destination doivent être différentes.');
    }

    return [transferResolveEnv((string) $fromName, true), $to];
}

/**
 * Stratégie de synchronisation des uploads. L'option --strategy permet un usage
 * scripté, mais l'usage normal est de répondre à la question, avec le détail des
 * conséquences affiché juste avant.
 */
function transferAskUploadsStrategy(): string
{
    $option = input()->getOption('strategy');

    if ($option !== null) {
        if (!in_array($option, ['merge', 'mirror'], true)) {
            throw new \RuntimeException('--strategy accepte « merge » ou « mirror ».');
        }

        return $option;
    }

    if (!input()->isInteractive()) {
        return 'merge';
    }

    info('Deux stratégies possibles :');
    info('   <comment>merge</comment>  fusion : ajoute et écrase les fichiers de même nom, ne supprime RIEN.');
    info('   <comment>mirror</comment> miroir : la destination devient identique à la source.');
    info('           Tout fichier présent à la destination mais absent de la source y sera SUPPRIMÉ.');

    return transferChoice('Stratégie de synchronisation des uploads ?', [
        'merge' => 'fusion (ne supprime rien)',
        'mirror' => 'miroir exact (--delete, supprime à la destination)',
    ], 'merge');
}

/*
|--------------------------------------------------------------------------
| Base de données
|--------------------------------------------------------------------------
*/

/**
 * URL publique d'un environnement. On interroge d'abord la configuration, qui
 * survit à un écrasement de base, puis la base en dernier recours.
 */
function transferSiteUrl(?Host $env): ?string
{
    $bin = transferWpBin($env);

    foreach (["$bin config get WP_HOME", "$bin option get home --skip-plugins --skip-themes"] as $command) {
        try {
            $value = transferWpLastLine(transferWpRun($env, $command));

            // Forme stricte et non un simple « contient :// » : cette valeur devient le
            // remplacement du search-replace, un texte parasite y serait écrit partout.
            if (preg_match('~^https?://\S+$~', $value)) {
                return $value;
            }
        } catch (\Throwable $e) {
            continue;
        }
    }

    return null;
}

/**
 * Valeur qu'une commande `wp config get` lit en local, ou chaîne vide avec la raison.
 *
 * @return array{0: string, 1: string} [valeur, message d'erreur]
 */
function transferLocalConfigValue(string $name): array
{
    try {
        return [transferWpLastLine(transferWpRun(
            null,
            sprintf('%s config get %s --skip-plugins --skip-themes', transferWpBin(null), $name),
        )), ''];
    } catch (\Throwable $e) {
        return ['', $e->getMessage()];
    }
}

/**
 * Vrai si un hôte au moins déclare {{transfer_local_env}} : le projet a plusieurs sites
 * locaux, et un hôte sans cette clé vise celui par défaut.
 */
function transferHasLocalSites(): bool
{
    foreach (Deployer::get()->hosts as $host) {
        if ($host->get('transfer_local_env', []) !== []) {
            return true;
        }
    }

    return false;
}

/**
 * Vérifie que WP-CLI vise bien le site local déclaré dans {{transfer_local_env}}, et
 * affiche la base et l'URL qu'il lit. À appeler avant toute écriture.
 *
 * Déclarer une variable ne garantit pas qu'elle soit lue : un DATABASE_URL du .env
 * l'emporte sur DB_NAME et DB_HOST, et une configuration peut l'ignorer. Sans ce contrôle,
 * l'import viderait la base d'un autre site.
 *
 * Hôte sans variables : rien, sauf si un autre hôte en déclare. La clé a alors pu être
 * oubliée, et le site par défaut est annoncé avant la question.
 */
function transferCheckLocalSite(): void
{
    $env = transferLocalEnv();
    $shown = static fn(string $value): string => $value !== '' ? $value : 'illisible';

    if ($env === []) {
        if (transferHasLocalSites()) {
            info(sprintf(
                '🎯 Site local par défaut (« %s » ne déclare pas transfer_local_env) : base <comment>%s</comment>, URL <comment>%s</comment>',
                transferLocalSite()['host'],
                $shown(transferLocalConfigValue('DB_NAME')[0]),
                $shown(transferLocalConfigValue('WP_HOME')[0]),
            ));
        }

        return;
    }

    // Tout ce qui désigne une base ou un site. DB_PREFIX se lit dans $table_prefix.
    $names = [
        'DB_NAME' => 'DB_NAME',
        'DB_HOST' => 'DB_HOST',
        'DB_PREFIX' => 'table_prefix',
        'WP_HOME' => 'WP_HOME',
        'DOMAIN_CURRENT_SITE' => 'DOMAIN_CURRENT_SITE',
    ];
    $read = [];

    foreach ($names as $name => $setting) {
        $declared = array_key_exists($name, $env);

        // Base et URL sont toujours affichées ; le reste n'est lu que s'il est déclaré.
        if (!$declared && $name !== 'DB_NAME' && $name !== 'WP_HOME') {
            continue;
        }

        [$read[$name], $reason] = transferLocalConfigValue($setting);

        if (!$declared) {
            continue;
        }

        $same = $name === 'WP_HOME'
            ? rtrim($read[$name], '/') === rtrim($env[$name], '/')
            : $read[$name] === $env[$name];

        if (!$same || $read[$name] === '') {
            throw new \RuntimeException(sprintf(
                "Site local inattendu : rien n'a été modifié.\n"
                . "   %s vaut « %s » dans transfer_local_env, mais WP-CLI lit « %s ».\n"
                . "   La configuration du projet doit laisser les variables d'environnement l'emporter\n"
                . "   sur le .env (Dotenv::createImmutable) ; un DATABASE_URL l'emporte sur DB_NAME et DB_HOST.%s",
                $name,
                $env[$name],
                $read[$name],
                $reason !== '' ? "\n" . $reason : '',
            ));
        }
    }

    info(sprintf(
        '🎯 Site local : base <comment>%s</comment>%s, URL <comment>%s</comment>',
        $shown($read['DB_NAME']),
        isset($read['DB_HOST']) ? sprintf(' sur <comment>%s</comment>', $read['DB_HOST']) : '',
        $shown($read['WP_HOME']),
    ));

    if (!array_key_exists('DB_NAME', $env)) {
        warning(sprintf(
            'DB_NAME n\'est pas déclaré dans transfer_local_env : la base locale visée est « %s ».',
            $shown($read['DB_NAME']),
        ));
    }

    if (!array_key_exists('WP_HOME', $env)) {
        warning(sprintf(
            'WP_HOME n\'est pas déclaré dans transfer_local_env : l\'URL locale utilisée est « %s ».',
            $shown($read['WP_HOME']),
        ));
    }

    try {
        transferWpRun(null, transferWpBin(null) . " db query 'SELECT 1' --skip-plugins --skip-themes");
    } catch (\Throwable $e) {
        throw new \RuntimeException(sprintf(
            "La base locale « %s » ne répond pas : rien n'a été modifié.\n%s%s",
            $read['DB_NAME'],
            $e->getMessage(),
            transferCreateDatabaseHint($read['DB_NAME']),
        ));
    }
}

/**
 * Commande DDEV qui crée une base locale et donne ses droits à l'utilisateur « db », ou
 * chaîne vide hors DDEV ou pour un nom à échapper. Le recipe ne crée jamais de base : une
 * faute de frappe dans DB_NAME passerait inaperçue.
 */
function transferCreateDatabaseHint(string $name): string
{
    if (strpos(trim(parse('{{transfer_local_prefix}}')), 'ddev') !== 0 || preg_match('/^[A-Za-z0-9_]+$/D', $name) !== 1) {
        return '';
    }

    return sprintf(
        "\n   Si elle n'existe pas encore, la créer depuis l'hôte :\n"
        . '   ddev mysql -uroot -proot -e "CREATE DATABASE %1$s; GRANT ALL ON %1$s.* TO \'db\'@\'%%\';"',
        $name,
    );
}

/**
 * Étapes de search-replace : d'abord l'URL complète (avec le protocole), puis le
 * domaine nu. La seconde passe rattrape ce que la première ne voit pas : http://,
 * les URLs protocol-relative (//domaine), celles échappées en JSON dans les blocs
 * Gutenberg (https:\/\/domaine) et les mentions du domaine en clair. L'ordre
 * compte : inverser les deux passes casserait la première.
 *
 * Attention : la passe « domaine nu » touche aussi les adresses e-mail du domaine.
 *
 * @return array<int, array{0: string, 1: string, 2: string}> [libellé, recherche, remplacement]
 */
function transferSearchReplaceSteps(string $fromUrl, string $toUrl): array
{
    $steps = [['URL complète', rtrim($fromUrl, '/'), rtrim($toUrl, '/')]];

    $fromDomain = parse_url($fromUrl, PHP_URL_HOST);
    $toDomain = parse_url($toUrl, PHP_URL_HOST);

    if ($fromDomain && $toDomain && $fromDomain !== $toDomain) {
        $steps[] = ['domaine nu', $fromDomain, $toDomain];
    }

    return $steps;
}

/*
|--------------------------------------------------------------------------
| Multisite : un domaine par site, pas une URL par environnement
|--------------------------------------------------------------------------
|
| Sur un réseau, WP_HOME ne désigne qu'UN site — souvent un sous-site — et le
| couple WP_HOME source → WP_HOME destination réécrit ce seul domaine… vers celui
| du site principal de la destination, en laissant tous les autres sur la source.
| Chaque domaine du réseau reçoit donc ici sa propre correspondance.
*/

/**
 * Lignes d'une requête SQL de lecture, chacune préfixée par « +dep| » côté SQL pour
 * l'isoler du bruit que PHP écrit sur stdout (voir transferWpLastLine()). Une
 * requête en échec — table absente, base vide — rend un tableau vide.
 *
 * @return array<int, array<int, string>>
 */
function transferDbRows(?Host $env, string $sql): array
{
    $command = sprintf(
        '%s db query %s --skip-column-names --skip-plugins --skip-themes 2>/dev/null || true',
        transferWpBin($env),
        escapeshellarg($sql),
    );

    try {
        $output = transferWpRun($env, $command);
    } catch (\Throwable $e) {
        return [];
    }

    $rows = [];

    foreach (preg_split('/\R/', $output) as $line) {
        $line = trim($line);

        if (strpos($line, '+dep|') === 0) {
            $rows[] = explode('|', substr($line, 5));
        }
    }

    return $rows;
}

/**
 * Domaines d'un réseau multisite, lus en SQL dans la base de l'environnement.
 *
 * SQL et non `wp site list` : WordPress refuse de démarrer tant que le domaine du
 * réseau en base diffère de DOMAIN_CURRENT_SITE (« Site … not found ») — c'est
 * précisément l'état d'une base fraîchement importée, et celui d'une base locale
 * restée sur les domaines de la source. `wp db query` ne charge pas WordPress.
 *
 * Les domaines mappés par Mercator ({prefix}domain_mapping) sont inclus.
 *
 * @return ?array{base: string, blogs: array<int, string>, mapped: array<int, array{0: int, 1: string}>}
 *         null si l'environnement n'est pas un multisite, ou si sa base est illisible.
 */
function transferMultisiteSites(?Host $env): ?array
{
    $prefix = '';

    try {
        $prefix = transferWpLastLine(transferWpRun($env, sprintf(
            '%s config get table_prefix --skip-plugins --skip-themes 2>/dev/null || true',
            transferWpBin($env),
        )));
    } catch (\Throwable $e) {
        // Préfixe par défaut ci-dessous.
    }

    // Le préfixe est interpolé dans du SQL : rien d'autre qu'un identifiant.
    if (preg_match('/^\w+$/', $prefix) !== 1) {
        $prefix = 'wp_';
    }

    $rows = transferDbRows($env, sprintf(
        "SELECT CONCAT_WS('|', '+dep', 'site', id, domain) FROM %1\$ssite"
            . " UNION ALL SELECT CONCAT_WS('|', '+dep', 'blog', blog_id, domain) FROM %1\$sblogs",
        $prefix,
    ));

    $sites = ['base' => '', 'blogs' => [], 'mapped' => []];
    $baseId = null;

    foreach ($rows as $row) {
        if (count($row) !== 3) {
            continue;
        }

        [$type, $id, $domain] = [$row[0], (int) $row[1], strtolower($row[2])];

        if ($type === 'site' && ($baseId === null || $id < $baseId)) {
            [$baseId, $sites['base']] = [$id, $domain];
        } elseif ($type === 'blog') {
            $sites['blogs'][$id] = $domain;
        }
    }

    if ($sites['base'] === '' || $sites['blogs'] === []) {
        return null;
    }

    $mapped = transferDbRows($env, sprintf(
        "SELECT CONCAT_WS('|', '+dep', blog_id, domain) FROM %sdomain_mapping WHERE active = 1",
        $prefix,
    ));

    foreach ($mapped as $row) {
        if (count($row) === 2) {
            $sites['mapped'][] = [(int) $row[0], strtolower($row[1])];
        }
    }

    return $sites;
}

/**
 * Domaine du réseau sur un environnement : DOMAIN_CURRENT_SITE, qui fait autorité
 * puisque c'est lui que WordPress compare à la base pour démarrer. Lu dans la
 * configuration, il survit à l'écrasement de la base. À défaut, l'hôte de l'URL.
 */
function transferMultisiteBase(?Host $env, ?string $siteUrl): ?string
{
    try {
        $domain = strtolower(transferWpLastLine(transferWpRun($env, sprintf(
            '%s config get DOMAIN_CURRENT_SITE --skip-plugins --skip-themes 2>/dev/null || true',
            transferWpBin($env),
        ))));

        if (transferIsDomain($domain)) {
            return $domain;
        }
    } catch (\Throwable $e) {
        // Repli sur l'URL ci-dessous.
    }

    $host = $siteUrl ? parse_url($siteUrl, PHP_URL_HOST) : null;

    return $host ? strtolower($host) : null;
}

function transferIsDomain(string $value): bool
{
    return preg_match('/^(?=.{1,253}$)[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+$/i', $value) === 1;
}

/**
 * Noms d'hôte que DDEV route vers le projet (primaire, additional_hostnames et
 * additional_fqdns), lus dans le conteneur. Vide hors DDEV : le recipe s'y exécute
 * normalement, la corrélation par hostname est simplement sautée.
 *
 * @return array<int, string>
 */
function transferDdevHostnames(): array
{
    return array_values(array_filter(
        array_map('trim', explode(',', strtolower((string) getenv('DDEV_HOSTNAME')))),
        'strlen',
    ));
}

/**
 * Un domaine est-il routé par DDEV ? Les hostnames joker (« *.projet ») couvrent
 * tous leurs sous-domaines.
 */
function transferDdevRoutes(string $domain, array $hostnames): bool
{
    foreach ($hostnames as $hostname) {
        if ($hostname === $domain
            || (strpos($hostname, '*.') === 0 && substr($domain, -strlen($hostname) + 1) === substr($hostname, 1))) {
            return true;
        }
    }

    return false;
}

/**
 * Le domaine cible d'un site source, avec la règle qui l'a désigné.
 *
 * Par ordre de confiance :
 *  1. le domaine du réseau, et ses sous-domaines (installation en sous-domaines) :
 *     « atrya.<réseau source> » devient « atrya.<réseau destination> » ;
 *  2. le domaine qu'avait le même blog_id sur la destination avant l'import —
 *     sauf s'il s'agit d'un domaine de la source : la base écrasée était alors une
 *     copie jamais réécrite, ce qui est justement le cas à corriger ;
 *  3. en local, l'unique hostname DDEV dont le premier libellé figure dans le
 *     domaine source (« www.newsandco.fr » → « newsandco.webzoom.ddev.site ») ;
 *  4. la réponse de l'utilisateur·rice.
 *
 * @param array<int, string> $sourceDomains tous les domaines de la source
 * @param array<int, string> $taken         cibles déjà attribuées
 * @return array{0: ?string, 1: string} [domaine cible ou null pour ignorer, règle]
 */
function transferMultisiteTarget(
    ?Host $env,
    string $domain,
    ?int $blogId,
    string $fromBase,
    string $toBase,
    ?array $before,
    array $sourceDomains,
    array $hostnames,
    array $taken
): array {
    if ($domain === $fromBase) {
        return [$toBase, 'domaine du réseau'];
    }

    $suffix = '.' . $fromBase;

    if (substr($domain, -strlen($suffix)) === $suffix) {
        return [substr($domain, 0, -strlen($suffix)) . '.' . $toBase, 'sous-domaine du réseau'];
    }

    $previous = $blogId !== null ? ($before['blogs'][$blogId] ?? null) : null;

    if ($previous !== null && !in_array($previous, $sourceDomains, true)) {
        return [$previous, sprintf('blog %d avant import', $blogId)];
    }

    $labels = explode('.', $domain);
    array_pop($labels);
    $labels = array_diff($labels, ['www']);
    $candidates = [];

    foreach ($hostnames as $hostname) {
        if (strpos($hostname, '*') === false
            && !in_array($hostname, $taken, true)
            && in_array(explode('.', $hostname)[0], $labels, true)) {
            $candidates[] = $hostname;
        }
    }

    if (count($candidates) === 1) {
        return [$candidates[0], 'hostname DDEV'];
    }

    if (!input()->isInteractive()) {
        return [null, 'aucune correspondance (-n)'];
    }

    $skip = '(laisser tel quel)';
    $choices = array_values(array_diff($candidates ?: $hostnames, $taken));

    if ($env === null && $choices !== []) {
        // Choix indexés par leur valeur, comme les autres questions : askChoice() attend
        // une clé pour défaut, et renvoie alors la même chose en interactif et en « quiet ».
        // Un hostname contient toujours un point : il ne peut pas valoir $skip.
        $answer = transferChoice(
            sprintf('Domaine local pour « %s »%s ?', $domain, $blogId !== null ? " (blog $blogId)" : ''),
            [$skip => $skip] + array_combine($choices, $choices),
            $skip,
        );

        return $answer === $skip ? [null, 'ignoré'] : [$answer, 'choisi'];
    }

    $answer = strtolower(trim((string) ask(sprintf(
        'Domaine sur « %s » pour « %s »%s ? (vide = laisser tel quel)',
        transferEnvLabel($env),
        $domain,
        $blogId !== null ? " (blog $blogId)" : '',
    ), '')));

    if ($answer === '') {
        return [null, 'ignoré'];
    }

    if (!transferIsDomain($answer)) {
        warning("« $answer » n'est pas un domaine : « $domain » est laissé tel quel.");

        return [null, 'ignoré'];
    }

    return [$answer, 'saisi'];
}

/**
 * Étapes de search-replace d'un réseau multisite, ou null si la réécriture ne peut
 * pas être faite sans risque.
 *
 * Chaque domaine reçoit une passe « domaine nu », précédée d'une passe « URL
 * complète » quand le protocole change. Les sous-domaines du réseau sont couverts
 * par la passe du domaine du réseau, qui les contient : leurs passes sont omises.
 * Les passes vont du domaine le plus long au plus court, pour qu'un domaine ne soit
 * pas entamé par la passe d'un domaine qu'il contient.
 *
 * @param ?array $imported sites de la base importée (transferMultisiteSites())
 * @param ?array $before   sites de la destination avant import, s'ils étaient lisibles
 * @return ?array<int, array{0: string, 1: string, 2: string}>
 */
function transferMultisiteSearchReplaceSteps(
    ?Host $env,
    array $imported,
    ?array $before,
    ?string $fromUrl,
    ?string $toUrl
): ?array {
    $label = transferEnvLabel($env);
    $fromBase = $imported['base'];
    $toBase = transferMultisiteBase($env, $toUrl);

    if ($toBase === null) {
        warning(sprintf('DOMAIN_CURRENT_SITE introuvable sur « %s » : réécriture des domaines ignorée.', $label));

        return null;
    }

    // Domaine source => blog_id (null pour le seul domaine du réseau ou un mapping).
    $sources = [$fromBase => null];

    foreach ($imported['blogs'] as $blogId => $domain) {
        $sources[$domain] = $sources[$domain] ?? $blogId;
    }

    foreach ($imported['mapped'] as [$blogId, $domain]) {
        $sources += [$domain => $blogId];
    }

    $hostnames = $env === null ? transferDdevHostnames() : [];
    $pairs = [];

    info(sprintf(
        '🌐 Multisite : réseau <comment>%s</comment> → <comment>%s</comment>, %d domaine(s) à faire correspondre.',
        $fromBase,
        $toBase,
        count($sources),
    ));

    foreach ($sources as $domain => $blogId) {
        [$target, $rule] = transferMultisiteTarget(
            $env,
            (string) $domain,
            $blogId,
            $fromBase,
            $toBase,
            $before,
            array_keys($sources),
            $hostnames,
            array_values($pairs),
        );

        info(sprintf(
            '   %-8s %s → %s <comment>(%s)</comment>',
            $blogId !== null ? "blog $blogId" : 'réseau',
            $domain,
            $target ?? '<comment>inchangé</comment>',
            $rule,
        ));

        if ($target !== null && $target !== $domain) {
            $pairs[(string) $domain] = $target;
        }
    }

    // En local, un domaine que DDEV ne route pas donnera une erreur réseau, pas une
    // erreur WordPress : autant le dire ici.
    if ($hostnames !== []) {
        $tld = '.' . strtolower((string) getenv('DDEV_TLD') ?: 'ddev.site');

        foreach (array_unique(array_merge([$toBase], array_values($pairs))) as $target) {
            if (transferDdevRoutes($target, $hostnames)) {
                continue;
            }

            warning(sprintf('« %s » n\'est pas routé par DDEV.', $target));
            info(substr($target, -strlen($tld)) === $tld
                ? sprintf('   .ddev/config.yaml : ajouter <comment>%s</comment> à additional_hostnames, puis ddev restart.', substr($target, 0, -strlen($tld)))
                : sprintf('   .ddev/config.yaml : ajouter <comment>%s</comment> à additional_fqdns, puis ddev restart.', $target));
        }
    }

    // Sous-domaines couverts par la passe du réseau.
    if (($pairs[$fromBase] ?? null) === $toBase) {
        foreach ($pairs as $search => $replace) {
            $suffix = '.' . $fromBase;

            if ($search !== $fromBase
                && substr($search, -strlen($suffix)) === $suffix
                && $replace === substr($search, 0, -strlen($suffix)) . '.' . $toBase) {
                unset($pairs[$search]);
            }
        }
    }

    uksort($pairs, static fn(string $a, string $b): int => strlen($b) <=> strlen($a) ?: strcmp($a, $b));

    // Une passe ne doit pas réécrire le résultat d'une passe précédente : la base
    // finirait sur un domaine que personne n'a choisi.
    $searches = array_keys($pairs);

    foreach ($searches as $i => $search) {
        foreach (array_slice($searches, $i + 1) as $later) {
            if (strpos($pairs[$search], $later) !== false) {
                warning(sprintf(
                    'Correspondances incompatibles : « %s » devient « %s », que la passe de « %s » réécrirait ensuite.',
                    $search,
                    $pairs[$search],
                    $later,
                ));

                return null;
            }
        }
    }

    $fromScheme = $fromUrl ? (string) parse_url($fromUrl, PHP_URL_SCHEME) : '';
    $toScheme = $toUrl ? (string) parse_url($toUrl, PHP_URL_SCHEME) : '';
    $steps = [];

    foreach ($pairs as $search => $replace) {
        if ($fromScheme !== '' && $toScheme !== '' && $fromScheme !== $toScheme) {
            $steps[] = ['URL complète', "$fromScheme://$search", "$toScheme://$replace"];
        }

        $steps[] = ['domaine nu', (string) $search, $replace];
    }

    return $steps;
}

/**
 * Propose puis applique la réécriture d'URLs sur un environnement.
 *
 * $before : sites multisite de la destination lus AVANT l'import (transferMultisiteSites()),
 * qui servent à retrouver le domaine d'un blog_id. Les sites de la source, eux, sont
 * lus dans la base qui vient d'être importée : c'est exactement ce qu'il faut réécrire,
 * dump réutilisé compris.
 */
function transferSearchReplace(?Host $env, ?string $fromUrl, ?string $toUrl, ?array $before = null): void
{
    $imported = transferMultisiteSites($env);
    $variables = $env === null ? transferLocalEnvPrefix() : '';

    if ($imported !== null) {
        $steps = transferMultisiteSearchReplaceSteps($env, $imported, $before, $fromUrl, $toUrl);

        if ($steps === null) {
            info('   À lancer à la main, domaine par domaine, du plus long au plus court :');
            info('   <comment>' . $variables . 'wp search-replace ANCIEN_DOMAINE NOUVEAU_DOMAINE --all-tables --skip-columns=guid</comment>');

            return;
        }

        if ($steps === []) {
            info('✅ Domaines du réseau déjà à jour.');

            return;
        }

        transferSearchReplaceRun($env, $steps, sprintf(
            'Réécrire les domaines du réseau sur « %s » maintenant (%d passes) ?',
            transferEnvLabel($env),
            count($steps),
        ));

        return;
    }

    // Une URL illisible n'est pas un cas « rien à faire » : la base garderait les URLs
    // de la source sans que personne ne le sache.
    if (!$fromUrl || !$toUrl) {
        warning(sprintf(
            'URL %s introuvable : réécriture des URLs ignorée sur « %s ».',
            $fromUrl ? 'de destination' : 'de la source',
            transferEnvLabel($env),
        ));
        info('   À lancer à la main : <comment>' . $variables . 'wp search-replace ANCIENNE_URL NOUVELLE_URL --all-tables --skip-columns=guid</comment>');

        return;
    }

    if (rtrim($fromUrl, '/') === rtrim($toUrl, '/')) {
        return;
    }

    $label = transferEnvLabel($env);
    $steps = transferSearchReplaceSteps($fromUrl, $toUrl);

    info(sprintf('🔗 La base de <comment>%s</comment> pointe encore vers <comment>%s</comment>.', $label, $fromUrl));

    transferSearchReplaceRun(
        $env,
        $steps,
        sprintf('Réécrire les URLs de « %s » vers %s maintenant (%d passes) ?', $label, $toUrl, count($steps)),
    );
}

/**
 * Confirme puis exécute des passes de search-replace sur un environnement.
 *
 * @param array<int, array{0: string, 1: string, 2: string}> $steps [libellé, recherche, remplacement]
 */
function transferSearchReplaceRun(?Host $env, array $steps, string $question): void
{
    $bin = transferWpBin($env);
    $label = transferEnvLabel($env);
    $commands = [];

    $skipTables = trim((string) transferResolve($env, '{{transfer_search_replace_skip_tables}}'));

    if ($skipTables !== '') {
        info(sprintf('   Tables exclues : <comment>%s</comment>', $skipTables));
    }

    // --precise reste optionnel : il force le traitement PHP de TOUTES les colonnes
    // et sature la mémoire sur les grosses tables. Par défaut, WP-CLI n'emploie PHP
    // que pour les colonnes contenant du sérialisé (et corrige alors les longueurs
    // s:NN, vérifié) et passe par un REPLACE() SQL ailleurs — bien plus léger.
    $precise = input()->getOption('precise') ? ' --precise' : '';

    // stdin fermé : sur erreur fatale, WP-CLI propose de relancer la commande et
    // attend une réponse. Sans cela, la tâche resterait bloquée sur cette question.
    foreach ($steps as [, $search, $replace]) {
        $commands[] = sprintf(
            '%s search-replace %s %s --all-tables --skip-columns=guid'
                . ' --report-changed-only --skip-plugins --skip-themes%s%s < /dev/null',
            $bin,
            escapeshellarg($search),
            escapeshellarg($replace),
            $skipTables === '' ? '' : ' --skip-tables=' . escapeshellarg($skipTables),
            $precise,
        );
    }

    if (!transferConfirm($question, false)) {
        info(sprintf('   URLs laissées en place. À lancer sur « %s », dans cet ordre :', $label));

        // Les commandes sont résolues dans le contexte de leur environnement, sinon
        // {{bin/wp}} viserait l'hôte courant et déclencherait un appel parasite.
        $prefix = $env === null ? parse('{{transfer_local_prefix}}') : '';

        foreach ($commands as $command) {
            info('   <comment>' . $prefix . transferResolve($env, $command) . '</comment>');
        }

        if ($env !== null) {
            info(sprintf('   Depuis le projet : <comment>dep run "…" %s</comment>', $label));
        }

        return;
    }

    foreach ($steps as $index => [$stepLabel, $search, $replace]) {
        info(sprintf(
            '   Passe %d/%d — %s : <comment>%s</comment> → <comment>%s</comment>',
            $index + 1,
            count($steps),
            $stepLabel,
            $search,
            $replace,
        ));

        try {
            transferWpRun($env, $commands[$index], ['timeout' => 3600, 'real_time_output' => true]);
        } catch (\Throwable $exception) {
            warning(sprintf(
                'La passe %d a échoué : la base de « %s » est partiellement réécrite.',
                $index + 1,
                $label,
            ));
            info('   Relancer la même commande est sans risque : ce qui est déjà remplacé ne correspond plus.');
            info('   En cas de saturation mémoire, deux leviers dans le deploy.php :');
            info('     exclure la table fautive  <comment>set(\'transfer_search_replace_skip_tables\', \'*_wf*,*_gf_entry\')</comment>');
            info('     relever la limite PHP     <comment>set(\'bin/wp_local\', \'php -d memory_limit=-1 /usr/local/bin/wp\')</comment>');

            throw $exception;
        }
    }

    info('✅ URLs réécrites.');
}

/**
 * Exporte la base d'un environnement dans son répertoire de travail, gzippée.
 */
function transferDbExport(?Host $env, string $workdir): string
{
    $label = transferEnvLabel($env);
    $bin = transferWpBin($env);
    $dump = $workdir . '/db.sql';

    [$installed, $wpOutput] = transferWpIsInstalled($env);

    if (!$installed) {
        throw new \RuntimeException(sprintf(
            "WordPress est inutilisable sur « %s » : export impossible.\n%s",
            $label,
            transferWpMissingDiagnosis($env, $wpOutput),
        ));
    }

    info("🔎 Lecture de la configuration de <comment>$label</comment> (lecture seule)...");
    info('   Base : <comment>' . transferWpRun($env, "$bin config get DB_NAME") . '</comment>');
    info('   Préfixe : <comment>' . transferWpRun($env, "$bin config get table_prefix") . '</comment>');

    info("💾 Export de la base de <comment>$label</comment>...");
    transferRunWatched(
        $env,
        sprintf('%s db export %s --skip-plugins --skip-themes', $bin, escapeshellarg($dump)),
        $dump,
        'dump SQL :',
    );
    info('   Dump brut : <comment>' . transferSize($env, $dump) . '</comment>');

    info('🗜️  Compression gzip...');
    transferRun($env, 'gzip -9 ' . escapeshellarg($dump), ['timeout' => 3600]);
    info('   Archive gzip : <comment>' . transferSize($env, "$dump.gz") . '</comment>');

    return $dump . '.gz';
}

/**
 * Dump de sécurité de la base de destination, CONSERVÉ hors du répertoire de
 * travail pour survivre au nettoyage.
 */
function transferDbBackup(Host $env, ?string $name = null): ?string
{
    $label = $env->getAlias();
    $bin = transferWpBin($env);

    [$installed, $wpOutput] = transferWpIsInstalled($env);

    if (!$installed) {
        warning("WordPress est inutilisable sur « $label » : pas de sauvegarde préalable.");
        writeln(transferWpMissingDiagnosis($env, $wpOutput));

        return null;
    }

    $dir = transferResolvePath($env, '{{transfer_backup_dir}}');
    $sql = sprintf('%s/%s.sql', $dir, $name ?? sprintf('%s-%s', $label, date('Ymd-His')));

    transferRun($env, 'mkdir -p ' . escapeshellarg($dir));
    info("🛟 Sauvegarde de la base de <comment>$label</comment> avant écrasement...");
    transferRunWatched(
        $env,
        sprintf('%s db export %s --skip-plugins --skip-themes', $bin, escapeshellarg($sql)),
        $sql,
        'sauvegarde :',
    );
    transferRun($env, 'gzip -9 ' . escapeshellarg($sql), ['timeout' => 3600]);

    info(sprintf('   Conservée : <comment>%s.gz</comment> (%s)', $sql, transferSize($env, "$sql.gz")));

    return $sql . '.gz';
}

/**
 * Numéro de la release concernée par une sauvegarde db:backup, ou null si aucune.
 *
 * Pendant `dep deploy`, le lien {{deploy_path}}/release désigne la release en cours de
 * publication (deploy:symlink le renomme ensuite en `current`) : on la retient, avec
 * $upcoming à true. Hors déploiement, c'est la release en ligne, pointée par current.
 *
 * @return array{0: ?string, 1: bool} [numéro, release à venir]
 */
function transferBackupRelease(Host $env): array
{
    $output = trim(transferRun($env, implode(' ', [
        'if [ -L {{deploy_path}}/release ]; then echo "upcoming $(basename "$(readlink {{deploy_path}}/release)")";',
        'elif [ -L {{deploy_path}}/current ]; then echo "current $(basename "$(readlink {{deploy_path}}/current)")";',
        'fi',
    ])));

    if (!preg_match('/^(upcoming|current) (\S+)$/', $output, $matches)) {
        return [null, false];
    }

    return [$matches[2], $matches[1] === 'upcoming'];
}

/**
 * Ne garde que les $keep sauvegardes db:backup les plus récentes de l'hôte. Les dumps
 * d'avant import (db:push, wp:update-db), nommés sans « release », ne sont pas touchés.
 *
 * @return string[] chemins supprimés
 */
function transferRotateBackups(Host $env, int $keep): array
{
    $dir = transferResolvePath($env, '{{transfer_backup_dir}}');
    $pattern = sprintf('%s/%s-*release-*.sql.gz', $dir, $env->getAlias());

    // ls -1t : du plus récent au plus ancien, sur la date de modification.
    $listing = trim(transferRun($env, sprintf('ls -1t %s 2>/dev/null || true', $pattern)));
    $files = $listing === '' ? [] : preg_split('/\R/', $listing);
    $obsolete = array_slice($files, $keep);

    foreach ($obsolete as $file) {
        transferRun($env, 'rm -f ' . escapeshellarg($file));
    }

    return $obsolete;
}

/**
 * Dump de la base de l'hôte courant nommé d'après sa release, puis rotation. Une
 * erreur d'export remonte : branchée sur le déploiement, elle l'interrompt AVANT la
 * bascule du symlink, donc sans conséquence pour le site en ligne.
 */
function transferBackupWithRelease(Host $env): void
{
    $label = $env->getAlias();
    $online = false;

    // Premier déploiement : sans release en ligne, il n'y a ni WordPress à dumper ni
    // {{current_path}} où lancer WP-CLI (transferWpRun() s'y place et échouerait).
    on($env, static function () use (&$online): void {
        $online = test('[ -d {{current_path}} ]');
    });

    if (!$online) {
        warning("Pas de sauvegarde de « $label » : aucune release en ligne (premier déploiement).");

        return;
    }

    [$release, $upcoming] = transferBackupRelease($env);

    $name = sprintf(
        '%s-%s-%s-%s',
        $label,
        $upcoming ? 'avant-release' : 'release',
        $release ?? 'inconnue',
        date('Ymd-His'),
    );

    if (transferDbBackup($env, $name) === null) {
        // Premier déploiement : pas encore de WordPress en ligne, donc rien à sauvegarder.
        warning("Pas de sauvegarde de « $label » : aucun WordPress utilisable à dumper.");

        return;
    }

    $keep = (int) get('transfer_backup_keep');

    if ($keep <= 0) {
        return;
    }

    // La rotation est un confort : son échec ne doit pas faire échouer le déploiement.
    try {
        $deleted = transferRotateBackups($env, $keep);
    } catch (\Throwable $e) {
        warning("Rotation des sauvegardes de « $label » impossible : " . $e->getMessage());

        return;
    }

    if ($deleted !== []) {
        info(sprintf(
            '   %d sauvegarde(s) ancienne(s) supprimée(s), %d conservée(s) au plus.',
            count($deleted),
            $keep,
        ));
    }
}

/**
 * Collations que le serveur de base d'un environnement sait manipuler.
 *
 * @return string[]
 */
function transferSupportedCollations(?Host $env): array
{
    $output = transferWpRun($env, sprintf(
        '%s db query "SHOW COLLATION" --skip-column-names --skip-plugins --skip-themes 2>/dev/null || true',
        transferWpBin($env),
    ));

    $collations = [];

    foreach (explode("\n", $output) as $line) {
        $name = preg_split('/\s+/', trim($line))[0] ?? '';

        if ($name !== '') {
            $collations[] = $name;
        }
    }

    return $collations;
}

/**
 * Collations référencées par un dump gzippé.
 *
 * Le dump est lu en entier, ce qui coûte quelques secondes — sans commune mesure
 * avec le temps d'un import, et surtout avec la perte d'une base vidée pour un
 * import qui ne pouvait pas aboutir.
 *
 * Les lignes de données sont écartées : un contenu en anglais (« collate the data »)
 * passerait sinon pour une collation « the ». Un dump échappe les sauts de ligne des
 * valeurs, donc une donnée ne se trouve jamais ailleurs. « ( » : certaines versions de
 * MariaDB écrivent chaque enregistrement d'un INSERT sur sa propre ligne.
 *
 * @return string[]
 */
function transferDumpCollations(?Host $env, string $dumpGz): array
{
    // Guillemets simples côté shell : les backticks entourant parfois le nom de la
    // collation seraient sinon pris pour une substitution de commande.
    $script = strtr(
        <<<'SH'
        gunzip -c :DUMP: | LC_ALL=C grep -avE '^(INSERT|REPLACE|\()' | grep -aoiE 'COLLATE[= ]+`?[a-zA-Z0-9_]+' | sed -E 's/.*[= ]`?//' | sort -u || true
        SH,
        [':DUMP:' => escapeshellarg($dumpGz)],
    );

    $collations = array_filter(array_map('trim', explode("\n", transferRun($env, $script, ['timeout' => 1800]))));

    return array_values(array_unique($collations));
}

/**
 * Charsets équivalents à essayer pour un charset donné, dans l'ordre de préférence.
 *
 * MariaDB 10.6 a renommé le charset « utf8 » en « utf8mb3 » : SHOW COLLATION n'y
 * annonce plus une seule collation « utf8_* », alors que le DDL les accepte encore
 * et les convertit silencieusement. Sans cette équivalence, un dump produit par une
 * version antérieure — ce que fait DDEV — voit toutes ses collations « utf8_* »
 * déclarées absentes de la destination, et --fix-collations ne leur trouve aucun
 * substitut alors que l'import serait passé sans rien changer.
 */
function transferCollationCharsets(string $charset): array
{
    $equivalents = [
        'utf8' => ['utf8', 'utf8mb3'],
        'utf8mb3' => ['utf8mb3', 'utf8'],
    ];

    return $equivalents[$charset] ?? [$charset];
}

/**
 * Substitut à donner à une collation absente de la destination : la déclinaison la
 * plus proche parmi celles qu'elle accepte, à charset identique ou équivalent.
 */
function transferCollationFallback(string $collation, array $supported): ?string
{
    $charset = strtok($collation, '_');
    $suffix = substr($collation, strlen($charset));

    foreach (transferCollationCharsets($charset) as $candidateCharset) {
        // Le suffixe d'origine d'abord : « utf8_bin » mérite « utf8mb3_bin » plutôt
        // que le « _unicode_ci » générique, qui changerait l'ordre de tri.
        $candidates = [
            $candidateCharset . $suffix,
            $candidateCharset . '_unicode_ci',
            $candidateCharset . '_general_ci',
            $candidateCharset . '_bin',
        ];

        foreach ($candidates as $candidate) {
            if (in_array($candidate, $supported, true)) {
                return $candidate;
            }
        }
    }

    return null;
}

/**
 * Exécute les commandes WP-CLI d'un hook d'import ({{transfer_before_import}} ou
 * {{transfer_after_import}}) sur un environnement.
 *
 * Lues dans le contexte de l'hôte visé : un hôte peut surcharger la liste dans
 * l'inventaire. Les hooks « avant » ne tournent que si WordPress est installé sur la
 * destination — au tout premier pull, il n'y a rien à préserver.
 */
function transferImportHooks(?Host $env, string $name, bool $abortOnFailure): void
{
    $commands = array();

    if ($env === null) {
        $commands = get($name, array());
    } else {
        on($env, static function () use ($name, &$commands): void {
            $commands = get($name, array());
        });
    }

    if (!is_array($commands) || $commands === array()) {
        return;
    }

    if ($abortOnFailure) {
        list($installed) = transferWpIsInstalled($env);

        if (!$installed) {
            info(sprintf('   %s ignoré : WordPress n\'est pas installé sur « %s ».', $name, transferEnvLabel($env)));

            return;
        }
    }

    foreach ($commands as $command) {
        $full = transferWpBin($env) . ' ' . $command;
        info(sprintf('🪝 %s sur « %s » : <comment>%s</comment>', $name, transferEnvLabel($env), $command));

        try {
            writeln(transferWpRun($env, $full));
        } catch (\Throwable $e) {
            if ($abortOnFailure) {
                throw new \RuntimeException(sprintf(
                    "%s : « %s » a échoué sur « %s », import annulé — rien n'a été modifié.\n%s",
                    $name,
                    $command,
                    transferEnvLabel($env),
                    $e->getMessage()
                ));
            }

            warning(sprintf('%s : « %s » a échoué sur « %s ». À relancer à la main.', $name, $command, transferEnvLabel($env)));
            writeln('   ' . $e->getMessage());
        }
    }
}

/**
 * Supprime les tables du préfixe d'un environnement, juste avant un import.
 *
 * `wp db clean` charge WordPress (`@when after_wp_load`) : il échoue donc avec
 * "The site you have requested is not installed" dès que WordPress n'est pas
 * installé dans la base. C'est pourtant l'état ordinaire d'une base qu'on s'apprête
 * à écraser : base locale neuve ou vide, import précédent interrompu à mi-chemin
 * (tables partielles, `options` absente), multisite dont le domaine en base diffère
 * de DOMAIN_CURRENT_SITE.
 *
 * Dans ce cas, les tables du préfixe sont listées puis supprimées en SQL :
 * `wp db query` ne lit que wp-config.php et ne dépend pas de l'état de la base. Le
 * résultat est celui de `wp db clean` (tables du préfixe seulement, jamais la base).
 * Une liste illisible (base injoignable) est traitée comme une base vide : l'import
 * qui suit échouera alors lui aussi, avec le message du client mysql.
 */
function transferDbDropTables(?Host $env): void
{
    $bin = transferWpBin($env);
    [$installed] = transferWpIsInstalled($env);

    if ($installed) {
        transferWpRun($env, "$bin db clean --yes --skip-plugins --skip-themes", ['timeout' => 600]);

        return;
    }

    $prefix = transferWpLastLine(transferWpRun($env, sprintf(
        '%s config get table_prefix --skip-plugins --skip-themes 2>/dev/null || true',
        $bin,
    )));

    // Interpolé dans du SQL, et pas de préfixe par défaut : on s'apprête à supprimer.
    if (preg_match('/^\w+$/', $prefix) !== 1) {
        throw new \RuntimeException(sprintf(
            "Préfixe des tables illisible sur \"%s\" (wp config get table_prefix) : rien n'a été supprimé.",
            transferEnvLabel($env),
        ));
    }

    // LEFT() et non LIKE : le "_" du préfixe serait un joker. Les vues sont écartées,
    // comme le fait `wp db clean`, puisque DROP TABLE les refuse.
    $tables = [];

    foreach (transferDbRows($env, sprintf(
        "SELECT CONCAT('+dep|', TABLE_NAME) FROM information_schema.TABLES"
        . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' AND LEFT(TABLE_NAME, %d) = '%s'",
        strlen($prefix),
        $prefix,
    )) as $row) {
        $tables[] = '`' . str_replace('`', '``', implode('|', $row)) . '`';
    }

    if ($tables === []) {
        info('   Base vide : aucune table à supprimer.');

        return;
    }

    warning(sprintf(
        'WordPress n\'est pas installé sur "%s" (import précédent interrompu ?) : suppression en SQL de %d table(s) du préfixe %s.',
        transferEnvLabel($env),
        count($tables),
        $prefix,
    ));

    transferWpRun($env, sprintf(
        '%s db query %s --skip-plugins --skip-themes',
        $bin,
        escapeshellarg('SET FOREIGN_KEY_CHECKS = 0; DROP TABLE ' . implode(', ', $tables) . ';'),
    ), ['timeout' => 600]);
}

/**
 * Fait passer une requête inoffensive (`SELECT 1;`) par stdin dans `wp db <sous-commande>`,
 * avec le même binaire, le même répertoire et les mêmes options que l'import réel. Ne
 * touche à aucune donnée.
 *
 * @return array{0: bool, 1: string} [réussite, sortie de WP-CLI et du client mysql]
 */
function transferDbImportProbe(?Host $env, string $subcommand): array
{
    $command = sprintf(
        "printf 'SELECT 1;\\n' | %s db %s --skip-plugins --skip-themes",
        transferWpBin($env),
        $subcommand,
    );

    try {
        $output = transferWpRun($env, "if $command 2>&1; then echo '+dep-probe-ok'; fi");
    } catch (\Throwable $e) {
        return [false, trim($e->getMessage())];
    }

    return [
        strpos($output, '+dep-probe-ok') !== false,
        trim(str_replace('+dep-probe-ok', '', $output)),
    ];
}

/**
 * Vrai si le client mysql a refusé l'option --binary-mode : WP-CLI 3 l'ajoute toujours à
 * `wp db import` (sans moyen de la retirer), et elle n'existe qu'à partir de MySQL 5.6.3.
 * Messages connus : « mysql: unknown option '--binary-mode' » (MySQL),
 * « unknown variable 'binary-mode' » (fichier d'options).
 */
function transferDbBinaryModeUnsupported(string $output): bool
{
    return preg_match('/unknown (option|variable)[^\n]*binary[-_]mode/i', $output) === 1;
}

/**
 * Prouve, AVANT toute suppression de tables, que l'import passera sur l'environnement.
 *
 * Rend 'import' (`wp db import -`, le cas courant) ou 'query' : repli quand le client
 * mysql refuse --binary-mode (WP-CLI 3 et client mysql < 5.6.3). Le repli envoie le dump à
 * `wp db query` par stdin : WP-CLI lance alors le même client mysql, avec les mêmes
 * identifiants lus dans wp-config.php (mot de passe passé par MYSQL_PWD, jamais dans une
 * commande), le même DB_HOST (port ou socket), le même DB_CHARSET et le même sql_mode,
 * mais sans --binary-mode : c'est l'import de WP-CLI 2. Le repli est sondé à son tour.
 *
 * @throws \RuntimeException si aucun des deux ne peut marcher : rien n'a été supprimé
 */
function transferDbImportMode(?Host $env): string
{
    $label = transferEnvLabel($env);
    [$ok, $output] = transferDbImportProbe($env, 'import -');

    if ($ok) {
        return 'import';
    }

    $explain = static function (string $text): string {
        $lines = [];

        foreach (explode("\n", $text) as $line) {
            if (trim($line) !== '') {
                $lines[] = '   ' . trim($line);
            }
        }

        return $lines === [] ? '   (aucune sortie)' : implode("\n", $lines);
    };

    $command = sprintf('   Commande : %s db import - --skip-plugins --skip-themes', transferResolve($env, transferWpBin($env)));

    if (!transferDbBinaryModeUnsupported($output)) {
        throw new \RuntimeException(sprintf(
            "L'import de test a échoué sur « %s » : rien n'a été supprimé.\n%s\n%s",
            $label,
            $command,
            $explain($output),
        ));
    }

    [$fallbackOk, $fallbackOutput] = transferDbImportProbe($env, 'query');

    if (!$fallbackOk) {
        throw new \RuntimeException(sprintf(
            "Import impossible sur « %s » : rien n'a été supprimé.\n"
            . "   Le client mysql ne connaît pas --binary-mode, que WP-CLI 3 ajoute toujours à\n"
            . "   `wp db import` (option apparue avec MySQL 5.6.3). Le repli par `wp db query` a\n"
            . "   échoué lui aussi :\n%s\n"
            . "   Mettre à jour le client mysql du serveur, ou utiliser WP-CLI 2.\n%s",
            $label,
            $explain($fallbackOutput),
            $command,
        ));
    }

    info(sprintf(
        '   Le client mysql de « %s » ne connaît pas --binary-mode, que WP-CLI 3 ajoute à `wp db import` : import par `wp db query`.',
        $label,
    ));

    return 'query';
}

/**
 * Vide la base d'un environnement puis y importe un dump gzippé.
 *
 * On passe par un pipe gunzip → wp db import avec `set -o pipefail`, sans quoi un
 * gunzip en échec laisserait WP-CLI annoncer un import réussi sur un flux vide.
 *
 * `--skip-plugins --skip-themes` comme partout ailleurs, et pas seulement par
 * principe : si WP-CLI doit charger WordPress ici — ce qui arrive quand il ne
 * connaît pas la commande `db` et la cherche du côté des extensions — un thème qui
 * démarre une session échoue en Fatal error, parce que la moindre notice émise par
 * le projet a déjà rendu headers_sent() vrai. Sans le thème, ce code ne tourne pas.
 */
function transferDbImport(?Host $env, string $dumpGz): void
{
    $bin = transferWpBin($env);
    $label = transferEnvLabel($env);

    // Vérifié AVANT la suppression des tables : sur une base vide, un WP-CLI amputé de ses commandes
    // rend la main en code 0 sans rien faire, et la tâche enchaînerait sur l'import.
    if (!transferWpHasCommand($env, 'db')) {
        throw new \RuntimeException(sprintf(
            "La commande « wp db » n'existe pas sur « %s » : rien n'a été modifié.\n"
            . "   Binaire : %s\n"
            . "   WP-CLI est installé sans ses paquets de commandes : « wp-cli/wp-cli » est le\n"
            . "   framework seul. Installer « wp-cli/wp-cli-bundle », ou faire pointer %s vers\n"
            . '   un phar complet.',
            $label,
            transferResolve($env, $bin),
            $env === null ? '{{bin/wp_local}}' : '{{bin/wp}}',
        ));
    }

    // Vérifié AVANT le reset lui aussi : une collation inconnue fait échouer l'import
    // en plein milieu, sur une base déjà vidée. Le cas courant est un dump MySQL 8
    // (utf8mb4_0900_ai_ci) importé dans MariaDB, qui n'a jamais implémenté ces
    // collations — aucune version de MariaDB ne les acceptera.
    info('🔎 Contrôle des collations du dump...');
    $supported = transferSupportedCollations($env);
    $missing = $supported === []
        ? []
        : array_values(array_diff(transferDumpCollations($env, $dumpGz), $supported));

    $rewrites = [];

    foreach ($missing as $collation) {
        $fallback = transferCollationFallback($collation, $supported);

        if ($fallback !== null) {
            $rewrites[$collation] = $fallback;
        }
    }

    if ($missing !== []) {
        if (!input()->getOption('fix-collations')) {
            throw new \RuntimeException(sprintf(
                "Le dump utilise des collations absentes de « %s » : %s.\n"
                . "   Rien n'a été supprimé : l'import aurait échoué en cours de route, sur une\n"
                . "   base déjà vidée. Une collation « utf8mb4_0900_* » vient de MySQL 8, que\n"
                . "   MariaDB n'implémente dans aucune version.\n"
                . "   Deux issues :\n"
                . "     — relancer avec --fix-collations pour les réécrire à la volée (%s) ;\n"
                . '     — aligner le moteur de « %s » sur celui de la source.',
                $label,
                implode(', ', $missing),
                $rewrites === []
                    ? 'aucun substitut trouvé pour ce charset'
                    : implode(', ', array_map(
                        static fn(string $from, string $to): string => "$from → $to",
                        array_keys($rewrites),
                        $rewrites,
                    )),
                $label,
            ));
        }

        foreach ($missing as $collation) {
            if (!isset($rewrites[$collation])) {
                throw new \RuntimeException(sprintf(
                    'Aucun substitut disponible sur « %s » pour la collation « %s » : import impossible.',
                    $label,
                    $collation,
                ));
            }

            warning(sprintf('Collation réécrite : %s → %s', $collation, $rewrites[$collation]));
        }
    }

    // `db clean` et non `db reset` : `reset` supprime puis recrée la base entière
    // (DROP DATABASE / CREATE DATABASE), ce que refusent les hébergements mutualisés
    // (OVH : « ERROR 1010 … can't rmdir »). `clean` ne supprime que les tables du
    // préfixe de la destination, ce qui suffit avant un import et épargne les autres
    // applications d'une base partagée. Base sans WordPress installé : voir
    // transferDbDropTables().
    // Vérifié AVANT la suppression encore : un import qui échoue après elle laisse une
    // base vide (WP-CLI 3 et client mysql 5.5 : « unknown option '--binary-mode' »).
    info('🔎 Contrôle de l\'import...');
    $mode = transferDbImportMode($env);

    info(sprintf('🗑️  Suppression des tables de <comment>%s</comment>...', $label));
    transferDbDropTables($env);

    // La réécriture s'insère dans le pipe : le dump n'est jamais modifié sur disque,
    // il reste donc réimportable tel quel ailleurs. Les lignes de données (voir
    // transferDumpCollations()) sont laissées intactes : changer la longueur d'un texte
    // rendrait illisible une valeur sérialisée.
    $filter = '';

    foreach ($rewrites as $from => $to) {
        $filter .= ' -e ' . escapeshellarg(sprintf('/^INSERT/!{/^REPLACE/!{/^(/!s/%s/%s/g;};}', $from, $to));
    }

    $read = 'gunzip -c ' . escapeshellarg($dumpGz) . ($filter === '' ? '' : " | sed$filter");

    // Repli (voir transferDbImportMode()) : les réglages que `wp db import` passe en
    // --init-command (unique_checks, foreign_key_checks) sont envoyés en tête du flux.
    $command = $mode === 'import'
        ? sprintf('set -o pipefail; %s | %s db import - --skip-plugins --skip-themes', $read, $bin)
        : sprintf(
            "set -o pipefail; { printf 'SET unique_checks = 0; SET foreign_key_checks = 0;\\n'; %s; } | %s db query --skip-plugins --skip-themes",
            $read,
            $bin,
        );

    info('📥 Import du dump...');
    transferWpRun($env, $command, ['timeout' => 7200, 'real_time_output' => true]);

    info('✅ Base à jour.');
}

/*
|--------------------------------------------------------------------------
| Uploads
|--------------------------------------------------------------------------
*/

/**
 * Fichiers composant le favicon du site (option `site_icon`), en chemins relatifs
 * au dossier uploads.
 *
 * Le navigateur ne réclame pas l'original mais ses déclinaisons — 32x32 pour
 * l'onglet, 180 pour Apple, 192 pour Android. La liste est donc lue dans
 * `_wp_attachment_metadata` plutôt que devinée par un motif « nom* », qui
 * ramasserait les médias voisins sans garantir les tailles réellement servies.
 *
 * @return string[] vide si aucun favicon n'est défini
 */
function transferFaviconFiles(?Host $env): array
{
    $bin = transferWpBin($env);

    // `|| true` : une option ou une méta absente sort en code 1, ce qui n'est pas
    // une erreur ici — c'est une réponse.
    $read = static fn(string $command): string => transferWpLastLine(transferWpRun(
        $env,
        sprintf('%s %s --skip-plugins --skip-themes 2>/dev/null || true', $bin, $command),
    ));

    $id = $read('option get site_icon');

    if (!ctype_digit($id) || (int) $id === 0) {
        return [];
    }

    $file = $read("post meta get $id _wp_attached_file");

    if ($file === '') {
        return [];
    }

    $files = [$file];
    $directory = dirname($file);
    $prefix = $directory === '.' ? '' : $directory . '/';
    $meta = json_decode($read("post meta get $id _wp_attachment_metadata --format=json"), true);

    foreach ($meta['sizes'] ?? [] as $size) {
        if (is_array($size) && is_string($size['file'] ?? null) && $size['file'] !== '') {
            $files[] = $prefix . $size['file'];
        }
    }

    return array_values(array_unique($files));
}

/**
 * Options rsync du mode minimal de uploads:pull : un --exclude par motif, dans l'ordre
 * du réglage, puis le plafond de taille.
 *
 * Le plafond s'applique fichier par fichier, et non par média : un original de 6 Mo
 * est écarté mais ses miniatures restent, ce qui suffit à l'affichage partout où le
 * thème n'appelle pas la taille « full ».
 *
 * Les réglages sont contrôlés ici, avant toute commande : un plafond mal écrit
 * (« 1 Mo ») ferait échouer rsync en plein transfert.
 *
 * @return string[]
 */
function transferMinimalRsyncOptions(): array
{
    $patterns = get('uploads_pull_minimal_exclude');
    $patterns = is_array($patterns) ? array_values($patterns) : array($patterns);
    $options = array();

    foreach ($patterns as $pattern) {
        $pattern = (string) $pattern;

        if (trim($pattern) === '' || strpbrk($pattern, "\r\n") !== false) {
            throw new \InvalidArgumentException(sprintf(
                'Motif invalide dans uploads_pull_minimal_exclude : « %s » (vide ou sur plusieurs lignes).',
                $pattern,
            ));
        }

        $options[] = '--exclude=' . $pattern;
    }

    $maxSize = trim((string) get('uploads_pull_minimal_max_size'));

    if ($maxSize !== '') {
        if (!preg_match('/^\d+(\.\d+)?[KMGkmg]?$/', $maxSize)) {
            throw new \InvalidArgumentException(sprintf(
                'Valeur invalide pour uploads_pull_minimal_max_size : « %s » (attendu : 500K, 1M, 1.5M, ou vide).',
                $maxSize,
            ));
        }

        $options[] = '--max-size=' . $maxSize;
    }

    return $options;
}

/**
 * Récupère le seul favicon plutôt que la totalité des uploads, qui peuvent peser
 * plusieurs gigaoctets pour quelques kilo-octets réellement utiles à l'affichage
 * d'un onglet.
 *
 * @param bool $confirm faux si l'appelant a déjà confirmé l'écriture en local
 */
function transferPullFavicon(Host $from, string $remoteUploads, string $uploads, bool $confirm = true): void
{
    // La base LOCALE d'abord : c'est elle qui sert le site local, donc c'est son
    // site_icon qui désigne le fichier que le navigateur va réclamer. Repli sur la
    // distante pour que l'option reste utilisable avant tout db:pull.
    $source = 'locale';
    $files = transferFaviconFiles(null);

    if ($files === []) {
        $source = sprintf('de « %s »', $from->getAlias());
        $files = transferFaviconFiles($from);
    }

    if ($files === []) {
        warning('Aucun favicon défini : l\'option « site_icon » est vide des deux côtés.');
        info('   Il se définit dans Réglages → Général → Icône du site.');

        return;
    }

    info(sprintf('🎨 Favicon référencé par la base <comment>%s</comment> :', $source));

    foreach ($files as $file) {
        info("   <comment>$file</comment>");
    }

    // Toutes les déclinaisons partagent le dossier de l'original.
    $directory = dirname($files[0]);
    $suffix = $directory === '.' ? '' : $directory . '/';
    $remoteDirectory = rtrim($remoteUploads, '/') . '/' . $suffix;

    // Ce que la base RÉFÉRENCE n'est pas forcément ce que l'hôte CONTIENT : un
    // identifiant de média ne désigne pas le même fichier d'un site à l'autre. Le
    // contrôle porte donc sur la source, seul endroit où la réponse est fiable —
    // vérifier la présence en local confondrait un fichier fraîchement rapatrié avec
    // le reliquat d'un pull précédent, et le compte de rsync vaut zéro aussi bien
    // quand la source est vide que quand la copie locale est déjà à jour.
    $listed = transferRun($from, sprintf(
        'ls -1 %s 2>/dev/null || true',
        implode(' ', array_map(
            static fn(string $file): string => escapeshellarg($remoteDirectory . basename($file)),
            $files,
        )),
    ));
    $lines = array_filter(array_map('trim', explode("\n", $listed)));
    $available = array_values(array_filter(
        $files,
        static fn(string $file): bool => in_array($remoteDirectory . basename($file), $lines, true),
    ));

    if ($available === []) {
        warning(sprintf('Le favicon référencé en base est introuvable sur « %s ».', $from->getAlias()));
        info(sprintf('   Aucun de ces fichiers n\'existe dans <comment>%s</comment>.', $remoteDirectory));
        info('   La cause habituelle est une base locale importée depuis un AUTRE environnement');
        info('   que l\'hôte ciblé : un identifiant de média n\'y désigne pas le même fichier.');
        info(sprintf('   Cibler l\'hôte dont provient la base, ou lancer db:pull %s au préalable.', $from->getAlias()));

        return;
    }

    if (count($available) < count($files)) {
        warning(sprintf(
            '%d des %d fichiers attendus sont absents de « %s » et seront ignorés.',
            count($files) - count($available),
            count($files),
            $from->getAlias(),
        ));
    }

    // $confirm vaut faux quand l'appelant a déjà obtenu un « oui » pour écrire dans les
    // uploads locaux (uploads:pull --minimal) : pas de seconde question.
    if ($confirm && !transferConfirm(sprintf('Écrire ces %d fichier(s) dans ./%s ?', count($available), $uploads), false)) {
        info('   Rien n\'a été écrit.');

        return;
    }

    // Un seul rsync, restreint à ces fichiers par --include suivi d'un --exclude global.
    $options = array_map(static fn(string $file): string => '--include=' . basename($file), $available);
    $options[] = '--exclude=*';

    $localDirectory = rtrim(transferProjectRoot() . '/' . $uploads, '/') . '/' . $suffix;
    runLocally('mkdir -p ' . escapeshellarg($localDirectory));
    transferRsync($from, $remoteDirectory, null, $localDirectory, $options);

    info(sprintf(
        '✅ Favicon récupéré : <comment>%d</comment> fichier(s) dans <comment>./%s/%s</comment>',
        count($available),
        trim($uploads, '/'),
        $suffix,
    ));
}

/**
 * Récupère l'essentiel des uploads (uploads:pull --minimal) : rsync direct, sans les
 * motifs de uploads_pull_minimal_exclude ni les fichiers au-delà du plafond, puis le
 * favicon, garanti.
 *
 * Pas d'archive : rien n'est écrit sur le serveur, et un second pull ne transfère que
 * les nouveautés. Pas de --delete : rien n'est supprimé en local.
 *
 * Le favicon passe par une étape à part parce que, pour rsync, --max-size l'emporte
 * sur --include : l'inclure dans le rsync principal ne le garantirait pas. Après un
 * « oui », il ne demande rien de plus ; quand la simulation ne trouve rien à copier,
 * aucune question n'a encore été posée, il pose donc la sienne.
 */
function transferPullMinimal(Host $from, string $remoteUploads, string $uploads): void
{
    $options = transferMinimalRsyncOptions();
    $maxSize = trim((string) get('uploads_pull_minimal_max_size'));
    $excluded = array_map(
        static fn(string $option): string => substr($option, strlen('--exclude=')),
        array_values(preg_grep('/^--exclude=/', $options)),
    );

    info(sprintf('📦 Mode minimal. Plafond : <comment>%s</comment>', $maxSize !== '' ? $maxSize . ' par fichier' : 'aucun'));
    info(sprintf('   Exclus : <comment>%s</comment>', $excluded !== [] ? implode(' ', $excluded) : 'rien'));

    // Slash final : on synchronise le CONTENU du dossier, pas le dossier lui-même.
    $source = rtrim($remoteUploads, '/') . '/';
    $localUploads = rtrim(transferProjectRoot() . '/' . $uploads, '/');

    info('🔍 Simulation (aucune écriture ; jusqu\'à une minute sur un gros site)...');
    $preview = transferRsyncPreview($from, $source, null, $localUploads . '/', array_merge($options, ['--stats']), 0, false);
    // Volume de ce qui sera réellement téléchargé : exclusions, plafond et fichiers déjà
    // présents en local sont décomptés par rsync lui-même.
    $volume = isset($preview['bytes']) ? transferHumanBytes($preview['bytes']) : null;

    if ($preview['transfer'] === 0) {
        info('✅ Rien à faire : la copie locale contient déjà ces fichiers.');
        transferPullFavicon($from, $remoteUploads, $uploads, true);

        return;
    }

    info(sprintf(
        '   → <comment>%d</comment> fichier(s) à télécharger%s',
        $preview['transfer'],
        $volume !== null ? ', <comment>' . $volume . '</comment>' : '',
    ));

    if (!transferConfirm(sprintf(
        'Écrire %d fichier(s)%s dans ./%s ?',
        $preview['transfer'],
        $volume !== null ? ' (' . $volume . ')' : '',
        $uploads,
    ), false)) {
        info('   Rien n\'a été écrit.');

        return;
    }

    // Créé après la confirmation seulement : en -n ou après un « non », rien n'est
    // écrit. La simulation n'en a pas besoin, rsync accepte une destination absente.
    runLocally('mkdir -p ' . escapeshellarg($localUploads));
    transferRsync($from, $source, null, $localUploads . '/', $options, $preview['bytes'] ?? null);
    info(sprintf(
        '✅ Uploads essentiels récupérés : <comment>%d</comment> fichier(s) dans <comment>./%s</comment>',
        $preview['transfer'],
        trim($uploads, '/'),
    ));

    transferPullFavicon($from, $remoteUploads, $uploads, false);
}

/**
 * Dossier local des uploads, relatif à la racine du projet : celui que l'hôte de la tâche
 * déclare ({{transfer_local_uploads_path}}), sinon {{uploads_path}}.
 */
function transferLocalUploads(): string
{
    $path = transferLocalSite()['uploads'];

    if ($path === '') {
        return get('uploads_path');
    }

    if ($path[0] === '/' || trim($path, './') === '' || in_array('..', explode('/', $path), true)) {
        throw new \InvalidArgumentException(sprintf(
            'transfer_local_uploads_path doit être un sous-dossier du projet, en chemin relatif et sans « .. » : « %s ».',
            $path,
        ));
    }

    return rtrim($path, '/');
}

/**
 * Avertit si l'hôte déclare un site local ({{transfer_local_env}}) sans dossier d'uploads :
 * ceux d'un autre site partiraient, ou seraient mélangés. Déclarer le dossier par défaut
 * suffit pour un partage voulu.
 */
function transferWarnDefaultUploads(): void
{
    $site = transferLocalSite();

    if ($site['env'] !== [] && $site['uploads'] === '') {
        warning(sprintf(
            'transfer_local_uploads_path n\'est pas déclaré pour « %s » : dossier local %s, peut-être celui d\'un autre site.',
            $site['host'],
            transferLocalUploads(),
        ));
    }
}

/**
 * Chemin réel du dossier uploads d'un environnement.
 *
 * Côté distant il y a deux symlinks à traverser : `current` vers la release, et
 * uploads (shared_dir) vers shared/. `find` et `du` ne descendent pas dans un
 * symlink passé en point de départ et renverraient 0 — d'où la résolution
 * explicite, avec repli sur `cd && pwd -P` si `readlink -f` n'existe pas.
 */
function transferUploadsPath(?Host $env): string
{
    $path = $env === null
        ? transferProjectRoot() . '/' . transferLocalUploads()
        : transferResolvePath($env, '{{current_path}}/{{uploads_path}}');

    if (!transferTest($env, sprintf('[ -d %s ]', escapeshellarg($path)))) {
        throw new \RuntimeException(sprintf('Dossier uploads introuvable sur « %s » : %s', transferEnvLabel($env), $path));
    }

    $escaped = escapeshellarg($path);
    $real = trim(transferRun($env, sprintf('readlink -f %s 2>/dev/null || (cd %s && pwd -P)', $escaped, $escaped)));

    return $real !== '' ? $real : $path;
}

/**
 * Amène un fichier de la source vers le répertoire de travail de la destination et
 * retourne son chemin là-bas. Aucun transfert quand les deux environnements
 * partagent le serveur ; passage par le local entre deux serveurs distincts.
 */
function transferFile(?Host $from, string $path, ?Host $to, string $basename): string
{
    if (transferSameServer($from, $to)) {
        info('   Même serveur : aucun transfert réseau nécessaire.');

        return $path;
    }

    $destination = transferWorkdir($to) . '/' . $basename;

    if ($from === null || $to === null) {
        info(sprintf('🚚 Transfert <comment>%s</comment> → <comment>%s</comment>...', transferEnvLabel($from), transferEnvLabel($to)));
        transferRsync($from, $path, $to, $destination);

        return $destination;
    }

    $localPath = transferWorkdir(null) . '/' . $basename;
    info(sprintf('🚚 Serveurs distincts : <comment>%s</comment> → local...', transferEnvLabel($from)));
    transferRsync($from, $path, null, $localPath);
    info(sprintf('🚚 local → <comment>%s</comment>...', transferEnvLabel($to)));
    transferRsync(null, $localPath, $to, $destination);

    return $destination;
}

/*
|--------------------------------------------------------------------------
| Tâches
|--------------------------------------------------------------------------
*/

desc('Exporte la base distante, la télécharge en .sql.gz à la racine du projet, puis propose l\'import local');
task('db:pull', static function (): void {
    transferResetState();
    $from = currentHost();
    transferUseLocalSite($from);
    $label = $from->getAlias();

    info("🌍 Source : <comment>$label</comment> — {{deploy_path}}");

    // Posé avant transferWorkdir() : réutiliser ne doit rien créer sur le serveur.
    $reused = transferReuseLocalArchive(
        sprintf('db-%s-*.sql.gz', $label),
        sprintf('Un dump de « %s »', $label),
    );
    $remoteUrl = transferSiteUrl($from);

    if ($reused !== null) {
        $localPath = $reused;
        $localName = basename($localPath);
    } else {
        $dumpGz = transferDbExport($from, transferWorkdir($from));

        $localName = sprintf('db-%s-%s.sql.gz', $label, date('Ymd-His'));
        $localPath = transferProjectRoot() . '/' . $localName;

        info("⬇️  Téléchargement vers <comment>./$localName</comment>...");
        transferRsync($from, $dumpGz, null, $localPath);

        // Le serveur est libéré tout de suite : plus rien n'en dépend à partir d'ici.
        invoke('transfer:cleanup');
    }

    info(sprintf(
        '✅ Dump %s : <comment>./%s</comment> (%s)',
        $reused !== null ? 'réutilisé' : 'récupéré',
        $localName,
        transferSize(null, $localPath),
    ));

    $manual = sprintf('gunzip -c %s | {{transfer_local_prefix}}%s db import -', $localName, transferWpBin(null));

    if (!testLocally('command -v {{bin/wp_local}} > /dev/null 2>&1')) {
        warning('WP-CLI est introuvable en local : import automatique impossible.');
        info("   Import manuel : <comment>$manual</comment>");

        return;
    }

    transferCheckLocalSite();

    if (!transferConfirm('Vider la base de données LOCALE et y importer ce dump maintenant ?', false)) {
        info('   Dump conservé, la base locale n\'a pas été touchée.');
        info("   Import manuel : <comment>$manual</comment>");

        return;
    }

    // Lus avant l'écrasement : retrouvent le domaine local d'un blog_id.
    $localSites = transferMultisiteSites(null);

    transferImportHooks(null, 'transfer_before_import', true);
    transferDbImport(null, $localPath);
    transferSearchReplace(null, $remoteUrl, transferSiteUrl(null), $localSites);
    transferImportHooks(null, 'transfer_after_import', false);
});

desc('Archive les uploads distants, les télécharge, puis propose l\'extraction dans le dossier uploads local (--favicon-only : le favicon seul ; --minimal : l\'essentiel, sans les fichiers lourds)');
task('uploads:pull', static function (): void {
    transferResetState();
    $from = currentHost();
    transferUseLocalSite($from);
    $label = $from->getAlias();
    $uploads = transferLocalUploads();
    transferWarnDefaultUploads();

    if (input()->getOption('favicon-only') && input()->getOption('minimal')) {
        throw error('--favicon-only et --minimal ne se combinent pas : --minimal récupère déjà le favicon.');
    }

    info("🌍 Source : <comment>$label</comment> — {{deploy_path}}");

    if (input()->getOption('minimal')) {
        $remoteUploads = transferUploadsPath($from);
        info("   Uploads distants : <comment>$remoteUploads</comment>");
        transferPullMinimal($from, $remoteUploads, $uploads);

        return;
    }

    // Court-circuit avant toute analyse : inutile de parcourir des milliers de
    // fichiers pour n'en récupérer qu'une poignée.
    if (input()->getOption('favicon-only')) {
        $remoteUploads = transferUploadsPath($from);
        info("   Uploads distants : <comment>$remoteUploads</comment>");
        transferPullFavicon($from, $remoteUploads, $uploads);

        return;
    }

    // Posée avant toute lecture distante, et pas seulement avant l'analyse qui
    // parcourt tout l'arbre : réutiliser un fichier local ne doit dépendre en rien de
    // l'état du serveur, sans quoi un dossier uploads introuvable — ou un serveur
    // injoignable — interdirait de réextraire une archive déjà téléchargée.
    $reused = transferReuseLocalArchive(
        sprintf('uploads-%s-*.tar.gz', $label),
        sprintf('Une archive des uploads de « %s »', $label),
    );

    if ($reused !== null) {
        $localPath = $reused;
        $localName = basename($localPath);
    } else {
        $remoteUploads = transferUploadsPath($from);
        info("   Uploads distants : <comment>$remoteUploads</comment>");

        info('🔎 Analyse du dossier uploads distant (lecture seule)...');
        $fileCount = trim(transferRun($from, sprintf('find %s -type f | wc -l', escapeshellarg($remoteUploads))));
        // Mesuré une seule fois : `du -hs` parcourt tout l'arbre, ce n'est pas gratuit.
        $uploadsSize = transferSize($from, $remoteUploads, true);
        info(sprintf('   <comment>%s</comment> fichiers, <comment>%s</comment> à archiver.', $fileCount, $uploadsSize));

        // Demandé AVANT transferWorkdir(), qui crée déjà un répertoire sur le serveur :
        // un refus ne doit rien y laisser. On annonce le volume, le disque du serveur
        // n'ayant aucune raison d'être saturé à l'insu de qui lance la tâche.
        info(sprintf(
            '⚠️  L\'archive sera écrite sur le serveur, dans <comment>%s</comment>,',
            transferResolvePath($from, '{{transfer_tmp_dir}}'),
        ));
        info(sprintf('   où elle occupera jusqu\'à <comment>%s</comment> le temps du transfert.', $uploadsSize));

        if (!transferConfirmDiskUsage(sprintf('Créer l\'archive sur « %s » ?', $label), $uploadsSize)) {
            info('Abandon : rien n\'a été écrit sur le serveur.');
            invoke('transfer:cleanup');

            return;
        }

        $archive = transferWorkdir($from) . '/uploads.tar.gz';
        $localName = sprintf('uploads-%s-%s.tar.gz', $label, date('Ymd-His'));
        $localPath = transferProjectRoot() . '/' . $localName;

        info('🗜️  Création de l\'archive sur le serveur...');
        transferRunWatched(
            $from,
            sprintf('tar -czf %s -C %s .', escapeshellarg($archive), escapeshellarg($remoteUploads)),
            $archive,
            'archive :',
        );
        info('   Archive créée : <comment>' . transferSize($from, $archive) . '</comment>');

        info("⬇️  Téléchargement vers <comment>./$localName</comment>...");
        transferRsync($from, $archive, null, $localPath);

        invoke('transfer:cleanup');
    }

    info(sprintf(
        '✅ Archive %s : <comment>./%s</comment> (%s)',
        $reused !== null ? 'réutilisée' : 'récupérée',
        $localName,
        transferSize(null, $localPath),
    ));

    $localUploads = transferProjectRoot() . '/' . $uploads;
    $question = sprintf(
        'Extraire l\'archive dans ./%s maintenant (fusion, les fichiers de même nom seront écrasés) ?',
        $uploads,
    );

    if (!transferConfirm($question, false)) {
        info("   Archive conservée, ./$uploads n'a pas été touché.");
        info(sprintf(
            '   Extraction manuelle : <comment>mkdir -p %s && tar -xzf %s -C %s</comment>',
            $uploads,
            $localName,
            $uploads,
        ));

        return;
    }

    info("📦 Extraction dans <comment>./$uploads</comment>...");
    runLocally('mkdir -p ' . escapeshellarg($localUploads));
    transferRun(null, sprintf('tar -xzf %s -C %s', escapeshellarg($localPath), escapeshellarg($localUploads)), ['timeout' => 3600]);

    $extracted = trim(runLocally(sprintf('find %s -type f | wc -l', escapeshellarg($localUploads))));
    info(sprintf('   <comment>%s</comment> fichiers présents en local après extraction.', $extracted));

    info('🧹 Suppression de l\'archive locale...');
    runLocally('rm -f ' . escapeshellarg($localPath));

    info("✅ Uploads récupérés dans <comment>./$uploads</comment>");
});

desc('Copie la base d\'un environnement vers un autre : dep db:push staging --from=production (le sélecteur d\'hôte est la destination)');
task('db:push', static function (): void {
    transferResetState();
    [$from, $to] = transferSelectEnvs('la base de données');
    // Le site local n'intervient que s'il est la source : c'est alors celui de la destination.
    transferUseLocalSite($from === null ? $to : null);

    if ($from === null) {
        transferCheckLocalSite();
    }

    info(sprintf(
        '📋 Base de données : <comment>%s</comment> → <comment>%s</comment>%s',
        transferEnvLabel($from),
        $to->getAlias(),
        transferSameServer($from, $to) ? ' (même serveur)' : '',
    ));

    // Lues avant tout écrasement : l'URL de destination sert au search-replace.
    $fromUrl = transferSiteUrl($from);
    $toUrl = transferSiteUrl($to);
    $toSites = transferMultisiteSites($to);

    if ($fromUrl && $toUrl) {
        info("   URLs : <comment>$fromUrl</comment> → <comment>$toUrl</comment>");
    }

    if (!transferConfirmDestination($to)) {
        info('Abandon, aucune modification.');

        return;
    }

    $dumpGz = transferDbExport($from, transferWorkdir($from));
    transferImportHooks($to, 'transfer_before_import', true);
    transferDbBackup($to);
    transferDbImport($to, transferFile($from, $dumpGz, $to, 'db.sql.gz'));

    invoke('transfer:cleanup');

    // Exécuté SUR la destination : sans ça l'environnement receveur servirait les
    // URLs de la source.
    transferSearchReplace($to, $fromUrl, $toUrl, $toSites);
    transferImportHooks($to, 'transfer_after_import', false);
})->once();

desc('Copie les uploads d\'un environnement vers un autre : dep uploads:push staging --from=production (le sélecteur d\'hôte est la destination)');
task('uploads:push', static function (): void {
    transferResetState();
    [$from, $to] = transferSelectEnvs('les uploads');
    transferUseLocalSite($from === null ? $to : null);
    transferWarnDefaultUploads();

    $sourcePath = transferUploadsPath($from);
    $targetPath = transferUploadsPath($to);

    info(sprintf(
        '📋 Uploads : <comment>%s</comment> → <comment>%s</comment>%s',
        transferEnvLabel($from),
        $to->getAlias(),
        transferSameServer($from, $to) ? ' (même serveur)' : '',
    ));

    info('🔎 Analyse (lecture seule)...');
    $sourceCount = trim(transferRun($from, sprintf('find %s -type f | wc -l', escapeshellarg($sourcePath))));
    $targetCount = trim(transferRun($to, sprintf('find %s -type f | wc -l', escapeshellarg($targetPath))));
    // Mesurée une seule fois : réutilisée pour annoncer le volume du staging local.
    $sourceSize = transferSize($from, $sourcePath, true);
    info(sprintf(
        '   Source      <comment>%s</comment> : %s fichiers, %s',
        $sourcePath,
        $sourceCount,
        $sourceSize,
    ));
    info(sprintf(
        '   Destination <comment>%s</comment> : %s fichiers, %s',
        $targetPath,
        $targetCount,
        transferSize($to, $targetPath, true),
    ));

    $strategy = transferAskUploadsStrategy();

    info(sprintf(
        '   Stratégie retenue : <comment>%s</comment>',
        $strategy === 'mirror'
            ? 'miroir exact — les fichiers absents de la source seront SUPPRIMÉS à la destination'
            : 'fusion — rien ne sera supprimé à la destination',
    ));

    $options = $strategy === 'mirror' ? ['--delete'] : [];

    if (input()->getOption('checksum')) {
        $options[] = '--checksum';
        info('   Comparaison sur le <comment>contenu</comment> des fichiers (--checksum) : plus lent, mais insensible aux dates.');
    }

    // Slash final : on synchronise le CONTENU du dossier, pas le dossier lui-même.
    $source = rtrim($sourcePath, '/') . '/';
    $target = rtrim($targetPath, '/') . '/';

    // rsync n'accepte qu'une extrémité distante : entre deux serveurs, le transit passe
    // par la machine locale, et la simulation se fait donc entre la copie locale et la
    // destination. La copie précède la simulation : elle n'écrit qu'en local.
    $transit = $from !== null && !transferSameServer($from, $to);
    $syncFrom = $from;
    $syncSource = $source;

    if ($transit) {
        // C'est le disque de qui lance la tâche qui se remplit, ce qui n'a rien
        // d'évident : d'où la confirmation, demandée avant transferWorkdir() pour
        // qu'un refus ne laisse aucun répertoire derrière lui.
        info(sprintf(
            '⚠️  Serveurs distincts : le transit passe par cette machine, dans <comment>%s</comment>,',
            get('transfer_local_tmp_dir'),
        ));
        info(sprintf('   qui recevra jusqu\'à <comment>%s</comment> le temps du transfert.', $sourceSize));

        if (!transferConfirmDiskUsage('Copier les uploads en local pour le transit ?', $sourceSize)) {
            info('Abandon : aucune modification, ni en local ni à la destination.');
            invoke('transfer:cleanup');

            return;
        }

        $syncFrom = null;
        $syncSource = transferWorkdir(null) . '/uploads/';
        info(sprintf('🚚 Serveurs distincts : <comment>%s</comment> → local...', transferEnvLabel($from)));
        runLocally('mkdir -p ' . escapeshellarg($syncSource));
        // Copie complète vers un dossier vide : le pourcentage de rsync est juste.
        transferRsync($from, $source, null, $syncSource, ['--delete'], 0);
    }

    info('🔍 Simulation avant écriture (aucune modification, progression ci-dessous)...');
    $preview = transferRsyncPreview($syncFrom, $syncSource, $to, $target, array_merge($options, ['--stats']), (int) $sourceCount);

    if ($preview['transfer'] === 0 && $preview['delete'] === 0) {
        info('✅ Rien à faire : la destination est déjà conforme à la source.');

        if (!input()->getOption('checksum')) {
            info('   La comparaison porte sur la taille et la date de modification. Pour comparer');
            info('   sur le contenu des fichiers : relancer avec <comment>--checksum</comment>.');
        }

        invoke('transfer:cleanup');

        return;
    }

    if (!transferConfirmDestination($to)) {
        info('Abandon, aucune modification.');
        invoke('transfer:cleanup');

        return;
    }

    if ($transit) {
        info(sprintf('🚚 local → <comment>%s</comment>...', $to->getAlias()));
    } else {
        info('🚚 Synchronisation...');
    }

    transferRsync($syncFrom, $syncSource, $to, $target, $options, $preview['bytes'] ?? null);

    invoke('transfer:cleanup');

    info(sprintf(
        '✅ Uploads synchronisés : <comment>%s</comment> fichiers sur « %s » (%s)',
        trim(transferRun($to, sprintf('find %s -type f | wc -l', escapeshellarg($targetPath)))),
        $to->getAlias(),
        transferSize($to, $targetPath, true),
    ));
})->once();

/*
|--------------------------------------------------------------------------
| Mise à jour du schéma de base après déploiement
|--------------------------------------------------------------------------
*/

/**
 * Version du schéma enregistrée dans la base d'un environnement, et version qu'exige
 * le cœur de WordPress qui vient d'y être déployé.
 *
 * On compare des entiers plutôt que d'interpréter `core update-db --dry-run`, dont la
 * seule différence entre « à jour » et « à mettre à jour » est le libellé anglais du
 * message de succès. Comme transferWpIsInstalled(), on se fie à un marqueur : une
 * défaillance de WP-CLI ressort en [null, sortie brute] au lieu de lever.
 *
 * @return array{0: ?array{current: int, required: int, multisite: bool}, 1: string}
 */
function transferDbSchemaVersions(?Host $env): array
{
    $command = sprintf(
        '%s eval %s --skip-plugins --skip-themes --no-color',
        transferWpBin($env),
        escapeshellarg(
            'global $wp_db_version;'
            . ' echo "+dep-dbv:", (int) get_option("db_version"), ":", (int) $wp_db_version,'
            . ' ":", is_multisite() ? 1 : 0;'
        ),
    );

    $output = trim(transferWpRun($env, "if $command 2>&1; then echo; fi"));

    // Une version requise à 0 trahit un $wp_db_version illisible, pas un schéma à
    // remettre à zéro : le marqueur est là mais ne veut rien dire. Une version
    // COURANTE à 0 reste exploitable — une base sans option « db_version » existe.
    if (preg_match('/\+dep-dbv:(\d+):(\d+):([01])/', $output, $matches) !== 1
        || (int) $matches[2] === 0) {
        return [null, $output];
    }

    return [
        [
            'current' => (int) $matches[1],
            'required' => (int) $matches[2],
            'multisite' => $matches[3] === '1',
        ],
        $output,
    ];
}

/**
 * Commit que le serveur va cloner pour la cible du déploiement ({{target}} : branche,
 * --tag ou --revision), lu sur le dépôt distant et non sur une référence locale qui
 * pourrait être en retard. Null si la cible est introuvable.
 */
function buildCheckRemoteCommit(string $target): ?string
{
    // Une révision explicite est déjà un commit.
    if (preg_match('/^[0-9a-f]{7,40}$/i', $target)) {
        return strtolower($target);
    }

    $refs = $target === 'HEAD'
        ? ['HEAD']
        : ["refs/heads/$target", "refs/tags/$target", "refs/tags/$target^{}"];

    $listing = runLocally(sprintf(
        'git ls-remote %s %s',
        escapeshellarg(get('repository')),
        implode(' ', array_map('escapeshellarg', $refs)),
    ));

    $commits = [];

    foreach (preg_split('/\R/', trim($listing)) as $line) {
        if (preg_match('/^([0-9a-f]{40})\s+(\S+)$/', $line, $matches)) {
            $commits[$matches[2]] = $matches[1];
        }
    }

    // Un tag annoté pointe sur un objet tag : c'est sa forme « déréférencée » (^{}) qui
    // donne le commit.
    foreach (array_merge(["refs/tags/$target^{}"], $refs) as $ref) {
        if (isset($commits[$ref])) {
            return $commits[$ref];
        }
    }

    return null;
}

/**
 * Commit de {{target}} dans le dépôt local, résolu comme le fait deploy:update_code en
 * stratégie `local_archive`. Null si la cible est introuvable.
 */
function buildCheckLocalCommit(string $target): ?string
{
    $commit = transferTryLocally(sprintf('git rev-list -1 %s --', escapeshellarg($target)));

    return $commit !== null && preg_match('/^[0-9a-f]{40}$/', $commit) ? $commit : null;
}

desc('Vérifie que le code local, d\'où sont buildés les assets, est exactement le commit déployé et sans modification non commitée dans {{build_check_paths}}');
task('build:check', static function (): void {
    if (!get('build_check')) {
        return;
    }

    $target = get('target');
    $local = runLocally('git rev-parse HEAD');

    // Stratégie `local_archive` (Deployer 8) : le serveur ne clone rien, la release est
    // l'archive de {{target}} prise dans le dépôt local. C'est donc là qu'il faut lire le
    // commit ; exiger qu'il soit poussé bloquerait à tort un déploiement légitime.
    $fromLocalRepository = get('update_code_strategy', 'archive') === 'local_archive';
    $remote = $fromLocalRepository ? buildCheckLocalCommit($target) : buildCheckRemoteCommit($target);

    if ($remote === null) {
        throw error($fromLocalRepository
            ? "Cible « $target » introuvable dans le dépôt local."
            : "Cible « $target » introuvable sur le dépôt distant : la pousser avant de déployer.");
    }

    if (strncmp($local, $remote, strlen($remote)) !== 0 && strncmp($remote, $local, strlen($local)) !== 0) {
        throw error(sprintf(
            "Le code local (%s) n'est pas celui qui va être déployé (« %s » = %s) : les assets ne correspondraient pas à la release. Se placer sur « %s » à jour (checkout, pull, push) avant de déployer.",
            substr($local, 0, 8),
            $target,
            substr($remote, 0, 8),
            $target,
        ));
    }

    $paths = array_map(static fn(string $path): string => parse($path), (array) get('build_check_paths'));

    if ($paths !== []) {
        $dirty = runLocally('git status --porcelain -- ' . implode(' ', array_map('escapeshellarg', $paths)));

        if ($dirty !== '') {
            throw error(sprintf(
                "Modifications non commitées dans %s : les committer ou les remiser avant de déployer.\n%s",
                implode(', ', $paths),
                $dirty,
            ));
        }
    }

    info(sprintf('   Code local = « %s » (%s) : les assets buildés correspondront à la release.', $target, substr($remote, 0, 8)));
});

desc('Dumpe la base de l\'hôte dans {{transfer_backup_dir}}, nommée d\'après sa release, et ne garde que les {{transfer_backup_keep}} derniers dumps : dep db:backup production');
task('db:backup', static function (): void {
    transferBackupWithRelease(currentHost());
});

// Variante branchée sur le déploiement : seule celle-ci tient compte du réglage, pour que
// `dep db:backup` fonctionne toujours à la main.
task('deploy:db-backup', static function (): void {
    if (!get('transfer_backup_on_deploy')) {
        return;
    }

    transferBackupWithRelease(currentHost());
})->hidden();

desc('Met à jour le schéma de base WordPress si le cœur déployé l\'exige. Branchée sur la fin du déploiement, également lançable à la main : dep wp:update-db production');
task('wp:update-db', static function (): void {
    if (!get('transfer_update_db')) {
        return;
    }

    // Ni source ni destination ici, contrairement aux tâches de transfert :
    // l'environnement est l'hôte sur lequel le déploiement vient de passer.
    $env = currentHost();
    $label = $env->getAlias();

    // La lecture résout {{bin/wp}}, qui peut télécharger wp-cli.phar sur l'hôte. Rien
    // dans cette tâche ne doit faire échouer un déploiement par ailleurs réussi, et le
    // marqueur ne couvre que WP-CLI — pas le curl ni le `cd` qui l'entourent.
    try {
        [$versions, $wpOutput] = transferDbSchemaVersions($env);
    } catch (\Throwable $e) {
        warning("Schéma de base non vérifié sur « $label » : la lecture a échoué.");
        writeln('   ' . $e->getMessage());

        return;
    }

    if ($versions === null) {
        warning("Version du schéma de base illisible sur « $label » : mise à jour non vérifiée.");
        writeln(transferWpMissingDiagnosis($env, $wpOutput));

        return;
    }

    if ($versions['current'] === $versions['required']) {
        info(sprintf(
            '   Schéma de base à jour sur « %s » (version <comment>%d</comment>).',
            $label,
            $versions['current'],
        ));

        return;
    }

    warning(sprintf(
        'Le schéma de base de « %s » doit passer de la version %d à %d.',
        $label,
        $versions['current'],
        $versions['required'],
    ));

    // Ne rien faire est sûr : wp-admin déclenche cette mise à jour de lui-même. La
    // tâche est un confort, pas une condition de correction.
    if (!input()->isInteractive()) {
        warning(sprintf(
            'Mode non interactif : aucune écriture. Pour la lancer : dep wp:update-db %s',
            $label,
        ));

        return;
    }

    // Deux questions à défauts sûrs, et non un askChoice dont le défaut écrirait : sans
    // TTY et sans -n, Symfony retombe silencieusement sur la réponse par défaut, et le
    // rattraper après coup est impossible. Voir CLAUDE.md, « Le défaut d'une question
    // qui écrit ne peut pas être l'écriture ».
    if (!askConfirmation(sprintf('Mettre à jour le schéma de base de « %s » ?', $label), false)) {
        info('   Schéma inchangé. wp-admin proposera la mise à jour dès la première connexion d\'un·e utilisateur·rice.');

        return;
    }

    // Défaut « oui » sans danger : on n'arrive ici qu'après un « oui » explicite, qu'un
    // EOF ne peut pas produire.
    $backup = askConfirmation('Sauvegarder la base avant la mise à jour ?', true);

    // Un échec n'échoue pas le déploiement : la release est publiée, le verrou relâché,
    // et la chaîne `deploy:failed` des projets lance de vraies actions de récupération.
    // La mise à jour reste rattrapable à la main, et par wp-admin de toute façon.
    try {
        // Sauvegarde demandée mais impossible : on n'écrit pas. transferDbBackup() se
        // contente d'un avertissement et rend null quand WordPress est inutilisable.
        if ($backup && transferDbBackup($env) === null) {
            warning("Sauvegarde impossible : le schéma de « $label » est laissé inchangé.");

            return;
        }

        info(sprintf('🔄 Mise à jour du schéma de base de <comment>%s</comment>...', $label));

        // --skip-plugins --skip-themes : wp_upgrade() est une routine du cœur. Charger
        // les plugins réveillerait leurs propres routines de mise à jour au passage.
        $result = trim(transferWpRun($env, sprintf(
            '%s core update-db --skip-plugins --skip-themes --no-color%s',
            transferWpBin($env),
            $versions['multisite'] ? ' --network' : '',
        )));
    } catch (\Throwable $e) {
        warning("Échec de la mise à jour du schéma sur « $label ». Le déploiement reste valide, le site est en ligne.");
        writeln('   ' . $e->getMessage());
        warning("À relancer une fois la cause levée : dep wp:update-db $label");

        return;
    }

    info('✅ ' . ($result !== '' ? $result : "Schéma de base de « $label » mis à jour."));
});

/*
|--------------------------------------------------------------------------
| Rôles déclarés dans le code (mu-plugin adeliom-roles)
|--------------------------------------------------------------------------
|
| Le mu-plugin adeliom-roles remplace User Role Editor : les rôles sont déclarés
| dans le code et synchronisés au chargement de WordPress. En production, sa
| PREMIÈRE application est conditionnée à une empreinte : si les rôles de la base
| ont changé depuis l'audit (clé « expected » de la déclaration), rien n'est
| appliqué et la synchro reste en attente. roles:check fait ce même contrôle avant
| le déploiement, pour que l'écart soit vu au moment de déployer et non découvert
| plus tard dans wp-admin.
*/

/**
 * Chemin absolu de la déclaration du mu-plugin adeliom-roles (adeliom-roles/roles.php),
 * ou null si le contrôle est désactivé ou le projet n'en a pas. Purement local : aucun
 * appel au serveur, pour que les projets sans ce mu-plugin ne voient aucune différence.
 */
function rolesCheckLocalFile(): ?string
{
    if (!get('roles_check')) {
        return null;
    }

    $file = (string) get('roles_check_file');
    $path = $file !== '' && $file[0] === '/' ? $file : transferProjectRoot() . '/' . $file;

    if ($file === '' || !is_file($path)) {
        writeln("   Pas de mu-plugin adeliom-roles ($file) : contrôle des rôles sans objet.", OutputInterface::VERBOSITY_VERBOSE);

        return null;
    }

    return $path;
}

/**
 * Chargeur du mu-plugin (adeliom-roles.php) correspondant à une déclaration
 * adeliom-roles/roles.php : il est à côté du dossier adeliom-roles/.
 */
function rolesCheckLoaderPath(string $file): string
{
    return dirname($file) . '.php';
}

/**
 * Avertit, en local seulement, si le projet a encore l'ancien mu-plugin adeliom-roles
 * d'un seul fichier (moteur 1.x) à la place de la structure en classes : sa déclaration
 * n'est pas un pur fichier de données, les rôles ne sont donc pas contrôlés.
 */
function rolesCheckWarnLegacy(): void
{
    if (!get('roles_check')) {
        return;
    }

    $file = (string) get('roles_check_file');

    if ($file === '') {
        return;
    }

    $path = $file[0] === '/' ? $file : transferProjectRoot() . '/' . $file;
    $legacy = rolesCheckLoaderPath($path);

    if (is_dir(dirname($path)) || !is_file($legacy)) {
        return;
    }

    $content = (string) @file_get_contents($legacy);

    if (strpos($content, 'function adeliom_roles_') !== false) {
        warning('Ancien mu-plugin adeliom-roles d\'un seul fichier (' . rolesCheckLoaderPath($file) . ') : rôles non contrôlés. Le migrer vers la structure en classes (skill wordpress-remplacer-ure).');
    }
}

/**
 * Lit une déclaration adeliom-roles/roles.php comme des données, SANS JAMAIS L'EXÉCUTER.
 *
 * Le fichier n'est ni inclus ni évalué : la valeur est reconstruite par un petit
 * analyseur de littéraux posé sur token_get_all(). Grammaire acceptée, rien d'autre :
 * `<?php`, puis `return`, une valeur, `;` et la fin du fichier (espaces et commentaires
 * permis partout). Une valeur est `array(…)` ou `[…]` (éléments `valeur` ou
 * `clé => valeur` séparés par des virgules, virgule finale permise, clé chaîne ou
 * entier), une chaîne entre apostrophes ou guillemets sans interpolation, un entier
 * décimal (avec `-` éventuel), `true`, `false` ou `null`. Tout autre jeton (appel,
 * constante, `new`, heredoc, interpolation, accolades, backticks…) : refus.
 *
 * @throws \RuntimeException si le contenu sort de cette grammaire
 * @return mixed
 */
function rolesCheckParseData(string $content)
{
    $tokens = [];

    foreach (token_get_all($content) as $token) {
        if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }

        $tokens[] = $token;
    }

    $fail = static function (string $why): \RuntimeException {
        return new \RuntimeException("Déclaration adeliom-roles/roles.php refusée, jamais exécutée : $why. Seul un pur fichier de données est lu (return d'un tableau littéral).");
    };
    $is = static function ($token, $type): bool {
        return is_array($token) ? $token[0] === $type : $token === $type;
    };

    if (!isset($tokens[0]) || !$is($tokens[0], T_OPEN_TAG) || !isset($tokens[1]) || !$is($tokens[1], T_RETURN)) {
        throw $fail('le fichier doit commencer par <?php puis return');
    }

    $i = 2;
    $value = rolesCheckParseValue($tokens, $i, $fail, 0);

    if (!isset($tokens[$i]) || !$is($tokens[$i], ';') || isset($tokens[$i + 1])) {
        throw $fail('rien n\'est permis après la valeur renvoyée, hormis « ; »');
    }

    return $value;
}

/**
 * Une valeur littérale à la position $i (avancée au-delà). Voir rolesCheckParseData().
 *
 * @return mixed
 */
function rolesCheckParseValue(array $tokens, int &$i, callable $fail, int $depth)
{
    if ($depth > 32) {
        throw $fail('tableaux trop imbriqués');
    }

    $token = $tokens[$i] ?? null;

    if ($token === null) {
        throw $fail('fin de fichier inattendue');
    }

    if ($token === '[' || (is_array($token) && $token[0] === T_ARRAY)) {
        if ($token !== '[') {
            $i++;

            if (($tokens[$i] ?? null) !== '(') {
                throw $fail('« array » doit être suivi de « ( »');
            }
        }

        $close = $token === '[' ? ']' : ')';
        $i++;
        $result = [];

        while (($tokens[$i] ?? null) !== $close) {
            $item = rolesCheckParseValue($tokens, $i, $fail, $depth + 1);

            if (is_array($tokens[$i] ?? null) && $tokens[$i][0] === T_DOUBLE_ARROW) {
                if (!is_string($item) && !is_int($item)) {
                    throw $fail('une clé de tableau doit être une chaîne ou un entier');
                }

                $i++;
                $result[$item] = rolesCheckParseValue($tokens, $i, $fail, $depth + 1);
            } else {
                $result[] = $item;
            }

            if (($tokens[$i] ?? null) === ',') {
                $i++;
            } elseif (($tokens[$i] ?? null) !== $close) {
                throw $fail("« , » ou « $close » attendu dans un tableau");
            }
        }

        $i++;

        return $result;
    }

    $negative = false;

    if ($token === '-') {
        $negative = true;
        $token = $tokens[++$i] ?? null;

        if (!is_array($token) || $token[0] !== T_LNUMBER) {
            throw $fail('« - » doit précéder un entier');
        }
    }

    if (is_array($token) && $token[0] === T_LNUMBER) {
        if (preg_match('/^(0|[1-9][0-9]*)$/', $token[1]) !== 1 || strlen($token[1]) > 18) {
            throw $fail('seuls les entiers décimaux sont permis (' . $token[1] . ')');
        }

        $i++;

        return $negative ? -(int) $token[1] : (int) $token[1];
    }

    if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING) {
        $i++;

        return rolesCheckUnquote($token[1]);
    }

    if (is_array($token) && $token[0] === T_STRING) {
        $word = strtolower($token[1]);
        $words = ['true' => true, 'false' => false, 'null' => null];

        if (array_key_exists($word, $words)) {
            $i++;

            return $words[$word];
        }
    }

    throw $fail('jeton non permis « ' . (is_array($token) ? token_name($token[0]) . ' ' . $token[1] : $token) . ' »');
}

/**
 * Valeur d'une chaîne PHP littérale sans interpolation (T_CONSTANT_ENCAPSED_STRING), avec
 * les séquences d'échappement de PHP : entre apostrophes `\\` et `\'` seulement ; entre
 * guillemets `\n \t \r \v \e \f \\ \$ \"`, octal, `\x`, `\u{…}`, toute autre séquence
 * gardée telle quelle. Préfixe binaire `b` / `B` ignoré, comme PHP. `\u{` ouvre toujours une
 * séquence Unicode : vide, non fermée, non hexadécimale ou au-delà de U+10FFFF, c'est une
 * erreur de compilation pour PHP, donc un refus ici (même règle que le lecteur du skill).
 *
 * @throws \RuntimeException séquence \u{…} invalide
 */
function rolesCheckUnquote(string $literal): string
{
    if ($literal[0] === 'b' || $literal[0] === 'B') {
        $literal = substr($literal, 1);
    }

    $quote = $literal[0];
    $body = substr($literal, 1, -1);

    if ($quote === "'") {
        return (string) preg_replace('/\\\\([\\\\\'])/', '$1', $body);
    }

    return (string) preg_replace_callback(
        '/\\\\(?:([ntrvef\\\\$"])|([0-7]{1,3})|x([0-9A-Fa-f]{1,2})|u\{([^}]*)(\}?))/',
        static function (array $m): string {
            if (isset($m[1]) && $m[1] !== '') {
                return ['n' => "\n", 't' => "\t", 'r' => "\r", 'v' => "\v", 'e' => "\e", 'f' => "\f", '\\' => '\\', '$' => '$', '"' => '"'][$m[1]];
            }

            if (isset($m[2]) && $m[2] !== '') {
                return chr(octdec($m[2]) & 0xFF);
            }

            if (isset($m[3]) && $m[3] !== '') {
                return chr(hexdec($m[3]));
            }

            if ($m[5] !== '}' || preg_match('/^[0-9A-Fa-f]+$/D', $m[4]) !== 1 || hexdec($m[4]) > 0x10FFFF) {
                throw new \RuntimeException('Déclaration adeliom-roles/roles.php refusée, jamais exécutée : séquence \\u{…} invalide (vide, non fermée ou hors de l\'Unicode).');
            }

            $code = (int) hexdec($m[4]);

            if ($code < 0x80) {
                return chr($code);
            }

            if ($code < 0x800) {
                return chr(0xC0 | ($code >> 6)) . chr(0x80 | ($code & 0x3F));
            }

            if ($code < 0x10000) {
                return chr(0xE0 | ($code >> 12)) . chr(0x80 | (($code >> 6) & 0x3F)) . chr(0x80 | ($code & 0x3F));
            }

            return chr(0xF0 | ($code >> 18)) . chr(0x80 | (($code >> 12) & 0x3F)) . chr(0x80 | (($code >> 6) & 0x3F)) . chr(0x80 | ($code & 0x3F));
        },
        $body,
    );
}

/**
 * Erreurs de format d'une déclaration adeliom-roles/roles.php, avec les règles de la classe
 * Declaration du moteur 2.x (à garder alignées) : les six clés présentes, `version` entier
 * ≥ 1, `roles` tableau de rôles (name chaîne, caps cap => booléen, remove liste de
 * chaînes), `expected` avec `roles` (liste de chaînes) et `caps` (cap => booléen ou null),
 * `extra_roles_ui` et `debug_page` booléens, `default_extra_roles` liste de chaînes. Une
 * déclaration invalide n'est jamais appliquée par le mu-plugin. Fonction pure.
 *
 * @return string[] liste vide si la déclaration est valide
 */
function rolesCheckDeclarationErrors(array $data): array
{
    $errors = [];

    foreach (['version', 'roles', 'expected', 'extra_roles_ui', 'default_extra_roles', 'debug_page'] as $key) {
        if (!array_key_exists($key, $data)) {
            $errors[] = "clé manquante : $key";
        }
    }

    if ($errors !== []) {
        return $errors;
    }

    $isStringList = static function ($value): bool {
        if (!is_array($value)) {
            return false;
        }

        foreach ($value as $item) {
            if (!is_string($item)) {
                return false;
            }
        }

        return true;
    };
    $isCapMap = static function ($value, bool $nullable): bool {
        if (!is_array($value)) {
            return false;
        }

        foreach ($value as $cap => $grant) {
            if ((string) $cap === '' || !(is_bool($grant) || ($nullable && $grant === null))) {
                return false;
            }
        }

        return true;
    };

    if (!is_int($data['version']) || $data['version'] < 1) {
        $errors[] = 'version doit être un entier positif';
    }

    if (!is_array($data['roles'])) {
        $errors[] = 'roles doit être un tableau';
    } else {
        foreach ($data['roles'] as $slug => $role) {
            $label = 'roles[' . $slug . ']';

            if ((string) $slug === '' || !is_array($role)) {
                $errors[] = "$label doit être un tableau, indexé par le slug du rôle";

                continue;
            }

            if (isset($role['name']) && !is_string($role['name'])) {
                $errors[] = "{$label}[name] doit être une chaîne";
            }

            if (isset($role['caps']) && !$isCapMap($role['caps'], false)) {
                $errors[] = "{$label}[caps] doit être un tableau cap => true ou false";
            }

            if (isset($role['remove']) && !$isStringList($role['remove'])) {
                $errors[] = "{$label}[remove] doit être une liste de caps";
            }
        }
    }

    $expected = $data['expected'];

    if (!is_array($expected) || !isset($expected['roles'], $expected['caps'])) {
        $errors[] = 'expected doit contenir roles et caps';
    } else {
        if (!$isStringList($expected['roles'])) {
            $errors[] = 'expected[roles] doit être une liste de slugs';
        }

        if (!is_array($expected['caps'])) {
            $errors[] = 'expected[caps] doit être un tableau';
        } else {
            foreach ($expected['caps'] as $slug => $caps) {
                if (!$isCapMap($caps, true)) {
                    $errors[] = "expected[caps][$slug] doit être un tableau cap => true, false ou null";
                }
            }
        }
    }

    if (!is_bool($data['extra_roles_ui'])) {
        $errors[] = 'extra_roles_ui doit valoir true ou false';
    }

    if (!$isStringList($data['default_extra_roles'])) {
        $errors[] = 'default_extra_roles doit être une liste de slugs';
    }

    if (!is_bool($data['debug_page'])) {
        $errors[] = 'debug_page doit valoir true ou false';
    }

    return $errors;
}

/**
 * Empreinte attendue (clé « expected ») de la déclaration adeliom-roles/roles.php.
 *
 * roles.php est un pur fichier de données (`return array(...)`) : il n'est jamais inclus
 * ni exécuté, sa valeur est reconstruite par rolesCheckParseData() à partir du contenu
 * lu une seule fois. Un fichier qui sort de la grammaire des littéraux (code, ancien
 * mu-plugin d'un seul fichier) lève une exception : un avertissement, pas de contrôle.
 * La déclaration est ensuite validée comme le fait le moteur (rolesCheckDeclarationErrors()).
 *
 * @throws \DomainException déclaration invalide (le mu-plugin ne l'appliquera pas), erreurs dans le message
 * @return array{roles: string[], caps: array<string, array<string, ?bool>>}
 */
function rolesCheckExpected(string $file): array
{
    $content = @file_get_contents($file);

    if (!is_string($content) || $content === '') {
        throw new \RuntimeException("Déclaration illisible : $file.");
    }

    if (strpos($content, 'adeliom-roles:declaration') !== false || strpos($content, 'function adeliom_roles_') !== false) {
        throw new \RuntimeException('Déclaration au format de l\'ancien mu-plugin adeliom-roles d\'un seul fichier (moteur 1.x) : le migrer vers la structure en classes (skill wordpress-remplacer-ure).');
    }

    $declaration = rolesCheckParseData($content);

    if (!is_array($declaration)) {
        throw new \RuntimeException('Déclaration adeliom-roles/roles.php invalide : elle doit renvoyer un tableau.');
    }

    $errors = rolesCheckDeclarationErrors($declaration);

    if ($errors !== []) {
        throw new \DomainException('- ' . implode("\n   - ", $errors));
    }

    return $declaration['expected'];
}

/**
 * Copie de la déclaration adeliom-roles/roles.php telle qu'au commit HEAD, dans un fichier temporaire local.
 *
 * HEAD et non la copie de travail : c'est le commit que build:check compare à la cible
 * déployée, donc la déclaration que le serveur recevra. Une modification non commitée
 * de « expected » ne doit pas changer le résultat du contrôle.
 *
 * @return ?string chemin du fichier temporaire (à supprimer par l'appelant), ou null si
 *         le fichier n'est pas suivi par git (hors dépôt, jamais commité)
 */
function rolesCheckCommittedCopy(string $path): ?string
{
    $tmp = tempnam(sys_get_temp_dir(), 'adeliom-roles-');

    if ($tmp === false) {
        return null;
    }

    try {
        transferRun(null, sprintf(
            'cd %s && git show %s > %s 2>/dev/null',
            escapeshellarg(dirname($path)),
            escapeshellarg('HEAD:./' . basename($path)),
            escapeshellarg($tmp),
        ));
    } catch (\Throwable $e) {
        @unlink($tmp);

        return null;
    }

    clearstatcache(true, $tmp);

    if (!is_file($tmp) || filesize($tmp) === 0) {
        @unlink($tmp);

        return null;
    }

    return $tmp;
}

/**
 * Variables WP_ENVIRONMENT_TYPE, WP_ENV et WP_HOME de {{deploy_path}}/shared/.env sur
 * l'hôte (lecture seule, sans charger WordPress), lues par transferHostEnvValues().
 * Commune à roles:check (type d'environnement) et aux tâches http-auth (URL du site).
 *
 * @return array<string, string> nom => valeur, sans les variables absentes du fichier
 */
function transferHostEnvironmentValues(Host $env): array
{
    return transferHostEnvValues($env, ['WP_ENV', 'WP_ENVIRONMENT_TYPE', 'WP_HOME']);
}

/**
 * Variables $names de {{deploy_path}}/shared/.env sur l'hôte (lecture seule, par grep,
 * sans charger WordPress). Première occurrence de chacune, comme le chargement immuable de
 * Dotenv dans Bedrock ; une variable présente mais vide vaut ''.
 *
 * @param list<string> $names noms de variables (lettres, chiffres, « _ »)
 * @return array<string, string> nom => valeur, sans les variables absentes du fichier
 * @throws \InvalidArgumentException nom de variable invalide
 */
function transferHostEnvValues(Host $env, array $names): array
{
    foreach ($names as $name) {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', (string) $name) !== 1) {
            throw new \InvalidArgumentException("Nom de variable invalide : $name");
        }
    }

    $alternatives = implode('|', $names);
    $output = transferRun($env, sprintf(
        'grep -E %s %s 2>/dev/null | sed %s || true',
        escapeshellarg('^[[:space:]]*(export[[:space:]]+)?(' . $alternatives . ')[[:space:]]*='),
        // transferResolvePath() et non transferResolve() : un deploy_path en « ~/ » (courant
        // sur les mutualisés) ne serait pas développé entre guillemets simples.
        escapeshellarg(transferResolvePath($env, '{{deploy_path}}/shared/.env')),
        escapeshellarg('s/^/+dep-env:/'),
    ));

    $values = [];

    foreach (preg_split('/\R/', $output) as $line) {
        if (preg_match('/^\+dep-env:\s*(?:export\s+)?(' . $alternatives . ')\s*=\s*(["\']?)([^"\'#\s]*)\2/', trim($line), $m) === 1
            && !isset($values[$m[1]])) {
            $values[$m[1]] = $m[3];
        }
    }

    return $values;
}

/**
 * Type d'environnement WordPress déduit des variables du .env, comme Bedrock puis
 * wp_get_environment_type() : un WP_ENVIRONMENT_TYPE non vide l'emporte (Bedrock n'infère
 * alors rien de WP_ENV) et vaut `production` s'il n'est pas valide, comme dans WordPress ;
 * sinon WP_ENV s'il est valide ; sinon `production` (WP_ENV vide ou non standard : une
 * « preprod » tourne en production pour WordPress). Valides : production, staging,
 * development, local. C'est ce type qui décide si le mu-plugin contrôle l'empreinte, pas
 * l'alias de l'hôte. Fonction pure.
 *
 * @param array<string, string> $values sortie de transferHostEnvironmentValues()
 * @return ?string null si ni WP_ENVIRONMENT_TYPE ni WP_ENV n'existe (fichier absent, site
 *         non Bedrock), WP_HOME n'entrant pas en compte
 */
function transferEnvironmentType(array $values): ?string
{
    if (!isset($values['WP_ENVIRONMENT_TYPE']) && !isset($values['WP_ENV'])) {
        return null;
    }

    $types = ['production', 'staging', 'development', 'local'];

    if (($values['WP_ENVIRONMENT_TYPE'] ?? '') !== '') {
        return in_array($values['WP_ENVIRONMENT_TYPE'], $types, true) ? $values['WP_ENVIRONMENT_TYPE'] : 'production';
    }

    return in_array($values['WP_ENV'] ?? '', $types, true) ? $values['WP_ENV'] : 'production';
}

/**
 * Rôles de la base de l'hôte et état de la synchro adeliom-roles, lus en SQL.
 *
 * SQL et non `wp option get` : celui-ci charge WordPress, et --skip-plugins ne retient
 * pas les mu-plugins. Le mu-plugin adeliom-roles synchronise les rôles à son
 * chargement : une simple lecture appliquerait la synchro qu'on cherche à contrôler.
 * `wp config get` et `wp db query` ne chargent pas WordPress. HEX() pour recevoir la
 * valeur sérialisée intacte, sans l'échappement du client mysql.
 *
 * @return array{roles: array, state: array}
 */
function rolesCheckHostRoles(Host $env): array
{
    $prefix = transferWpLastLine(transferWpRun($env, sprintf(
        '%s config get table_prefix --skip-plugins --skip-themes 2>/dev/null || true',
        transferWpBin($env),
    )));

    if (preg_match('/^\w+$/', $prefix) !== 1) {
        throw new \RuntimeException('Préfixe des tables illisible (wp config get table_prefix).');
    }

    $values = [];

    foreach (transferDbRows($env, sprintf(
        "SELECT CONCAT('+dep|', option_name, '|', HEX(option_value)) FROM `%soptions` WHERE option_name IN ('adeliom_roles_state', '%suser_roles')",
        $prefix,
        $prefix,
    )) as $row) {
        if (count($row) === 2) {
            $value = @unserialize((string) hex2bin($row[1]), ['allowed_classes' => false]);
            $values[$row[0]] = is_array($value) ? $value : null;
        }
    }

    if (!isset($values[$prefix . 'user_roles'])) {
        throw new \RuntimeException("Option {$prefix}user_roles introuvable ou illisible.");
    }

    return [
        'roles' => $values[$prefix . 'user_roles'],
        'state' => $values['adeliom_roles_state'] ?? [],
    ];
}

/**
 * Écarts entre l'empreinte attendue et les rôles de l'hôte, avec la sémantique exacte
 * du moteur 2.x du mu-plugin (Fingerprint::snapshot() puis Fingerprint::diff()) : liste triée de
 * tous les rôles, et pour chaque rôle surveillé ses seules caps surveillées, une cap
 * absente valant null. Une cap ajoutée par un plugin et non surveillée n'est donc
 * jamais un écart.
 *
 * @return string[] une ligne lisible par écart
 */
function rolesCheckDiff(array $expected, array $roles): array
{
    $actualRoles = array_keys($roles);
    $expectedRoles = $expected['roles'];
    $allRoles = array_unique(array_merge($expectedRoles, $actualRoles));
    sort($allRoles);

    $show = static fn($value): string => $value === null ? 'absente' : ($value ? 'true' : 'false');
    $lines = [];

    foreach ($allRoles as $slug) {
        $inExpected = in_array($slug, $expectedRoles, true);

        if ($inExpected !== in_array($slug, $actualRoles, true)) {
            $lines[] = sprintf(
                'Rôle %s : %s',
                $slug,
                $inExpected ? 'attendu, absent sur l\'hôte' : 'absent de l\'audit, présent sur l\'hôte',
            );
        }
    }

    foreach ((array) ($expected['caps'] ?? []) as $slug => $caps) {
        $current = isset($roles[$slug]['capabilities']) && is_array($roles[$slug]['capabilities'])
            ? $roles[$slug]['capabilities']
            : [];

        foreach ((array) $caps as $cap => $value) {
            $actual = array_key_exists($cap, $current) ? (bool) $current[$cap] : null;

            if ($actual !== $value) {
                $lines[] = sprintf('Rôle %s, cap %s : attendu %s, hôte %s', $slug, $cap, $show($value), $show($actual));
            }
        }
    }

    return $lines;
}

desc('Compare les rôles de l\'hôte à l\'empreinte attendue par le mu-plugin adeliom-roles, avant sa première application. Branchée avant le déploiement de la production (type d\'environnement lu dans shared/.env comme le fait Bedrock, à défaut hôte protégé) : dep roles:check production');
task('roles:check', static function (): void {
    $file = rolesCheckLocalFile();

    if ($file === null) {
        rolesCheckWarnLegacy();

        return;
    }

    $env = currentHost();
    $label = $env->getAlias();

    // Le mu-plugin ne contrôle l'empreinte qu'en production, au sens de
    // wp_get_environment_type() : on lit donc le .env de l'hôte, et non son alias (une
    // « preprod » contient « prod », une production peut s'appeler « live »).
    try {
        $values = transferHostEnvironmentValues($env);
    } catch (\Throwable $e) {
        $values = [];
    }

    $type = transferEnvironmentType($values);

    if ($type !== null && $type !== 'production') {
        writeln("   « $label » est en environnement « $type » (shared/.env) : empreinte des rôles non contrôlée.", OutputInterface::VERBOSITY_VERBOSE);

        return;
    }

    // Valeur vide ou non standard (WP_ENV=preprod) : WordPress tourne en production,
    // comme le décident Bedrock (WP_ENV vide = production) puis wp_get_environment_type().
    if ($type === 'production') {
        $name = ($values['WP_ENVIRONMENT_TYPE'] ?? '') !== '' ? 'WP_ENVIRONMENT_TYPE' : 'WP_ENV';
        $value = $values[$name] ?? '';

        if ($value !== 'production') {
            info(sprintf(
                '   %s dans shared/.env de « %s » : valeur vide ou non standard, WordPress tourne en production. Empreinte contrôlée.',
                $value === '' ? "$name vide" : "$name « $value »",
                $label,
            ));
        }
    }

    if ($type === null) {
        // Repli : ni WP_ENVIRONMENT_TYPE ni WP_ENV (site non Bedrock, .env absent ou
        // illisible), on retombe sur les hôtes protégés.
        if (!transferIsProtected($env)) {
            writeln("   WP_ENV introuvable sur « $label », hôte non protégé : empreinte des rôles non contrôlée.", OutputInterface::VERBOSITY_VERBOSE);

            return;
        }

        info("   WP_ENV introuvable dans shared/.env de « $label » : hôte protégé, contrôlé si cet hôte est la production.");
    }

    // Une lecture en échec (hôte ou déclaration) n'interrompt rien : le mu-plugin refait
    // lui-même ce contrôle en production et met la synchro en attente en cas d'écart.
    try {
        $host = rolesCheckHostRoles($env);

        // Le mu-plugin ne contrôle l'empreinte qu'à sa première application.
        if (!empty($host['state']['applied_version'])) {
            info(sprintf(
                '   Rôles déjà synchronisés par adeliom-roles (version %s) : pas de contrôle d\'empreinte.',
                (string) $host['state']['applied_version'],
            ));

            return;
        }

        // Déclaration du commit HEAD (celui que build:check compare à la cible), et non
        // de la copie de travail. Hors dépôt git ou fichier non commité : copie de
        // travail, avec un avertissement.
        $committed = rolesCheckCommittedCopy($file);

        if ($committed === null) {
            warning("Déclaration adeliom-roles lue dans la copie de travail : $file n'est pas commitée (ou hors dépôt git), l'empreinte peut différer de celle déployée.");
        }

        try {
            $expected = rolesCheckExpected($committed ?? $file);
        } finally {
            if ($committed !== null) {
                @unlink($committed);
            }
        }
    } catch (\DomainException $e) {
        // Le mu-plugin refuse une déclaration invalide : rien ne sera appliqué, même sans écart.
        warning('Déclaration adeliom-roles/roles.php invalide : la synchro ne s\'appliquera pas. Corriger roles.php avant de déployer.');
        writeln('   ' . $e->getMessage());

        return;
    } catch (\Throwable $e) {
        warning("Rôles de « $label » non contrôlés : la lecture a échoué. Le déploiement continue.");
        writeln('   ' . $e->getMessage());

        return;
    }

    $diff = rolesCheckDiff($expected, $host['roles']);

    if ($diff === []) {
        info("   Rôles de « $label » conformes à l'empreinte de l'audit : la synchro adeliom-roles s'appliquera.");

        return;
    }

    warning("Les rôles de « $label » ont changé depuis l'audit : adeliom-roles ne s'appliquera pas et restera en attente.");

    foreach ($diff as $line) {
        writeln("   - $line");
    }

    writeln('   Refaire l\'audit et mettre à jour « expected » dans la déclaration, ou vérifier la production avant de déployer.');

    if (!input()->isInteractive()) {
        warning('Mode non interactif : déploiement poursuivi malgré l\'écart.');

        return;
    }

    // Défaut « non » : sans TTY et sans -n, Symfony retombe sur le défaut, et un
    // déploiement ne doit pas passer sur un écart sans décision. Voir CLAUDE.md.
    if (!askConfirmation('Continuer le déploiement ?', false)) {
        throw error("Déploiement interrompu : rôles de « $label » différents de l'empreinte de l'audit.");
    }
});

desc('Affiche l\'état de la synchro adeliom-roles sur l\'hôte (wp adeliom-roles status). Branchée sur la fin du déploiement : dep roles:status production');
task('roles:status', static function (): void {
    if (rolesCheckLocalFile() === null) {
        return;
    }

    $env = currentHost();
    $label = $env->getAlias();
    $file = (string) get('roles_check_file');

    // Jamais d'échec : le déploiement est publié, le statut n'est qu'informatif.
    try {
        // Présence du chargeur du mu-plugin (adeliom-roles.php, à côté du dossier
        // adeliom-roles/ de la déclaration) dans la release en ligne, et non
        // transferWpHasCommand() : `wp cli cmd-dump` tourne avant le chargement de
        // WordPress et ne voit donc jamais une commande déclarée par un mu-plugin. Un
        // chemin absolu est local, pas testable sur l'hôte : la commande est alors lancée
        // directement.
        $loader = rolesCheckLoaderPath($file);

        if ($file[0] !== '/' && !transferTest($env, '[ -f ' . escapeshellarg($loader) . ' ]')) {
            writeln("   Mu-plugin adeliom-roles absent de la release de « $label » : état non affiché.", OutputInterface::VERBOSITY_VERBOSE);

            return;
        }

        // Sans --skip-plugins : la commande est déclarée par le mu-plugin, qui doit se
        // charger. Le chargement applique la synchro si elle est due, comme le ferait la
        // première requête sur le site.
        $output = trim(transferWpRun($env, sprintf(
            '%s adeliom-roles status --no-color 2>&1 || echo "+dep-failed"',
            transferWpBin($env),
        )));
    } catch (\Throwable $e) {
        warning("État des rôles illisible sur « $label ».");
        writeln('   ' . $e->getMessage());

        return;
    }

    if (strpos($output, '+dep-failed') !== false) {
        warning("État des rôles illisible sur « $label » (wp adeliom-roles status).");
        $output = trim(str_replace('+dep-failed', '', $output));
    } else {
        info("Rôles adeliom-roles sur « $label » :");
    }

    foreach (preg_split('/\R/', $output) as $line) {
        if (trim($line) !== '') {
            writeln('   ' . $line);
        }
    }
});

/**
 * Bloc d'authentification HTTP du .htaccess, marqueurs compris, terminé par un saut de
 * ligne. Sont servis sans authentification : 127.0.0.1, ::1 et $ips (sans doublon, sur une
 * seule ligne `Require ip`), puis chaque préfixe d'URL de $exceptPaths (une ligne
 * `Require expr` par préfixe, échappé pour l'expression régulière). Fonction pure.
 *
 * Une valeur qui casserait la syntaxe du .htaccess est refusée avant toute écriture : Apache
 * répondrait par une erreur 500 sur tout le site. Chaque IP est contrôlée à part : une liste
 * séparée par des virgules, un nom d'hôte ou une chaîne vide donneraient un `Require ip`
 * invalide. Formes admises : IPv4, IPv6, adresse partielle d'Apache (`10.1`, `10.1.`), suivies
 * ou non d'un masque (`/24`, `/255.0.0.0`). Contrôle volontairement simple : chiffres
 * hexadécimaux, « : » et « . », au moins un chiffre décimal.
 *
 * Derrière un reverse proxy ($proxyIps non vide), Apache voit tous les visiteurs avec
 * l'adresse du proxy : une ligne `Require ip` qui la contiendrait ouvrirait le site à tout le
 * monde. Les IP de $ips n'y figurent donc plus. Chacune donne une ligne `Require expr` qui
 * exige une requête venue du proxy (`-R`) dont le dernier élément de X-Forwarded-For, celui
 * qu'ajoute le proxy, est cette IP : un X-Forwarded-For forgé par le client reste en tête de la
 * liste et ne passe pas. Seules des adresses complètes sont alors admises dans $ips (aucune
 * expression régulière ne couvre proprement un masque). 127.0.0.1 et ::1 restent en
 * `Require ip` : les requêtes du serveur web vers lui-même ne traversent pas le proxy.
 *
 * @param string   $htpasswdPath chemin absolu du .htpasswd tel que le serveur web le voit
 * @param string[] $ips
 * @param string[] $exceptPaths
 * @param string[] $proxyIps adresses ou réseaux du reverse proxy (REMOTE_ADDR vu par Apache)
 * @throws \InvalidArgumentException saut de ligne dans une valeur ; « " » dans le chemin ;
 *         « \ » dans $realm (les anciens analyseurs d'Apache ne comprennent que \" entre
 *         guillemets) ; « # » dans un préfixe (délimiteur de l'expression ap_expr, qu'on ne
 *         peut pas échapper de façon fiable, et absent de REQUEST_URI de toute façon) ;
 *         IP qui n'a pas la forme d'une adresse ou d'un réseau ; derrière un proxy, IP de
 *         $ips qui n'est pas une adresse complète
 */
function httpAuthBlock(string $htpasswdPath, string $realm, array $ips, array $exceptPaths, array $proxyIps = []): string
{
    $values = array_merge([$htpasswdPath, $realm], $ips, $exceptPaths, $proxyIps);

    foreach ($values as $value) {
        if (strpbrk((string) $value, "\r\n") !== false) {
            throw new \InvalidArgumentException('Saut de ligne dans une valeur du bloc .htaccess (http_auth_realm, http_auth_allow_ips, http_auth_except_paths ou chemin du .htpasswd) : ' . json_encode((string) $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
    }

    if (strpos($htpasswdPath, '"') !== false) {
        throw new \InvalidArgumentException("Guillemet dans le chemin du .htpasswd : $htpasswdPath");
    }

    if (strpos($realm, '\\') !== false) {
        throw new \InvalidArgumentException("Barre oblique inverse dans http_auth_realm : $realm");
    }

    foreach ($exceptPaths as $path) {
        if (strpos((string) $path, '#') !== false) {
            throw new \InvalidArgumentException("« # » dans un préfixe de http_auth_except_paths : $path");
        }
    }

    foreach (array_merge($ips, $proxyIps) as $ip) {
        $trimmed = trim((string) $ip);

        if (preg_match('#^[0-9A-Fa-f:.]+(/[0-9.]+)?$#', $trimmed) !== 1 || preg_match('/[0-9]/', $trimmed) !== 1) {
            throw new \InvalidArgumentException(sprintf(
                'IP invalide pour le bloc .htaccess (http_auth_allow_ips, http_auth_proxy_ips ou IP du serveur) : %s. Une seule adresse par élément de la liste : IPv4, IPv6 ou adresse partielle (10.1), avec un masque éventuel (/24).',
                json_encode((string) $ip, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            ));
        }
    }

    $proxies = [];

    foreach ($proxyIps as $proxy) {
        $proxy = trim((string) $proxy);

        // Apache refuse un masque nul dans `-R` (« parsing of subnet/netmask failed ») : 500.
        if (preg_match('#/0*$#', $proxy) === 1) {
            throw new \InvalidArgumentException("Masque nul refusé dans http_auth_proxy_ips (Apache le rejette) : $proxy");
        }

        if (!in_array($proxy, $proxies, true)) {
            $proxies[] = $proxy;
        }
    }

    if ($proxies !== []) {
        foreach ($ips as $ip) {
            $trimmed = trim((string) $ip);

            if (!in_array($trimmed, ['127.0.0.1', '::1'], true) && filter_var($trimmed, FILTER_VALIDATE_IP) === false) {
                throw new \InvalidArgumentException(sprintf(
                    'Derrière un reverse proxy (http_auth_proxy_ips), seule une adresse complète est admise parmi les IP autorisées (http_auth_allow_ips ou IP du serveur) : %s.',
                    json_encode((string) $ip, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                ));
            }
        }
    }

    $allowed = ['127.0.0.1', '::1'];

    foreach ($ips as $ip) {
        $ip = trim((string) $ip);

        if (!in_array($ip, $allowed, true)) {
            $allowed[] = $ip;
        }
    }

    $lines = [
        '# BEGIN Horizon HTTP auth',
        '# Géré par horizon-deployer-recipe (http-auth:setup). Ne pas modifier à la main.',
        'AuthType Basic',
        'AuthName "' . str_replace('"', '\\"', $realm) . '"',
        'AuthUserFile "' . $htpasswdPath . '"',
        '<RequireAny>',
        '    Require ip ' . implode(' ', $proxies === [] ? $allowed : ['127.0.0.1', '::1']),
    ];

    if ($proxies !== []) {
        $fromProxy = '(' . implode(' || ', array_map(static function (string $proxy): string {
            return "-R '$proxy'";
        }, $proxies)) . ')';

        foreach (array_slice($allowed, 2) as $ip) {
            $lines[] = '    Require expr "' . $fromProxy . ' && %{HTTP:X-Forwarded-For} =~ m#(^|,)[ ]*' . preg_quote($ip, '#') . '$#"';
        }
    }

    foreach ($exceptPaths as $path) {
        $lines[] = '    Require expr %{REQUEST_URI} =~ m#^' . preg_quote((string) $path, '#') . '#';
    }

    $lines[] = '    Require valid-user';
    $lines[] = '</RequireAny>';
    $lines[] = '# END Horizon HTTP auth';

    return implode("\n", $lines) . "\n";
}

/**
 * Découpe un .htaccess autour du bloc d'authentification HTTP. Les lignes gardent leur fin
 * (CRLF compris) et ne sont comparées aux marqueurs qu'après trim() : le reste du fichier est
 * rendu octet pour octet, et un marqueur indenté ou suivi d'espaces est reconnu. Fonction pure.
 *
 * @return ?array{0: string, 1: string, 2: string} texte avant le bloc, bloc, texte après ;
 *         null sans bloc
 * @throws \UnexpectedValueException bloc mal formé (marqueur seul, ordre inversé, deux blocs) :
 *         modifié à la main, il ne doit pas être réécrit à l'aveugle
 */
function httpAuthSplitBlock(string $htaccess): ?array
{
    $lines = preg_split('/(?<=\n)/', $htaccess, -1, PREG_SPLIT_NO_EMPTY);
    $begins = [];
    $ends = [];

    foreach ($lines as $i => $line) {
        if (trim($line) === '# BEGIN Horizon HTTP auth') {
            $begins[] = $i;
        } elseif (trim($line) === '# END Horizon HTTP auth') {
            $ends[] = $i;
        }
    }

    if ($begins === [] && $ends === []) {
        return null;
    }

    if (count($begins) !== 1 || count($ends) !== 1 || $ends[0] < $begins[0]) {
        throw new \UnexpectedValueException('Bloc « Horizon HTTP auth » mal formé dans le .htaccess (marqueur seul, ordre inversé ou bloc en double) : à corriger à la main.');
    }

    return [
        implode('', array_slice($lines, 0, $begins[0])),
        implode('', array_slice($lines, $begins[0], $ends[0] - $begins[0] + 1)),
        implode('', array_slice($lines, $ends[0] + 1)),
    ];
}

/**
 * .htaccess sans le bloc d'authentification HTTP ni la ligne vide qui le suit. Sans bloc,
 * le texte est rendu tel quel. Fonction pure.
 *
 * @throws \UnexpectedValueException bloc mal formé
 */
function httpAuthRemoveBlock(string $htaccess): string
{
    $parts = httpAuthSplitBlock($htaccess);

    if ($parts === null) {
        return $htaccess;
    }

    [$before, , $after] = $parts;

    // Ligne vide qui sépare le bloc du reste du fichier, quelle que soit sa fin de ligne.
    return $before . preg_replace('/\A[ \t]*\r?\n/', '', $after);
}

/**
 * .htaccess avec $block en tête, à la place de l'éventuel bloc existant, séparé du reste
 * par une ligne vide. Fichier vide (ou ne contenant que le bloc) : $block seul. Fonction pure.
 *
 * @throws \UnexpectedValueException bloc mal formé
 */
function httpAuthInsertBlock(string $htaccess, string $block): string
{
    $rest = httpAuthRemoveBlock($htaccess);

    return $rest === '' ? $block : $block . "\n" . $rest;
}

/**
 * IP autorisées du bloc d'authentification HTTP, hors 127.0.0.1 et ::1, que httpAuthBlock()
 * ajoute d'office : celles de la ligne `Require ip`, puis, derrière un proxy, celles des lignes
 * `Require expr` sur X-Forwarded-For (dans l'ordre du bloc). Sans bloc : []. Fonction pure.
 *
 * @return string[]
 * @throws \UnexpectedValueException bloc mal formé
 */
function httpAuthBlockIps(string $htaccess): array
{
    $parts = httpAuthSplitBlock($htaccess);

    if ($parts === null) {
        return [];
    }

    $ips = [];

    if (preg_match('/^[ \t]*Require[ \t]+ip[ \t]+(.+)$/m', $parts[1], $m) === 1) {
        $ips = preg_split('/\s+/', trim($m[1]), -1, PREG_SPLIT_NO_EMPTY);
    }

    if (preg_match_all('/^[ \t]*Require[ \t]+expr[ \t]+"\([^"]*\) && %\{HTTP:X-Forwarded-For\} =~ m#\(\^\|,\)\[ \]\*([0-9A-Fa-f:.\\\\]+)\$#"[ \t]*$/m', $parts[1], $all) > 0) {
        foreach ($all[1] as $escaped) {
            $ips[] = str_replace('\\', '', $escaped);
        }
    }

    return array_values(array_unique(array_diff($ips, ['127.0.0.1', '::1'])));
}

/**
 * Mot de passe de 24 caractères, sans caractères ambigus (i, l, o, I, O, 0, 1) ni
 * caractères spéciaux, pour une saisie facile sur mobile. random_int() puise dans le
 * générateur cryptographique du système.
 */
function httpAuthGeneratePassword(): string
{
    $alphabet = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $password = '';

    for ($i = 0; $i < 24; $i++) {
        $password .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    }

    return $password;
}

/**
 * Mot de passe saisi deux fois, en saisie masquée, ou généré si la première saisie est vide.
 * Trois essais : une confirmation différente ou un saut de ligne (refusé plus loin par
 * httpAuthHttpStatus()) compte pour un écart. $askHidden remplace askHiddenResponse() dans
 * les tests, celle-ci refusant un flux sans TTY.
 * Symfony supprime les espaces en début et en fin de saisie masquée : ils ne font pas
 * partie du mot de passe.
 *
 * @return array{password: string, generated: bool}
 * @throws \RuntimeException trois écarts de suite
 */
function httpAuthAskPassword(?callable $askHidden = null): array
{
    $askHidden = $askHidden ?? 'Deployer\askHiddenResponse';

    for ($attempt = 0; $attempt < 3; $attempt++) {
        $password = (string) $askHidden('Mot de passe HTTP (laisser vide pour en générer un) :');

        if ($password === '') {
            return ['password' => httpAuthGeneratePassword(), 'generated' => true];
        }

        if (strpbrk($password, "\r\n") !== false) {
            warning('Le mot de passe ne peut contenir de saut de ligne, recommencez.');
            continue;
        }

        if ((string) $askHidden('Confirmez le mot de passe :') === $password) {
            return ['password' => $password, 'generated' => false];
        }

        warning('Les deux saisies diffèrent, recommencez.');
    }

    throw new \RuntimeException('Les mots de passe saisis diffèrent.');
}

/**
 * Contrôle d'un identifiant du .htpasswd, sans calcul de hash. Fonction pure.
 *
 * @throws \InvalidArgumentException identifiant vide ou contenant « : » ou un saut de ligne
 */
function httpAuthValidUser(string $user): void
{
    if ($user === '' || strpbrk($user, ":\r\n") !== false) {
        throw new \InvalidArgumentException('Identifiant invalide : il ne peut être vide ni contenir « : » ou un saut de ligne.');
    }
}

/**
 * Ligne du .htpasswd, hash bcrypt calculé en local : seul le hash part vers le serveur, le
 * mot de passe en clair n'apparaît dans aucune commande. Le coût est volontairement bas
 * (voir http_auth_bcrypt_cost) : Apache le paie à chaque requête protégée.
 *
 * @throws \InvalidArgumentException identifiant vide ou contenant « : » ou un saut de ligne,
 *                                   coût hors de 4 à 31
 */
function httpAuthHtpasswdLine(string $user, string $password, int $cost = 5): string
{
    httpAuthValidUser($user);

    if ($cost < 4 || $cost > 31) {
        throw new \InvalidArgumentException("Coût bcrypt invalide : $cost (http_auth_bcrypt_cost doit être compris entre 4 et 31).");
    }

    return $user . ':' . password_hash($password, PASSWORD_BCRYPT, ['cost' => $cost]) . "\n";
}

/**
 * Identifiant de la première ligne non vide d'un .htpasswd, null s'il n'en a aucune.
 * Fonction pure.
 */
function httpAuthHtpasswdUser(string $content): ?string
{
    foreach (preg_split('/\R/', $content) as $line) {
        if (trim($line) !== '') {
            return explode(':', trim($line), 2)[0];
        }
    }

    return null;
}

/**
 * Garde-fou production des tâches http-auth : message de refus, ou null pour continuer.
 * Refus si WordPress considère l'hôte en production (type lu comme pour roles:check), ou
 * si le type est introuvable sur un hôte protégé. Fonction pure.
 *
 * @param array<string, string> $values sortie de transferHostEnvironmentValues()
 * @param bool                  $protected transferIsProtected() de l'hôte
 */
function httpAuthProductionRefusal(array $values, bool $protected): ?string
{
    $type = transferEnvironmentType($values);

    if ($type === null) {
        return $protected
            ? 'Type d\'environnement introuvable dans shared/.env (ni WP_ENVIRONMENT_TYPE ni WP_ENV) sur un hôte protégé : authentification HTTP refusée par précaution.'
            : null;
    }

    if ($type !== 'production') {
        return null;
    }

    // Variable qui a décidé du type, comme dans transferEnvironmentType().
    $name = ($values['WP_ENVIRONMENT_TYPE'] ?? '') !== '' || !isset($values['WP_ENV']) ? 'WP_ENVIRONMENT_TYPE' : 'WP_ENV';
    $value = $values[$name];
    $message = "WordPress considère cet hôte comme une production ($name=$value dans shared/.env) : authentification HTTP refusée.";

    if ($value !== 'production') {
        $message .= " Pour une préproduction, déclarer $name=staging dans shared/.env.";
    }

    return $message;
}

/**
 * Chemin réel du .htaccess de l'authentification HTTP sur l'hôte. $root vaut
 * '{{current_path}}' ou '{{release_path}}', résolu dans le contexte de l'hôte (« ~/ »
 * compris). `readlink -f` suit les liens : un .htaccess partagé désigne le fichier de
 * shared/, celui qu'il faut réécrire. Fichier absent (`readlink -f` de BSD ne rend alors
 * rien, contrairement à celui de GNU) ou readlink manquant : dossier résolu par
 * `cd && pwd -P`. Dossier manquant : chemin non résolu.
 */
function httpAuthHtaccessPath(Host $env, string $root): string
{
    $path = transferResolvePath($env, $root . '/{{http_auth_htaccess}}');
    $real = trim(transferRun($env, sprintf(
        'readlink -f %s 2>/dev/null || (cd %s 2>/dev/null && printf "%%s/%%s\n" "$(pwd -P)" %s) || true',
        escapeshellarg($path),
        escapeshellarg(dirname($path)),
        escapeshellarg(basename($path))
    )));

    return $real !== '' ? $real : $path;
}

/**
 * Contenu d'un fichier de l'hôte, null s'il n'existe pas. Transmis en base64 : la sortie
 * des commandes perd ses blancs de fin, ce qui altérerait un fichier sans saut de ligne
 * final ou en CRLF.
 *
 * @throws \RuntimeException sortie illisible
 */
function httpAuthReadFile(Host $env, string $path): ?string
{
    $quoted = escapeshellarg($path);
    $output = transferRun($env, "if [ -f $quoted ]; then echo +dep; base64 < $quoted; fi");

    if (strpos(ltrim($output), '+dep') !== 0) {
        return null;
    }

    $content = base64_decode((string) preg_replace('/\s+/', '', substr(ltrim($output), 4)), true);

    if ($content === false) {
        throw new \RuntimeException("Lecture de $path impossible : contenu base64 invalide.");
    }

    return $content;
}

/**
 * Écrit un fichier de l'hôte d'un seul coup : contenu passé en base64 (aucun échappement
 * à craindre), écrit dans `<cible>.horizon-tmp` à côté de la cible, droits posés, puis
 * `mv` sur la cible. Le temporaire est supprimé si une étape échoue.
 *
 * @param string $mode droits en octal, « 644 » par exemple
 * @throws \InvalidArgumentException droits qui ne sont pas un nombre octal
 */
function httpAuthWriteFile(Host $env, string $path, string $content, string $mode): void
{
    if (preg_match('/^[0-7]{3,4}$/', $mode) !== 1) {
        throw new \InvalidArgumentException("Droits invalides : $mode");
    }

    $target = escapeshellarg($path);
    $tmp = escapeshellarg($path . '.horizon-tmp');

    transferRun($env, sprintf(
        '{ set -o pipefail; printf %%s %s | base64 -d > %s && chmod %s %s && mv -f %s %s; } || { rm -f %s; exit 1; }',
        escapeshellarg(base64_encode($content)),
        $tmp,
        $mode,
        $tmp,
        $tmp,
        $target,
        $tmp
    ));
}

/**
 * Code HTTP de $url, interrogée par curl depuis l'hôte (en local si $env vaut null) ;
 * null si curl échoue ou n'obtient aucune réponse. Les redirections ne sont pas suivies.
 * `-q`, premier argument, écarte le ~/.curlrc de l'utilisateur·rice : un `-L` ou un `--fail`
 * qui s'y trouverait fausserait les codes.
 *
 * Les identifiants passent par un fichier de configuration curl temporaire, en droits 600
 * et supprimé après l'appel, jamais par la commande (affichée en -vvv). Ils ne sont admis
 * qu'en local : le mot de passe en clair ne doit pas aller sur le serveur.
 *
 * @throws \LogicException identifiants demandés pour un hôte distant
 * @throws \InvalidArgumentException saut de ligne dans l'identifiant ou le mot de passe (il
 *         casserait le fichier de configuration curl)
 */
function httpAuthHttpStatus(?Host $env, string $url, ?string $user = null, ?string $password = null): ?int
{
    $withCredentials = $user !== null || $password !== null;

    if ($withCredentials && $env !== null) {
        throw new \LogicException('Les identifiants de l\'authentification HTTP ne quittent pas le poste local : curl doit être lancé en local.');
    }

    if ($withCredentials && strpbrk((string) $user . (string) $password, "\r\n") !== false) {
        throw new \InvalidArgumentException('Saut de ligne dans l\'identifiant ou le mot de passe de l\'authentification HTTP.');
    }

    $config = null;
    $command = "curl -q -sS -o /dev/null -w '%{http_code}' --max-time 20";

    try {
        if ($withCredentials) {
            $config = tempnam(sys_get_temp_dir(), 'horizon-curl-');

            if ($config === false) {
                throw new \RuntimeException('Fichier de configuration curl impossible à créer.');
            }

            // Droits restreints avant d'y écrire le mot de passe.
            chmod($config, 0600);
            file_put_contents($config, 'user = "' . addcslashes((string) $user . ':' . (string) $password, '"\\') . "\"\n");
            $command .= ' -K ' . escapeshellarg($config);
        }

        try {
            $output = trim(transferRun($env, $command . ' ' . escapeshellarg($url)));
        } catch (\Throwable $e) {
            return null;
        }
    } finally {
        if (is_string($config) && is_file($config)) {
            unlink($config);
        }
    }

    return preg_match('/^[1-5][0-9]{2}$/', $output) === 1 ? (int) $output : null;
}

/**
 * Sonde Apache : le serveur applique-t-il un .htaccess d'authentification ? Un dossier
 * `horizon-http-auth-<aléa>` est créé sous $webRoot (chemin résolu de la racine publique),
 * avec un .htaccess qui exige une authentification, un .htpasswd vide et un index.php qui
 * affiche l'adresse du client. Il est interrogé depuis le poste local :
 *
 *  - 401 : `ok`. Le .htaccess passe alors à `Require all granted` (une authentification
 *    héritée d'un .htaccess parent, site déjà protégé, ne doit pas répondre 401 à la place
 *    de l'index.php), qui est interrogé depuis le serveur, une fois en IPv4 (`curl -4`) et
 *    une fois en IPv6 (`curl -6`) : un serveur doté des deux familles s'adresse à lui-même
 *    par l'une ou l'autre selon le programme (curl préfère IPv6, WP-Cron peut passer par
 *    IPv4). Les adresses affichées sont celles qu'Apache voit pour ces requêtes (`ips`,
 *    sans doublon ; une famille absente, une sortie qui n'est pas une IP ou un curl en
 *    échec n'y ajoutent rien) ;
 *  - 200 : `ignored` (Nginx, ou AllowOverride sans AuthConfig) ;
 *  - 500 : `error` (directives refusées : Apache 2.2, module manquant) ;
 *  - aucune réponse ou autre code : `unreachable`.
 *
 * L'index.php affiche REMOTE_ADDR, puis, sur une seconde ligne, le dernier élément de
 * X-Forwarded-For (celui qu'ajoute un reverse proxy). Sans proxy déclaré ($proxyIps vide), les
 * IP du serveur sont les REMOTE_ADDR ; derrière un proxy, ce sont les X-Forwarded-For, seuls à
 * distinguer le serveur des visiteurs. `remote` garde les REMOTE_ADDR vus pour le serveur, et
 * `local` ce que le serveur voit du poste local (index.php interrogé depuis ce poste, null si
 * illisible) : httpAuthProxyRefusal() s'en sert pour détecter un proxy non déclaré.
 *
 * Le .htaccess de la sonde est un vrai bloc (httpAuthBlock()), avec RequireAny et une
 * exception en `Require expr` : une directive non prise en charge y produit le même 500 que
 * sur le site. Le dossier est supprimé dans tous les cas ; si la suppression échoue, un
 * avertissement le signale, sans masquer le résultat ni l'exception d'origine.
 *
 * @param string[] $proxyIps adresses du reverse proxy (http_auth_proxy_ips)
 * @return array{status: string, code: ?int, ips: list<string>, remote: list<string>, local: ?array{remote: ?string, forwarded: ?string}}
 * @throws \InvalidArgumentException $webRoot qui n'est pas un chemin absolu résolu
 */
function httpAuthProbe(Host $env, string $webRoot, string $url, array $proxyIps = []): array
{
    if (strpos($webRoot, '/') !== 0 || strpos($webRoot, '{{') !== false) {
        throw new \InvalidArgumentException("Racine publique de la sonde invalide (chemin absolu résolu attendu) : $webRoot");
    }

    $name = 'horizon-http-auth-' . bin2hex(random_bytes(6));
    $dir = rtrim($webRoot, '/') . '/' . $name;

    // Garde-fou du rm -rf final : jamais d'autre chemin que le dossier de la sonde.
    if (preg_match('/^horizon-http-auth-[0-9a-f]{12}$/', basename($dir)) !== 1) {
        throw new \InvalidArgumentException("Dossier de sonde invalide : $dir");
    }

    $probeUrl = rtrim($url, '/') . '/' . $name . '/';
    $htaccess = httpAuthBlock($dir . '/.htpasswd', 'Horizon', [], ['/.well-known/acme-challenge/']);
    $result = ['status' => 'unreachable', 'code' => null, 'ips' => [], 'remote' => [], 'local' => null];

    try {
        transferRun($env, 'mkdir ' . escapeshellarg($dir));
        httpAuthWriteFile($env, "$dir/.htpasswd", '', '644');
        httpAuthWriteFile($env, "$dir/index.php", httpAuthProbeIndex(), '644');
        httpAuthWriteFile($env, "$dir/.htaccess", $htaccess, '644');

        $code = httpAuthHttpStatus(null, $probeUrl);
        $statuses = [401 => 'ok', 200 => 'ignored', 500 => 'error'];
        $result['code'] = $code;
        $result['status'] = $code !== null && isset($statuses[$code]) ? $statuses[$code] : 'unreachable';

        if ($result['status'] === 'ok') {
            httpAuthWriteFile($env, "$dir/.htaccess", "Require all granted\n", '644');

            foreach (['-4', '-6'] as $family) {
                try {
                    $seen = httpAuthProbeSeen(transferRun($env, "curl -fsS $family --max-time 20 " . escapeshellarg($probeUrl)));
                } catch (\Throwable $e) {
                    // Famille absente ou IP inconnue : le bloc s'en passe, http_auth_allow_ips
                    // permet de la fournir.
                    continue;
                }

                if ($seen['remote'] !== null && !in_array($seen['remote'], $result['remote'], true)) {
                    $result['remote'][] = $seen['remote'];
                }

                $ip = $proxyIps === [] ? $seen['remote'] : $seen['forwarded'];

                if ($ip !== null && !in_array($ip, $result['ips'], true)) {
                    $result['ips'][] = $ip;
                }
            }

            // Ce que le serveur voit du poste local : un proxy non déclaré se trahit par le même
            // REMOTE_ADDR pour ce poste et pour le serveur (httpAuthProxyRefusal()).
            try {
                $result['local'] = httpAuthProbeSeen(transferRun(null, 'curl -q -fsS --max-time 20 ' . escapeshellarg($probeUrl)));
            } catch (\Throwable $e) {
                $result['local'] = null;
            }
        }
    } finally {
        // Un échec ici ne doit masquer ni le résultat ni l'exception en cours.
        try {
            transferRun($env, 'rm -rf ' . escapeshellarg($dir));
        } catch (\Throwable $e) {
            warning("Dossier de la sonde laissé en place, à supprimer à la main : $dir");
        }
    }

    return $result;
}

/** index.php de la sonde : REMOTE_ADDR, puis le dernier élément de X-Forwarded-For. */
function httpAuthProbeIndex(): string
{
    return "<?php\n"
        . "\$forwarded = array_map('trim', explode(',', (string) (\$_SERVER['HTTP_X_FORWARDED_FOR'] ?? '')));\n"
        . "echo \$_SERVER['REMOTE_ADDR'], \"\\n\", end(\$forwarded);\n";
}

/**
 * Réponse de l'index.php de la sonde : REMOTE_ADDR (1re ligne) et dernier élément de
 * X-Forwarded-For (2e ligne). Une valeur absente ou qui n'est pas une IP vaut null. Fonction pure.
 *
 * @return array{remote: ?string, forwarded: ?string}
 */
function httpAuthProbeSeen(string $output): array
{
    $lines = array_map('trim', explode("\n", str_replace("\r", '', trim($output, "\r\n")) . "\n"));
    $valid = static function (string $value): ?string {
        return filter_var($value, FILTER_VALIDATE_IP) !== false ? $value : null;
    };

    return ['remote' => $valid($lines[0] ?? ''), 'forwarded' => $valid($lines[1] ?? '')];
}

/**
 * Refus d'installer le bloc quand un reverse proxy masquerait les vraies adresses. Le bloc
 * autorise sans identifiants les IP vues pour le serveur : si le serveur voit le poste local
 * avec la même adresse que ses propres requêtes, ces IP sont celles d'un proxy, et le bloc
 * ouvrirait le site à tout le monde. Avec un proxy déclaré, le poste local doit arriver par
 * lui, avec un X-Forwarded-For distinct de celui du serveur. Sans vue du poste local
 * ($probe['local'] null), pas de refus : la vérification finale reste le dernier rempart.
 * Rend le message de refus, ou null. Fonction pure.
 *
 * @param array{ips: list<string>, remote: list<string>, local: ?array{remote: ?string, forwarded: ?string}} $probe
 * @param string[] $proxyIps
 */
function httpAuthProxyRefusal(array $probe, array $proxyIps): ?string
{
    $local = $probe['local'] ?? null;

    if (!is_array($local) || ($local['remote'] ?? null) === null) {
        return null;
    }

    if ($proxyIps === []) {
        if (in_array($local['remote'], $probe['remote'] ?? [], true)) {
            return sprintf(
                'Le serveur voit ce poste et ses propres requêtes avec la même adresse (%s) : un reverse proxy (Traefik, Nginx…) masque les vraies IP, et le bloc ouvrirait le site à tout le monde. Déclarer cette adresse dans http_auth_proxy_ips, puis relancer la tâche. Rien n\'a été écrit.',
                $local['remote']
            );
        }

        return null;
    }

    $fromProxy = false;

    foreach ($proxyIps as $proxy) {
        if (httpAuthIpMatches($local['remote'], trim((string) $proxy))) {
            $fromProxy = true;
        }
    }

    if (!$fromProxy) {
        return sprintf(
            'http_auth_proxy_ips (%s) ne correspond pas à l\'adresse que le serveur voit pour ce poste (%s) : les IP autorisées ne seraient jamais reconnues. Corriger http_auth_proxy_ips, puis relancer la tâche. Rien n\'a été écrit.',
            implode(', ', array_map('strval', $proxyIps)),
            $local['remote']
        );
    }

    if (($local['forwarded'] ?? null) === null) {
        return 'Le reverse proxy ne transmet pas X-Forwarded-For : les IP du serveur ne peuvent pas être distinguées de celles des visiteurs. Rien n\'a été écrit.';
    }

    if (in_array($local['forwarded'], $probe['ips'] ?? [], true)) {
        return sprintf(
            'Le serveur voit ce poste et ses propres requêtes avec le même X-Forwarded-For (%s) : le bloc ouvrirait le site à ce réseau. Lancer la tâche depuis un autre réseau. Rien n\'a été écrit.',
            $local['forwarded']
        );
    }

    return null;
}

/**
 * $ip appartient-elle à $spec (adresse exacte, ou réseau « adresse/longueur ») ? IPv4 et IPv6.
 * Une forme non reconnue (adresse partielle d'Apache, masque pointé) ne correspond pas.
 * Fonction pure.
 */
function httpAuthIpMatches(string $ip, string $spec): bool
{
    if (strpos($spec, '/') === false) {
        $ipBin = @inet_pton($ip);

        return $ipBin !== false && $ipBin === @inet_pton($spec);
    }

    [$network, $length] = explode('/', $spec, 2);
    $ipBin = @inet_pton($ip);
    $netBin = @inet_pton($network);

    if ($ipBin === false || $netBin === false || strlen($ipBin) !== strlen($netBin) || preg_match('/^[0-9]+$/', $length) !== 1) {
        return false;
    }

    $bits = (int) $length;

    if ($bits > strlen($ipBin) * 8) {
        return false;
    }

    $bytes = intdiv($bits, 8);
    $rest = $bits % 8;

    if (substr($ipBin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
        return false;
    }

    if ($rest === 0) {
        return true;
    }

    $mask = (0xFF << (8 - $rest)) & 0xFF;

    return (ord($ipBin[$bytes]) & $mask) === (ord($netBin[$bytes]) & $mask);
}

/**
 * Garde-fou production des tâches http-auth, appliqué à l'hôte : lit shared/.env, lève
 * error() avec le message de httpAuthProductionRefusal() en cas de refus, et signale par une
 * ligne d'information un type introuvable sur un hôte non protégé.
 *
 * @return array<string, string> valeurs de transferHostEnvironmentValues() (WP_HOME compris)
 */
function httpAuthGuard(Host $env): array
{
    $values = transferHostEnvironmentValues($env);
    $refusal = httpAuthProductionRefusal($values, transferIsProtected($env));

    if ($refusal !== null) {
        throw error($refusal);
    }

    if (transferEnvironmentType($values) === null) {
        info(sprintf('Type d\'environnement introuvable dans shared/.env de « %s » (ni WP_ENVIRONMENT_TYPE ni WP_ENV), hôte non protégé : authentification HTTP autorisée.', $env->getAlias()));
    }

    return $values;
}

/**
 * Définition de ENABLED_HTTP_LOGIN dans les lignes d'un fichier de configuration Bedrock
 * (sortie de grep, jamais exécutée). Formes reconnues, en début de ligne :
 * `Config::define('ENABLED_HTTP_LOGIN', <valeur>);` (classe éventuellement qualifiée) et
 * `define('ENABLED_HTTP_LOGIN', <valeur>);`, guillemets simples ou doubles, espaces libres,
 * commentaire de fin permis. Valeurs : `true`, `false` (casse libre), `env('NOM')` suivi
 * ou non de `?? …` (`coalesce`, rendu brut). Un second argument de env() est accepté et
 * ignoré : Env\env() de Bedrock n'en prend qu'un, PHP écarte le surplus. Une autre valeur
 * vaut `unknown`, comme toute ligne qui cite la constante entre guillemets sans être une
 * définition complète (dans un `if`, sur plusieurs lignes). Les lignes de commentaire
 * sont ignorées. Plusieurs définitions : la dernière l'emporte, comme Config::define().
 * Fonction pure.
 *
 * @return ?array{form: string, name: ?string, coalesce: ?string} form : 'true', 'false',
 *         'env' (name : la variable) ou 'unknown' ; null sans définition
 */
function httpAuthLegacyDefinition(string $lines): ?array
{
    $found = null;
    $none = ['name' => null, 'coalesce' => null];

    foreach (preg_split('/\R/', $lines) as $line) {
        $line = trim($line);

        if ($line === '' || preg_match('~^(//|#|/\*|\*)~', $line) === 1) {
            continue;
        }

        if (preg_match('/^(?:\\\\?(?:Roots\\\\WPConfig\\\\)?Config::)?define\s*\(\s*([\'"])ENABLED_HTTP_LOGIN\1\s*,\s*(.*?)\s*\)\s*;\s*(?:(?:\/\/|#).*)?$/i', $line, $m) === 1) {
            $value = $m[2];

            if (preg_match('/^(true|false)$/i', $value, $bool) === 1) {
                $found = ['form' => strtolower($bool[1])] + $none;
            } elseif (preg_match('/^env\s*\(\s*([\'"])([A-Za-z_][A-Za-z0-9_]*)\1\s*(?:,[^()]*)?\)(?:\s*\?\?\s*(.+))?$/i', $value, $variable) === 1) {
                $found = [
                    'form' => 'env',
                    'name' => $variable[2],
                    'coalesce' => ($variable[3] ?? '') !== '' ? trim($variable[3]) : null,
                ];
            } else {
                $found = ['form' => 'unknown'] + $none;
            }
        } elseif (preg_match('/([\'"])ENABLED_HTTP_LOGIN\1/', $line) === 1) {
            $found = ['form' => 'unknown'] + $none;
        }
    }

    return $found;
}

/**
 * État du provider HttpLogin pour `env('NOM') ?? $coalesce`, $value étant la valeur brute
 * de NOM dans shared/.env (null : variable absente). Le provider teste la constante en
 * booléen PHP. Env\env() de Bedrock (oscarotero/env 2.1) ne convertit que true, false et
 * null (casse libre) et les chaînes de chiffres, en entier. `(false)`, `empty`, `no` ou
 * `off` restent des chaînes non vides, donc vraies. Inactif : false, null, '' et un entier
 * nul. Valeur null (variable absente ou « null ») : celle de `??`, si elle est littérale
 * (true, false, null, entier, chaîne entre guillemets). Sinon, variable absente : `unknown`,
 * une variable d'environnement du serveur pouvant aussi la fournir. Fonction pure.
 *
 * @return string `active`, `inactive` ou `unknown`
 */
function httpAuthLegacyEnvState(?string $value, ?string $coalesce = null): string
{
    if ($value !== null) {
        $converted = ['true' => true, 'false' => false, 'null' => null];
        $lower = strtolower($value);

        if (array_key_exists($lower, $converted)) {
            $result = $converted[$lower];
        } elseif (ctype_digit($value)) {
            $result = (int) $value;
        } else {
            $result = $value;
        }
    } else {
        $result = null;
    }

    if ($result === null) {
        if ($coalesce === null) {
            return $value === null ? 'unknown' : 'inactive';
        }

        if (preg_match('/^(true|false|null)$/i', $coalesce, $m) === 1) {
            $result = ['true' => true, 'false' => false, 'null' => null][strtolower($m[1])];
        } elseif (preg_match('/^-?[0-9]+$/', $coalesce) === 1) {
            $result = (int) $coalesce;
        } elseif (preg_match('/^(?:\'([^\'\\\\]*)\'|"([^"\\\\$]*)")$/', $coalesce, $m) === 1) {
            $result = ($m[1] ?? '') . ($m[2] ?? '');
        } else {
            return 'unknown';
        }
    }

    return $result ? 'active' : 'inactive';
}

/**
 * Ancienne protection PHP d'une release : le provider Acorn
 * `Adeliom\HorizonTools\Providers\HttpLoginServiceProvider` (paquet
 * agence-adeliom/horizon-tools) répond 401 si la constante ENABLED_HTTP_LOGIN est vraie.
 * $root vaut '{{current_path}}' (setup : release en ligne) ou '{{release_path}}'
 * (deploy:http-auth : code en cours de déploiement). Lecture seule par une seule commande,
 * rien n'est exécuté par PHP : présence du provider dans <release>/vendor, puis lignes
 * ENABLED_HTTP_LOGIN de config/environments/<WP_ENV>.php et de config/application.php
 * (httpAuthLegacyDefinition()). Le fichier d'environnement l'emporte, comme dans Bedrock
 * qui le charge en second. WP_ENV absent ou vide vaut `production`, comme dans Bedrock.
 * Un WP_ENV qui n'est pas un simple nom (« / », par exemple) : application.php seul.
 * `env('NOM')` est résolu dans shared/.env (httpAuthLegacyEnvState()).
 *
 * Toute erreur de lecture rend null : la détection ne fait qu'enrichir un message, elle ne
 * doit jamais faire échouer setup ni un déploiement, et un « unknown » sans fichier lu
 * n'apprendrait rien de plus que l'avertissement générique.
 *
 * @param array<string, string> $envValues sortie de transferHostEnvironmentValues() (WP_ENV brut)
 * @return ?array{state: string, file: string} null si le provider est absent, inactif ou
 *         sans définition ; sinon state `active` ou `unknown` et le chemin, relatif à la
 *         release, du fichier qui décide
 */
function httpAuthLegacyProvider(Host $env, array $envValues, string $root = '{{current_path}}'): ?array
{
    try {
        $release = transferResolvePath($env, $root);
        $files = [];
        $wpEnv = ($envValues['WP_ENV'] ?? '') !== '' ? $envValues['WP_ENV'] : 'production';

        if (preg_match('/^[A-Za-z0-9_-]+$/', $wpEnv) === 1) {
            $files['env'] = "config/environments/$wpEnv.php";
        }

        $files['app'] = 'config/application.php';
        $reads = '';

        foreach ($files as $key => $file) {
            $reads .= sprintf(
                ' grep -F ENABLED_HTTP_LOGIN %s 2>/dev/null | sed %s;',
                escapeshellarg("$release/$file"),
                escapeshellarg("s/^/+dep-login-$key:/")
            );
        }

        $output = transferRun($env, sprintf(
            'if [ -f %s ]; then echo +dep-login;%s fi',
            escapeshellarg("$release/vendor/agence-adeliom/horizon-tools/src/Providers/HttpLoginServiceProvider.php"),
            $reads
        ));

        $lines = preg_split('/\R/', $output);

        if (!in_array('+dep-login', array_map('trim', $lines), true)) {
            return null;
        }

        foreach ($files as $key => $file) {
            $prefix = "+dep-login-$key:";
            $own = '';

            foreach ($lines as $line) {
                if (strpos($line, $prefix) === 0) {
                    $own .= substr($line, strlen($prefix)) . "\n";
                }
            }

            $definition = httpAuthLegacyDefinition($own);

            if ($definition === null) {
                continue;
            }

            if ($definition['form'] === 'env') {
                $values = transferHostEnvValues($env, [(string) $definition['name']]);
                $state = httpAuthLegacyEnvState($values[$definition['name']] ?? null, $definition['coalesce']);
            } else {
                $state = ['true' => 'active', 'false' => 'inactive'][$definition['form']] ?? 'unknown';
            }

            return $state === 'inactive' ? null : ['state' => $state, 'file' => $file];
        }
    } catch (\Throwable $e) {
        // Détection indicative : jamais d'échec pour elle.
    }

    return null;
}

/**
 * Droits du fichier existant $path sur l'hôte, en octal ; $default s'ils sont illisibles.
 * `stat -c` (GNU) puis `stat -f` (BSD, macOS).
 */
function httpAuthFileMode(Host $env, string $path, string $default): string
{
    $quoted = escapeshellarg($path);
    $mode = trim(transferRun($env, "stat -c %a $quoted 2>/dev/null || stat -f %Lp $quoted 2>/dev/null || true"));

    return preg_match('/^[0-7]{3,4}$/', $mode) === 1 ? $mode : $default;
}

/**
 * Fonction de saisie masquée des tâches http-auth : null en usage normal (askHiddenResponse()).
 * http_auth_password_asker, réservé aux tests et absent par défaut, est une closure qui rend
 * la fonction de saisie passée à httpAuthAskPassword() (Deployer évalue une closure stockée
 * en configuration), askHiddenResponse() refusant une entrée sans TTY. Closure exigée : une
 * chaîne de l'inventaire (« system ») ne doit jamais être appelée.
 */
function httpAuthPasswordAsker(): ?\Closure
{
    $asker = has('http_auth_password_asker') ? get('http_auth_password_asker') : null;

    return $asker instanceof \Closure ? $asker : null;
}

desc('Installe l\'authentification HTTP (bloc .htaccess + .htpasswd) sur une préproduction dont l\'inventaire porte http_auth: true : dep http-auth:setup staging');
task('http-auth:setup', static function (): void {
    $env = currentHost();
    $label = $env->getAlias();

    // 1. Réglage : sans http_auth, aucune commande distante.
    if (!(bool) get('http_auth')) {
        info("Authentification HTTP non activée pour « $label » : poser `http_auth: true` sur cet hôte dans .inventory.yaml, puis relancer la tâche.");

        return;
    }

    // 2. Garde-fou production, 3. URL du site.
    $values = httpAuthGuard($env);
    $url = $values['WP_HOME'] ?? '';

    if ($url === '') {
        throw error("WP_HOME introuvable dans shared/.env de « $label » : URL du site inconnue. Rien n'a été écrit.");
    }

    $htpasswdPath = transferResolvePath($env, '{{http_auth_htpasswd}}');
    // Chemin du .htpasswd vu par le serveur web (AuthUserFile) : différent quand Apache tourne
    // dans un conteneur.
    $htpasswdWebPath = transferResolvePath($env, '{{http_auth_htpasswd_web}}');
    $proxyIps = (array) get('http_auth_proxy_ips');
    // Racine publique de la release, et non le chemin du .htaccess résolu : partagé, celui-ci
    // désigne shared/, hors du dossier servi.
    $servedHtaccess = transferResolvePath($env, '{{current_path}}/{{http_auth_htaccess}}');

    // Valeurs de l'inventaire contrôlées avant toute question, -n compris : le bloc final,
    // avec les IP de la sonde, est recalculé plus bas.
    try {
        httpAuthBlock($htpasswdWebPath, (string) get('http_auth_realm'), (array) get('http_auth_allow_ips'), (array) get('http_auth_except_paths'), $proxyIps);
    } catch (\InvalidArgumentException $e) {
        throw error($e->getMessage() . ' Rien n\'a été écrit.');
    }

    // 4. Protection existante, vue depuis le poste local : depuis le serveur, la requête
    // passerait par l'exception d'IP d'un bloc déjà posé.
    $status = httpAuthHttpStatus(null, $url);
    // Protection autre que le bloc Horizon (mu-plugin, provider Acorn), qui survivra au
    // remplacement du bloc : seule elle rend la vérification finale non concluante.
    $alreadyProtected = false;
    $liveHtaccessPath = null;
    // Provider HttpLogin de horizon-tools, cherché seulement si le site répond déjà 401.
    $legacy = null;

    if ($status === null) {
        warning("$url ne répond pas depuis ce poste (DNS, TLS ?) : protection existante non vérifiée.");
    } elseif ($status === 401) {
        $liveHtaccessPath = httpAuthHtaccessPath($env, '{{current_path}}');
        $liveHtaccess = httpAuthReadFile($env, $liveHtaccessPath);
        $ownBlock = false;

        try {
            $ownBlock = $liveHtaccess !== null && httpAuthSplitBlock($liveHtaccess) !== null;
        } catch (\UnexpectedValueException $e) {
            // Bloc mal formé : traité comme une protection inconnue, refusé plus bas.
        }

        if ($ownBlock) {
            info("$url répond déjà 401 : le bloc Horizon de $liveHtaccessPath est en place. Il sera remplacé, avec les IP à jour.");

            // Le provider HttpLogin peut rester actif derrière le bloc (relance pour mettre les
            // IP à jour) : il répondrait 401 même avec les identifiants, la vérification
            // finale ne pourrait pas conclure. Aucune question : le bloc est déjà le nôtre.
            $legacy = httpAuthLegacyProvider($env, $values);

            if ($legacy !== null) {
                $alreadyProtected = true;
                info($legacy['state'] === 'active'
                    ? sprintf('Le provider HttpLoginServiceProvider de horizon-tools est aussi actif (ENABLED_HTTP_LOGIN est vraie selon %s). Passer ENABLED_HTTP_LOGIN à false dans ce fichier, commiter, puis déployer.', $legacy['file'])
                    : sprintf('Le provider HttpLoginServiceProvider de horizon-tools est aussi présent, mais la valeur de ENABLED_HTTP_LOGIN n\'a pas pu être lue (%s).', $legacy['file']));
            }
        } else {
            $alreadyProtected = true;
            $legacy = httpAuthLegacyProvider($env, $values);

            if ($legacy !== null && $legacy['state'] === 'active') {
                warning(sprintf(
                    '%s répond déjà 401 : le provider HttpLoginServiceProvider de horizon-tools est actif (ENABLED_HTTP_LOGIN est vraie selon %s). Après l\'installation, passer ENABLED_HTTP_LOGIN à false dans ce fichier, commiter, puis déployer. Sinon, le site demanderait deux authentifications.',
                    $url,
                    $legacy['file']
                ));
            } else {
                warning("$url répond déjà 401 : une authentification est peut-être en place (mu-plugin, provider Acorn ou bloc existant).");

                if ($legacy !== null) {
                    writeln(sprintf('   Le provider HttpLoginServiceProvider de horizon-tools est présent, mais la valeur de ENABLED_HTTP_LOGIN n\'a pas pu être lue (%s).', $legacy['file']));
                }
            }

            // En -n, pas de question : l'étape 5 décrit ce que la tâche ferait.
            if (input()->isInteractive() && !transferConfirm('Installer quand même ?', false)) {
                info('Installation abandonnée : rien n\'a été écrit.');

                return;
            }
        }
    }

    // 5. Mode non interactif : description, aucune écriture. Le chemin décrit est celui du
    // fichier réellement écrit, celui de shared/ pour un .htaccess partagé.
    if (!input()->isInteractive()) {
        $describedHtaccess = $liveHtaccessPath ?? httpAuthHtaccessPath($env, '{{current_path}}');
        warning("Mode non interactif (-n) : rien n'est écrit sur « $label ». Sans -n, la tâche :");
        writeln("   - Vérifie par une sonde qu'Apache applique un .htaccess d'authentification.");
        writeln("   - Écrit $htpasswdPath, s'il n'existe pas encore.");
        writeln("   - Ajoute le bloc d'authentification en tête de $describedHtaccess.");
        writeln("   - Vérifie que $url répond 401 sans identifiants.");

        return;
    }

    // 6. Confirmation, défaut « non » (voir transferConfirm()).
    if (!transferConfirm("Installer l'authentification HTTP sur « $label » ?", false)) {
        info('Installation abandonnée : rien n\'a été écrit.');

        return;
    }

    // 7. Sonde Apache.
    $probe = httpAuthProbe($env, dirname($servedHtaccess), $url, $proxyIps);

    if ($probe['status'] === 'ignored') {
        throw error("Le serveur de « $label » ignore les .htaccess d'authentification (Nginx, ou AllowOverride sans AuthConfig) : authentification HTTP non prise en charge. Rien n'a été écrit.");
    }

    if ($probe['status'] === 'error') {
        throw error("Le serveur de « $label » refuse les directives d'authentification (erreur 500 : Apache 2.2 ou module manquant). Rien n'a été écrit.");
    }

    if ($probe['status'] !== 'ok') {
        // Une redirection vient le plus souvent d'un WP_HOME en http:// que le vhost renvoie
        // vers https://, ou d'un www manquant.
        $redirected = $probe['code'] !== null && $probe['code'] >= 300 && $probe['code'] <= 399;

        throw error(sprintf(
            'Sonde Apache sans réponse exploitable sur %s (code %s) : authentification HTTP non vérifiable.%s Rien n\'a été écrit.',
            $url,
            $probe['code'] ?? 'aucun',
            $redirected ? " Le site redirige : vérifier que WP_HOME de shared/.env donne l'URL finale du site (https, www)." : ''
        ));
    }

    // Reverse proxy non déclaré (ou mal déclaré) : le bloc ouvrirait le site à tout le monde.
    $proxyRefusal = httpAuthProxyRefusal($probe, $proxyIps);

    if ($proxyRefusal !== null) {
        throw error($proxyRefusal);
    }

    if ($probe['ips'] === []) {
        warning('Aucune IP du serveur détectée : ses requêtes vers le site (WP-Cron, santé du site) demanderont des identifiants. Déclarer ses IP dans http_auth_allow_ips au besoin.');
    }

    // 8. Mot de passe : un .htpasswd existant est conservé sans question.
    $user = (string) get('http_auth_user');
    $password = null;
    $generated = false;
    $htpasswdLine = null;
    $existing = httpAuthReadFile($env, $htpasswdPath);

    if ($existing !== null) {
        $user = httpAuthHtpasswdUser($existing);

        if ($user === null) {
            throw error("$htpasswdPath existe mais ne contient aucun identifiant lisible : authentification HTTP non installée. Le remplacer par dep http-auth:update $label. Rien n'a été écrit.");
        }

        info(sprintf('%s existe déjà (identifiant « %s ») : conservé. Pour changer les identifiants : dep http-auth:update %s', $htpasswdPath, $user, $label));

        if ($user !== (string) get('http_auth_user')) {
            warning(sprintf('L\'identifiant du .htpasswd (« %s ») diffère de http_auth_user (« %s »).', $user, (string) get('http_auth_user')));
        }
    } else {
        $asked = httpAuthAskPassword(httpAuthPasswordAsker());
        $password = $asked['password'];
        $generated = $asked['generated'];
        $htpasswdLine = httpAuthHtpasswdLine($user, $password, (int) get('http_auth_bcrypt_cost'));
    }

    // Bloc et nouveau .htaccess calculés avant toute écriture : une valeur refusée ou un bloc
    // mal formé arrête la tâche sans rien avoir modifié.
    $ips = array_merge($probe['ips'], (array) get('http_auth_allow_ips'));
    $block = httpAuthBlock($htpasswdWebPath, (string) get('http_auth_realm'), $ips, (array) get('http_auth_except_paths'), $proxyIps);
    $htaccessPath = httpAuthHtaccessPath($env, '{{current_path}}');
    $original = httpAuthReadFile($env, $htaccessPath);
    $htaccess = httpAuthInsertBlock($original ?? '', $block);

    // 9. .htpasswd, 10. bloc du .htaccess (droits du fichier existant conservés), 11.
    // vérification. Tout échec à partir de la première écriture remet les fichiers en état :
    // .htaccess d'origine réécrit octet pour octet (ou supprimé s'il a été créé), .htpasswd
    // supprimé s'il a été créé par cette exécution (un .htpasswd existant n'est jamais touché).
    // Un .htpasswd laissé en place garderait un mot de passe jamais affiché, et un nouveau
    // setup le conserverait sans pouvoir le vérifier.
    $written = $htaccess !== $original;
    $mode = '644';
    $htpasswdCreated = false;
    $htaccessTouched = false;
    $rollback = static function () use ($env, $htpasswdPath, $htaccessPath, $original, &$mode, &$htpasswdCreated, &$htaccessTouched): string {
        $report = [];

        if ($htaccessTouched) {
            try {
                if ($original === null) {
                    transferRun($env, 'rm -f ' . escapeshellarg($htaccessPath));
                    $report[] = "Le .htaccess créé ($htaccessPath) est supprimé.";
                } else {
                    httpAuthWriteFile($env, $htaccessPath, $original, $mode);
                    $report[] = "Le .htaccess d'origine ($htaccessPath) est remis en place.";
                }
            } catch (\Throwable $e) {
                $report[] = "Le .htaccess ($htaccessPath) n'a pas pu être remis en état : à vérifier à la main.";
                writeln('   ' . $e->getMessage());
            }
        } else {
            $report[] = 'Le .htaccess n\'a pas été modifié.';
        }

        if ($htpasswdCreated) {
            try {
                transferRun($env, 'rm -f ' . escapeshellarg($htpasswdPath));
                $report[] = "Le .htpasswd créé ($htpasswdPath) est supprimé.";
            } catch (\Throwable $e) {
                $report[] = "Le .htpasswd créé ($htpasswdPath) n'a pas pu être supprimé : à supprimer à la main.";
                writeln('   ' . $e->getMessage());
            }
        }

        return implode(' ', $report);
    };

    $failure = null;

    try {
        if ($htpasswdLine !== null) {
            // Marqué avant l'écriture : le fichier n'existait pas, le supprimer est sans risque.
            $htpasswdCreated = true;
            httpAuthWriteFile($env, $htpasswdPath, $htpasswdLine, '644');
        }

        if ($written) {
            $mode = $original !== null ? httpAuthFileMode($env, $htaccessPath, '644') : '644';
            $htaccessTouched = true;
            httpAuthWriteFile($env, $htaccessPath, $htaccess, $mode);
        } else {
            info("Bloc déjà présent et identique dans $htaccessPath : non réécrit.");
        }

        // 11. Vérification depuis le poste local : 401 sans identifiants, 200 ou 30x avec.
        $without = httpAuthHttpStatus(null, $url);
        // IP servies sans identifiants hors IP locales : le poste qui lance dep peut en faire
        // partie (réseau du bureau, IP du serveur s'il y tourne). Un 200 ou un 30x sans
        // identifiants ne prouve alors rien : le bloc, appliqué selon la sonde, est conservé.
        $openIps = array_values(array_diff(array_unique(array_map('trim', array_map('strval', $ips))), ['127.0.0.1', '::1']));
        $open = $without !== null && ($without === 200 || ($without >= 300 && $without <= 399));

        if ($open && $openIps !== []) {
            warning(sprintf(
                'Vérification non concluante : sans identifiants, %s répond %d depuis ce poste. Le bloc autorise sans identifiants les IP du serveur (%s) et celles de http_auth_allow_ips (%s). Ce poste utilise peut-être l\'une de ces IP. Bloc conservé. Tester dans un navigateur depuis un autre réseau, par exemple le partage de connexion d\'un téléphone. Le site doit y demander des identifiants.',
                $url,
                $without,
                $probe['ips'] !== [] ? implode(', ', $probe['ips']) : 'aucune détectée',
                (array) get('http_auth_allow_ips') !== [] ? implode(', ', (array) get('http_auth_allow_ips')) : 'aucune'
            ));
        } elseif ($without !== 401) {
            $failure = sprintf('sans identifiants, %s répond %s (401 attendu)', $url, $without ?? 'rien');
        } elseif ($password !== null) {
            $with = httpAuthHttpStatus(null, $url, $user, $password);

            if ($with === null || ($with !== 200 && ($with < 300 || $with > 399))) {
                if ($alreadyProtected && $with === 401) {
                    // Protection détectée à l'étape 4 : l'autre couche (mu-plugin, provider
                    // Acorn) répond 401 à tout le monde, la vérification ne peut pas conclure.
                    // La sonde a déjà prouvé qu'Apache applique le bloc : il est conservé.
                    if ($legacy !== null && $legacy['state'] === 'active') {
                        warning("Vérification non concluante : le provider HttpLoginServiceProvider de horizon-tools répond déjà 401 sur $url, même avec les nouveaux identifiants. Bloc conservé. Tester dans un navigateur avec les nouveaux identifiants, puis passer ENABLED_HTTP_LOGIN à false dans {$legacy['file']}, commiter et déployer.");
                    } else {
                        warning("Vérification non concluante : une autre protection répond déjà 401 sur $url, même avec les nouveaux identifiants. Bloc conservé. Tester dans un navigateur avec les nouveaux identifiants, puis retirer l'ancienne protection PHP du projet.");
                    }
                } else {
                    $failure = sprintf('avec les identifiants, %s répond %s (200 ou 30x attendu)', $url, $with ?? 'rien');
                }
            }
        } else {
            info('Mot de passe du .htpasswd existant inconnu : vérification avec identifiants sautée.');
        }
    } catch (\Throwable $e) {
        warning('Installation interrompue. ' . $rollback());

        throw $e;
    }

    if ($failure !== null) {
        throw error("Vérification en échec : $failure. " . $rollback());
    }

    // 12. Récapitulatif. Le mot de passe généré n'est affiché qu'ici, une seule fois.
    info("Authentification HTTP installée sur « $label ».");
    writeln("   URL : $url");
    writeln("   Identifiant : $user");
    writeln('   IP détectées pour le serveur : ' . ($probe['ips'] !== [] ? implode(', ', $probe['ips']) : 'aucune'));

    if ($generated) {
        writeln("   Mot de passe : $password");
        writeln('   Copiez-le dans Bitwarden : il ne sera plus affiché.');
    }
});

desc('Change l\'identifiant et le mot de passe de l\'authentification HTTP d\'une préproduction (seul le .htpasswd est réécrit) : dep http-auth:update staging');
task('http-auth:update', static function (): void {
    $env = currentHost();
    $label = $env->getAlias();

    // 1. Installation existante : .htpasswd, et bloc dans le .htaccess de la release en ligne.
    $htpasswdPath = transferResolvePath($env, '{{http_auth_htpasswd}}');
    $existing = httpAuthReadFile($env, $htpasswdPath);

    if ($existing === null) {
        throw error("$htpasswdPath introuvable sur « $label » : aucune authentification HTTP installée. L'installer par dep http-auth:setup $label. Rien n'a été écrit.");
    }

    $htaccessPath = httpAuthHtaccessPath($env, '{{current_path}}');
    $htaccess = httpAuthReadFile($env, $htaccessPath);

    try {
        $parts = $htaccess !== null ? httpAuthSplitBlock($htaccess) : null;
    } catch (\UnexpectedValueException $e) {
        throw error("$htaccessPath : " . $e->getMessage() . ' Rien n\'a été écrit.');
    }

    if ($parts === null) {
        throw error("Aucun bloc d'authentification HTTP dans $htaccessPath : l'installer par dep http-auth:setup $label. Rien n'a été écrit.");
    }

    // Le bloc doit désigner ce .htpasswd : réécrire un autre fichier que celui lu par Apache
    // (http_auth_htpasswd modifié depuis l'installation) ne changerait rien. Le bloc porte le
    // chemin vu par le serveur web (http_auth_htpasswd_web, égal à http_auth_htpasswd hors
    // conteneur).
    $htpasswdWebPath = transferResolvePath($env, '{{http_auth_htpasswd_web}}');
    $blockHtpasswd = preg_match('/^\s*AuthUserFile\s+"?([^"\r\n]*?)"?\s*$/mi', $parts[1], $m) === 1 ? $m[1] : null;

    if ($blockHtpasswd !== $htpasswdWebPath) {
        throw error(sprintf('Le bloc de %s désigne %s, mais http_auth_htpasswd_web vaut %s : relancer dep http-auth:setup %s pour aligner le bloc. Rien n\'a été écrit.', $htaccessPath, $blockHtpasswd ?? 'aucun .htpasswd', $htpasswdWebPath, $label));
    }

    // Copie laissée par une exécution interrompue : la seule trace des identifiants
    // précédents, qu'une nouvelle copie écraserait.
    $backupPath = $htpasswdPath . '.bak';

    if (transferTest($env, '[ -e ' . escapeshellarg($backupPath) . ' ]')) {
        throw error("$backupPath existe déjà (exécution précédente interrompue ?) : le remettre en place sur $htpasswdPath ou le supprimer à la main, puis relancer la tâche. Rien n'a été écrit.");
    }

    // 2. Garde-fou production ; URL de la vérification.
    $values = httpAuthGuard($env);
    $url = $values['WP_HOME'] ?? '';

    if ($url === '') {
        throw error("WP_HOME introuvable dans shared/.env de « $label » : URL du site inconnue. Rien n'a été écrit.");
    }

    // 3. Mode non interactif : identifiant actuel, aucune question ni écriture.
    if (!input()->isInteractive()) {
        $current = httpAuthHtpasswdUser($existing);
        warning("Mode non interactif (-n) : rien n'est écrit sur « $label ».");
        writeln($current !== null ? "   Identifiant actuel : « $current »." : "   Aucun identifiant lisible dans $htpasswdPath.");

        return;
    }

    // 4. Identifiant, proposé depuis l'inventaire, contrôlé comme la ligne écrite.
    $inventoryUser = (string) get('http_auth_user');
    $user = null;

    for ($attempt = 0; $attempt < 3 && $user === null; $attempt++) {
        $answer = (string) ask('Identifiant HTTP', $inventoryUser);

        try {
            httpAuthValidUser($answer);
            $user = $answer;
        } catch (\InvalidArgumentException $e) {
            warning($e->getMessage() . ' Recommencez.');
        }
    }

    if ($user === null) {
        throw error('Identifiant invalide trois fois de suite : rien n\'a été écrit.');
    }

    if ($user !== $inventoryUser) {
        info("Pensez à reporter http_auth_user: $user dans .inventory.yaml.");
    }

    // 5. Mot de passe, comme pour http-auth:setup.
    $asked = httpAuthAskPassword(httpAuthPasswordAsker());
    $password = $asked['password'];
    $line = httpAuthHtpasswdLine($user, $password, (int) get('http_auth_bcrypt_cost'));

    // 6. Confirmation, défaut « non » (voir transferConfirm()).
    if (!transferConfirm("Remplacer les identifiants HTTP de « $label » ?", false)) {
        info('Mise à jour abandonnée : rien n\'a été écrit.');

        return;
    }

    // 7. Copie de l'ancien .htpasswd, puis écriture du nouveau (temporaire et mv, droits du
    // fichier conservés). 8. Vérification. À partir de la copie, tout échec ou exception remet
    // l'ancien .htpasswd en place ; le .htaccess n'est jamais touché.
    $mode = httpAuthFileMode($env, $htpasswdPath, '644');
    $backedUp = false;
    $restore = static function () use ($env, $htpasswdPath, $backupPath, &$backedUp): string {
        if (!$backedUp) {
            return "Le .htpasswd ($htpasswdPath) n'a pas été modifié.";
        }

        try {
            transferRun($env, sprintf('mv -f %s %s', escapeshellarg($backupPath), escapeshellarg($htpasswdPath)));

            return "L'ancien .htpasswd ($htpasswdPath) est remis en place.";
        } catch (\Throwable $e) {
            writeln('   ' . $e->getMessage());

            return "L'ancien .htpasswd n'a pas pu être remis en place : le restaurer à la main depuis $backupPath.";
        }
    };

    $failure = null;

    try {
        transferRun($env, sprintf('cp -p %s %s', escapeshellarg($htpasswdPath), escapeshellarg($backupPath)));
        $backedUp = true;
        httpAuthWriteFile($env, $htpasswdPath, $line, $mode);

        // 8. Vérification depuis le poste local avec les nouveaux identifiants.
        $with = httpAuthHttpStatus(null, $url, $user, $password);

        if ($with === null || ($with !== 200 && ($with < 300 || $with > 399))) {
            $failure = sprintf('avec les nouveaux identifiants, %s répond %s (200 ou 30x attendu)', $url, $with ?? 'rien');
        }
    } catch (\Throwable $e) {
        warning('Mise à jour interrompue. ' . $restore());

        throw $e;
    }

    if ($failure !== null) {
        throw error("Vérification en échec : $failure. " . $restore());
    }

    try {
        transferRun($env, 'rm -f ' . escapeshellarg($backupPath));
    } catch (\Throwable $e) {
        warning("Copie de l'ancien .htpasswd laissée en place, à supprimer à la main : $backupPath");
    }

    // 9. Récapitulatif. Le mot de passe généré n'est affiché qu'ici, une seule fois ; un mot
    // de passe saisi ne l'est jamais.
    info("Identifiants HTTP remplacés sur « $label ».");
    writeln("   URL : $url");
    writeln("   Identifiant : $user");

    if ($asked['generated']) {
        writeln("   Mot de passe : $password");
        writeln('   Mettez à jour l\'entrée Bitwarden : le mot de passe ne sera plus affiché.');
    }
});

desc('Retire le bloc d\'authentification HTTP du .htaccess de la release en ligne (le .htpasswd est conservé) : dep http-auth:remove staging');
task('http-auth:remove', static function (): void {
    $env = currentHost();
    $label = $env->getAlias();

    // Pas de garde-fou production : retirer une protection posée par erreur doit rester possible.
    $htaccessPath = httpAuthHtaccessPath($env, '{{current_path}}');
    $original = httpAuthReadFile($env, $htaccessPath);

    try {
        $parts = $original !== null ? httpAuthSplitBlock($original) : null;
    } catch (\UnexpectedValueException $e) {
        throw error("$htaccessPath : " . $e->getMessage() . ' Rien n\'a été écrit.');
    }

    if ($original === null || $parts === null) {
        info("Aucun bloc d'authentification HTTP dans $htaccessPath : rien à retirer.");

        return;
    }

    $htpasswdPath = transferResolvePath($env, '{{http_auth_htpasswd}}');

    // Mode non interactif : description, aucune écriture.
    if (!input()->isInteractive()) {
        warning("Mode non interactif (-n) : rien n'est écrit sur « $label ». Sans -n, la tâche :");
        writeln("   - Retire le bloc d'authentification HTTP de $htaccessPath.");
        writeln("   - Conserve $htpasswdPath, pour une réactivation.");

        return;
    }

    // Confirmation, défaut « non » (voir transferConfirm()).
    if (!transferConfirm("Retirer l'authentification HTTP de « $label » ?", false)) {
        info('Retrait abandonné : rien n\'a été écrit.');

        return;
    }

    // Fichier conservé même vide, droits conservés ; le .htpasswd n'est pas touché.
    httpAuthWriteFile($env, $htaccessPath, httpAuthRemoveBlock($original), httpAuthFileMode($env, $htaccessPath, '644'));
    info("Authentification HTTP retirée de « $label » ($htaccessPath). $htpasswdPath est conservé pour une réactivation.");

    if ((bool) get('http_auth')) {
        warning('http_auth vaut encore true : le prochain déploiement remettra la protection. Passez-le à false dans .inventory.yaml.');
    }
});

// Réinjection du bloc dans chaque nouvelle release : un .htaccess versionné remplace à chaque
// déploiement celui de la release précédente, sans le bloc.
desc('Réinjecte le bloc d\'authentification HTTP dans la nouvelle release (avant deploy:symlink)');
task('deploy:http-auth', static function (): void {
    $env = currentHost();
    $label = $env->getAlias();

    // 1. Réglage : sans http_auth, aucune commande distante.
    if (!(bool) get('http_auth')) {
        return;
    }

    // 2. Garde-fou production, sans error() : le déploiement d'une production ne doit pas
    // échouer pour un réglage d'inventaire. Rien n'est écrit.
    $values = transferHostEnvironmentValues($env);
    $refusal = httpAuthProductionRefusal($values, transferIsProtected($env));

    if ($refusal !== null) {
        warning("$refusal Bloc non réinjecté dans la nouvelle release de « $label ».");

        return;
    }

    // 3. Installation jamais faite. Test hors de {{current_path}} (transferTest() s'y place),
    // absent au premier déploiement.
    $htpasswdPath = transferResolvePath($env, '{{http_auth_htpasswd}}');

    if (trim(transferRun($env, 'if [ -f ' . escapeshellarg($htpasswdPath) . ' ]; then echo +true; fi')) !== '+true') {
        warning("$htpasswdPath introuvable sur « $label » : authentification HTTP jamais installée, la nouvelle release ne sera pas protégée. L'installer par dep http-auth:setup $label.");

        return;
    }

    // 4. IP du serveur (IPv4 et IPv6), connues seulement par la sonde de http-auth:setup :
    // relues dans le bloc de la release en ligne. Premier déploiement ou bloc absent : aucune.
    $currentPath = httpAuthHtaccessPath($env, '{{current_path}}');
    $current = httpAuthReadFile($env, $currentPath);
    $ips = [];

    try {
        $ips = $current !== null ? httpAuthBlockIps($current) : [];
    } catch (\UnexpectedValueException $e) {
        warning("$currentPath : " . $e->getMessage() . ' IP du serveur non reprises : seules celles de http_auth_allow_ips sont autorisées sans identifiants.');
    }

    // Une valeur refusée (IP invalide de http_auth_allow_ips, par exemple) donnerait une 500
    // sur tout le site : le déploiement s'arrête avant la bascule.
    try {
        $block = httpAuthBlock(
            transferResolvePath($env, '{{http_auth_htpasswd_web}}'),
            (string) get('http_auth_realm'),
            array_merge($ips, (array) get('http_auth_allow_ips')),
            (array) get('http_auth_except_paths'),
            (array) get('http_auth_proxy_ips')
        );
    } catch (\InvalidArgumentException $e) {
        throw error($e->getMessage() . ' Déploiement interrompu avant la bascule : la release en ligne reste en place.');
    }

    // 5. Bloc inséré dans le .htaccess de la release, droits conservés (644 s'il est créé).
    $releasePath = httpAuthHtaccessPath($env, '{{release_path}}');
    $original = httpAuthReadFile($env, $releasePath);

    try {
        $htaccess = httpAuthInsertBlock($original ?? '', $block);
    } catch (\UnexpectedValueException $e) {
        throw error("$releasePath : " . $e->getMessage() . ' Déploiement interrompu avant la bascule : la release en ligne reste en place.');
    }

    if ($htaccess === $original) {
        info("Bloc d'authentification HTTP déjà présent et identique dans $releasePath : non réécrit.");
    } else {
        try {
            httpAuthWriteFile($env, $releasePath, $htaccess, $original !== null ? httpAuthFileMode($env, $releasePath, '644') : '644');
        } catch (\Throwable $e) {
            warning("Bloc d'authentification HTTP non écrit dans $releasePath : déploiement interrompu avant la bascule, la release en ligne reste en place.");

            throw $e;
        }

        info("Bloc d'authentification HTTP réinjecté dans $releasePath.");
    }

    // 6. Provider HttpLogin de horizon-tools encore actif dans la release déployée : le site
    // demanderait deux authentifications. Lue dans {{release_path}}, la détection se tait
    // dès le déploiement qui passe ENABLED_HTTP_LOGIN à false. Avertissement, jamais d'échec.
    try {
        $legacy = httpAuthLegacyProvider($env, $values, '{{release_path}}');

        if ($legacy !== null && $legacy['state'] === 'active') {
            warning("Double authentification sur « $label » : le provider HttpLoginServiceProvider de horizon-tools est actif. Pour la retirer, passer ENABLED_HTTP_LOGIN à false dans {$legacy['file']}, commiter, puis déployer.");
        }
    } catch (\Throwable $e) {
        // Détection indicative : le déploiement continue.
    }
})->hidden();

/*
|--------------------------------------------------------------------------
| Build des assets et traductions : npm:install-and-build, deploy:language
|--------------------------------------------------------------------------
|
| Les deux tâches existent depuis longtemps dans le deploy.php de chaque projet, sous ces
| noms, avec leur propre accroche. Le recipe les déclare sous les mêmes noms, mais ne les
| accroche JAMAIS directement : deux `before()` vers la même tâche la lanceraient deux fois
| (Task::addBefore() ne dédoublonne pas). Les accroches posées par le recipe visent deux
| tâches cachées, deploy:assets-build et deploy:language-update, inertes tant que
| assets_build ou language_update ne valent pas true. Une redéfinition par un projet
| remplace seulement le corps de la tâche (même objet Task) : un projet non migré garde
| donc exactement son comportement.
|
*/

// Build des assets du thème sur la machine qui déploie, puis envoi dans la release, avant
// deploy:symlink. Désactivé par défaut : le projet l'active après avoir retiré sa propre
// tâche npm:install-and-build et son accroche.
set('assets_build', false);

// Dossier du thème qui contient package.json, relatif à la racine du projet.
set('assets_build_path', static fn(): string => has('theme') ? 'web/app/themes/{{theme}}' : '');

// Non définies par défaut (détection) :
//   assets_build_install  commande d'installation ('' : aucune), déduite du lockfile ;
//   assets_build_script   script de package.json ('' : build déjà fait, seulement vérifié) ;
//   assets_build_dir      dossier du build, relatif au thème (défaut public/build, puis
//                         build, dist ou static/app/dist s'il est le seul à porter un manifeste).

// Manifestes dont l'un doit exister dans le dossier du build. [] : aucun exigé.
set('assets_build_manifests', ['manifest.json', '.vite/manifest.json', 'mix-manifest.json']);

// Délai maximal de l'installation, puis du build, en secondes.
set('assets_build_timeout', 900);

// Droits 755 (dossiers) et 644 (fichiers) sur le build extrait dans la release.
set('assets_build_chmod', true);

// Traductions du cœur, des extensions et de Gravity Forms dans la release, avant
// deploy:symlink. Désactivé par défaut, pour la même raison que assets_build.
set('language_update', false);

// Locales à installer. [] : langue du site lue par WP-CLI (language core list --status=active).
set('language_update_locales', []);

/**
 * Tâche qui accroche $name dans l'arbre de `deploy` (avant, après ou dans un groupe), ou null.
 * Parcours en lecture seule : ScriptManager::getTasks() modifierait les sélecteurs des tâches.
 */
function transferDeployHook(string $name): ?string
{
    $tasks = Deployer::get()->tasks;

    if (!$tasks->has('deploy')) {
        return null;
    }

    $seen = [];
    $walk = static function (string $parent) use (&$walk, &$seen, $tasks, $name): ?string {
        if (isset($seen[$parent]) || !$tasks->has($parent)) {
            return null;
        }

        $seen[$parent] = true;
        $task = $tasks->get($parent);
        $children = array_merge(
            $task->getBefore(),
            $task instanceof \Deployer\Task\GroupTask ? $task->getGroup() : [],
            $task->getAfter(),
        );

        foreach ($children as $child) {
            if ($child === $name) {
                return $parent;
            }

            if (($found = $walk($child)) !== null) {
                return $found;
            }
        }

        return null;
    };

    return $walk('deploy');
}

/**
 * Dossier du thème : chemin relatif à la racine du projet et chemin local absolu.
 *
 * @return array{0: string, 1: string}
 */
function assetsBuildTheme(): array
{
    $path = rtrim(parse((string) get('assets_build_path')), '/');

    if ($path === '') {
        throw error("Thème inconnu : définir set('theme', '<dossier du thème>') dans deploy.php, ou set('assets_build_path', '<dossier qui contient package.json>').");
    }

    assetsBuildCheckRelative($path, 'assets_build_path');
    $dir = transferProjectRoot() . '/' . $path;

    if (!is_file("$dir/package.json")) {
        throw error("Pas de package.json dans $path : vérifier la clé theme (ou assets_build_path).");
    }

    return [$path, $dir];
}

/** Refuse un chemin absolu, vide ou qui remonte : il servirait à écrire dans la release. */
function assetsBuildCheckRelative(string $path, string $key): void
{
    if ($path === '' || $path[0] === '/' || in_array('..', explode('/', $path), true) || trim($path, './') === '') {
        throw error("Chemin « $path » refusé pour $key : un dossier relatif, sans « .. », est attendu.");
    }
}

/**
 * Gestionnaire de paquets d'après le lockfile du thème : [gestionnaire, lockfile ou null].
 *
 * @return array{0: string, 1: ?string}
 */
function assetsBuildPackageManager(string $dir): array
{
    $found = [];

    foreach (['package-lock.json' => 'npm', 'yarn.lock' => 'yarn', 'pnpm-lock.yaml' => 'pnpm'] as $file => $manager) {
        if (is_file("$dir/$file")) {
            $found[$file] = $manager;
        }
    }

    if ($found === []) {
        return ['npm', null];
    }

    $lockfile = (string) array_key_first($found);

    if (count($found) > 1) {
        warning(sprintf('Plusieurs lockfiles dans le thème (%s) : %s retenu.', implode(', ', array_keys($found)), $lockfile));
    }

    return [$found[$lockfile], $lockfile];
}

/** Commande d'installation : assets_build_install si défini, sinon d'après le lockfile. */
function assetsBuildInstallCommand(string $manager, ?string $lockfile): string
{
    if (has('assets_build_install')) {
        return trim((string) get('assets_build_install'));
    }

    if ($manager === 'yarn') {
        return 'yarn install --frozen-lockfile';
    }

    if ($manager === 'pnpm') {
        return 'pnpm install --frozen-lockfile';
    }

    // Sans lockfile, `npm ci` refuse de tourner.
    return $lockfile === null ? 'npm install --no-audit --no-fund' : 'npm ci --no-audit --no-fund';
}

/** Script de build : assets_build_script si défini, sinon build:production, production ou build. */
function assetsBuildScript(string $dir): string
{
    if (has('assets_build_script')) {
        return trim((string) get('assets_build_script'));
    }

    $package = json_decode((string) file_get_contents("$dir/package.json"), true);

    if (!is_array($package)) {
        throw error("package.json du thème illisible (JSON invalide).");
    }

    $scripts = isset($package['scripts']) && is_array($package['scripts']) ? $package['scripts'] : [];

    foreach (['build:production', 'production', 'build'] as $script) {
        if (isset($scripts[$script])) {
            return $script;
        }
    }

    throw error("Aucun script build:production, production ni build dans package.json : régler set('assets_build_script', '<script>'), ou '' si le build est déjà fait.");
}

/**
 * Manifeste trouvé dans un dossier de build, '' si aucun n'est exigé, null si le dossier est
 * absent, vide ou sans manifeste.
 */
function assetsBuildManifest(string $dir): ?string
{
    if (!is_dir($dir) || array_diff((array) scandir($dir), ['.', '..']) === []) {
        return null;
    }

    $manifests = (array) get('assets_build_manifests');

    if ($manifests === []) {
        return '';
    }

    foreach ($manifests as $manifest) {
        if (is_file("$dir/$manifest")) {
            return (string) $manifest;
        }
    }

    return null;
}

/**
 * Dossier du build, relatif au thème, lu APRÈS le build : assets_build_dir s'il est défini
 * (pas de recherche), sinon public/build s'il existe, sinon le seul de build, dist et
 * static/app/dist à porter un manifeste. Le garde-fou (dossier non vide, manifeste)
 * s'applique dans tous les cas, avant toute écriture sur le serveur.
 */
function assetsBuildDir(string $themeDir): string
{
    $hint = "régler set('assets_build_dir', '<dossier du build, relatif au thème>')";

    if (has('assets_build_dir')) {
        $dir = rtrim(parse((string) get('assets_build_dir')), '/');
        assetsBuildCheckRelative($dir, 'assets_build_dir');
    } elseif (is_dir("$themeDir/public/build")) {
        $dir = 'public/build';
    } else {
        $found = array_values(array_filter(['build', 'dist', 'static/app/dist'], static fn(string $candidate): bool => assetsBuildManifest("$themeDir/$candidate") !== null));

        if (count($found) !== 1) {
            throw error($found === []
                ? "Dossier du build introuvable : ni public/build, ni build, dist ou static/app/dist avec un manifeste. Rien n'a été envoyé ; $hint."
                : sprintf("Plusieurs dossiers de build possibles (%s). Rien n'a été envoyé ; %s.", implode(', ', $found), $hint));
        }

        $dir = $found[0];
    }

    if (!is_dir("$themeDir/$dir") || array_diff((array) scandir("$themeDir/$dir"), ['.', '..']) === []) {
        throw error("Dossier du build $dir absent ou vide après le build. Rien n'a été envoyé ; vérifier le script de build ou $hint.");
    }

    if (assetsBuildManifest("$themeDir/$dir") === null) {
        throw error(sprintf(
            "Aucun manifeste (%s) dans le dossier du build %s : build incomplet ou mauvais dossier. Rien n'a été envoyé ; %s, ou set('assets_build_manifests', []) pour ne pas en exiger.",
            implode(', ', (array) get('assets_build_manifests')),
            $dir,
            $hint,
        ));
    }

    return $dir;
}

/**
 * Script shell d'une étape longue (installation, build) : la commande tourne en tâche de
 * fond, sa sortie complète va dans $log, et une ligne d'état est rafraîchie chaque seconde
 * sur {{transfer_progress_tty}} (descripteur 3, voir transferProgressTtyOpen()) : temps
 * écoulé, compteur éventuel, puis dernière ligne non vide de la sortie de l'outil (le
 * pourcentage de webpack, l'étape de Vite). Le journal est relu à chaque tour (tail sur
 * un fichier) : aucun pipe ne bufferise la sortie de l'outil. Sans terminal, une ligne
 * toutes les 15 secondes. Le code de sortie de la commande est propagé (wait).
 *
 * Deux processus écrivent sur le terminal : ce script, directement, et le maître de
 * Deployer, qui relaie les lignes du worker avec un décalage (relève toutes les 30 ms) puis
 * efface à partir du curseur ([K) avant d'écrire. Chaque ligne d'état ramène donc le
 * curseur en colonne 0 (
 final) : une ligne relayée la remplace au lieu de s'y accoler.
 * La première ligne d'état attend une seconde, le temps que le maître relaie la ligne
 * `info` écrite juste avant l'étape.
 */
function assetsBuildStepScript(string $cwd, string $command, string $log, string $label, bool $countPackages): string
{
    $counter = $countPackages
        ? '        dep_status="$(ls -A node_modules 2>/dev/null | wc -l | tr -d \' \') paquets  $dep_status"'
        : '';

    return strtr(
        <<<'SH'
        set -o pipefail
        cd :CWD: || exit 1
        :TTY_OPEN:
        dep_esc=$(printf '\033')
        dep_start=$(date +%s)
        dep_next=15
        ( :COMMAND: ) </dev/null >:LOG: 2>&1 &
        dep_pid=$!
        while kill -0 "$dep_pid" 2>/dev/null; do
            sleep 1
            kill -0 "$dep_pid" 2>/dev/null || break
            dep_s=$(( $(date +%s) - dep_start ))
            dep_status=$(tail -c 2048 :LOG: 2>/dev/null | tr '\r' '\n' | sed "s/${dep_esc}\[[0-9;?]*[A-Za-z]//g" | grep -v '^[[:space:]]*$' | tail -n 1 | cut -c 1-70)
        :COUNTER:
            dep_time=$(printf '%d:%02d' $((dep_s / 60)) $((dep_s % 60)))
            if [ -n "$dep_tty" ]; then
                printf '\r      … %s %s  %s\033[K\r' :LABEL: "$dep_time" "$dep_status" >&3
            elif [ "$dep_s" -ge "$dep_next" ]; then
                dep_next=$((dep_s + 15))
                printf '   … %s %s  %s\n' :LABEL: "$dep_time" "$dep_status"
            fi
        done
        wait "$dep_pid"
        dep_rc=$?
        :TTY_CLOSE:
        exit "$dep_rc"
        SH,
        [
            ':CWD:' => escapeshellarg($cwd),
            ':TTY_OPEN:' => transferProgressTtyOpen(),
            ':TTY_CLOSE:' => transferProgressTtyClose(),
            ':COMMAND:' => $command,
            ':LOG:' => escapeshellarg($log),
            ':LABEL:' => escapeshellarg($label),
            ':COUNTER:' => $counter,
        ],
    );
}

/**
 * Lance une étape longue en local (voir assetsBuildStepScript()). En cas d'échec, la sortie
 * complète de l'outil est affichée, puis la tâche échoue. Le journal est supprimé dans tous
 * les cas.
 */
function assetsBuildStep(string $cwd, string $command, string $label, bool $countPackages = false): void
{
    $log = (string) tempnam(sys_get_temp_dir(), 'horizon-assets-');
    $start = microtime(true);

    try {
        $script = assetsBuildStepScript($cwd, $command, $log, $label, $countPackages);

        try {
            transferExec(true, $script, ['timeout' => (int) get('assets_build_timeout'), 'real_time_output' => true]);
        } catch (\Throwable $e) {
            $output = is_file($log) ? (string) file_get_contents($log) : '';
            output()->writeln("Sortie complète de « $command » :");
            output()->writeln($output === '' ? '(aucune sortie)' : rtrim($output), OutputInterface::OUTPUT_RAW);

            throw error("$label en échec (« $command », dans $cwd) : sortie complète ci-dessus.");
        }

        $seconds = (int) round(microtime(true) - $start);
        info(sprintf('   ✓ %s en %d:%02d', $label, intdiv($seconds, 60), $seconds % 60));
    } finally {
        if (is_file($log)) {
            unlink($log);
        }
    }
}

/**
 * Corps de npm:install-and-build : installation et build en local (dans le conteneur DDEV
 * sous `ddev deployer`), contrôle du dossier du build, archive vérifiée par `tar -tzf`, envoi
 * par rsync avec progression, extraction dans {{release_path}}, droits. L'archive locale est
 * supprimée dans tous les cas.
 */
function assetsBuildRun(Host $host): void
{
    [$themePath, $themeDir] = assetsBuildTheme();
    [$manager, $lockfile] = assetsBuildPackageManager($themeDir);
    $install = assetsBuildInstallCommand($manager, $lockfile);
    $script = assetsBuildScript($themeDir);

    if ($install !== '') {
        if ($lockfile === null && !has('assets_build_install')) {
            warning("Aucun lockfile dans $themePath : `npm install` résout les versions à nouveau.");
        }

        info("📦 Installation des dépendances du thème ($install)...");
        assetsBuildStep($themeDir, $install, 'installation', true);
    }

    if ($script !== '') {
        $command = "$manager run " . escapeshellarg($script);
        info("🛠️  Build des assets ($command)...");
        assetsBuildStep($themeDir, $command, 'build', false);
    } else {
        info('🛠️  Build déjà fait (assets_build_script vide) : seulement vérifié.');
    }

    // Avant toute écriture sur le serveur : dossier présent, non vide, avec un manifeste.
    $buildDir = assetsBuildDir($themeDir);
    $localTmp = parse((string) get('transfer_local_tmp_dir'));
    $archive = sprintf('%s/assets-%s-%s.tar.gz', $localTmp, preg_replace('/[^A-Za-z0-9_.-]/', '-', $host->getAlias()), date('Ymd-His'));
    $remoteDir = transferResolvePath($host, '{{release_path}}') . "/$themePath/$buildDir";
    $remoteArchive = $remoteDir . '/' . basename($archive);

    try {
        transferExec(true, sprintf(
            'mkdir -p %s && tar -czf %s -C %s . && tar -tzf %s > /dev/null',
            escapeshellarg($localTmp),
            escapeshellarg($archive),
            escapeshellarg("$themeDir/$buildDir"),
            escapeshellarg($archive),
        ));

        info(sprintf('📤 Envoi du build (%s/%s, %s)...', $themePath, $buildDir, transferSize(null, $archive)));
        transferRun($host, 'mkdir -p ' . escapeshellarg($remoteDir));
        transferRsync(null, $archive, $host, $remoteArchive);

        $chmod = get('assets_build_chmod')
            ? sprintf(
                ' && find %1$s -type d -exec chmod 755 {} + && find %1$s -type f -exec chmod 644 {} +',
                escapeshellarg($remoteDir),
            )
            : '';
        transferRun($host, sprintf(
            'cd %s && { tar -xzf %s; dep_rc=$?; rm -f %s; [ "$dep_rc" -eq 0 ]; }%s',
            escapeshellarg($remoteDir),
            escapeshellarg(basename($archive)),
            escapeshellarg(basename($archive)),
            $chmod,
        ));
    } finally {
        if (is_file($archive)) {
            unlink($archive);
        }
    }

    info("✅ Assets du thème envoyés dans la release ($themePath/$buildDir).");
}

desc('Builde les assets du thème en local (dépendances d\'après le lockfile, script build:production, production ou build), puis les envoie dans la release. Lancée par dep deploy avec assets_build: true');
task('npm:install-and-build', static function (): void {
    assetsBuildRun(currentHost());
});

// Variante branchée sur le déploiement : ne fait rien sans assets_build, ni si le deploy.php
// accroche déjà npm:install-and-build (projet non migré qui l'aurait activée), pour ne
// jamais builder deux fois.
task('deploy:assets-build', static function (): void {
    if (!get('assets_build')) {
        return;
    }

    if (($hook = transferDeployHook('npm:install-and-build')) !== null) {
        warning("npm:install-and-build est déjà accrochée à « $hook » par le deploy.php : le recipe ne la relance pas. Retirer cette accroche pour laisser le recipe la lancer.");

        return;
    }

    if (!get('build_check')) {
        warning('build_check est désactivé : rien ne garantit que le code local, d\'où sont buildés les assets, est celui de la release.');
    }

    invoke('npm:install-and-build');
})->hidden();

/** Locale WordPress plausible (fr_FR, de_DE_formal, pt_PT_ao90, fi). */
function languageUpdateIsLocale(string $value): bool
{
    return preg_match('/^[a-z]{2,3}(_[A-Z]{2})?(_[a-z0-9]+)?$/', $value) === 1;
}

/**
 * Locales à installer : language_update_locales si non vide, sinon les langues actives du
 * site lues par WP-CLI dans le répertoire courant (sans charger extensions ni thème).
 * en_US, langue native de WordPress, n'a rien à installer. À appeler dans un within().
 *
 * @return string[]
 */
function languageUpdateLocales(): array
{
    $locales = (array) get('language_update_locales');

    if ($locales === []) {
        $output = transferExec(false, '{{bin/wp}} language core list --status=active --field=language --skip-plugins --skip-themes');
        $locales = preg_split('/\R/', trim($output)) ?: [];
    }

    $valid = [];

    foreach ($locales as $locale) {
        $locale = trim((string) $locale);

        if ($locale !== 'en_US' && languageUpdateIsLocale($locale) && !in_array($locale, $valid, true)) {
            $valid[] = $locale;
        }
    }

    return $valid;
}

/**
 * Commandes WP-CLI (sans le binaire) qui installent et mettent à jour les traductions.
 *
 * @param string[] $locales
 * @return string[]
 */
function languageUpdateCommands(array $locales, bool $gravityForms): array
{
    $commands = [];

    foreach ($locales as $locale) {
        $commands[] = 'language core install ' . escapeshellarg($locale) . ' --skip-plugins --skip-themes';
    }

    $commands[] = 'language core update --skip-plugins --skip-themes';

    foreach ($locales as $locale) {
        $commands[] = 'language plugin install --all ' . escapeshellarg($locale) . ' --skip-plugins --skip-themes';
    }

    $commands[] = 'language plugin update --all --skip-plugins --skip-themes';

    // Gravity Forms tire ses traductions de TranslationsPress, pas de wordpress.org : son
    // installeur demande l'extension chargée, donc sans --skip-plugins.
    if ($gravityForms) {
        $commands[] = 'eval \'if (class_exists("GFForms")) { GFForms::install_translations(); }\' --skip-themes';
    }

    return $commands;
}

/**
 * Corps de deploy:language, dans {{release_or_current_path}} : la nouvelle release pendant un
 * déploiement, la release en ligne à la main. Chaque échec n'est qu'un avertissement : la
 * release garde les traductions déjà présentes (web/app/languages est d'ordinaire partagé).
 */
function languageUpdateRun(): void
{
    within('{{release_or_current_path}}', static function (): void {
        if (!test('{{bin/wp}} core is-installed --skip-plugins --skip-themes 2>/dev/null')) {
            warning('WordPress n\'est pas installé sur cet hôte : traductions ignorées.');

            return;
        }

        try {
            $locales = languageUpdateLocales();
        } catch (\Throwable $e) {
            warning('Traductions : langue du site illisible (' . $e->getMessage() . '), seules les mises à jour sont lancées.');
            $locales = [];
        }

        $gravityForms = test('{{bin/wp}} plugin is-active gravityforms --skip-plugins --skip-themes 2>/dev/null');
        $failed = 0;

        foreach (languageUpdateCommands($locales, $gravityForms) as $command) {
            try {
                transferExec(false, "{{bin/wp}} $command", ['timeout' => 900]);
            } catch (\Throwable $e) {
                $failed++;
                warning("Traductions : « $command » en échec (" . trim($e->getMessage()) . ').');
            }
        }

        $what = ($locales === [] ? 'mises à jour' : 'installées et mises à jour (' . implode(', ', $locales) . ')')
            . ($gravityForms ? ', Gravity Forms compris' : '');

        if ($failed === 0) {
            info("🌐 Traductions $what.");
        } else {
            warning("Traductions $what, avec $failed commande(s) en échec : le déploiement continue.");
        }
    });
}

desc('Installe et met à jour les traductions du cœur, des extensions et de Gravity Forms (langue du site, ou language_update_locales). Lancée par dep deploy avec language_update: true, également lançable à la main');
task('deploy:language', static function (): void {
    languageUpdateRun();
});

// Variante branchée sur le déploiement, inerte sans language_update ou si le deploy.php
// accroche déjà deploy:language.
task('deploy:language-update', static function (): void {
    if (!get('language_update')) {
        return;
    }

    if (($hook = transferDeployHook('deploy:language')) !== null) {
        warning("deploy:language est déjà accrochée à « $hook » par le deploy.php : le recipe ne la relance pas. Retirer cette accroche pour laisser le recipe la lancer.");

        return;
    }

    invoke('deploy:language');
})->hidden();

// deploy:success et non deploy:symlink : la question ne doit pas être posée tant que le
// verrou de déploiement est tenu, un Ctrl-C dessus laisserait le projet verrouillé.
// deploy:unlock est écarté pour une autre raison — c'est la commande qu'on lance à la
// main pour débloquer un déploiement. Voir CLAUDE.md pour le détail.
if (Deployer::get()->tasks->has('deploy:success')) {
    after('deploy:success', 'wp:update-db');
    // Après wp:update-db : le schéma est à jour quand le mu-plugin se charge.
    after('deploy:success', 'roles:status');
}

// Les `before` s'empilent en tête (array_unshift) : roles:check, déclarée en premier,
// passe donc APRÈS build:check. Toutes deux avant le verrou : une question posée ou un
// refus n'y laisse rien de verrouillé.
if (Deployer::get()->tasks->has('deploy')) {
    before('deploy', 'roles:check');
    before('deploy', 'build:check');
}

// Juste avant deploy:symlink : la base est encore celle de la release en ligne, et ni les
// routines de mise à jour des plugins (au premier chargement de la nouvelle release) ni
// wp:update-db n'ont tourné. Aucune question n'est posée, le verrou tenu ne pose donc pas
// de problème ; un échec d'export interrompt le déploiement avant la bascule.
if (Deployer::get()->tasks->has('deploy:symlink')) {
    // Déclarée en premier, donc lancée en dernier : les traductions chargent la nouvelle
    // release (et Gravity Forms) sur la base en ligne, une fois celle-ci sauvegardée.
    before('deploy:symlink', 'deploy:language-update');
    before('deploy:symlink', 'deploy:db-backup');
    // Un échec de la réinjection interrompt le déploiement avant la bascule : mettre en
    // ligne une préproduction sans protection serait une régression silencieuse.
    // Les `before` s'empilent en tête (array_unshift) : deploy:http-auth, déclarée après
    // deploy:db-backup, passe donc AVANT elle.
    before('deploy:symlink', 'deploy:http-auth');
    // Déclarée en dernier, donc lancée en premier : le build, long et local, échoue avant
    // toute autre écriture sur le serveur.
    before('deploy:symlink', 'deploy:assets-build');
}

// En cas d'échec, on supprime les répertoires temporaires de tous les environnements.
fail('db:pull', 'transfer:cleanup');
fail('uploads:pull', 'transfer:cleanup');
fail('db:push', 'transfer:cleanup');
fail('uploads:push', 'transfer:cleanup');
