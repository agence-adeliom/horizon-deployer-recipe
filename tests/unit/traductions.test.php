<?php
/*
 * Traductions : languageUpdateIsLocale, languageUpdateLocales, languageUpdateCommands, languageUpdateRun
 * et les tâches deploy:language et deploy:language-update.
 */

namespace Deployer;

/** Réponse à un test() de Deployer (`if …; then echo +marqueur; fi`) dont la commande correspond à $motif. */
function traductionsTestVrai(string $motif): void
{
    Shell::quand($motif, static function (array $appel): string {
        return preg_match('/echo (\+\w+); fi$/', $appel['commande'], $m) === 1 ? $m[1] : '';
    });
}

/** Hôte dont la release est installée, avec Gravity Forms actif ou non. */
function traductionsHote(bool $gravityForms, array $config = array()): \Deployer\Host\Host
{
    $h = hote('production', array_merge(array('release_or_current_path' => '/srv/production/releases/9'), $config));
    traductionsTestVrai('/core is-installed/');

    if ($gravityForms) {
        traductionsTestVrai('/plugin is-active gravityforms/');
    }

    return $h;
}

cas('languageUpdateIsLocale', static function (): void {
    foreach (array('fr_FR', 'de_DE_formal', 'pt_PT_ao90', 'fi', 'fr_BE', 'ast') as $locale) {
        vrai("$locale accepté", languageUpdateIsLocale($locale));
    }

    foreach (array('', 'FR_fr', 'fr-FR', 'Deprecated: x', "fr_FR'; rm -rf /", 'fr_FR ') as $valeur) {
        vrai("« $valeur » refusé", !languageUpdateIsLocale($valeur));
    }
});

cas('languageUpdateCommands : locales, mises à jour, Gravity Forms', static function (): void {
    verifie('fr_FR et Gravity Forms', languageUpdateCommands(array('fr_FR'), true), array(
        "language core install 'fr_FR' --skip-plugins --skip-themes",
        'language core update --skip-plugins --skip-themes',
        "language plugin install --all 'fr_FR' --skip-plugins --skip-themes",
        'language plugin update --all --skip-plugins --skip-themes',
        'eval \'if (class_exists("GFForms")) { GFForms::install_translations(); }\' --skip-themes',
    ));
    verifie('site en anglais, sans Gravity Forms : mises à jour seules', languageUpdateCommands(array(), false), array(
        'language core update --skip-plugins --skip-themes',
        'language plugin update --all --skip-plugins --skip-themes',
    ));
    verifie('deux locales', count(languageUpdateCommands(array('fr_FR', 'de_DE'), false)), 6);
});

cas('languageUpdateLocales : clé, ou langue active du site lue par WP-CLI', static function (): void {
    Shell::quand('/language core list --status=active/', "Deprecated: Creation of dynamic property in x.php\nfr_FR\n");
    verifie('détectée, lignes parasites écartées', languageUpdateLocales(), array('fr_FR'));
    uneCommande('lecture sans extensions ni thème', "#^wp language core list --status=active --field=language --skip-plugins --skip-themes$#");

    Shell::reinitialiser();
    Shell::quand('/language core list/', "en_US\n");
    verifie('en_US : rien à installer', languageUpdateLocales(), array());

    Shell::reinitialiser();
    Suite::$courant->set('language_update_locales', array('fr_FR', 'de_DE', 'fr_FR', 'pas une locale', 'en_US'));
    verifie('clé : dédoublonnée et filtrée', languageUpdateLocales(), array('fr_FR', 'de_DE'));
    verifie('clé : aucune lecture', Shell::commandes(), array());
});

cas('deploy:language : dans la release, chaque commande lancée, Gravity Forms si actif', static function (): void {
    $h = traductionsHote(true);
    Shell::quand('/language core list/', "fr_FR\n");

    tache('deploy:language', $h);
    $commandes = array_values(array_filter(Shell::commandes($h->getAlias()), static fn(string $c): bool => strpos($c, 'wp language') === 0 || strpos($c, 'wp eval') === 0));
    verifie('commandes', $commandes, array_map(static fn(string $c): string => "wp $c", array_merge(array('language core list --status=active --field=language --skip-plugins --skip-themes'), languageUpdateCommands(array('fr_FR'), true))));
    $appel = Shell::appel('/^wp eval/');
    verifie('lancée dans la release', $appel['cwd'] ?? null, '/srv/production/releases/9');
    contient('bilan', sortie(), 'Traductions installées et mises à jour (fr_FR), Gravity Forms compris.');
});

cas('deploy:language : un échec n\'est qu\'un avertissement', static function (): void {
    $h = traductionsHote(false, array('language_update_locales' => array('fr_FR')));
    Shell::quand('/language plugin install/', new \RuntimeException('Error: Could not connect to api.wordpress.org'));

    tache('deploy:language', $h);
    uneCommande('la suite tourne', '/language plugin update --all/');
    aucuneCommande('pas de Gravity Forms inactif', '/GFForms/');
    $sortie = sortie();
    contient('avertissement de la commande', $sortie, "« language plugin install --all 'fr_FR' --skip-plugins --skip-themes » en échec (Error: Could not connect");
    contient('bilan', $sortie, 'avec 1 commande(s) en échec : le déploiement continue.');
});

cas('deploy:language : WordPress non installé, langue illisible', static function (): void {
    $h = hote('premier', array('release_or_current_path' => '/srv/premier/releases/1'));
    tache('deploy:language', $h);
    contient('ignorée', sortie(), 'WordPress n\'est pas installé sur cet hôte : traductions ignorées.');
    aucuneCommande('aucune commande de langue', '/wp language/');

    Shell::reinitialiser();
    $h = traductionsHote(false);
    Shell::quand('/language core list/', new \RuntimeException('Error: boom'));
    tache('deploy:language', $h);
    contient('lecture en échec', sortie(), 'langue du site illisible');
    uneCommande('mises à jour quand même', '/language core update/');
    aucuneCommande('aucune installation', '/language core install/');
});

cas('deploy:language-update : inerte par défaut, invoque deploy:language sur activation', static function (): void {
    tache('deploy:language-update', hote('staging'));
    verifie('aucune commande', Shell::commandes(), array());
    verifie('rien d\'affiché', sortie(), '');

    $h = traductionsHote(false, array('language_update' => true, 'language_update_locales' => array('fr_FR')));
    tache('deploy:language-update', $h);
    uneCommande('deploy:language lancée', "#^wp language core install 'fr_FR'#");
});
