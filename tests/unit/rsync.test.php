<?php
/*
 * rsync : transferRsyncRunHost, transferRsyncLineBuffered, transferRsyncCommand, transferRsyncPreview,
 * transferRsync, transferFile. Les scripts générés sont vérifiés comme chaînes, puis exécutés pour de
 * vrai (bash, et rsync 3 quand il est installé) entre dossiers temporaires.
 */

namespace Deployer;

/** Paire d'hôtes sur la même machine et le même compte : rsync tourne sur le serveur. */
function rsyncMemeServeur(): array
{
    return array(
        hote('prod-rs', array('hostname' => 'srv.test', 'remote_user' => 'web')),
        hote('staging-rs', array('hostname' => 'srv.test', 'remote_user' => 'web')),
    );
}

/**
 * Règle qui exécute réellement le script généré en remplaçant l'appel à rsync par une sortie
 * fabriquée ($sortieRsync : commande shell), et garde ce que le script affiche dans $capture.
 */
function rsyncSimule(string $sortieRsync, ?string &$capture = null): callable
{
    return static function (array $appel) use ($sortieRsync, &$capture): string {
        $script = (string) preg_replace('/^rsync .* \| \{$/m', $sortieRsync . ' | {', $appel['commande'], 1);

        return $capture = Shell::bash($script);
    };
}

cas('transferRsyncRunHost : sur la source si les deux extrémités sont distantes', static function (): void {
    $a = hote('a');
    $b = hote('b');
    $boite = hoteLocal('boite-rh');

    verifie('distant → distant : la source', transferRsyncRunHost($a, $b), $a);
    verifie('distant → local', transferRsyncRunHost($a, null), null);
    verifie('local → distant', transferRsyncRunHost(null, $b), null);
    verifie('localhost() → distant', transferRsyncRunHost($boite, $b), null);
});

cas('transferRsyncLineBuffered : --outbuf=L après détection, une fois par environnement', static function (): void {
    $h = hote('outbuf');
    Shell::quand('/--outbuf/', '+true');

    verifie('rsync 3.1+', transferRsyncLineBuffered($h), array('--outbuf=L'));
    verifie('détection', Shell::$appels[0]['commande'], 'if rsync --help 2>&1 | grep -q -- --outbuf; then echo +true; fi');
    transferRsyncLineBuffered($h);
    verifie('mise en cache', count(Shell::$appels), 1);

    Shell::reinitialiser();
    verifie('rsync ancien', transferRsyncLineBuffered(hote('vieux-rsync')), array());
});

cas('transferRsyncCommand : local → local, même serveur, deux serveurs distincts', static function (): void {
    verifie('local → local', transferRsyncCommand(null, '/a b/', null, "/c'd/", array('-a', '--delete')), array(
        null,
        "rsync '-a' '--delete' '/a b/' '/c'\\''d/'",
    ));

    list($prod, $staging) = rsyncMemeServeur();
    verifie('même serveur : exécuté sur la source, chemins locaux, sans ssh', transferRsyncCommand($prod, '/srv/p/', $staging, '/srv/s/', array('-a')), array(
        $prod,
        "rsync '-a' '/srv/p/' '/srv/s/'",
    ));

    leve('deux serveurs distincts refusés', static function (): void {
        transferRsyncCommand(hote('x'), '/a', hote('y'), '/b', array('-a'));
    }, \RuntimeException::class, 'rsync direct impossible entre deux serveurs distincts');

    $boite = hoteLocal('boite-cmd');
    verifie('localhost() : un simple chemin', transferRsyncCommand($boite, '/a', null, '/b', array('-a')), array(null, "rsync '-a' '/a' '/b'"));
});

cas('transferRsyncCommand : une extrémité distante, options ssh de Deployer', static function (): void {
    $h = hote('distant', array('hostname' => 'srv.test', 'remote_user' => 'web', 'port' => 2222));

    $attendu = "rsync '-a' '-e' " . escapeshellarg(optionsSsh($h)) . " 'web@srv.test:/srv/x' '/tmp/y'";
    verifie('distant → local', transferRsyncCommand($h, '/srv/x', null, '/tmp/y', array('-a')), array(null, $attendu));
    contient('port transmis à ssh', optionsSsh($h), '-p 2222');

    $attendu = "rsync '-a' '-e' " . escapeshellarg(optionsSsh($h)) . " '/tmp/y' 'web@srv.test:/srv/x'";
    verifie('local → distant', transferRsyncCommand(null, '/tmp/y', $h, '/srv/x', array('-a')), array(null, $attendu));
});

cas('transferRsyncPreview : script de simulation (set -e, pipefail, paliers)', static function (): void {
    list($prod, $staging) = rsyncMemeServeur();
    Shell::quand('/^if rsync --help/', '+true');
    Shell::quand('/--dry-run/', "   … 2 fichiers analysés sur ~25\n   → 3 fichier(s) à transférer, 1 à supprimer à la destination.\n");

    verifie('bilan lu', transferRsyncPreview($prod, '/srv/p/', $staging, '/srv/s/', array('--delete'), 25), array('transfer' => 3, 'delete' => 1));

    $appel = Shell::appel('/--dry-run/');
    $script = $appel['commande'] ?? '';
    contient('set -e', $script, "set -e\n");
    contient('pipefail', $script, 'set -o pipefail');
    contient('options', $script, "rsync '-a' '--dry-run' '-ii' '--outbuf=L' '--delete' '/srv/p/' '/srv/s/' | {");
    contient('palier de 10 %', $script, 'dep_next=2');
    contient('total annoncé', $script, 'analysés sur ~25');
    contient('« < » (envoi) compté comme « > » (réception)', $script, "'<'*|'>'*) dep_t=");
    verifie('exécuté sur le serveur commun', $appel['env'] ?? null, $prod->getAlias());
    verifie('délai', $appel['timeout'] ?? null, 14400);
    vrai('progression affichée par défaut', ($appel['temps_reel'] ?? false) === true);

    Shell::reinitialiser();
    Shell::quand('/--dry-run/', "   → 3 fichier(s) à transférer, 1 à supprimer à la destination.\n");
    transferRsyncPreview($prod, '/srv/p/', $staging, '/srv/s/', array(), 0, false);
    $appel = Shell::appel('/--dry-run/');
    vrai('sans progression : rien en direct', ($appel['temps_reel'] ?? true) === false);
    contient('compteur sur le terminal', $appel['commande'] ?? '', '>&3');
    absent('pas de paliers en lignes', $appel['commande'] ?? '', "printf '   … %d fichiers analysés");

    Shell::reinitialiser();
    Shell::quand('/--dry-run/', "   → 0 fichier(s) à transférer, 0 à supprimer à la destination.\n");
    transferRsyncPreview($prod, '/srv/p/', $staging, '/srv/s/');
    $script = Shell::appel('/--dry-run/')['commande'] ?? '';
    contient('sans total : tous les 500', $script, 'dep_next=500');
    absent('sans total : pas de « sur ~ »', $script, 'sur ~');

    Shell::reinitialiser();
    leve('bilan absent : exception', static function () use ($prod, $staging): void {
        transferRsyncPreview($prod, '/srv/p/', $staging, '/srv/s/');
    }, \RuntimeException::class, 'Impossible de lire le bilan');
});

cas('transferRsyncPreview --stats : volume à transférer lu dans le bilan de rsync', static function (): void {
    list($prod, $staging) = rsyncMemeServeur();
    $capture = null;
    Shell::quand('/--dry-run/', rsyncSimule(
        "printf '%s\\n' '>f+++++++++ a.jpg' '' 'Number of files: 2' 'Total transferred file size: 1,234,567 bytes' 'Total bytes sent: 99'",
        $capture
    ));

    verifie('volume lu, séparateurs retirés', transferRsyncPreview($prod, '/p/', $staging, '/s/', array('--stats')), array('transfer' => 1, 'delete' => 0, 'bytes' => 1234567));
    contient('volume affiché', (string) $capture, '1234567 octet(s)');

    Shell::reinitialiser();
    Shell::quand('/--dry-run/', rsyncSimule("printf '%s\\n' '>f+++++++++ a.jpg'"));
    verifie('--stats sans bilan lisible : volume inconnu', transferRsyncPreview($prod, '/p/', $staging, '/s/', array('--stats')), array('transfer' => 1, 'delete' => 0, 'bytes' => null));

    Shell::reinitialiser();
    Shell::quand('/--dry-run/', rsyncSimule("printf '%s\\n' '>f+++++++++ a.jpg' 'Total transferred file size: 5 bytes'"));
    verifie('sans --stats : clé absente', transferRsyncPreview($prod, '/p/', $staging, '/s/'), array('transfer' => 1, 'delete' => 0));
});

cas('transferHumanBytes : tailles lisibles', static function (): void {
    verifie('octets', transferHumanBytes(512), '512 o');
    verifie('Ko entiers', transferHumanBytes(10240), '10 Ko');
    verifie('Mo décimaux', transferHumanBytes(4404019), '4,2 Mo');
    verifie('Go', transferHumanBytes(3 * 1024 * 1024 * 1024), '3 Go');
});

cas('transferRsyncPreview sans progression : bilan lu, même sans terminal (exécution réelle)', static function (): void {
    list($prod, $staging) = rsyncMemeServeur();
    Shell::quand('/--dry-run/', rsyncSimule("printf '%s\\n' '>f+++++++++ a.jpg' '.f          b.jpg'"));

    verifie('bilan', transferRsyncPreview($prod, '/p/', $staging, '/s/', array(), 0, false), array('transfer' => 1, 'delete' => 0));
});

cas('transferRsyncPreview : comptage réel des lignes -ii (envoi, réception, suppression)', static function (): void {
    list($prod, $staging) = rsyncMemeServeur();
    $capture = null;
    Shell::quand('/--dry-run/', rsyncSimule(
        "printf '%s\\n' '<f+++++++++ a.jpg' '>f.st...... b.jpg' '.f          c.jpg' '*deleting   d.jpg' 'cd+++++++++ e/'",
        $capture
    ));

    verifie('2 transferts (dont un envoi), 1 suppression', transferRsyncPreview($prod, '/p/', $staging, '/s/', array(), 4), array('transfer' => 2, 'delete' => 1));
    contient('progression par palier', (string) $capture, '… 4 fichiers analysés sur ~4');

    Shell::reinitialiser();
    Shell::quand('/--dry-run/', rsyncSimule('false'));
    leve('rsync en échec : exception, jamais « 0 fichier »', static function () use ($prod, $staging): void {
        transferRsyncPreview($prod, '/p/', $staging, '/s/');
    }, \RuntimeException::class);
});

cas('transferRsync : script de progression (read -d $\'\\r\', jamais awk ni tr)', static function (): void {
    list($prod, $staging) = rsyncMemeServeur();
    transferRsync($prod, '/srv/p/', $staging, '/srv/s/', array('--delete'));

    $appel = Shell::$appels[0];
    contient('options', $appel['commande'], "rsync '-a' '--no-inc-recursive' '--info=progress2' '--human-readable' '--stats' '--delete' '/srv/p/' '/srv/s/' | {");
    contient('pipefail', $appel['commande'], 'set -o pipefail');
    contient('lecture octet par octet', $appel['commande'], "read -r -d \$'\\r' dep_line");
    verifie('aucun pipe vers awk ou tr', preg_match('/\|\s*(awk|tr)\b/', $appel['commande']), 0);
    verifie('sur le serveur commun', $appel['env'], $prod->getAlias());
    verifie('délai', $appel['timeout'], 14400);
    verifie('temps réel', $appel['temps_reel'], true);
});

cas('transferRsync : paliers de 10 % et bilan --stats traduit (exécution réelle du script)', static function (): void {
    list($prod, $staging) = rsyncMemeServeur();
    $capture = null;
    $fichier = dossierTemporaire() . '/sortie-rsync';
    file_put_contents($fichier, implode("\r", array(
        '      1.00K   5%   1.00MB/s    0:00:09',
        '      2.00K  12%   1.00MB/s    0:00:08',
        '      3.00K  15%   1.00MB/s    0:00:07',
        '     10.00K 100%   1.00MB/s    0:00:00 (xfr#2, to-chk=0/2)',
        "\nNumber of files: 3\nNumber of regular files transferred: 2\nTotal transferred file size: 10,240 bytes\n",
    )));
    Shell::quand('/--info=progress2/', rsyncSimule('cat ' . escapeshellarg($fichier), $capture));

    transferRsync($prod, '/p/', $staging, '/s/', array(), 0);
    $sortie = (string) $capture;
    contient('premier palier', $sortie, '… 5% transférés (1.00K, 1.00MB/s)');
    contient('palier suivant', $sortie, '… 15% transférés');
    absent('moins de 10 points d\'écart : ignoré', $sortie, '12%');
    contient('100 %', $sortie, '… 100% transférés');
    contient('fichiers transférés', $sortie, 'fichiers transférés : 2');
    contient('volume', $sortie, 'volume transféré : 10,240 octets');
    absent('autres lignes de --stats filtrées', $sortie, 'Number of files:');

    Shell::reinitialiser();
    Shell::quand('/--info=progress2/', rsyncSimule('false'));
    leve('rsync en échec : exception (pipefail)', static function () use ($prod, $staging): void {
        transferRsync($prod, '/p/', $staging, '/s/');
    }, \RuntimeException::class);
});

cas('transferRsync : pourcentage et temps restant d\'après le volume à copier (exécution réelle du script)', static function (): void {
    list($prod, $staging) = rsyncMemeServeur();
    $capture = null;
    // rsync compte les fichiers écartés (4 %) et donne le temps écoulé à la place du temps restant.
    $rsync = "{ sleep 2; printf '%s\\r' '  999   0%  1.00MB/s  0:00:00' '  325.44M   4%   10.61MB/s    0:00:29' '  1.60G  20%   10.61MB/s    0:02:30' '  1.70G  21%   10.61MB/s    0:02:31'; }";
    Shell::quand('/--info=progress2/', rsyncSimule($rsync, $capture));

    transferRsync($prod, '/p/', $staging, '/s/', array(), 1600000000);
    $sortie = (string) $capture;
    contient('octets sans unité', $sortie, '… 0% transférés (999, 1.00MB/s)');
    verifie('20 % et temps restant calculé', preg_match('#… 20% transférés \(325\.44M, 10\.61MB/s, reste 0:00:(08|12)\)#', $sortie), 1);
    contient('100 % à la fin', $sortie, '… 100% transférés (1.60G, 10.61MB/s, reste 0:00:00)');
    absent('jamais au-delà de 100 %', $sortie, '106%');
    absent('temps écoulé de rsync ignoré', $sortie, '0:00:29');
});

cas('transferRsync : tailles de rsync avec ou sans décimales (exécution réelle du script)', static function (): void {
    list($prod, $staging) = rsyncMemeServeur();
    $capture = null;
    $tailles = array('300.00K' => 300000, '300K' => 300000, '1.6M' => 1600000, '1,60M' => 1600000, '2G' => 2000000000, '1.05T' => 1050000000000, '1,234' => 1234, '999' => 999, '300KB' => 300000, '325.4MB' => 325400000, '999B' => 999);

    foreach ($tailles as $affichee => $octets) {
        Shell::reinitialiser();
        Shell::quand('/--info=progress2/', rsyncSimule("printf '%s\\r' '  $affichee   4%   10.61MB/s    0:00:29'", $capture));
        transferRsync($prod, '/p/', $staging, '/s/', array(), $octets * 2);
        contient((string) $affichee, (string) $capture, "… 50% transférés ($affichee, 10.61MB/s)");
    }

    Shell::reinitialiser();
    Shell::quand('/--info=progress2/', rsyncSimule("printf '%s\\r' '  300KiB   4%   10.61MB/s    0:00:29'", $capture));
    transferRsync($prod, '/p/', $staging, '/s/', array(), 600000);
    contient('écriture inconnue : quantité sans pourcentage', (string) $capture, '… 300KiB transférés (10.61MB/s, en 0:00:0');
});

cas('transferRsync : dossier au volume inconnu, aucun pourcentage ; fichier seul, celui de rsync', static function (): void {
    list($prod, $staging) = rsyncMemeServeur();
    $capture = null;
    Shell::quand('/--info=progress2/', rsyncSimule("printf '%s\\r' '  325.44M   4%   10.61MB/s    0:00:29'", $capture));

    transferRsync($prod, '/p/', $staging, '/s/');
    verifie('dossier : quantité et temps écoulé', preg_match('#… 325\.44M transférés \(10\.61MB/s, en 0:00:0\d\)#', (string) $capture), 1);
    absent('dossier : pas de pourcentage', (string) $capture, '%');

    transferRsync($prod, '/p/dump.sql.gz', $staging, '/s/dump.sql.gz');
    contient('fichier seul', (string) $capture, '… 4% transférés (325.44M, 10.61MB/s)');
});

cas('transferRsync : 100 % à la fin malgré les fichiers écartés (rsync réel)', static function (): void {
    if (!rsync3()) {
        saute('rsync 3 absent');
    }
    $capture = null;
    Shell::quand('/--info=progress2/', static function (array $appel) use (&$capture): string {
        return $capture = Shell::bash($appel['commande']);
    });
    Shell::$reel = true;
    $d = dossierTemporaire();
    mkdir("$d/a");
    file_put_contents("$d/a/petit.jpg", str_repeat('x', 300000));
    file_put_contents("$d/a/gros.zip", str_repeat('x', 5000000));
    $options = array('--max-size=1M');

    $apercu = transferRsyncPreview(null, "$d/a/", null, "$d/b/", array_merge($options, array('--stats')));
    verifie('volume à copier', $apercu['bytes'] ?? null, 300000);
    transferRsync(null, "$d/a/", null, "$d/b/", $options, $apercu['bytes']);
    // « 300.00K » ou « 300KB » selon la version de rsync.
    verifie('100 %', preg_match('#… 100% transférés \(300(\.0+)?KB?,#', (string) $capture), 1);
    vrai('gros fichier écarté', !is_file("$d/b/gros.zip"));
});

cas('transferProgressTtyOpen : ouverture testée, réglage vide = jamais de terminal', static function (): void {
    Suite::$courant->set('transfer_progress_tty', '/dev/tty');
    verifie('ouverture sans échec possible', transferProgressTtyOpen(), "dep_tty=; if { exec 3>'/dev/tty'; } 2>/dev/null; then dep_tty=1; fi");
    Suite::$courant->set('transfer_progress_tty', '');
    verifie('désactivé', transferProgressTtyOpen(), 'dep_tty=');
    Suite::$courant->set('transfer_progress_tty', '/inexistant/tty');
    verifie('terminal absent : pas d\'échec, pas de compteur', Shell::bash('set -e; ' . transferProgressTtyOpen() . '; echo "[$dep_tty]"'), "[]\n");
});

cas('transferRsync : avec un terminal, compteur sur une ligne au lieu des paliers (exécution réelle du script)', static function (): void {
    list($prod, $staging) = rsyncMemeServeur();
    $tty = dossierTemporaire() . '/tty';
    touch($tty);
    Suite::$courant->set('transfer_progress_tty', $tty);
    $capture = null;
    $fichier = dossierTemporaire() . '/sortie-rsync';
    file_put_contents($fichier, implode("\r", array(
        '      1.00K   5%   1.00MB/s    0:00:09',
        '     10.00K 100%   1.00MB/s    0:00:00 (xfr#2, to-chk=0/2)',
        "\nNumber of regular files transferred: 2\nTotal transferred file size: 10,240 bytes\n",
    )));
    Shell::quand('/--info=progress2/', rsyncSimule('cat ' . escapeshellarg($fichier), $capture));

    transferRsync($prod, '/p/', $staging, '/s/', array(), 0);
    $ecrit = (string) file_get_contents($tty);
    contient('progression sur le terminal', $ecrit, "\r      … 5% transférés (1.00K, 1.00MB/s)");
    contient('100 % sur le terminal', $ecrit, '… 100% transférés');
    verifie('ligne effacée à la fin', substr($ecrit, -4), "\r\033[K");
    absent('aucun palier en lignes', (string) $capture, 'transférés (');
    contient('bilan toujours en lignes', (string) $capture, 'fichiers transférés : 2');
});

cas('transferRsyncPreview : avec un terminal, compteur sur une ligne (exécution réelle du script)', static function (): void {
    list($prod, $staging) = rsyncMemeServeur();
    $tty = dossierTemporaire() . '/tty';
    touch($tty);
    Suite::$courant->set('transfer_progress_tty', $tty);
    $capture = null;
    Shell::quand('/--dry-run/', rsyncSimule("for i in $(seq 1 120); do printf '>f+++++++++ f%d\\n' \$i; done", $capture));

    verifie('bilan', transferRsyncPreview($prod, '/p/', $staging, '/s/', array(), 120), array('transfer' => 120, 'delete' => 0));
    $ecrit = (string) file_get_contents($tty);
    contient('compteur sur le terminal', $ecrit, "\r      … 100 fichiers analysés sur ~120");
    verifie('ligne effacée à la fin', substr($ecrit, -4), "\r\033[K");
    absent('aucun palier en lignes', (string) $capture, 'fichiers analysés');
});

cas('rsync réel entre deux dossiers : simulation puis copie', static function (): void {
    if (!rsync3()) {
        saute('rsync 3 absent');
    }

    Shell::$reel = true;
    $source = dossierTemporaire();
    $destination = dossierTemporaire();
    file_put_contents("$source/a.txt", 'a');
    file_put_contents("$source/b.txt", 'b');
    mkdir("$source/2024");
    file_put_contents("$source/2024/c.txt", 'c');
    Shell::bash("cp -p '$source/b.txt' '$destination/b.txt'");
    file_put_contents("$destination/obsolete.txt", 'x');

    verifie('simulation miroir', transferRsyncPreview(null, "$source/", null, "$destination/", array('--delete'), 3), array('transfer' => 2, 'delete' => 1));
    vrai('simulation : rien d\'écrit', !is_file("$destination/a.txt") && is_file("$destination/obsolete.txt"));

    verifie('simulation fusion', transferRsyncPreview(null, "$source/", null, "$destination/"), array('transfer' => 2, 'delete' => 0));

    transferRsync(null, "$source/", null, "$destination/", array('--delete'));
    verifie('copie', array(is_file("$destination/a.txt"), is_file("$destination/2024/c.txt"), is_file("$destination/obsolete.txt")), array(true, true, false));
    verifie('plus rien à faire', transferRsyncPreview(null, "$source/", null, "$destination/", array('--delete')), array('transfer' => 0, 'delete' => 0));

    leve('source absente : exception', static function () use ($destination): void {
        transferRsync(null, '/nexiste/pas/', null, "$destination/");
    }, \RuntimeException::class);
});

cas('transferFile : même serveur, aucun transfert', static function (): void {
    list($prod, $staging) = rsyncMemeServeur();

    verifie('chemin inchangé', transferFile($prod, '/srv/p/.dep/transfer/x/db.sql.gz', $staging, 'db.sql.gz'), '/srv/p/.dep/transfer/x/db.sql.gz');
    verifie('aucune commande', Shell::commandes(), array());
    contient('annoncé', sortie(), 'Même serveur : aucun transfert réseau nécessaire.');
});

cas('transferFile : local → distant, puis entre deux serveurs via le local', static function (): void {
    $staging = hote('staging-tf');
    $chemin = transferFile(null, '/tmp/db.sql.gz', $staging, 'db.sql.gz');
    verifie('dans le répertoire de travail distant', preg_match('#^/srv/' . preg_quote($staging->getAlias(), '#') . '/\.dep/transfer/\d{8}-\d{6}-[0-9a-f]{6}/db\.sql\.gz$#', $chemin), 1);
    uneCommande('rsync vers l\'hôte', '#^set -o pipefail\nrsync .*\'/tmp/db\.sql\.gz\' \'deploy@' . preg_quote($staging->getAlias(), '#') . '\.exemple\.test:/srv/#');

    Shell::reinitialiser();
    $prod = hote('prod-tf');
    $autre = hote('autre-tf');
    $chemin = transferFile($prod, '/srv/p/db.sql.gz', $autre, 'db.sql.gz');
    $rsyncs = array_values(array_filter(Shell::commandes('local'), static function (string $c): bool {
        return strpos($c, 'rsync ') !== false;
    }));
    verifie('deux rsync lancés en local', count($rsyncs), 2);
    contient('1 : source → local', $rsyncs[0] ?? '', "deploy@" . $prod->getAlias() . '.exemple.test:/srv/p/db.sql.gz');
    contient('2 : local → destination', $rsyncs[1] ?? '', $chemin);
});
