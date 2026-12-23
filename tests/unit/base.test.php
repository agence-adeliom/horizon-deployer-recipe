<?php
/*
 * Base de données : collations (transferSupportedCollations, transferDumpCollations,
 * transferCollationCharsets, transferCollationFallback), hooks d'import (transferImportHooks), import
 * (transferDbImport) et export (transferDbExport).
 */

namespace Deployer;

/** Dump gzippé fabriqué dans un dossier temporaire. */
function baseDump(string $sql): string
{
    $fichier = dossierTemporaire() . '/db.sql.gz';
    file_put_contents($fichier, gzencode($sql));

    return $fichier;
}

/**
 * Destination prête à l'import : wp db connu, WordPress installé (sauf $installe faux), collations du
 * serveur, dump scanné.
 */
function baseDestinationPrete(array $collationsServeur, string $collationsDump, bool $installe = true): void
{
    Shell::quand('/cmd-dump/', '1');
    Shell::quand('/core is-installed/', $installe ? '+dep-installed' : 'Error: The site you have requested is not installed.');
    Shell::quand('/SHOW COLLATION/', implode("\n", array_map(static function (string $c): string {
        return "$c\tutf8mb4\t45\t\tYes\t1";
    }, $collationsServeur)));
    Shell::quand('/^gunzip -c .* \| grep -aoiE/', $collationsDump);
}

cas('transferSupportedCollations', static function (): void {
    $h = hote('staging');
    Shell::quand('/SHOW COLLATION/', "utf8mb4_general_ci\tutf8mb4\t45\tYes\tYes\t1\n\nutf8mb3_bin\tutf8mb3\t83\t\tYes\t1\n");

    verifie('premières colonnes', transferSupportedCollations($h), array('utf8mb4_general_ci', 'utf8mb3_bin'));
    verifie('commande', Shell::$appels[0]['commande'], 'wp db query "SHOW COLLATION" --skip-column-names --skip-plugins --skip-themes 2>/dev/null || true');

    Shell::reinitialiser();
    verifie('serveur muet : vide', transferSupportedCollations($h), array());
});

cas('transferDumpCollations : vrai gunzip | grep | sed sur un dump', static function (): void {
    Shell::$reel = true;
    $dump = baseDump(implode("\n", array(
        'CREATE TABLE `a` (`x` text COLLATE utf8mb4_unicode_ci) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;',
        'CREATE TABLE `b` (`y` text) DEFAULT CHARSET=utf8 COLLATE=`utf8_general_ci`;',
        "INSERT INTO `c` VALUES ('collate utf8mb4_unicode_ci');",
        'CREATE TABLE `d` (`z` text) collate latin1_swedish_ci;',
    )));

    $collations = transferDumpCollations(null, $dump);
    sort($collations);
    verifie('collations distinctes, backticks retirés', $collations, array('latin1_swedish_ci', 'utf8_general_ci', 'utf8mb4_0900_ai_ci', 'utf8mb4_unicode_ci'));
    verifie('délai', Shell::$appels[0]['timeout'], 1800);

    verifie('dump sans collation', transferDumpCollations(null, baseDump('SELECT 1;')), array());
});

cas('transferDumpCollations : le texte des contenus n\'est pas une collation', static function (): void {
    Shell::$reel = true;
    $dump = baseDump(implode("\n", array(
        'CREATE TABLE `a` (',
        '  `x` text COLLATE utf8mb4_unicode_ci',
        ') ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_bin;',
        "INSERT INTO `a` VALUES ('Members collate the data.\\nThey collate it. \x80'),('collate all');",
        // Un enregistrement par ligne, comme certaines versions de mariadb-dump.
        'INSERT INTO `a` VALUES',
        "('collate these'),",
        "('collate those');",
        "REPLACE INTO `a` VALUES ('collate them');",
    )));

    $collations = transferDumpCollations(null, $dump);
    sort($collations);
    verifie('collations des tables seulement', $collations, array('utf8_bin', 'utf8mb4_unicode_ci'));
});

cas('transferDbImport : --fix-collations laisse les données intactes (exécution réelle)', static function (): void {
    Shell::$reel = true;
    $recu = dossierTemporaire() . '/recu.sql';
    Suite::$courant->set('bin/wp_local', 'cat > ' . escapeshellarg($recu) . ' #');
    Shell::quand('/cmd-dump/', '1');
    Shell::quand('/core is-installed/', '+dep-installed');
    Shell::quand('/SHOW COLLATION/', "utf8_bin\tutf8\t83\t\tYes\t1");
    Shell::quand('/db clean/', '');
    entree(array('fix-collations' => true));

    $donnees = "INSERT INTO `a` VALUES ('s:11:\"utf8mb3_bin\";');\nINSERT INTO `a` VALUES\n('utf8mb3_bin');\n";
    transferDbImport(null, baseDump("CREATE TABLE `a` (`x` text COLLATE utf8mb3_bin) COLLATE=utf8mb3_bin;\n" . $donnees));

    verifie('tables réécrites, données intactes', file_get_contents($recu), "CREATE TABLE `a` (`x` text COLLATE utf8_bin) COLLATE=utf8_bin;\n" . $donnees);
});

cas('transferCollationCharsets et transferCollationFallback', static function (): void {
    verifie('utf8 ↔ utf8mb3', transferCollationCharsets('utf8'), array('utf8', 'utf8mb3'));
    verifie('utf8mb3 ↔ utf8', transferCollationCharsets('utf8mb3'), array('utf8mb3', 'utf8'));
    verifie('autre charset : lui seul', transferCollationCharsets('latin1'), array('latin1'));

    $mariadb = array('utf8mb4_general_ci', 'utf8mb4_unicode_ci', 'utf8mb4_bin', 'utf8mb3_general_ci', 'utf8mb3_bin');
    verifie('MySQL 8 → MariaDB : unicode_ci', transferCollationFallback('utf8mb4_0900_ai_ci', $mariadb), 'utf8mb4_unicode_ci');
    verifie('suffixe d\'origine préféré', transferCollationFallback('utf8mb4_bin', array('utf8mb4_unicode_ci', 'utf8mb4_bin')), 'utf8mb4_bin');
    verifie('utf8_bin → utf8mb3_bin (même suffixe)', transferCollationFallback('utf8_bin', $mariadb), 'utf8mb3_bin');
    verifie('utf8_general_ci → utf8mb3_general_ci', transferCollationFallback('utf8_general_ci', $mariadb), 'utf8mb3_general_ci');
    verifie('ordre : unicode_ci avant general_ci', transferCollationFallback('utf8mb4_0900_as_cs', array('utf8mb4_general_ci', 'utf8mb4_unicode_ci')), 'utf8mb4_unicode_ci');
    verifie('general_ci avant bin', transferCollationFallback('utf8mb4_0900_as_cs', array('utf8mb4_bin', 'utf8mb4_general_ci')), 'utf8mb4_general_ci');
    verifie('aucun substitut', transferCollationFallback('latin7_estonian_cs', $mariadb), null);
});

cas('transferImportHooks : liste lue sur l\'hôte, sans --skip-plugins', static function (): void {
    $h = hote('staging', array('transfer_before_import' => array('acorn encryption:snapshot', 'cache flush')));
    Shell::quand('/core is-installed/', '+dep-installed');
    Shell::quand('/acorn/', 'Snapshot écrit.');

    transferImportHooks($h, 'transfer_before_import', true);
    verifie('commandes du projet', Shell::commandes($h->getAlias()), array(
        "if wp core is-installed --skip-plugins --skip-themes --no-color 2>&1; then echo '+dep-installed'; fi",
        'wp acorn encryption:snapshot',
        'wp cache flush',
    ));
    verifie('depuis la release', Shell::appel('/acorn/')['cwd'] ?? null, '/srv/' . $h->getAlias() . '/current');
    contient('sortie reprise', sortie(), 'Snapshot écrit.');

    Shell::reinitialiser();
    transferImportHooks(hote('vide'), 'transfer_before_import', true);
    transferImportHooks(null, 'transfer_after_import', false);
    verifie('liste vide : aucune commande', Shell::commandes(), array());

    Suite::$courant->set('transfer_after_import', 'pas une liste');
    transferImportHooks(null, 'transfer_after_import', false);
    verifie('valeur non tableau : ignorée', Shell::commandes(), array());

    Suite::$courant->set('transfer_after_import', array('acorn x'));
    transferImportHooks(null, 'transfer_after_import', false);
    verifie('local : liste du contexte courant, sans test d\'installation', Shell::commandes('local'), array('wp acorn x'));
});

cas('transferImportHooks : avant l\'import, WordPress absent ou échec ; après, avertissement', static function (): void {
    $h = hote('staging', array('transfer_before_import' => array('acorn a', 'acorn b'), 'transfer_after_import' => array('acorn c', 'acorn d')));

    transferImportHooks($h, 'transfer_before_import', true);
    aucuneCommande('WordPress absent : hooks avant ignorés', '/acorn/');
    contient('annoncé', sortie(), 'transfer_before_import ignoré : WordPress n\'est pas installé');

    Shell::quand('/core is-installed/', '+dep-installed');
    Shell::quand('/acorn a/', new \RuntimeException('Fatal error'));
    leve('échec avant : import annulé', static function () use ($h): void {
        transferImportHooks($h, 'transfer_before_import', true);
    }, \RuntimeException::class, 'import annulé');
    aucuneCommande('commande suivante non lancée', '/acorn b/');

    Shell::reinitialiser();
    Shell::quand('/acorn c/', new \RuntimeException('Fatal error'));
    transferImportHooks($h, 'transfer_after_import', false);
    uneCommande('échec après : on continue', '/acorn d/');
    aucuneCommande('après : pas de test d\'installation', '/is-installed/');
    contient('avertissement', sortie(), '« acorn c » a échoué sur « ' . $h->getAlias() . ' ». À relancer à la main.');
});

cas('transferDbImport : contrôles avant suppression, puis clean et import', static function (): void {
    $h = hote('staging');
    baseDestinationPrete(array('utf8mb4_unicode_ci'), "utf8mb4_unicode_ci\n");

    transferDbImport($h, '/srv/s/.dep/transfer/x/db.sql.gz');
    $commandes = Shell::commandes();
    verifie('ordre', array_map(static function (string $c): string {
        return (string) preg_replace('/^(wp \S+ \S+|if wp \S+ \S+|if printf|gunzip -c|set -o pipefail).*$/s', '$1', $c);
    }, $commandes), array('wp cli cmd-dump', 'wp db query', 'gunzip -c', 'if printf', 'if wp core is-installed', 'wp db clean', 'set -o pipefail'));
    verifie('sonde d\'import avant la suppression', $commandes[3], "if printf 'SELECT 1;\\n' | wp db import - --skip-plugins --skip-themes 2>&1; then echo '+dep-probe-ok'; fi");
    verifie('db clean et non db reset', $commandes[5], 'wp db clean --yes --skip-plugins --skip-themes');
    verifie('import en pipe avec pipefail', $commandes[6], "set -o pipefail; gunzip -c '/srv/s/.dep/transfer/x/db.sql.gz' | wp db import - --skip-plugins --skip-themes");
    aucuneCommande('jamais db reset', '/db reset/');
    $import = Shell::appel('/^set -o pipefail/');
    verifie('délai', $import['timeout'] ?? null, 7200);
    verifie('depuis la release', $import['cwd'] ?? null, '/srv/' . $h->getAlias() . '/current');
});

cas('transferDbImport : wp db absent, rien n\'est supprimé', static function (): void {
    Shell::quand('/cmd-dump/', '0');

    leve('exception explicite', static function (): void {
        transferDbImport(hote('staging'), '/x.sql.gz');
    }, \RuntimeException::class, 'La commande « wp db » n\'existe pas');
    aucuneCommande('pas de suppression', '/db clean/');
});

cas('transferDbImport : WordPress non installé et base vide, rien à supprimer', static function (): void {
    $h = hote('staging');
    baseDestinationPrete(array('utf8mb4_unicode_ci'), "utf8mb4_unicode_ci\n", false);
    Shell::quand('/config get table_prefix/', 'wp_');

    transferDbImport($h, '/x.sql.gz');
    aucuneCommande('pas de db clean, qui échouerait', '/db clean/');
    aucuneCommande('rien à supprimer', '/DROP TABLE/');
    contient('liste en SQL, préfixe exact', Shell::appel('/information_schema/')['commande'] ?? '', "LEFT(TABLE_NAME, 3) = '\''wp_'\''");
    contient('annoncé', sortie(), 'Base vide : aucune table à supprimer.');
    uneCommande('import quand même', '/^set -o pipefail.*db import/');
});

cas('transferDbImport : WordPress non installé, tables restantes supprimées en SQL', static function (): void {
    $h = hote('staging');
    baseDestinationPrete(array('utf8mb4_unicode_ci'), "utf8mb4_unicode_ci\n", false);
    Shell::quand('/config get table_prefix/', 'wp_');
    Shell::quand('/information_schema/', "+dep|wp_commentmeta\n+dep|wp_comments\n");

    transferDbImport($h, '/x.sql.gz');
    aucuneCommande('pas de db clean', '/db clean/');
    verifie('suppression des seules tables listées', Shell::appel('/DROP TABLE/')['commande'] ?? null, "wp db query 'SET FOREIGN_KEY_CHECKS = 0; DROP TABLE `wp_commentmeta`, `wp_comments`;' --skip-plugins --skip-themes");
    contient('avertissement', sortie(), '2 table(s) du préfixe wp_');
    $commandes = Shell::commandes();
    $rang = static function (string $motif) use ($commandes): int {
        foreach ($commandes as $i => $c) {
            if (preg_match($motif, $c) === 1) {
                return $i;
            }
        }

        return -1;
    };
    verifie('suppression avant import', $rang('/DROP TABLE/') < $rang('/^set -o pipefail/'), true);
});

cas('transferDbImport : WordPress non installé, préfixe illisible, rien n\'est supprimé', static function (): void {
    $h = hote('staging');
    baseDestinationPrete(array('utf8mb4_unicode_ci'), "utf8mb4_unicode_ci\n", false);
    Shell::quand('/config get table_prefix/', 'Error: wp-config.php introuvable');

    leve('exception explicite', static function () use ($h): void {
        transferDbImport($h, '/x.sql.gz');
    }, \RuntimeException::class, 'Préfixe des tables illisible');
    aucuneCommande('pas de suppression', '/DROP TABLE|db clean/');
    aucuneCommande('pas d\'import', '/^set -o pipefail/');
});

cas('transferDbImport : collations absentes, --fix-collations', static function (): void {
    $h = hote('staging');
    baseDestinationPrete(array('utf8mb4_unicode_ci', 'utf8mb4_general_ci'), "utf8mb4_0900_ai_ci\nutf8mb4_unicode_ci\n");

    $e = leve('sans --fix-collations : refus avant suppression', static function () use ($h): void {
        transferDbImport($h, '/x.sql.gz');
    }, \RuntimeException::class, 'Le dump utilise des collations absentes');
    contient('substitut proposé', $e !== null ? $e->getMessage() : '', 'utf8mb4_0900_ai_ci → utf8mb4_unicode_ci');
    aucuneCommande('pas de suppression', '/db clean/');

    Shell::reinitialiser();
    baseDestinationPrete(array('utf8mb4_unicode_ci'), "latin7_estonian_cs\n");
    entree(array('fix-collations' => true));
    leve('sans substitut : refus même avec --fix-collations', static function () use ($h): void {
        transferDbImport($h, '/x.sql.gz');
    }, \RuntimeException::class, 'Aucun substitut disponible');
    aucuneCommande('toujours rien de supprimé', '/db clean/');

    Shell::reinitialiser();
    baseDestinationPrete(array('utf8mb4_unicode_ci'), "utf8mb4_0900_ai_ci\n");
    transferDbImport($h, '/x.sql.gz');
    verifie('réécriture dans le pipe, dump intact', Shell::appel('/^set -o pipefail/')['commande'] ?? null, "set -o pipefail; gunzip -c '/x.sql.gz' | sed -e '/^INSERT/!{/^REPLACE/!{/^(/!s/utf8mb4_0900_ai_ci/utf8mb4_unicode_ci/g;};}' | wp db import - --skip-plugins --skip-themes");
    contient('avertissement', sortie(), 'Collation réécrite : utf8mb4_0900_ai_ci → utf8mb4_unicode_ci');

    Shell::reinitialiser();
    Shell::quand('/cmd-dump/', '1');
    Shell::quand('/core is-installed/', '+dep-installed');
    transferDbImport($h, '/x.sql.gz');
    aucuneCommande('collations du serveur illisibles : dump non scanné', '/grep -aoiE/');
    uneCommande('import quand même', '/^set -o pipefail.*db import/');
});

cas('transferDbImport : pipefail fait échouer un import sur un dump tronqué (exécution réelle)', static function (): void {
    Shell::$reel = true;
    // « wp » qui lit tout son entrée et réussit toujours : seul pipefail peut faire échouer le pipe.
    Suite::$courant->set('bin/wp_local', 'cat > /dev/null #');
    Shell::quand('/cmd-dump/', '1');
    Shell::quand('/SHOW COLLATION/', '');
    Shell::quand('/core is-installed/', '+dep-installed');
    Shell::quand('/db clean/', '');

    $dump = baseDump(str_repeat("INSERT INTO t VALUES (1);\n", 500));
    file_put_contents($dump, substr((string) file_get_contents($dump), 0, 40));

    leve('gunzip en échec : exception malgré un « wp » qui réussit', static function () use ($dump): void {
        transferDbImport(null, $dump);
    }, \RuntimeException::class);
});

cas('transferDbBinaryModeUnsupported', static function (): void {
    vrai('client MySQL 5.5', transferDbBinaryModeUnsupported("/usr/bin/mysql: unknown option '--binary-mode'\n"));
    vrai('fichier d\'options', transferDbBinaryModeUnsupported("mysql: unknown variable 'binary_mode=1'"));
    vrai('autre erreur', !transferDbBinaryModeUnsupported("ERROR 1045 (28000): Access denied\nbinary-mode"));
});

cas('transferDbImport : sonde d\'import réussie, import WP-CLI normal', static function (): void {
    $h = hote('staging');
    baseDestinationPrete(array('utf8mb4_unicode_ci'), "utf8mb4_unicode_ci\n");

    transferDbImport($h, '/x.sql.gz');
    $sonde = uneCommande('sonde', '/^if printf/');
    verifie('depuis la release, comme l\'import', $sonde['cwd'] ?? null, '/srv/' . $h->getAlias() . '/current');
    aucuneCommande('pas de repli', '/db query --skip-plugins --skip-themes( 2>&1|$)/');
    verifie('import', Shell::appel('/^set -o pipefail/')['commande'] ?? null, "set -o pipefail; gunzip -c '/x.sql.gz' | wp db import - --skip-plugins --skip-themes");
    absent('pas d\'annonce de repli', sortie(), 'binary-mode');
});

cas('transferDbImport : client mysql sans --binary-mode, repli sondé puis import par wp db query', static function (): void {
    $h = hote('staging');
    baseDestinationPrete(array('utf8mb4_unicode_ci'), "utf8mb4_unicode_ci\n");
    Shell::quand('/^if printf .* db import - /', "/usr/bin/mysql: unknown option '--binary-mode'\n");

    transferDbImport($h, '/x.sql.gz');
    $commandes = Shell::commandes();
    $rang = static function (string $motif) use ($commandes): int {
        foreach ($commandes as $i => $c) {
            if (preg_match($motif, $c) === 1) {
                return $i;
            }
        }

        return -1;
    };
    verifie('sonde du repli', $commandes[$rang('/^if printf .* db query /')] ?? null, "if printf 'SELECT 1;\\n' | wp db query --skip-plugins --skip-themes 2>&1; then echo '+dep-probe-ok'; fi");
    vrai('sonde du repli avant la suppression', $rang('/^if printf .* db query /') >= 0 && $rang('/^if printf .* db query /') < $rang('/db clean/'));
    verifie('import par wp db query, pipefail, réglages de wp db import en tête', Shell::appel('/^set -o pipefail/')['commande'] ?? null, "set -o pipefail; { printf 'SET unique_checks = 0; SET foreign_key_checks = 0;\\n'; gunzip -c '/x.sql.gz'; } | wp db query --skip-plugins --skip-themes");
    vrai('suppression avant import', $rang('/db clean/') < $rang('/^set -o pipefail/'));
    aucuneCommande('pas de wp db import après la sonde', '/^set -o pipefail.*db import/');
    aucuneCommande('identifiants jamais dans une commande', '/password|MYSQL_PWD|DB_USER|--user|defaults-extra-file/i');
    contient('repli annoncé', sortie(), 'ne connaît pas --binary-mode, que WP-CLI 3 ajoute à `wp db import` : import par `wp db query`.');
    verifie('délai de l\'import', Shell::appel('/^set -o pipefail/')['timeout'] ?? null, 7200);
});

cas('transferDbImport : repli impossible, rien n\'est supprimé', static function (): void {
    $h = hote('staging');
    baseDestinationPrete(array('utf8mb4_unicode_ci'), "utf8mb4_unicode_ci\n");
    Shell::quand('/^if printf .* db import - /', "/usr/bin/mysql: unknown option '--binary-mode'\n");
    Shell::quand('/^if printf .* db query /', "ERROR 2002 (HY000): Can't connect\n");

    $e = leve('échec avant toute suppression', static function () use ($h): void {
        transferDbImport($h, '/x.sql.gz');
    }, \RuntimeException::class, 'Import impossible sur « ' . $h->getAlias() . ' » : rien n\'a été supprimé.');
    $message = $e !== null ? $e->getMessage() : '';
    contient('cause', $message, 'Le client mysql ne connaît pas --binary-mode, que WP-CLI 3 ajoute toujours');
    contient('sortie du repli', $message, "ERROR 2002 (HY000): Can't connect");
    contient('commande', $message, 'Commande : wp db import - --skip-plugins --skip-themes');
    aucuneCommande('pas de suppression', '/db clean|DROP TABLE|is-installed/');
    aucuneCommande('pas d\'import', '/^set -o pipefail/');
});

cas('transferDbImport : sonde en échec pour une autre cause, ni repli ni suppression', static function (): void {
    $h = hote('staging');
    baseDestinationPrete(array('utf8mb4_unicode_ci'), "utf8mb4_unicode_ci\n");
    Shell::quand('/^if printf .* db import - /', "ERROR 1045 (28000): Access denied for user\n");

    $e = leve('échec explicite', static function () use ($h): void {
        transferDbImport($h, '/x.sql.gz');
    }, \RuntimeException::class, 'L\'import de test a échoué sur « ' . $h->getAlias() . ' » : rien n\'a été supprimé.');
    contient('sortie du client', $e !== null ? $e->getMessage() : '', 'ERROR 1045 (28000): Access denied for user');
    aucuneCommande('pas de repli', '/db query --skip-plugins --skip-themes 2>&1/');
    aucuneCommande('pas de suppression', '/db clean|DROP TABLE/');

    Shell::reinitialiser();
    baseDestinationPrete(array('utf8mb4_unicode_ci'), "utf8mb4_unicode_ci\n");
    Shell::quand('/^if printf .* db import - /', new \RuntimeException('ssh: connexion perdue'));
    leve('commande en échec : même refus', static function () use ($h): void {
        transferDbImport($h, '/x.sql.gz');
    }, \RuntimeException::class, 'ssh: connexion perdue');
    aucuneCommande('toujours rien de supprimé', '/db clean|DROP TABLE/');
});

cas('transferDbImport : repli par wp db query (exécution réelle)', static function (): void {
    Shell::$reel = true;
    $dossier = dossierTemporaire();
    // Faux WP-CLI : `db import` échoue comme avec un client mysql 5.5, `db query` garde son entrée.
    file_put_contents("$dossier/wp.sh", "case \"\$2\" in\n"
        . "  import) echo \"/usr/bin/mysql: unknown option '--binary-mode'\" >&2; exit 2 ;;\n"
        . "  query) cat >> '$dossier/recu.sql' ;;\n"
        . "esac\n");
    Suite::$courant->set('bin/wp_local', "sh '$dossier/wp.sh'");
    $reel = static function (array $appel): string {
        return Shell::bash($appel['commande'], $appel['cwd']);
    };
    Shell::quand('/^if printf/', $reel);
    Shell::quand('/^set -o pipefail/', $reel);
    Shell::quand('/cmd-dump/', '1');
    Shell::quand('/SHOW COLLATION/', '');
    Shell::quand('/core is-installed/', '+dep-installed');
    Shell::quand('/db clean/', '');

    transferDbImport(null, baseDump("INSERT INTO t VALUES (1);\n"));
    verifie('sonde, puis réglages et dump reçus par wp db query', file_get_contents("$dossier/recu.sql"), "SELECT 1;\nSET unique_checks = 0; SET foreign_key_checks = 0;\nINSERT INTO t VALUES (1);\n");
});

cas('transferDbExport : WordPress inutilisable, puis export, compression', static function (): void {
    $h = hote('production');
    Shell::quand('/core is-installed/', 'Error: Error establishing a database connection.');

    $e = leve('inutilisable : exception avec diagnostic', static function () use ($h): void {
        transferDbExport($h, '/srv/p/.dep/transfer/w');
    }, \RuntimeException::class, 'WordPress est inutilisable sur « ' . $h->getAlias() . ' » : export impossible.');
    contient('message de WP-CLI', $e !== null ? $e->getMessage() : '', 'WP-CLI : Error: Error establishing a database connection.');
    aucuneCommande('pas d\'export', '/db export/');

    Shell::reinitialiser();
    Shell::quand('/core is-installed/', '+dep-installed');
    Shell::quand('/config get DB_NAME/', 'prod_db');
    Shell::quand('/^du /', '12M');

    verifie('archive rendue', transferDbExport($h, '/srv/p/.dep/transfer/w'), '/srv/p/.dep/transfer/w/db.sql.gz');
    contient('export surveillé', Shell::appel('/db export/')['commande'] ?? '', "( wp db export '/srv/p/.dep/transfer/w/db.sql' --skip-plugins --skip-themes ) &");
    $gzip = uneCommande('compression', '/^gzip -9 /');
    verifie('gzip -9 du dump', $gzip['commande'] ?? null, "gzip -9 '/srv/p/.dep/transfer/w/db.sql'");
    verifie('délai de compression', $gzip['timeout'] ?? null, 3600);
    contient('base annoncée', sortie(), 'Base : prod_db');
    verifie('tout sur la source', array_unique(array_column(Shell::$appels, 'env')), array($h->getAlias()));
});
