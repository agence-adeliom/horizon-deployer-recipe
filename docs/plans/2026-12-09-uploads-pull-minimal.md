# uploads:pull --minimal Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add `dep uploads:pull <host> --minimal`, a direct rsync of the remote uploads that skips configured folders and extensions and every file over 1 MB, and always brings the favicon.

**Architecture:** One pure function builds and validates the rsync filter options from two settings; one function runs the pull (preview, confirmation, rsync), alongside `transferPullFavicon()`. `uploads:pull` dispatches to it before any archive logic, like `--favicon-only`.

**Tech Stack:** PHP 7.4+, Deployer 7.4+/8, rsync, the test harness in `tests/unit/bootstrap.php`.

**Spec:** `docs/specs/2026-12-09-uploads-pull-minimal.md`

## Global Constraints

- Everything stays in `recipe/horizon-transfer.php`, namespace `Deployer`, global functions prefixed `transfer*`, PHP 7.4 syntax (no named arguments, no `match`).
- No direct `run()` / `runLocally()` with an options array: use `transferRun()`, `transferRsync()`, `transferRsyncPreview()`.
- Defaults: `set('uploads_pull_minimal_max_size', '1M')` and `set('uploads_pull_minimal_exclude', [...])` with exactly: `/gravity_forms/`, `/ShortpixelBackups/`, `/backup/`, `/wc-logs/`, `/woocommerce_uploads/`, `/wpforms/`, `/elementor/css/`, `/et-cache/`, `*.mp4`, `*.mov`, `*.m4v`, `*.webm`, `*.avi`, `*.zip`, `*.rar`, `*.7z`, `*.tar.gz`.
- Empty max size = no `--max-size` option.
- Nothing written on the server (no `transferWorkdir()`), nothing deleted locally (never `--delete`), no archive reuse.
- `transferConfirm(..., false)`: default answer "no"; with `-n` the preview runs and nothing is written.
- `--minimal` together with `--favicon-only`: `error()` before any remote command.
- Favicon guaranteed: after the minimal rsync, `transferPullFavicon()` runs without cap or exclusions. It asks no second question after a confirmed minimal pull; it asks its own question when the preview found nothing to transfer. A missing favicon is a message, never a failure. (`--max-size` beats `--include` in rsync, hence a separate step.)
- User-facing messages in French, inclusive writing with the middle dot where a person is named generically, French typography in messages (non-breaking space before `:` `?` `!`, guillemets).
- Tests: fictitious fixtures only. Each new function gets cases and a line in `tests/COUVERTURE.md`.
- Commits in French, conventional format (`feat:`, `docs:`, `test:`).

## Review Focus

1. Malformed max size in the inventory (`'1 Mo'`, `'abc'`): expect `\InvalidArgumentException` before any remote command, not an rsync error mid-run. Test in Task 1.
2. Exclude setting given as a single string instead of a list: expect it to be treated as a one-item list, not a TypeError. Test in Task 1.
3. Pattern with a space or a quote (`/Mes fichiers/`): expect it to reach rsync as one argument (escaped). Test in Task 2 (real execution).
4. Simulation finds 0 file to transfer (local copy already up to date): expect "rien a faire", then only the favicon question. Test in Task 2.
5. Local uploads folder absent (fresh clone): expect `mkdir -p` then a successful pull. Test in Task 2 (real execution).

---

### Task 1: Settings, option and filter builder

**Files:**
- Modify: `recipe/horizon-transfer.php` (settings near `uploads_path` l. 82, option near `favicon-only` l. 272, new function before `transferPullFavicon()`)
- Test: `tests/unit/declarations.test.php`, `tests/unit/uploads.test.php`

**Interfaces:**
- Produces: `transferMinimalRsyncOptions(): array` returning a list of strings: one `--exclude=<pattern>` per pattern, in setting order, then `--max-size=<value>` if the value is not empty. Throws `\InvalidArgumentException` if the max size does not match `/^\d+(\.\d+)?[KMGkmg]?$/` (message names the setting and the value) or if a pattern is empty or contains a newline. A string setting is read as a one-item list.
- Produces: option `minimal` (`InputOption::VALUE_NONE`, description `uploads:pull : ne recupere que l'essentiel des uploads (exclusions et plafond de taille)` with accents).

- [ ] **Step 1: Write the failing tests**

In `declarations.test.php`: add `'minimal' => false` to the expected options, and the two defaults (exact values from Global Constraints) to `valeurs par defaut`.

In `uploads.test.php`, case `transferMinimalRsyncOptions : filtres et plafond`:
- defaults: first item `'--exclude=/gravity_forms/'`, last item `'--max-size=1M'`, count 18;
- `set('uploads_pull_minimal_max_size', '')`: no item starts with `--max-size`;
- `set('uploads_pull_minimal_exclude', '*.psd')` and max `'500K'`: exactly `['--exclude=*.psd', '--max-size=500K']`;
- `leve()` with `\InvalidArgumentException` for max `'1 Mo'`, for max `'abc'`, for a pattern `''`, for a pattern `"a\nb"`.

- [ ] **Step 2: Run to verify they fail**

Run: `php tests/run.php declarations uploads`
Expected: FAIL (`--minimal` not declared, function undefined).

- [ ] **Step 3: Implement** the two `set()`, the `option()`, and `transferMinimalRsyncOptions()` with a docblock explaining why the max size is per file (originals over the cap are skipped, their thumbnails kept).

- [ ] **Step 4: Run to verify they pass**

Run: `php tests/run.php declarations uploads`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add recipe/horizon-transfer.php tests/unit/declarations.test.php tests/unit/uploads.test.php
git commit -m "feat: reglages et filtres rsync de uploads:pull --minimal"
```

### Task 2: The minimal pull and its wiring in uploads:pull

**Files:**
- Modify: `recipe/horizon-transfer.php` (new function after `transferPullFavicon()`, dispatch in `uploads:pull` l. ~2695, task `desc()`)
- Test: `tests/unit/uploads.test.php`, `tests/unit/taches.test.php`

**Interfaces:**
- Consumes: `transferMinimalRsyncOptions()` (Task 1), `transferRsyncPreview(?Host, string, ?Host, string, array, int): array{transfer:int, delete:int}`, `transferRsync(?Host, string, ?Host, string, array): void`, `transferConfirm(string, bool): bool`, `transferProjectRoot()`.
- Produces: `transferPullMinimal(Host $from, string $remoteUploads, string $uploads): void`.
- Changes: `transferPullFavicon(Host $from, string $remoteUploads, string $uploads, bool $confirm = true): void`. With `$confirm === false` the `transferConfirm()` is skipped; every other behavior (base lookup, presence check, messages) is unchanged. Existing callers keep the default.

Behavior, in order:
1. Build options (exceptions propagate before any rsync).
2. `info()` the cap (`Plafond : 1M par fichier` or `aucun plafond`) and the exclusion patterns, one line.
3. `runLocally('mkdir -p ' . escapeshellarg(<root>/<uploads>))`.
4. `transferRsyncPreview($from, <remote>/, null, <local>/, $options)`; `transfer === 0` -> `info('Rien a faire...')`, then `transferPullFavicon($from, $remoteUploads, $uploads, true)`, return.
5. `transferConfirm(sprintf('Ecrire %d fichier(s) dans ./%s ?', $n, $uploads), false)` (accents in code); no -> `Rien n'a ete ecrit.`, return (no favicon either).
6. `transferRsync($from, <remote>/, null, <local>/, $options)`, then a summary line with the count and the local path.
7. `transferPullFavicon($from, $remoteUploads, $uploads, false)`.

Trailing slash on both paths: the content of the folder is synced, not the folder.

Dispatch in `uploads:pull`: if both `favicon-only` and `minimal` -> `error('--favicon-only et --minimal ne se combinent pas.')` as the first statement after `transferResetState()`. Then, next to the favicon branch, `minimal` -> `transferUploadsPath($from)`, `info` of the path, `transferPullMinimal()`, return. Update the task `desc()` to mention `--minimal`.

- [ ] **Step 1: Write the failing tests**

In `uploads.test.php`:
- `transferPullMinimal : simulation, confirmation, rsync filtre` (mocked): `Shell::quand('/--dry-run/', '   → 3 fichier(s) à transférer, 0 à supprimer à la destination.', 'local')`, answer `y`; assert one non-dry-run rsync containing `'--exclude=/gravity_forms/'` and `'--max-size=1M'`, from `<host>:/srv/p/shared/uploads/` to `escapeshellarg("$racine/web/app/uploads/")`; no command contains `--delete`; output contains `3 fichier(s)`.
- `transferPullMinimal : rien a faire` (mocked, preview returns `0 fichier(s)`, favicon fixture as in `uploadsFavicon('local')` with `ls -1` listing it, answer `y`): output contains `Rien à faire` and `Favicon récupéré`; besides the dry-run, the only rsync is the favicon one (`--include=icone.png`, no `--max-size`).
- `transferPullMinimal : favicon sans seconde question` (mocked, preview `3 fichier(s)`, favicon fixture, a single answer `y`): two non-dry-run rsync, the second with `--include=` and without `--max-size`; no unanswered question (the harness fails on a missing answer).
- `transferPullMinimal : sans favicon, pas d'echec` (preview `3 fichier(s)`, `site_icon` empty on both sides, answer `y`): output contains `Aucun favicon défini`, the task completes.
- `transferPullFavicon : sans question quand $confirm vaut false` (interactive input, no answer provided, favicon fixture): the rsync runs, no question is asked.
- `transferPullMinimal -n : simulation seule`: non-interactive input; output contains `Rien n'a été écrit.`, no rsync without `--dry-run`.
- `transferPullMinimal : execution reelle` (skip without rsync 3, like `rsync.test.php`): `Shell::$reel = true`, `dossierTemporaire()` source with `2024/05/photo.jpg` (10 KB), `2024/05/grosse.jpg` (2 MB), `gravity_forms/1-abc/cv.pdf`, `Mes fichiers/a.txt`, `video.mp4` (1 KB); setting exclude adds `/Mes fichiers/`; source host `hoteLocal()` whose uploads path is the temp dir; local uploads folder absent beforehand. Assert only `2024/05/photo.jpg` exists locally afterwards.

In `taches.test.php`:
- `uploads:pull --minimal : rsync direct, sans archive`: assert no `tar ` and no `find ` command, no `mkdir` on the remote host, one rsync with `--max-size=1M`.
- `uploads:pull --favicon-only --minimal : refuse`: `leve()` on the task, no remote command (`Shell` journal has no call on the host).

- [ ] **Step 2: Run to verify they fail**

Run: `php tests/run.php uploads taches`
Expected: FAIL (function undefined, option ignored).

- [ ] **Step 3: Implement** `transferPullMinimal()`, the `$confirm` parameter of `transferPullFavicon()` and the dispatch as described above.

- [ ] **Step 4: Run the whole suite**

Run: `php tests/run.php && php -l recipe/horizon-transfer.php`
Expected: all cases PASS (known `casBug` reported as before), no syntax error.

- [ ] **Step 5: Commit**

```bash
git add recipe/horizon-transfer.php tests/unit/uploads.test.php tests/unit/taches.test.php
git commit -m "feat: uploads:pull --minimal, rsync direct sans les fichiers lourds"
```

### Task 3: Documentation and version

**Files:**
- Modify: `README.md` (task table l. 99, examples near l. 118, new section after "Recuperer le seul favicon" l. 905, configuration table near l. 1009)
- Modify: `tests/COUVERTURE.md` (row `uploads:pull` l. 136, new rows for the two functions, options row l. 151)
- Modify: `recipe/horizon-transfer.php` (`HORIZON_TRANSFER_RECIPE` -> `1.12.0`, header usage block l. 13)
- Modify: `CLAUDE.md` (one sentence in "Nature du depot" naming `--minimal`)

- [ ] **Step 1: Update README**: task table mentions `--minimal`; one example `dep uploads:pull production --minimal`; section "Recuperer l'essentiel des uploads" (what is excluded, the per-file cap and its effect on originals vs thumbnails, the favicon always fetched, rsync direct so relaunching only fetches new files, nothing deleted locally, how to override the two settings in `deploy.php`); two rows in the configuration table. French typography rules of the org apply in README.
- [ ] **Step 2: Update COUVERTURE.md and CLAUDE.md** as listed.
- [ ] **Step 3: Bump the version** to `1.12.0`.
- [ ] **Step 4: Verify**

Run: `php tests/run.php declarations && composer validate`
Expected: PASS, `./composer.json is valid`.

- [ ] **Step 5: Commit**

```bash
git add README.md tests/COUVERTURE.md CLAUDE.md recipe/horizon-transfer.php docs/specs/2026-12-09-uploads-pull-minimal.md docs/plans/2026-12-09-uploads-pull-minimal.md
git commit -m "docs: uploads:pull --minimal, version 1.12.0"
```

The git tag `v1.12.0` is created at publication, on the user's request only.
