#!/usr/bin/env bash
# Verify that deploy/upgrade.sh restores application service mode after a failed migration.
set -Eeuo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
[[ -f "$ROOT_DIR/.env" ]] || { echo "Run this test after the clean-install job has created .env." >&2; exit 1; }

TMP_DIR="$(mktemp -d)"
trap 'rm -rf "$TMP_DIR"' EXIT
mkdir -p "$TMP_DIR/bin" "$TMP_DIR/backups"
export MOCK_DOCKER_LOG="$TMP_DIR/docker.log"

cat > "$TMP_DIR/bin/docker" <<'MOCK'
#!/usr/bin/env bash
set -Eeuo pipefail
printf '%s\n' "$*" >> "$MOCK_DOCKER_LOG"
case "$*" in
  *"pg_dump"*) printf 'mock-postgres-custom-dump\n'; exit 0 ;;
  *"tar -czf -"*) tar -czf - --files-from /dev/null; exit 0 ;;
  *"php artisan migrate --force"*) exit 42 ;;
  *) exit 0 ;;
esac
MOCK
chmod +x "$TMP_DIR/bin/docker"

set +e
PATH="$TMP_DIR/bin:$PATH" ANERP_BACKUP_DIR="$TMP_DIR/backups" bash "$ROOT_DIR/deploy/upgrade.sh"
status=$?
set -e

if [[ "$status" -eq 0 ]]; then
  echo "Expected the simulated migration to fail." >&2
  exit 1
fi
grep -Fq 'php artisan down' "$MOCK_DOCKER_LOG"
grep -Fq 'php artisan migrate --force' "$MOCK_DOCKER_LOG"
grep -Fq 'php artisan up' "$MOCK_DOCKER_LOG" || {
  echo "Upgrade failure did not restore Laravel service mode." >&2
  cat "$MOCK_DOCKER_LOG" >&2
  exit 1
}
find "$TMP_DIR/backups" -maxdepth 1 -type f -name 'anerp-db-*.dump' -size +0c | grep -q .
find "$TMP_DIR/backups" -maxdepth 1 -type f -name 'anerp-storage-*.tar.gz' -size +0c | grep -q .
find "$TMP_DIR/backups" -maxdepth 1 -type f -name 'anerp-env-*' -size +0c | grep -q .
echo "Upgrade failure recovery test passed: backup artifacts retained and maintenance mode cleared."
