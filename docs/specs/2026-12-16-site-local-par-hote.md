# Un site local par hôte

## Intention

Un même code peut servir plusieurs sites (deux marques, par exemple), chacun avec ses
hôtes. En local, le recipe ne connaît qu'un site : `db:pull marque-b:staging` écrase la
base de la marque A, et `uploads:pull` mélange les uploads. On veut pouvoir indiquer,
hôte par hôte, le site local correspondant.

- But : les quatre tâches de transfert visent le bon site local, dans les deux sens.
- Hors périmètre : la configuration DDEV et Bedrock, la création des bases, les hooks PHP.
- Anti-but : changer quoi que ce soit pour un projet qui n'utilise pas ces clés.

## Contrainte première : aucune régression

Les projets existants reçoivent la version par un simple `composer update`. Sans les
nouvelles clés : mêmes commandes, mêmes questions, mêmes messages, même ordre. Seule
exception : le correctif de réutilisation décrit plus bas.

Preuve attendue :
- les cas unitaires existants passent sans être modifiés ;
- une comparaison rejoue les mêmes scénarios des quatre tâches avec le recipe du tag
  `v1.14.0` et avec le nouveau : journal des commandes et sortie identiques ;
- les tests d'intégration passent sous Deployer 7 et 8.

## Approches envisagées

1. Surcharger `bin/wp_local` par hôte (`env DB_NAME=... wp`) : presque rien à coder, mais
   peu lisible, sans contrôle de la base visée, et la détection de WP-CLI est perdue.
2. **Déclarer la destination locale par hôte** (retenue) : lisible, contrôlable, inerte
   par défaut.
3. Hooks PHP à chaque étape : souples, mais chaque point d'accroche devient une interface
   à maintenir, sans besoin concret aujourd'hui.

## Configuration

    marque-b:staging:
      transfer_local_env:
        WP_ENV: marque-b
        WP_HOME: https://marque-b.ddev.site
        WP_SITEURL: https://marque-b.ddev.site/wp
        DB_NAME: marque_b
      transfer_local_uploads_path: web/app/uploads-marque-b

- `transfer_local_env` (défaut `[]`) : variables passées aux commandes WP-CLI locales.
- `transfer_local_uploads_path` (défaut `''`, soit `uploads_path`) : dossier local des
  uploads, relatif à la racine du projet. Chemin absolu ou contenant `..` : refusé.

## Conception

- **Hôte de référence.** Le site local est celui de l'hôte distant de l'opération : la
  source d'un pull, la destination d'un push, même si `--to` désigne un autre hôte que
  l'hôte courant. Chaque tâche de transfert le fixe à son début. Entre deux hôtes
  distants, les clés sont ignorées.
- **Injection en un seul point.** `transferWpBin(null)` rend
  `env NOM='valeur' ... {{bin/wp_local}}` si des variables sont déclarées, et exactement
  `{{bin/wp_local}}` sinon. Les commandes suggérées passent par le même chemin. La
  détection du binaire (`command -v`, closure `bin/wp_local`) reste sans variables.
- **Validation.** Noms : `^[A-Za-z_][A-Za-z0-9_]*$`. Valeurs scalaires, échappées par
  `escapeshellarg()` ; `null` et tableau refusés. Les valeurs apparaissent dans `-vvv` et
  dans les commandes suggérées : le README déconseille d'y mettre un mot de passe.
- **Contrôle du site local** (seulement si `transfer_local_env` est renseigné), dans
  `db:pull` avant la question d'import, et dans `db:push` depuis le local avant la
  confirmation de la destination :
  1. lire `DB_NAME` et `WP_HOME` par `wp config get` et les afficher ;
  2. une valeur déclarée différente de la valeur lue, ou illisible, arrête la tâche
     (slash final de `WP_HOME` ignoré) ;
  3. `SELECT 1` doit répondre, sinon arrêt avec la sortie de WP-CLI ; la base n'est jamais
     créée (une faute de frappe dans `DB_NAME` passerait inaperçue), mais le message
     donne la commande DDEV qui la crée avec les droits nécessaires ;
  4. variables déclarées sans `DB_NAME` : avertissement, la base est celle par défaut.

  Dans `db:pull`, le dump téléchargé est conservé, donc réutilisable après correction.
- **Uploads.** Les pulls créent le dossier local s'il manque, après confirmation. Un push
  depuis un dossier absent échoue et ne le crée pas : un dossier vide en mode miroir
  viderait le distant. Les archives contiennent des chemins relatifs (`tar -C ... .`),
  l'extraction dans un autre dossier fonctionne donc sans renommage.
- **Réutilisation des dumps et archives (correctif pour tous).** Le motif
  `db-prod-*.sql.gz` trouve aussi `db-prod-b-<date>.sql.gz`, dump d'un autre hôte. Un
  fichier est écarté si la partie couverte par `*` est un texte suivi de
  `-<AAAAMMJJ-HHMMSS>` (`b-20261216-120000`). Tous les autres noms, fichiers renommés à la
  main compris, restent proposés comme aujourd'hui.

## Vérifié

- Une variable d'environnement l'emporte sur `.env` avec phpdotenv 4.2.2, 4.3.0 et 5.6.2 à
  5.8.1 (oscarotero/env 2.1.1), avec `variables_order` `EGPCS` ou `GPCS`. Avec
  `createMutable()`, ce serait l'inverse : le contrôle du site local arrêterait la tâche.
- Les commandes locales lisent bien la configuration de l'hôte courant.

## Écarts avec la demande

- L'affichage de la base et de l'URL avant import n'a lieu qu'avec `transfer_local_env`,
  pour ne pas changer la sortie des projets existants.
- `db:pull` ne sauvegarde pas la base locale aujourd'hui. Ce chantier ne l'ajoute pas.

## Livrable

- `recipe/horizon-transfer.php`, cas unitaires et `tests/COUVERTURE.md`.
- Scénario d'intégration avec deux bases locales.
- README (configuration et exemple) et CLAUDE.md (invariants).
- Version 1.15.0. Le tag et la publication attendent un accord explicite.
