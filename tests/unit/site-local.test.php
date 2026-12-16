<?php
/*
 * Site local déclaré par hôte : transfer_local_env, transfer_local_uploads_path, contrôle de la base
 * et de l'URL avant écriture, et les quatre tâches de transfert qui en dépendent.
 */

namespace Deployer;

/** Variables locales de la marque B, telles qu'un inventaire les déclare. */
function siteLocalVariables(): array
{
    return array('WP_ENV' => 'marque-b', 'WP_HOME' => 'https://marque-b.ddev.site', 'DB_NAME' => 'marque_b');
}

cas('transferWpBin : aucune variable sans hôte de référence ni réglage', static function (): void {
    verifie('sans hôte de référence', transferWpBin(null), '{{bin/wp_local}}');

    transferUseLocalSite(hote('marque-a'));
    verifie('hôte sans réglage', transferWpBin(null), '{{bin/wp_local}}');
    verifie('aucune commande', Shell::commandes(), array());
});

cas('transferWpBin : variables de l\'hôte de référence, en local seulement', static function (): void {
    $hote = hote('marque-b', array('transfer_local_env' => array('WP_ENV' => 'marque-b', 'DB_NAME' => 'marque_b')));
    transferUseLocalSite($hote);

    verifie('local', transferWpBin(null), "env WP_ENV='marque-b' DB_NAME='marque_b' {{bin/wp_local}}");
    verifie('distant', transferWpBin($hote), '{{bin/wp}}');

    transferUseLocalSite(hote('marque-a'));
    verifie('rien ne reste de l\'hôte précédent', transferWpBin(null), '{{bin/wp_local}}');
});

cas('transferLocalEnv : valeurs converties et échappées', static function (): void {
    transferUseLocalSite(hote('marque-b', array('transfer_local_env' => array('OUI' => true, 'NON' => false, 'PORT' => 3306, 'VIDE' => ''))));
    verifie('scalaires', transferLocalEnv(), array('OUI' => 'true', 'NON' => 'false', 'PORT' => '3306', 'VIDE' => ''));

    $valeur = 'l\'été $HOME "x" `id`';
    transferUseLocalSite(hote('marque-b', array('transfer_local_env' => array('X' => $valeur))));
    verifie('transmise telle quelle par bash', Shell::bash(transferLocalEnvPrefix() . 'sh -c \'printf %s "$X"\''), $valeur);
});

cas('transferUseLocalSite : réglages refusés dès le début de la tâche', static function (): void {
    $refuses = array(
        'tiret' => array('DB-NAME' => 'x'),
        'chiffre initial' => array('1X' => 'x'),
        'espace' => array('A B' => 'x'),
        'saut de ligne final' => array("A\n" => 'x'),
        'liste' => array('DB_NAME=x'),
        'valeur nulle' => array('DB_NAME' => null),
        'valeur tableau' => array('DB_NAME' => array('x')),
        'placeholder' => array('DB_NAME' => '{{inconnu'),
        'chaîne' => 'DB_NAME=x',
    );

    foreach ($refuses as $libelle => $reglage) {
        $hote = hote('marque-b', array('transfer_local_env' => $reglage));
        leve($libelle, static function () use ($hote): void {
            transferUseLocalSite($hote);
        }, \InvalidArgumentException::class, 'transfer_local_env');
    }
});

/** Hôte de référence de la marque B, et ce que WP-CLI lit en local. */
function siteLocalLu(string $base, string $url, ?array $variables = null): void
{
    transferUseLocalSite(hote('marque-b', array('transfer_local_env' => $variables ?? siteLocalVariables())));
    Shell::quand('/config get DB_NAME/', "Deprecated: bruit\n$base\n", 'local');
    Shell::quand('/config get WP_HOME/', $url, 'local');
}

cas('transferCheckLocalSite : inerte sans variables', static function (): void {
    transferUseLocalSite(hote('marque-a'));
    transferCheckLocalSite();
    verifie('aucune commande', Shell::commandes(), array());
    verifie('aucune sortie', sortie(), '');
});

cas('transferCheckLocalSite : site conforme, base et URL affichées', static function (): void {
    siteLocalLu('marque_b', 'https://marque-b.ddev.site/');
    transferCheckLocalSite();
    $sortie = sortie();
    contient('base lue', $sortie, 'marque_b');
    contient('URL lue, slash final toléré', $sortie, 'https://marque-b.ddev.site/');
    $sonde = uneCommande('base interrogée', '/db query /');
    contient('avec les variables', $sonde['commande'] ?? '', "DB_NAME='marque_b' wp db query 'SELECT 1'");
    contient('sans code du projet', $sonde['commande'] ?? '', '--skip-plugins --skip-themes');
});

cas('transferCheckLocalSite : autre base que celle déclarée', static function (): void {
    siteLocalLu('db', 'https://marque-b.ddev.site');
    $e = leve('arrêt', static function (): void {
        transferCheckLocalSite();
    }, \RuntimeException::class, 'marque_b');
    contient('base lue citée', $e ? $e->getMessage() : '', '« db »');
    contient('cause possible', $e ? $e->getMessage() : '', 'DATABASE_URL');
    aucuneCommande('base jamais touchée', '/ db /');
});

cas('transferCheckLocalSite : autre URL que celle déclarée', static function (): void {
    siteLocalLu('marque_b', 'https://marque-a.ddev.site');
    leve('arrêt', static function (): void {
        transferCheckLocalSite();
    }, \RuntimeException::class, 'https://marque-a.ddev.site');
    aucuneCommande('base jamais touchée', '/ db /');
});

cas('transferCheckLocalSite : valeur déclarée illisible', static function (): void {
    transferUseLocalSite(hote('marque-b', array('transfer_local_env' => siteLocalVariables())));
    Shell::quand('/config get DB_NAME/', new \RuntimeException('wp-config.php introuvable'));
    leve('arrêt', static function (): void {
        transferCheckLocalSite();
    }, \RuntimeException::class, 'wp-config.php introuvable');
    aucuneCommande('base jamais touchée', '/ db /');
});

cas('transferCheckLocalSite : base absente, jamais créée', static function (): void {
    siteLocalLu('marque_b', 'https://marque-b.ddev.site');
    Shell::quand('/db query /', new \RuntimeException("ERROR 1049 (42000): Unknown database 'marque_b'"));
    $e = leve('arrêt', static function (): void {
        transferCheckLocalSite();
    }, \RuntimeException::class, 'Unknown database');
    $message = $e ? $e->getMessage() : '';
    contient('rien de modifié', $message, "rien n'a été modifié");
    contient('commande de création', $message, 'ddev mysql -uroot -proot -e "CREATE DATABASE marque_b; GRANT ALL ON marque_b.* TO \'db\'@\'%\';"');
    aucuneCommande('aucune création', '/CREATE DATABASE/');
});

cas('transferCheckLocalSite : pas de commande de création hors DDEV ou pour un nom inhabituel', static function (): void {
    foreach (array(array('marque_b', ''), array('marque-b', 'ddev exec ')) as $essai) {
        Shell::reinitialiser();
        Suite::$courant->set('transfer_local_prefix', $essai[1]);
        siteLocalLu($essai[0], 'https://marque-b.ddev.site', array('DB_NAME' => $essai[0]));
        Shell::quand('/db query /', new \RuntimeException('Unknown database'));
        $e = leve('arrêt', static function (): void {
            transferCheckLocalSite();
        }, \RuntimeException::class);
        absent('aucune suggestion', $e ? $e->getMessage() : 'CREATE DATABASE', 'CREATE DATABASE');
    }
});

cas('transferCheckLocalSite : DB_NAME non déclaré, avertissement', static function (): void {
    siteLocalLu('db', 'https://marque-b.ddev.site', array('WP_HOME' => 'https://marque-b.ddev.site'));
    transferCheckLocalSite();
    contient('base par défaut nommée', sortie(), 'DB_NAME n\'est pas déclaré dans transfer_local_env : la base locale visée est « db ».');
});

/**
 * Marque A (site par défaut) et marque B (variables et uploads locaux), en hôtes localhost() avec
 * WordPress installé. $base : base que WP-CLI lit en local.
 *
 * @return array{0: Host\Host, 1: Host\Host}
 */
function siteLocalMarques(string $base = 'marque_b', array $config = array()): array
{
    $a = hoteLocal('marque-a');
    $b = hoteLocal('marque-b', $config + array(
        'transfer_local_env' => siteLocalVariables(),
        'transfer_local_uploads_path' => 'web/app/uploads-marque-b',
    ));

    Shell::quand('/core is-installed/', '+dep-installed');
    Shell::quand('/cmd-dump/', '1');
    Shell::quand('/config get WP_HOME/', 'https://a.test', $a->getAlias());
    Shell::quand('/config get WP_HOME/', 'https://b.test', $b->getAlias());
    Shell::quand("/WP_HOME='https:\\/\\/marque-b\\.ddev\\.site'.* config get WP_HOME/", 'https://marque-b.ddev.site', 'local');
    Shell::quand('/config get WP_HOME/', 'https://marque-a.ddev.site', 'local');
    Shell::quand('/config get DB_NAME/', $base, 'local');
    Shell::quand('/config get DB_NAME/', 'distante');
    Shell::quand('/^du /', '1M');
    Shell::quand('/command -v wp/', '+true');

    return array($a, $b);
}

/** Commandes WP-CLI locales, sans la recherche du binaire. */
function siteLocalWp(): array
{
    return array_values(array_filter(Shell::commandes('local'), static function (string $commande): bool {
        return preg_match('/\bwp (db|config|core|cli|search-replace|option|post|acorn) /', $commande) === 1;
    }));
}

cas('db:pull : tout le local vise le site de l\'hôte', static function (): void {
    list(, $b) = siteLocalMarques('marque_b', array('transfer_before_import' => array('acorn avant'), 'transfer_after_import' => array('acorn apres')));
    entree(array(), true, array('y', 'y'));
    tache('db:pull', $b);

    $commandes = siteLocalWp();
    $texte = implode("\n", $commandes);
    foreach (array('db clean', 'db import', 'config get DB_NAME', 'acorn avant', 'acorn apres') as $attendue) {
        contient($attendue, $texte, 'wp ' . $attendue);
    }
    verifie('aucune commande sans les variables', array_values(array_filter($commandes, static function (string $c): bool {
        return substr_count($c, "DB_NAME='marque_b' wp ") !== preg_match_all('/\bwp (db|config|core|cli|search-replace|option|post|acorn) /', $c);
    })), array());
    contient('réécriture vers l\'URL de la marque', $texte, "search-replace 'https://b.test' 'https://marque-b.ddev.site'");
    contient('site annoncé', sortie(), 'base marque_b, URL https://marque-b.ddev.site');

    foreach (Shell::commandes($b->getAlias()) as $commande) {
        absent('rien sur la source', $commande, 'env WP_ENV');
    }
});

cas('db:pull : commandes manuelles avec les variables', static function (): void {
    list(, $b) = siteLocalMarques();
    $prefixe = "env WP_ENV='marque-b' WP_HOME='https://marque-b.ddev.site' DB_NAME='marque_b' wp ";

    tache('db:pull', $b);
    contient('import manuel', sortie(), '.sql.gz | ddev exec ' . $prefixe . 'db import -');

    entree(array(), true, array('y', 'n'));
    tache('db:pull', $b);
    contient('réécriture manuelle', sortie(), 'ddev exec ' . $prefixe . 'search-replace');
});

cas('transferSearchReplace : URL inconnue, commande générique avec les variables', static function (): void {
    list(, $b) = siteLocalMarques();
    transferUseLocalSite($b);
    transferSearchReplace(null, null, 'https://marque-b.ddev.site');
    contient('avec variables', sortie(), "DB_NAME='marque_b' wp search-replace ANCIENNE_URL NOUVELLE_URL");

    transferUseLocalSite(null);
    transferSearchReplace(null, null, 'https://marque-b.ddev.site');
    contient('sans variables, inchangée', sortie(), 'À lancer à la main : wp search-replace ANCIENNE_URL');
});

cas('db:pull : autre base lue, arrêt avant l\'import', static function (): void {
    list(, $b) = siteLocalMarques('db');
    entree(array(), true, array('y', 'y'));
    leve('arrêt', static function () use ($b): void {
        tache('db:pull', $b);
    }, \RuntimeException::class, 'Site local inattendu');
    aucuneCommande('base intacte', '/db (clean|import)/');
    contient('dump conservé et annoncé', sortie(), 'Dump récupéré');
    aucuneCommande('dump non supprimé', '/^rm -f /');
});

cas('db:push depuis le local : réglages de --to, pas de l\'hôte courant', static function (): void {
    list($a, $b) = siteLocalMarques();
    entree(array('from' => 'local', 'to' => $b->getAlias()), true, array('y', 'n'));
    tache('db:push', $a);
    $export = Shell::appel('/db export .*\/db\.sql/');
    verifie('export local', $export['env'] ?? null, 'local');
    contient('base de la marque B', $export['commande'] ?? '', "DB_NAME='marque_b' wp db export");
    contient('réécriture depuis l\'URL locale de la marque', sortie(), "wp search-replace 'https://marque-b.ddev.site' 'https://b.test'");
});

cas('db:push depuis le local : autre base lue, arrêt avant toute question', static function (): void {
    list($a, $b) = siteLocalMarques('db');
    entree(array('from' => 'local', 'to' => $b->getAlias()), true, array('y', 'y'));
    leve('arrêt', static function () use ($a): void {
        tache('db:push', $a);
    }, \RuntimeException::class, 'Site local inattendu');
    aucuneCommande('aucun export ni import', '/db (export|clean|import)/');
    absent('aucune question', sortie(), 'Écraser les données');
});

cas('db:push entre deux hôtes distants : variables ignorées', static function (): void {
    list($a, $b) = siteLocalMarques('db');
    entree(array('from' => $a->getAlias(), 'to' => $b->getAlias()), true, array('y', 'y'));
    tache('db:push', $b);
    vrai('import fait', Shell::appel('/db import/') !== null);
    aucuneCommande('aucune variable', '/env WP_ENV/');
});

/** Hôte de la marque B dont les uploads distants existent. */
function siteLocalUploads(): Host\Host
{
    list(, $b) = siteLocalMarques();
    Shell::quand('/^if \[ -d /', '+true');
    Shell::quand('/readlink -f/', '/srv/b/shared/uploads', $b->getAlias());
    Shell::quand('/find .* \| wc -l/', '12');

    return $b;
}

cas('transferLocalUploads : dossier de l\'hôte, sinon uploads_path', static function (): void {
    verifie('par défaut', transferLocalUploads(), 'web/app/uploads');

    Suite::$courant->set('uploads_path', 'wp-content/uploads');
    verifie('uploads_path du projet', transferLocalUploads(), 'wp-content/uploads');

    transferUseLocalSite(hote('marque-b', array('transfer_local_uploads_path' => 'web/app/uploads-marque-b/')));
    verifie('dossier de l\'hôte, sans slash final', transferLocalUploads(), 'web/app/uploads-marque-b');

    foreach (array('/tmp/x', 'web/../../x', '..', '/', '.', './', './.') as $chemin) {
        transferUseLocalSite(hote('marque-b', array('transfer_local_uploads_path' => $chemin)));
        leve($chemin, static function (): void {
            transferLocalUploads();
        }, \InvalidArgumentException::class, 'transfer_local_uploads_path');
    }
});

cas('uploads:pull : archive extraite dans le dossier de la marque', static function (): void {
    $b = siteLocalUploads();
    $racine = (string) getenv('DEPLOYER_ROOT');
    entree(array(), true, array('y', 'y'));
    tache('uploads:pull', $b);

    $test = Shell::appel('/^if \[ -d /');
    contient('distant : uploads_path', $test['commande'] ?? '', "/current/web/app/uploads'");
    uneCommande('dossier créé', '#^mkdir -p \'' . preg_quote($racine, '#') . '/web/app/uploads-marque-b\'$#');
    contient('extraction', Shell::appel('/^tar -xzf/')['commande'] ?? '', "-C '$racine/web/app/uploads-marque-b'");
    contient('message', sortie(), 'Uploads récupérés dans ./web/app/uploads-marque-b');
});

cas('uploads:pull -n : extraction manuelle dans le dossier de la marque', static function (): void {
    tache('uploads:pull', siteLocalUploads());
    contient('commande', sortie(), 'mkdir -p web/app/uploads-marque-b && tar -xzf uploads-');
});

cas('uploads:pull : extraction réelle dans un dossier absent', static function (): void {
    $racine = (string) getenv('DEPLOYER_ROOT');
    $deploy = dossierTemporaire();
    mkdir("$deploy/current/web/app/uploads/2024", 0777, true);
    file_put_contents("$deploy/current/web/app/uploads/2024/a.jpg", 'a');
    $b = hoteLocal('marque-b', array('deploy_path' => $deploy, 'transfer_local_uploads_path' => 'web/app/uploads-marque-b'));
    // Archive récente déjà là : le transfert rsync n'est pas en jeu ici.
    Shell::bash('tar -czf ' . escapeshellarg("$racine/uploads-" . $b->getAlias() . '-20260101-000000.tar.gz') . ' -C ' . escapeshellarg("$deploy/current/web/app/uploads") . ' .');
    Shell::$reel = true;
    entree(array(), true, array('y', 'y'));
    tache('uploads:pull', $b);
    verifie('fichier extrait', is_file("$racine/web/app/uploads-marque-b/2024/a.jpg"), true);
    verifie('dossier par défaut intact', is_dir("$racine/web/app/uploads"), false);
});

cas('uploads:pull --minimal : dossier de la marque', static function (): void {
    $b = siteLocalUploads();
    Shell::quand('/--dry-run/', '   → 4 fichier(s) à transférer, 0 à supprimer à la destination.', 'local');
    entree(array('minimal' => true), true, array('y'));
    tache('uploads:pull', $b);
    $rsync = uneCommande('rsync', '/^set -o pipefail\nrsync .*--max-size=1M/');
    contient('source et destination', $rsync['commande'] ?? '', "'/srv/b/shared/uploads/' '" . getenv('DEPLOYER_ROOT') . "/web/app/uploads-marque-b/'");
});

cas('uploads:pull --favicon-only : base et dossier de la marque', static function (): void {
    $b = siteLocalUploads();
    Shell::quand("/DB_NAME='marque_b' wp option get site_icon/", '5', 'local');
    Shell::quand("/DB_NAME='marque_b' wp post meta get 5 _wp_attached_file/", 'icone.png', 'local');
    Shell::quand('/^ls -1 /', '/srv/b/shared/uploads/icone.png');
    entree(array('favicon-only' => true), true, array('y'));
    tache('uploads:pull', $b);
    contient('rsync', Shell::appel('/rsync /')['commande'] ?? '', "'/srv/b/shared/uploads/' '" . getenv('DEPLOYER_ROOT') . "/web/app/uploads-marque-b/'");
});

cas('uploads:push depuis le local : dossier de la marque visée par --to', static function (): void {
    $b = siteLocalUploads();
    Shell::quand('/--dry-run/', '   → 2 fichier(s) à transférer, 0 à supprimer à la destination.');
    entree(array('from' => 'local', 'to' => $b->getAlias(), 'strategy' => 'merge'), true, array('y'));
    tache('uploads:push', Suite::$courant);
    contient('source et destination', Shell::appel('/--info=progress2/')['commande'] ?? '', "'" . getenv('DEPLOYER_ROOT') . "/web/app/uploads-marque-b/' '/srv/b/shared/uploads/'");
});

cas('uploads:push --strategy=mirror : dossier local absent, distant intact', static function (): void {
    list(, $b) = siteLocalMarques();
    Shell::quand('/^if \[ -d .*uploads-marque-b/', '', 'local');
    Shell::quand('/^if \[ -d /', '+true');
    entree(array('from' => 'local', 'to' => $b->getAlias(), 'strategy' => 'mirror'), true, array('y'));
    leve('arrêt', static function (): void {
        tache('uploads:push', Suite::$courant);
    }, \RuntimeException::class, 'uploads-marque-b');
    aucuneCommande('aucune synchronisation', '/rsync|^mkdir/');
});

cas('uploads:push entre deux hôtes distants : dossier local ignoré', static function (): void {
    list($a, $b) = siteLocalMarques();
    Shell::quand('/^if \[ -d /', '+true');
    Shell::quand('/--dry-run/', '   → 2 fichier(s) à transférer, 0 à supprimer à la destination.');
    entree(array('from' => $a->getAlias(), 'to' => $b->getAlias(), 'strategy' => 'merge'));
    tache('uploads:push', $b);
    aucuneCommande('dossier de la marque jamais utilisé', '/uploads-marque-b/');
});

cas('db:pull : hôte sans variables à côté d\'un hôte qui en a, site par défaut annoncé avant la question', static function (): void {
    list($a) = siteLocalMarques('db');
    entree(array(), true, array('n'));
    tache('db:pull', $a);
    $sortie = sortie();
    $annonce = 'Site local par défaut (« ' . $a->getAlias() . ' » ne déclare pas transfer_local_env) : base db, URL https://marque-a.ddev.site';
    contient('annonce', $sortie, $annonce);
    vrai('avant la question', strpos($sortie, $annonce) < strpos($sortie, 'Vider la base de données LOCALE'));
    aucuneCommande('aucune sonde', '/db query .SELECT 1/');
});

cas('db:push depuis le local : hôte sans variables, site par défaut annoncé avant la confirmation', static function (): void {
    list($a) = siteLocalMarques('db');
    entree(array('from' => 'local', 'to' => $a->getAlias()), true, array('n'));
    tache('db:push', Suite::$courant);
    $sortie = sortie();
    contient('annonce', $sortie, ') : base db, URL https://marque-a.ddev.site');
    vrai('avant la question', strpos($sortie, 'Site local par défaut') < strpos($sortie, 'Écraser les données'));
});

cas('transferCheckLocalSite : aucun hôte ne déclare de variables, rien', static function (): void {
    foreach (Deployer::get()->hosts as $hote) {
        $hote->set('transfer_local_env', array());
    }
    transferUseLocalSite(hote('marque-a'));
    transferCheckLocalSite();
    verifie('aucune commande', Shell::commandes(), array());
    verifie('aucune sortie', sortie(), '');
});

cas('transferCheckLocalSite : serveur, préfixe et domaine du réseau comparés s\'ils sont déclarés', static function (): void {
    $essais = array(
        'DB_HOST' => array('DB_HOST', 'db-b', 'db'),
        'DB_PREFIX' => array('table_prefix', 'b_', 'wp_'),
        'DOMAIN_CURRENT_SITE' => array('DOMAIN_CURRENT_SITE', 'marque-b.ddev.site', 'marque-a.ddev.site'),
    );

    foreach ($essais as $variable => $essai) {
        foreach (array(true, false) as $conforme) {
            Shell::reinitialiser();
            siteLocalLu('marque_b', 'https://marque-b.ddev.site', siteLocalVariables() + array($variable => $essai[1]));
            Shell::quand('/config get ' . $essai[0] . ' /', $conforme ? $essai[1] : $essai[2], 'local');

            if ($conforme) {
                transferCheckLocalSite();
                vrai("$variable conforme : base sondée", Shell::appel('/db query/') !== null);
            } else {
                leve("$variable différent : arrêt", static function (): void {
                    transferCheckLocalSite();
                }, \RuntimeException::class, $variable . ' vaut « ' . $essai[1] . ' »');
                aucuneCommande("$variable différent : base jamais touchée", '/ db /');
            }
        }
    }
});

cas('transferCheckLocalSite : WP_HOME non déclaré, avertissement', static function (): void {
    siteLocalLu('marque_b', 'https://marque-a.ddev.site', array('DB_NAME' => 'marque_b'));
    transferCheckLocalSite();
    contient('URL par défaut nommée', sortie(), 'WP_HOME n\'est pas déclaré dans transfer_local_env : l\'URL locale utilisée est « https://marque-a.ddev.site ».');
});

cas('uploads : variables sans dossier local déclaré, avertissement', static function (): void {
    $message = 'transfer_local_uploads_path n\'est pas déclaré pour « ';

    foreach (array('uploads:pull' => array(), 'uploads:push' => array('from' => 'local', 'strategy' => 'mirror')) as $tache => $options) {
        foreach (array('' => true, 'web/app/uploads' => false) as $dossier => $averti) {
            Shell::reinitialiser();
            list(, $b) = siteLocalMarques('marque_b', array('transfer_local_uploads_path' => $dossier));
            Shell::quand('/^if \[ -d /', '+true');
            Shell::quand('/find .* \| wc -l/', '12');
            Shell::quand('/--dry-run/', '   → 2 fichier(s) à transférer, 0 à supprimer à la destination.');
            entree($options + ($tache === 'uploads:push' ? array('to' => $b->getAlias()) : array()));
            sortie();
            tache($tache, $b);
            $sortie = sortie();
            $averti
                ? contient("$tache : averti", $sortie, $message . $b->getAlias() . ' » : dossier local web/app/uploads')
                : absent("$tache : partage voulu, silence", $sortie, $message);
        }
    }
});
