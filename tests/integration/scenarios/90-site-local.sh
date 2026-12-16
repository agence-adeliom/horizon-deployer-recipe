#!/bin/bash
# Deux sites locaux pour un même code : staging déclare sa base, son URL et son dossier
# d'uploads locaux (transfer_local_env, transfer_local_uploads_path) ; les autres hôtes
# gardent le site local par défaut.
source /tests/lib/common.sh

DBNAME[local-b]=local_b
UPLOADS_B=$PROJECT/web/app/uploads-b

# Site B : copie de la base locale, reconnaissable à son marqueur et à son URL.
reset_b() {
    reset_all
    rm -rf "$UPLOADS_B"
    mysql -h db -uwp -pwp -e "DROP DATABASE IF EXISTS local_b; DROP DATABASE IF EXISTS local_absente; CREATE DATABASE local_b;" 2>/dev/null
    mysql -h db -uwp -pwp local_b <"$SNAPSHOTS/local.sql" 2>/dev/null
    sql local-b "UPDATE wp_options SET option_value='site-b' WHERE option_name='hdr_marker'; UPDATE wp_options SET option_value='http://local-b.test' WHERE option_name IN ('home', 'siteurl')"
}

marker() { sql "$1" "SELECT option_value FROM wp_options WHERE option_name='hdr_marker'"; }
home() { sql "$1" "SELECT option_value FROM wp_options WHERE option_name='home'"; }

log "db:pull staging : base B remplie, base par défaut intacte"
reset_b
HDR_LOCAL_DB=local_b dep_run 'y\ny\n' db:pull staging
assert_success
assert_contains "$OUT" "Site local : base local_b, URL http://local-b.test" "site visé annoncé"
assert_eq "$(marker local-b)" staging "base B importée depuis staging"
assert_eq "$(home local-b)" http://local-b.test "URL réécrite vers le site B"
assert_eq "$(marker local)" local "base par défaut intacte"
assert_eq "$(home local)" http://local.test "URL par défaut intacte"

log "db:pull production : hôte sans réglage, site par défaut"
reset_b
HDR_LOCAL_DB=local_b dep_run 'y\ny\n' db:pull production
assert_success
assert_contains "$OUT" "ne déclare pas transfer_local_env) : base local, URL http://local.test" "site par défaut annoncé"
assert_eq "$(marker local)" production "base par défaut importée"
assert_eq "$(marker local-b)" site-b "base B intacte"

log "db:pull staging, base locale absente : arrêt, jamais créée"
reset_b
HDR_LOCAL_DB=local_absente dep_run 'y\ny\n' db:pull staging
assert_failure
assert_contains "$OUT" "ne répond pas" "arrêt expliqué"
assert_eq "$(marker local)" local "base par défaut intacte"
assert_eq "$(mysql -h db -uwp -pwp -N -B -e "SHOW DATABASES LIKE 'local_absente'" 2>/dev/null)" "" "base non créée"

log "db:push staging depuis le local : la base B part"
reset_b
HDR_LOCAL_DB=local_b dep_run 'y\ny\n' db:push staging --from=local
assert_success
assert_eq "$(marker staging)" site-b "staging reçoit la base B"
assert_eq "$(home staging)" http://staging.test "URL réécrite vers staging"

log "uploads:pull staging : dossier B seulement"
reset_b
HDR_LOCAL_DB=local_b dep_run 'y\ny\n' uploads:pull staging
assert_success
assert_local_file "$UPLOADS_B/2023/05/seulement-staging.txt" "archive extraite dans le dossier B"
assert_no_local_file "$PROJECT/web/app/uploads/2023" "dossier par défaut intact"

log "uploads:pull staging --minimal : dossier B seulement"
reset_b
HDR_LOCAL_DB=local_b dep_run 'y\n' uploads:pull staging --minimal
assert_success
assert_local_file "$UPLOADS_B/2023/05/seulement-staging.txt" "copie dans le dossier B"
assert_no_local_file "$PROJECT/web/app/uploads/2023" "dossier par défaut intact"

log "uploads:push staging depuis le local, dossier B absent : staging intact"
reset_b
HDR_LOCAL_DB=local_b dep_run 'y\n' uploads:push staging --from=local --strategy=mirror
assert_failure
assert_remote_file staging "$(uploads_dir staging)/2023/05/seulement-staging.txt" "rien de supprimé sur staging"

log "uploads:push staging depuis le local : dossier B envoyé"
reset_b
mkdir -p "$UPLOADS_B" && echo b >"$UPLOADS_B/seulement-b.txt"
HDR_LOCAL_DB=local_b dep_run 'y\n' uploads:push staging --from=local --strategy=merge
assert_success
assert_remote_file staging "$(uploads_dir staging)/seulement-b.txt" "fichier du dossier B reçu"
assert_no_remote_file staging "$(uploads_dir staging)/local/seulement-local.txt" "dossier par défaut non envoyé"

rm -rf "$UPLOADS_B"
finish
