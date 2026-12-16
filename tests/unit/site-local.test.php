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
