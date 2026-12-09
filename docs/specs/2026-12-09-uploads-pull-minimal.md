# uploads:pull --minimal

## Intention

Certains sites ont plusieurs Go d'uploads. Pour travailler en local, on veut l'essentiel
de la mediatheque sans remplir le disque : ni les pieces jointes de Gravity Forms, ni les
sauvegardes des optimiseurs d'images, ni les gros fichiers.

- But : un pull partiel, leger et relancable, qui suffit a afficher le site en local.
- Hors perimetre : une copie fidele (c'est le pull complet), le choix des medias par page
  ou par la base, un proxy des fichiers absents vers le distant.
- Anti-but : supprimer quoi que ce soit en local, ou ecrire quoi que ce soit sur le serveur.

## Approches envisagees

1. **rsync direct, exclusions + plafond de taille par fichier** (retenue). Pas d'archive
   tar, donc rien d'ecrit sur le serveur ; un second pull ne transfere que les nouveautes.
   Le plafond s'applique fichier par fichier : un original lourd est ecarte, ses miniatures
   restent, ce qui suffit a l'affichage hors taille `full`.
2. Regroupement par original (original + declinaisons gardes ou ecartes ensemble) :
   ecartee, il faut lister tout l'arbre et reconstruire les groupes, pour un resultat plus
   lourd puisque ce sont les miniatures qui servent a l'affichage.
3. Exclusions seules, sans plafond : ecartee, une mediatheque de photos de 8 Mo resterait
   lourde.

Choix fait par l'utilisateur·rice : approche 1, plafond par defaut a 1 Mo.

## Conception

- Nouvelle option `--minimal` de `uploads:pull`. Avec `--favicon-only` : `error()`, les
  deux modes s'excluent.
- Deux reglages, surchargeables apres le `require_once` :
  - `uploads_pull_minimal_max_size` = `'1M'`, passe a `rsync --max-size`. Vide = pas de
    plafond.
  - `uploads_pull_minimal_exclude` = liste de motifs rsync, chacun passe en `--exclude=` :
    `/gravity_forms/`, `/ShortpixelBackups/`, `/backup/` (Imagify), `/wc-logs/`,
    `/woocommerce_uploads/`, `/wpforms/`, `/elementor/css/`, `/et-cache/`, et les extensions
    video et archive (`*.mp4`, `*.mov`, `*.m4v`, `*.webm`, `*.avi`, `*.zip`, `*.rar`,
    `*.7z`, `*.tar.gz`). Les motifs commencant par `/` sont ancres a la racine des uploads.
- Deroulement, a la suite de `transferUploadsPath($from)` :
  1. afficher le plafond et les exclusions appliques ;
  2. `mkdir -p` du dossier uploads local ;
  3. simulation par `transferRsyncPreview()` (lecture seule), avec les memes options et
     `--stats` : elle annonce le nombre de fichiers et le volume reellement a telecharger
     (exclusions, plafond et fichiers deja presents en local decomptes), dans la meme
     passe ; le volume figure aussi dans la question de l'etape 5 ;
  4. 0 fichier a transferer : « rien a faire », puis etape 7 avec question ;
  5. `transferConfirm('Ecrire N fichier(s) dans ./<uploads> ?', false)` ; en `-n`, la
     simulation s'affiche et rien n'est ecrit ;
  6. `transferRsync()` de la source vers le local, en fusion, sans `--delete` ;
  7. favicon garanti : la routine de `--favicon-only` (`transferPullFavicon()`) est relancee
     sans plafond ni exclusions et sans seconde question (la confirmation de l'etape 5
     suffit). Sans favicon defini ou introuvable sur la source : message, pas d'echec.
     Si la simulation ne trouve rien a transferer (etape 4), la routine tourne quand meme,
     avec sa propre question (defaut « non ») : une ecriture se confirme toujours. En `-n`,
     rien n'est ecrit.
- Pas de reutilisation d'archive (`transferReuseLocalArchive`), pas de `transferWorkdir()` :
  le mode ne cree aucun repertoire de travail, le triptyque de nettoyage reste celui de la
  tache (`transferResetState()` en tete, sans effet ici).
- Le pull complet reste inchange.
- Pourquoi une etape a part : pour rsync, `--max-size` l'emporte sur `--include`, un include
  du favicon dans le rsync principal ne le garantirait pas.

## Livrable

- Code dans `recipe/horizon-transfer.php`, a cote de `transferPullFavicon()`.
- Cas unitaires dans le fichier de tests des uploads, ligne(s) dans `tests/COUVERTURE.md`.
- README : tableau des taches, tableau de configuration (deux cles), section d'exemple.
- Bump de `HORIZON_TRANSFER_RECIPE` et tag a la publication.

## Laisse a l'implementation

- Le nom exact de la fonction (`transferPullMinimal()` par exemple).
- Le libelle des messages, dans le ton des messages existants.
