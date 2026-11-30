#!/usr/bin/env bash
# Run the plugin menu hook test in a throwaway Registry 5 stack.
# Usage: app/tests/docker/run.sh [--keep] [extra phpunit args]
# Set MENUHOOK_IMAGE to the Registry 5 base image to use.
set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
WT="$(cd "$HERE/../../.." && pwd)"
export WT
C=(docker compose -p menuhook -f "$HERE/compose.yaml")
keep=false
if [ "${1:-}" = "--keep" ]; then keep=true; shift; fi
if [ "$keep" = false ]; then trap '"${C[@]}" down -v --remove-orphans >/dev/null 2>&1 || true' EXIT; fi

LOG="$(mktemp)"
"${C[@]}" down -v --remove-orphans >/dev/null 2>&1 || true
"${C[@]}" up -d --wait >/dev/null 2>&1
"${C[@]}" exec -T registry bash -c '
  source /usr/local/lib/comanage_utils.sh
  OUTPUT=/dev/stdout
  comanage_utils::prepare_database_config
  set -e
  cd /srv/comanage-registry/app
  ./bin/cake database
  ./bin/cake setup --admin-given-name Test --admin-family-name Admin --admin-username test.admin
' > "$LOG" 2>&1 || { tail -40 "$LOG"; exit 1; }

"${C[@]}" exec -T --workdir /srv/comanage-registry/app registry bash -c '
  cp /patched/phpunit.xml.dist phpunit.xml.dist
  vendor/bin/phpunit "$@"
' _ "${@:-tests/TestCase/Controller/PluginMenuItemsTest.php}"
