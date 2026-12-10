<?php
/*
 * Build des assets : transferDeployHook, assetsBuildTheme, assetsBuildCheckRelative,
 * assetsBuildPackageManager, assetsBuildInstallCommand, assetsBuildScript, assetsBuildManifest,
 * assetsBuildDir, assetsBuildStepScript, assetsBuildStep, assetsBuildRun et les tâches
 * npm:install-and-build et deploy:assets-build. Les étapes longues sont exécutées pour de vrai, avec un
 * faux npm placé en tête du PATH ; les commandes distantes sont simulées.
 */

namespace Deployer;

use Deployer\Host\Host;

/** Thème fictif « sage » dans la racine du projet du cas : package.json, lockfiles éventuels. Rend son chemin. */
function assetsTheme(array $scripts = array('build' => 'vite build'), array $fichiers = array('package-lock.json' => '{}')): string
{
    $theme = getenv('DEPLOYER_ROOT') . '/web/app/themes/sage';
    mkdir($theme, 0777, true);
    file_put_contents("$theme/package.json", json_encode(array('name' => 'sage', 'scripts' => $scripts)));

    foreach ($fichiers as $nom => $contenu) {
        if (!is_dir(dirname("$theme/$nom"))) {
            mkdir(dirname("$theme/$nom"), 0777, true);
        }

        file_put_contents("$theme/$nom", $contenu);
    }

    Suite::$courant->set('theme', 'sage');

    return $theme;
}

/**
 * Faux npm en tête du PATH pour la durée de $fn : `npm ci` crée node_modules, `npm run <script>`
 * exécute $build (shell) dans le dossier courant. Rend le résultat de $fn.
 */
function assetsAvecNpm(string $build, callable $fn)
{
    $bin = dossierTemporaire();
    file_put_contents("$bin/npm", "#!/bin/sh\ncase \"\$1\" in\n  ci|install) mkdir -p node_modules/a node_modules/b; echo \"added 2 packages\" ;;\n  run) $build ;;\nesac\n");
    chmod("$bin/npm", 0755);
    $path = (string) getenv('PATH');
    putenv("PATH=$bin:$path");

    try {
        return $fn();
    } finally {
        putenv("PATH=$path");
    }
}

/** Build Vite réussi : public/build avec .vite/manifest.json. */
const ASSETS_BUILD_VITE = 'echo "transforming..."; mkdir -p public/build/.vite public/build/assets; echo "{}" > public/build/.vite/manifest.json; echo "x" > public/build/assets/app.js; echo "✓ built in 1.2s"';

cas('transferDeployHook : tâche accrochée dans l\'arbre de deploy, ou null', static function (): void {
    verifie('deploy:db-backup avant deploy:symlink', transferDeployHook('deploy:db-backup'), 'deploy:symlink');
    verifie('build:check avant deploy', transferDeployHook('build:check'), 'deploy');
    verifie('deploy:symlink dans le groupe deploy (ou deploy:publish)', in_array(transferDeployHook('deploy:symlink'), array('deploy', 'deploy:publish'), true), true);
    verifie('npm:install-and-build jamais accrochée par le recipe', transferDeployHook('npm:install-and-build'), null);
    verifie('deploy:language jamais accrochée par le recipe', transferDeployHook('deploy:language'), null);
    verifie('tâche inconnue', transferDeployHook('nexiste:pas'), null);
});

cas('assetsBuildTheme : clé theme, assets_build_path, package.json', static function (): void {
    $h = hote('sans-theme');
    leve('ni theme ni assets_build_path', static function () use ($h): void {
        dans($h, 'Deployer\assetsBuildTheme');
    }, \Throwable::class, "set('theme', '<dossier du thème>')");

    // Valeur calculée gardée en cache par hôte, comme dans Deployer : un autre hôte.
    $h = hote('avec-theme', array('theme' => 'sage'));
    leve('thème sans package.json', static function () use ($h): void {
        dans($h, 'Deployer\assetsBuildTheme');
    }, \Throwable::class, 'Pas de package.json dans web/app/themes/sage');

    $theme = assetsTheme();
    verifie('chemin relatif et absolu', dans(Suite::$courant, 'Deployer\assetsBuildTheme'), array('web/app/themes/sage', $theme));

    Suite::$courant->set('assets_build_path', '../ailleurs');
    leve('chemin qui remonte refusé', 'Deployer\assetsBuildTheme', \Throwable::class, 'Chemin « ../ailleurs » refusé pour assets_build_path');
});

cas('assetsBuildCheckRelative : absolu, vide, point, remontée', static function (): void {
    foreach (array('/srv/x', '', '.', './', 'a/../b', '..') as $chemin) {
        leve("« $chemin » refusé", static function () use ($chemin): void {
            assetsBuildCheckRelative($chemin, 'assets_build_dir');
        }, \Throwable::class, 'refusé pour assets_build_dir');
    }

    assetsBuildCheckRelative('public/build', 'assets_build_dir');
    assetsBuildCheckRelative('static/app/dist', 'assets_build_dir');
    vrai('chemins relatifs acceptés', true);
});

cas('assetsBuildPackageManager et assetsBuildInstallCommand : d\'après le lockfile, surcharge', static function (): void {
    $dossier = dossierTemporaire();
    verifie('sans lockfile : npm', assetsBuildPackageManager($dossier), array('npm', null));
    verifie('sans lockfile : npm install', assetsBuildInstallCommand('npm', null), 'npm install --no-audit --no-fund');

    file_put_contents("$dossier/yarn.lock", '');
    verifie('yarn', assetsBuildPackageManager($dossier), array('yarn', 'yarn.lock'));
    verifie('yarn : lockfile figé', assetsBuildInstallCommand('yarn', 'yarn.lock'), 'yarn install --frozen-lockfile');
    unlink("$dossier/yarn.lock");

    file_put_contents("$dossier/pnpm-lock.yaml", '');
    verifie('pnpm', assetsBuildPackageManager($dossier), array('pnpm', 'pnpm-lock.yaml'));
    verifie('pnpm : lockfile figé', assetsBuildInstallCommand('pnpm', 'pnpm-lock.yaml'), 'pnpm install --frozen-lockfile');

    file_put_contents("$dossier/package-lock.json", '{}');
    sortie();
    verifie('plusieurs : package-lock.json d\'abord', assetsBuildPackageManager($dossier), array('npm', 'package-lock.json'));
    contient('avertissement', sortie(), 'Plusieurs lockfiles dans le thème (package-lock.json, pnpm-lock.yaml) : package-lock.json retenu.');
    verifie('npm ci', assetsBuildInstallCommand('npm', 'package-lock.json'), 'npm ci --no-audit --no-fund');

    Suite::$courant->set('assets_build_install', 'npm install --legacy-peer-deps');
    verifie('surcharge', assetsBuildInstallCommand('npm', 'package-lock.json'), 'npm install --legacy-peer-deps');
    Suite::$courant->set('assets_build_install', '');
    verifie('surcharge vide : aucune installation', assetsBuildInstallCommand('npm', 'package-lock.json'), '');
});

cas('assetsBuildScript : build:production, puis production, puis build ; surcharge', static function (): void {
    $dossier = dossierTemporaire();
    $package = static function (array $scripts) use ($dossier): void {
        file_put_contents("$dossier/package.json", json_encode(array('scripts' => $scripts)));
    };

    $package(array('build' => 'vite build', 'production' => 'mix --production', 'build:production' => 'x'));
    verifie('build:production d\'abord', assetsBuildScript($dossier), 'build:production');
    $package(array('build' => 'vite build', 'production' => 'mix --production'));
    verifie('puis production', assetsBuildScript($dossier), 'production');
    $package(array('dev' => 'vite', 'build' => 'vite build'));
    verifie('puis build', assetsBuildScript($dossier), 'build');

    $package(array('dev' => 'vite'));
    leve('aucun script', static function () use ($dossier): void {
        assetsBuildScript($dossier);
    }, \Throwable::class, "régler set('assets_build_script', '<script>'), ou '' si le build est déjà fait");

    file_put_contents("$dossier/package.json", '{');
    leve('JSON invalide', static function () use ($dossier): void {
        assetsBuildScript($dossier);
    }, \Throwable::class, 'package.json du thème illisible');

    Suite::$courant->set('assets_build_script', 'build:staging');
    verifie('surcharge, sans lire package.json', assetsBuildScript($dossier), 'build:staging');
    Suite::$courant->set('assets_build_script', '');
    verifie('vide : build déjà fait', assetsBuildScript($dossier), '');
});

cas('assetsBuildManifest : dossier absent, vide, manifestes, aucun exigé', static function (): void {
    $dossier = dossierTemporaire();
    verifie('absent', assetsBuildManifest("$dossier/build"), null);
    mkdir("$dossier/build");
    verifie('vide', assetsBuildManifest("$dossier/build"), null);
    file_put_contents("$dossier/build/app.js", 'x');
    verifie('sans manifeste', assetsBuildManifest("$dossier/build"), null);
    mkdir("$dossier/build/.vite");
    file_put_contents("$dossier/build/.vite/manifest.json", '{}');
    verifie('manifeste de Vite 5', assetsBuildManifest("$dossier/build"), '.vite/manifest.json');
    file_put_contents("$dossier/build/manifest.json", '{}');
    verifie('plusieurs : le premier de assets_build_manifests', assetsBuildManifest("$dossier/build"), 'manifest.json');
    mkdir("$dossier/mix");
    file_put_contents("$dossier/mix/mix-manifest.json", '{}');
    verifie('manifeste de Laravel Mix', assetsBuildManifest("$dossier/mix"), 'mix-manifest.json');

    Suite::$courant->set('assets_build_manifests', array());
    verifie('aucun exigé : dossier non vide suffit', assetsBuildManifest("$dossier/build"), '');
    verifie('aucun exigé : vide refusé quand même', assetsBuildManifest("$dossier/rien"), null);
});

cas('assetsBuildDir : public/build par défaut, repli sur le seul dossier connu avec un manifeste', static function (): void {
    $theme = dossierTemporaire();
    mkdir("$theme/public/build/.vite", 0777, true);
    file_put_contents("$theme/public/build/.vite/manifest.json", '{}');
    verifie('public/build', assetsBuildDir($theme), 'public/build');

    $theme = dossierTemporaire();
    mkdir("$theme/dist");
    file_put_contents("$theme/dist/mix-manifest.json", '{}');
    mkdir("$theme/build");
    file_put_contents("$theme/build/vieux.js", 'x');
    verifie('dist, seul à porter un manifeste', assetsBuildDir($theme), 'dist');

    mkdir("$theme/static/app/dist", 0777, true);
    file_put_contents("$theme/static/app/dist/manifest.json", '{}');
    leve('plusieurs candidats', static function () use ($theme): void {
        assetsBuildDir($theme);
    }, \Throwable::class, "Plusieurs dossiers de build possibles (dist, static/app/dist). Rien n'a été envoyé ; régler set('assets_build_dir'");

    leve('aucun candidat', static function (): void {
        assetsBuildDir(dossierTemporaire());
    }, \Throwable::class, "Dossier du build introuvable : ni public/build, ni build, dist ou static/app/dist avec un manifeste. Rien n'a été envoyé ; régler set('assets_build_dir'");
});

cas('assetsBuildDir : garde-fou (vide, sans manifeste) et clé explicite sans recherche', static function (): void {
    $theme = dossierTemporaire();
    mkdir("$theme/public/build", 0777, true);
    leve('public/build vide', static function () use ($theme): void {
        assetsBuildDir($theme);
    }, \Throwable::class, 'Dossier du build public/build absent ou vide après le build');

    file_put_contents("$theme/public/build/app.js", 'x');
    leve('public/build sans manifeste', static function () use ($theme): void {
        assetsBuildDir($theme);
    }, \Throwable::class, 'Aucun manifeste (manifest.json, .vite/manifest.json, mix-manifest.json) dans le dossier du build public/build');

    mkdir("$theme/dist");
    file_put_contents("$theme/dist/manifest.json", '{}');
    Suite::$courant->set('assets_build_dir', 'dist/');
    verifie('clé explicite, même si public/build existe', assetsBuildDir($theme), 'dist');

    Suite::$courant->set('assets_build_dir', 'build');
    leve('clé explicite vers un dossier absent : pas de recherche', static function () use ($theme): void {
        assetsBuildDir($theme);
    }, \Throwable::class, 'Dossier du build build absent ou vide');

    Suite::$courant->set('assets_build_dir', '/var/www');
    leve('clé absolue refusée', static function () use ($theme): void {
        assetsBuildDir($theme);
    }, \Throwable::class, 'refusé pour assets_build_dir');
});

cas('assetsBuildStepScript : commande en fond, journal, terminal, code de sortie', static function (): void {
    $script = assetsBuildStepScript('/projet/thème', 'npm run build', '/tmp/journal', 'build', false);
    contient('dossier du thème', $script, "cd '/projet/thème' || exit 1");
    contient('sortie complète dans le journal', $script, "( npm run build ) </dev/null >'/tmp/journal' 2>&1 &");
    contient('code de sortie propagé', $script, 'wait "$dep_pid"');
    contient('terminal ouvert', $script, 'dep_tty=');
    contient('compteur sur une ligne', $script, ">&3\n");
    absent('pas de compteur de paquets', $script, 'node_modules');
    absent('aucun pipe sur la sortie de l\'outil', $script, 'npm run build |');
    contient('compteur de paquets à l\'installation', assetsBuildStepScript('/p', 'npm ci', '/tmp/j', 'installation', true), 'ls -A node_modules');
});

cas('assetsBuildStep : exécution réelle, terminal mis à jour, ligne effacée, bilan', static function (): void {
    Shell::$reel = true;
    $dossier = dossierTemporaire();
    $tty = dossierTemporaire() . '/tty';
    touch($tty);
    Suite::$courant->set('transfer_progress_tty', $tty);

    assetsBuildStep($dossier, 'mkdir -p node_modules/a node_modules/b; printf "\033[32mtransforming (12) src/app.js\033[0m\r"; sleep 2; echo "  45% building 3/7 modules"; sleep 2', 'installation', true);
    $ecrit = (string) file_get_contents($tty);
    contient('étape et temps écoulé', $ecrit, "\r      … installation 0:0");
    contient('compteur de paquets', $ecrit, '2 paquets');
    contient('pourcentage de l\'outil', $ecrit, '45% building 3/7 modules');
    contient('ligne après un \r, sans couleur', $ecrit, 'transforming (12) src/app.js');
    verifie('ligne effacée à la fin', substr($ecrit, -4), "\r\033[K");
    contient('bilan en lignes', sortie(), '✓ installation en 0:0');
    $journaux = glob(sys_get_temp_dir() . '/horizon-assets-*') ?: array();
    verifie('journal supprimé', array_filter($journaux, static fn(string $f): bool => filemtime($f) >= time() - 10), array());
});

/**
 * Lignes d'état écrites sur le terminal : [étape, temps, état] pour chaque mise à jour complète,
 * qui doit se terminer par l'effacement de fin de ligne puis le retour en colonne 0.
 *
 * @return array<int, array{0: string, 1: string, 2: string}>
 */
function assetsMisesAJour(string $ecrit): array
{
    preg_match_all('/\r      … (\S+) (\d+:\d{2})  ([^\r\033]*)\033\[K\r/', $ecrit, $m, PREG_SET_ORDER);

    return array_map(static fn(array $l): array => array($l[1], $l[2], $l[3]), $m);
}

cas('assetsBuildStep : ligne d\'état mise à jour chaque seconde, avec l\'étape en cours (exécution réelle)', static function (): void {
    Shell::$reel = true;
    $dossier = dossierTemporaire();
    $tty = dossierTemporaire() . '/tty';
    touch($tty);
    Suite::$courant->set('transfer_progress_tty', $tty);

    assetsBuildStep($dossier, 'for i in 1 2 3 4 5; do mkdir -p node_modules/p$i; echo "paquet $i"; sleep 1; done', 'installation', true);
    $installation = assetsMisesAJour((string) file_get_contents($tty));
    vrai('au moins 3 mises à jour pendant l\'installation (' . count($installation) . ')', count($installation) >= 3);
    verifie('toujours le libellé « installation »', array_values(array_unique(array_column($installation, 0))), array('installation'));
    vrai('temps écoulé qui avance', count(array_unique(array_column($installation, 1))) >= 3);
    vrai('dernière ligne de l\'outil qui change', count(array_unique(array_column($installation, 2))) >= 3);
    absent('première ligne après une seconde, pas à 0:00', (string) file_get_contents($tty), 'installation 0:00');
    verifie('ligne effacée à la fin', substr((string) file_get_contents($tty), -4), "\r\033[K");

    file_put_contents($tty, '');
    assetsBuildStep($dossier, 'for p in 25 50 75 100; do echo "  $p% building"; sleep 1; done', 'build', false);
    $build = assetsMisesAJour((string) file_get_contents($tty));
    vrai('au moins 2 mises à jour pendant le build (' . count($build) . ')', count($build) >= 2);
    verifie('libellé « build » seulement', array_values(array_unique(array_column($build, 0))), array('build'));
    contient('pourcentage de l\'outil', implode("\n", array_column($build, 2)), '% building');
    $sortie = sortie();
    contient('bilan de l\'installation', $sortie, '✓ installation en 0:0');
    contient('bilan du build', $sortie, '✓ build en 0:0');
});

cas('assetsBuildStep : vrai dep sous pseudo-terminal, lignes relayées jamais accolées à la ligne d\'état', static function (): void {
    $linux = disponible('script --version');

    if (!$linux && !disponible('script -q /dev/null true < /dev/null')) {
        saute('script (pseudo-terminal) absent');
    }

    $vendor = dirname(AUTOLOAD_TESTS);
    $racineDeployer = is_dir("$vendor/deployer/deployer/recipe") ? "$vendor/deployer/deployer" : dirname($vendor);
    $projet = dossierTemporaire();
    mkdir("$projet/theme");
    file_put_contents("$projet/deploy.php", '<?php
namespace Deployer;
require "recipe/common.php";
require_once ' . var_export(RECIPE_TESTE, true) . ';
localhost("x")->set("deploy_path", __DIR__ . "/srv");
task("essai", function () {
    info("avant l\'installation");
    assetsBuildStep(__DIR__ . "/theme", "for i in 1 2 3 4 5; do mkdir -p node_modules/p\$i; echo paquet \$i; sleep 1; done", "installation", true);
    assetsBuildStep(__DIR__ . "/theme", "for p in 25 50 75 100; do echo \"\$p% building\"; sleep 1; done", "build", false);
    info("fin");
});
');
    $capture = "$projet/terminal.log";
    $dep = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$racineDeployer/bin/dep") . ' essai -f deploy.php';
    $commande = $linux
        ? 'script -q -c ' . escapeshellarg($dep) . ' ' . escapeshellarg($capture)
        : 'script -q ' . escapeshellarg($capture) . ' ' . $dep;
    Shell::bash('cd ' . escapeshellarg($projet) . ' && TERM=xterm-256color ' . $commande . ' < /dev/null > /dev/null 2>&1');

    $ecrit = (string) file_get_contents($capture);
    $mises = assetsMisesAJour($ecrit);
    $etapes = array_count_values(array_column($mises, 0));
    vrai('plusieurs mises à jour de l\'installation (' . ($etapes['installation'] ?? 0) . ')', ($etapes['installation'] ?? 0) >= 3);
    vrai('plusieurs mises à jour du build (' . ($etapes['build'] ?? 0) . ')', ($etapes['build'] ?? 0) >= 2);
    contient('bilan de l\'installation relayé', $ecrit, '✓ installation en');
    contient('bilan du build relayé', $ecrit, '✓ build en');

    $accolees = array_filter(preg_split('/[\r\n]/', $ecrit) ?: array(), static fn(string $segment): bool => strpos($segment, '… ') !== false && strpos($segment, 'info') !== false);
    verifie('aucune ligne info accolée à une ligne d\'état', array_values($accolees), array());
});

cas('assetsBuildStep : échec, sortie complète affichée puis erreur', static function (): void {
    Shell::$reel = true;
    $dossier = dossierTemporaire();

    leve('échec propagé', static function () use ($dossier): void {
        assetsBuildStep($dossier, 'echo "ligne 1"; echo "ERR! Missing script: build" >&2; exit 3', 'build');
    }, \Throwable::class, 'build en échec (« echo "ligne 1"');
    $sortie = sortie();
    contient('sortie standard', $sortie, 'ligne 1');
    contient('erreur de l\'outil, en entier', $sortie, 'ERR! Missing script: build');
    absent('pas de bilan de réussite', $sortie, '✓ build');
});

cas('assetsBuildStep : sans terminal, une ligne toutes les 15 s seulement', static function (): void {
    Shell::$reel = true;
    assetsBuildStep(dossierTemporaire(), 'echo rapide', 'build');
    $sortie = sortie();
    absent('rien avant 15 s', $sortie, '… build');
    contient('bilan', $sortie, '✓ build en 0:0');
});

/** Hôte distant fictif avec une release, et réponses des commandes distantes et de rsync. */
function assetsHote(): Host
{
    $h = hote('staging', array('release_path' => '/srv/staging/releases/7', 'theme' => 'sage'));
    Shell::quand('/^mkdir -p \'\/srv\//', '', $h->getAlias());
    Shell::quand('/tar -xzf/', '', $h->getAlias());
    Shell::quand('/--info=progress2/', 'Number of regular files transferred: 1');

    return $h;
}

cas('assetsBuildRun : npm ci, build, contrôle, archive vérifiée, envoi, extraction, droits', static function (): void {
    if (!disponible('tar --version')) {
        saute('tar absent');
    }

    Shell::$reel = true;
    $theme = assetsTheme(array('build' => 'vite build', 'production' => 'mix'));
    $h = assetsHote();

    assetsAvecNpm(ASSETS_BUILD_VITE, static function () use ($h): void {
        dans($h, static function () use ($h): void {
            assetsBuildRun($h);
        });
    });

    $sortie = sortie();
    contient('installation d\'après le lockfile', $sortie, 'Installation des dépendances du thème (npm ci --no-audit --no-fund)');
    contient('script production avant build', $sortie, "Build des assets (npm run 'production')");
    vrai('node_modules installé', is_dir("$theme/node_modules/a"));
    $archive = uneCommande('archive créée puis vérifiée', "#tar -czf '[^']+/\\.dep/transfer/assets-staging[^']*\\.tar\\.gz' -C '" . preg_quote($theme, '#') . "/public/build' \\. && tar -tzf #");
    $distant = '/srv/staging/releases/7/web/app/themes/sage/public/build';
    uneCommande('dossier distant créé', '#^mkdir -p ' . preg_quote("'$distant'", '#') . '$#');
    $rsync = uneCommande('envoi par rsync, avec progression', '#--info=progress2#');
    verifie('rsync lancé en local', $rsync['env'] ?? null, 'local');
    contient('vers la release', $rsync['commande'] ?? '', ":$distant/assets-staging-");
    $extraction = uneCommande('extraction, archive distante supprimée même en échec', "#^cd '" . preg_quote($distant, '#') . "' && \\{ tar -xzf 'assets-staging-[^']+'; dep_rc=\\$\\?; rm -f #");
    contient('droits 755 et 644', $extraction['commande'] ?? '', "find '$distant' -type d -exec chmod 755 {} + && find '$distant' -type f -exec chmod 644 {} +");
    verifie('archive locale supprimée', glob(getenv('DEPLOYER_ROOT') . '/.dep/transfer/*.tar.gz') ?: array(), array());
    contient('fin', $sortie, 'Assets du thème envoyés dans la release (web/app/themes/sage/public/build)');
});

cas('assetsBuildRun : build en échec ou dossier introuvable, rien n\'est écrit sur le serveur', static function (): void {
    Shell::$reel = true;
    assetsTheme();
    $h = assetsHote();

    leve('build en échec', static function () use ($h): void {
        assetsAvecNpm('echo "error during build: Could not resolve ./app" >&2; exit 1', static function () use ($h): void {
            dans($h, static function () use ($h): void {
                assetsBuildRun($h);
            });
        });
    }, \Throwable::class, 'build en échec');
    contient('erreur de Vite visible', sortie(), 'Could not resolve ./app');
    verifie('aucune commande distante', Shell::commandes($h->getAlias()), array());

    leve('build sans manifeste', static function () use ($h): void {
        assetsAvecNpm('mkdir -p public/build; echo x > public/build/app.js', static function () use ($h): void {
            dans($h, static function () use ($h): void {
                assetsBuildRun($h);
            });
        });
    }, \Throwable::class, 'Aucun manifeste');
    verifie('toujours aucune commande distante', Shell::commandes($h->getAlias()), array());
    aucuneCommande('aucune archive', '/tar -czf/');
});

cas('assetsBuildRun : build déjà fait, sans installation ni droits, dossier explicite', static function (): void {
    Shell::$reel = true;
    $theme = assetsTheme(array('dev' => 'vite'), array('static/app/dist/manifest.json' => '{}'));
    $h = assetsHote();
    $h->set('assets_build_install', '');
    $h->set('assets_build_script', '');
    $h->set('assets_build_dir', 'static/app/dist');
    $h->set('assets_build_chmod', false);

    dans($h, static function () use ($h): void {
        assetsBuildRun($h);
    });
    $sortie = sortie();
    absent('pas d\'installation', $sortie, 'Installation des dépendances');
    contient('build seulement vérifié', $sortie, 'Build déjà fait (assets_build_script vide) : seulement vérifié.');
    $extraction = uneCommande('extraction dans le dossier explicite', "#^cd '/srv/staging/releases/7/web/app/themes/sage/static/app/dist' #");
    absent('pas de chmod', $extraction['commande'] ?? '', 'chmod');
    vrai('build local intact', is_file("$theme/static/app/dist/manifest.json"));
});

cas('deploy:assets-build : inerte par défaut, invoque npm:install-and-build sur activation', static function (): void {
    tache('deploy:assets-build', hote('staging'));
    verifie('par défaut : aucune commande', Shell::commandes(), array());
    verifie('par défaut : rien d\'affiché', sortie(), '');

    $h = hote('staging', array('assets_build' => true, 'build_check' => false));
    leve('activée : la tâche du recipe tourne (et réclame le thème)', static function () use ($h): void {
        tache('deploy:assets-build', $h);
    }, \Throwable::class, "set('theme', '<dossier du thème>')");
    contient('build_check désactivé signalé', sortie(), 'build_check est désactivé');
});

cas('projet non migré : sa tâche et son accroche restent seules, aucune double exécution (Deployer réel, autre processus)', static function (): void {
    // Deux deploy.php types, chargés après recipe/common.php + recipe/wordpress.php et le recipe.
    $entete = '<?php
namespace Deployer;
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
require ' . var_export(AUTOLOAD_TESTS, true) . ';
new Deployer(new \Symfony\Component\Console\Application());
require "recipe/common.php";
require_once ' . var_export(RECIPE_TESTE, true) . ';
';
    $bilan = '
$d = Deployer::get();
$noms = array_map(function ($t) { return $t->getName(); }, $d->scriptManager->getTasks("deploy"));
$compte = array_count_values($noms);
echo json_encode(array(
    "npm" => $compte["npm:install-and-build"] ?? 0,
    "langue" => $compte["deploy:language"] ?? 0,
    "accroche_build" => transferDeployHook("npm:install-and-build"),
    "accroche_langue" => transferDeployHook("deploy:language"),
    "symlink" => $d->tasks->get("deploy:symlink")->getBefore(),
    "projet" => $d->tasks->get("npm:install-and-build")->run(new Task\Context(localhost("x"))) ?? ($GLOBALS["corps"] ?? null),
));
';
    $nonMigre = $entete . '
task("npm:install-and-build", function () { $GLOBALS["corps"] = "projet"; });
task("deploy:language", function () {});
before("deploy:symlink", "npm:install-and-build");
after("npm:install-and-build", "deploy:language");
' . $bilan;
    $migre = $entete . '
set("assets_build", true);
set("language_update", true);
' . str_replace('"projet" => $d->tasks->get("npm:install-and-build")->run(new Task\Context(localhost("x"))) ?? ($GLOBALS["corps"] ?? null),', '', $bilan);

    $vendor = dirname(AUTOLOAD_TESTS);
    $racineDeployer = is_dir("$vendor/deployer/deployer/recipe") ? "$vendor/deployer/deployer" : dirname($vendor);
    $lancer = static function (string $code) use ($racineDeployer): array {
        $fichier = dossierTemporaire() . '/deploy.php';
        file_put_contents($fichier, $code);

        return (array) json_decode(Shell::bash('cd ' . escapeshellarg($racineDeployer) . ' && ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($fichier)), true);
    };

    $resultat = $lancer($nonMigre);
    verifie('non migré : build une seule fois', $resultat['npm'] ?? null, 1);
    verifie('non migré : traductions une seule fois', $resultat['langue'] ?? null, 1);
    verifie('non migré : accroche du projet trouvée', $resultat['accroche_build'] ?? null, 'deploy:symlink');
    verifie('non migré : deploy:language après le build du projet', $resultat['accroche_langue'] ?? null, 'npm:install-and-build');
    verifie('non migré : accroches du recipe en plus, inertes', $resultat['symlink'] ?? null, array('npm:install-and-build', 'deploy:assets-build', 'deploy:http-auth', 'deploy:db-backup', 'deploy:language-update'));
    verifie('non migré : son corps remplace celui du recipe', $resultat['projet'] ?? null, 'projet');

    $resultat = $lancer($migre);
    verifie('migré : aucune accroche directe (invoquées par le recipe)', array_intersect_key($resultat, array_flip(array('npm', 'langue', 'accroche_build', 'accroche_langue'))), array('npm' => 0, 'langue' => 0, 'accroche_build' => null, 'accroche_langue' => null));
    verifie('migré : ordre avant deploy:symlink', $resultat['symlink'] ?? null, array('deploy:assets-build', 'deploy:http-auth', 'deploy:db-backup', 'deploy:language-update'));

    // Clés activées sans retirer les accroches du projet : le recipe ne relance rien.
    $moitie = $entete . '
set("assets_build", true);
set("language_update", true);
$GLOBALS["lances"] = array();
task("npm:install-and-build", function () { $GLOBALS["lances"][] = "npm"; });
task("deploy:language", function () { $GLOBALS["lances"][] = "langue"; });
before("deploy:symlink", "npm:install-and-build");
after("npm:install-and-build", "deploy:language");
$sortie = new \Symfony\Component\Console\Output\BufferedOutput();
Deployer::get()["output"] = function () use ($sortie) { return $sortie; };
$contexte = new Task\Context(localhost("x"));
Deployer::get()->tasks->get("deploy:assets-build")->run($contexte);
Deployer::get()->tasks->get("deploy:language-update")->run($contexte);
echo json_encode(array("lances" => $GLOBALS["lances"], "sortie" => $sortie->fetch()));
';
    $resultat = $lancer($moitie);
    verifie('activé avec les accroches du projet : rien relancé', $resultat['lances'] ?? null, array());
    contient('build : avertissement', (string) ($resultat['sortie'] ?? ''), 'npm:install-and-build est déjà accrochée à « deploy:symlink » par le deploy.php : le recipe ne la relance pas.');
    contient('traductions : avertissement', (string) ($resultat['sortie'] ?? ''), 'deploy:language est déjà accrochée à « npm:install-and-build » par le deploy.php');
});
