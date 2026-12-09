#!/bin/bash
#
# Prépare l'instance wp-env (http://localhost:8888) pour valider à la main le
# bandeau d'avis WordPress.org : un compte par état, compteur d'imports réglé.
# Idempotent : relancer le script remet chaque compte dans son état initial.
#
# Usage (depuis wp-env-test/, wp-env démarré) :
#   bash review-notice-fixtures.sh          # compteur à 10 (seuil atteint)
#   bash review-notice-fixtures.sh below    # compteur à 9 (aucun bandeau)
#
# Comptes (mot de passe "password", instance locale uniquement) :
#   admin-neuf            bandeau visible
#   admin-reporte         « Plus tard » actif (report dans 30 jours) : masqué
#   admin-reporte-expire  report échu (2 reports déjà faits) : visible, dernier affichage
#   admin-3-reports       3 reports : masqué définitivement
#   admin-fait            « Déjà fait » : masqué définitivement
#   editeur               rôle éditeur, sans manage_options : jamais de bandeau

set -e

COUNT=10
if [ "${1:-}" = "below" ]; then
  COUNT=9
fi

# Un seul appel wp-env : chaque "wp-env run" coûte plusieurs secondes.
wp-env run cli bash -c "
set -e
ensure_user() {
  if ! wp user get \"\$1\" --field=ID >/dev/null 2>&1; then
    wp user create \"\$1\" \"\$1@example.test\" --role=\"\$2\" --user_pass=password --quiet
  fi
  wp user set-role \"\$1\" \"\$2\" --quiet
  wp user meta delete \"\$1\" eimn_review_notice --quiet >/dev/null 2>&1 || true
}
NOW=\$(date +%s)
LATER=\$((NOW + 30 * 86400))
PAST=\$((NOW - 60))

ensure_user admin-neuf administrator
ensure_user admin-reporte administrator
wp user meta update admin-reporte eimn_review_notice \"{\\\"status\\\":\\\"\\\",\\\"snoozed_until\\\":\$LATER,\\\"snoozes\\\":1}\" --format=json --quiet
ensure_user admin-reporte-expire administrator
wp user meta update admin-reporte-expire eimn_review_notice \"{\\\"status\\\":\\\"\\\",\\\"snoozed_until\\\":\$PAST,\\\"snoozes\\\":2}\" --format=json --quiet
ensure_user admin-3-reports administrator
wp user meta update admin-3-reports eimn_review_notice \"{\\\"status\\\":\\\"\\\",\\\"snoozed_until\\\":\$PAST,\\\"snoozes\\\":3}\" --format=json --quiet
ensure_user admin-fait administrator
wp user meta update admin-fait eimn_review_notice '{\"status\":\"done\",\"snoozed_until\":0,\"snoozes\":0}' --format=json --quiet
ensure_user editeur editor

wp option delete eimn_successful_imports --quiet >/dev/null 2>&1 || true
wp option add eimn_successful_imports $COUNT --autoload=no --quiet
echo \"Compteur eimn_successful_imports = \$(wp option get eimn_successful_imports)\"
for U in admin-neuf admin-reporte admin-reporte-expire admin-3-reports admin-fait editeur; do
  echo \"  \$U : \$(wp user meta get \$U eimn_review_notice --format=json 2>/dev/null || echo '(aucun état)')\"
done
"

echo
echo "Connexion : http://localhost:8888/wp-login.php (mot de passe : password)"
echo "Écrans    : http://localhost:8888/wp-admin/  et  http://localhost:8888/wp-admin/admin.php?page=eimn-import"
