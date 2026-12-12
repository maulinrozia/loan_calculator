#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_NAME="${CF_PAGES_PROJECT:-multi-bank-debt-tracker}"
DB_NAME="${CF_D1_NAME:-debt-tracker-db}"
BRANCH="${CF_PAGES_BRANCH:-main}"

echo "==> Checking Wrangler & Cloudflare authentication..."
if ! npx --yes wrangler whoami >/dev/null 2>&1; then
  echo "Not logged in to Cloudflare. Running wrangler login..."
  npx --yes wrangler login
fi

resolve_d1_id() {
  npx --yes wrangler d1 list --json 2>/dev/null | node -e "
    let d=''; process.stdin.on('data',c=>d+=c); process.stdin.on('end',()=>{
      try {
        const list = JSON.parse(d);
        const found = list.find(x => x.name === process.argv[1]);
        if (found && found.uuid) process.stdout.write(found.uuid);
      } catch {}
    });
  " "$DB_NAME"
}

echo "==> Resolving D1 database '$DB_NAME' in your Cloudflare account..."
DB_ID="$(resolve_d1_id || true)"
if [ -z "$DB_ID" ]; then
  echo "Creating D1 database '$DB_NAME'..."
  CREATE_OUT="$(npx --yes wrangler d1 create "$DB_NAME")"
  DB_ID="$(printf '%s\n' "$CREATE_OUT" | sed -n 's/.*database_id *= *"\([^"]*\)".*/\1/p' | head -n 1)"
  if [ -z "$DB_ID" ]; then
    DB_ID="$(resolve_d1_id || true)"
  fi
fi

if [ -z "$DB_ID" ]; then
  echo "Error: Could not determine D1 database_id for '$DB_NAME'." >&2
  exit 1
fi
echo "Using D1 database_id: $DB_ID"

cat > "$SCRIPT_DIR/wrangler.toml" <<EOF
name = "$PROJECT_NAME"
pages_build_output_dir = "."
compatibility_date = "2026-12-01"

[[d1_databases]]
binding = "DB"
database_name = "$DB_NAME"
database_id = "$DB_ID"
EOF

echo "==> Applying schema.sql to remote D1 database '$DB_NAME'..."
npx --yes wrangler d1 execute "$DB_NAME" --remote --file="$SCRIPT_DIR/schema.sql"

echo "==> Ensuring Cloudflare Pages project '$PROJECT_NAME' exists..."
npx --yes wrangler pages project create "$PROJECT_NAME" --production-branch="$BRANCH" >/dev/null 2>&1 || true

echo "==> Deploying to Cloudflare Pages..."
npx --yes wrangler pages deploy "$SCRIPT_DIR" --project-name="$PROJECT_NAME" --branch="$BRANCH"

echo ""
echo "Deploy complete!"
echo "Default login: admin / changeme (change this immediately in Security settings)."
