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
