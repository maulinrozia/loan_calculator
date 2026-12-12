# Multi-Bank Debt & Payment Tracker (Cloudflare Pages + D1)

A single-file frontend (`index.html`) backed by Cloudflare Pages Functions (`functions/api/state.js`, `functions/api/versions.js`) and Cloudflare D1 (`schema.sql`).

All default accounts and payment logs in this repository are **empty (`[]`)** so no personal financial data is stored in Git. Your real accounts, balances, payment logs, version snapshots, and custom lock credentials are stored in your own Cloudflare D1 database.

---

## Option 1: One-Command Deploy (No AI Needed)

### Prerequisites
- [Node.js](https://nodejs.org/) (v18+)
- A free [Cloudflare](https://dash.cloudflare.com/) account

### Windows (PowerShell)
```powershell
.\deploy.ps1
```
Optional custom names:
```powershell
.\deploy.ps1 -ProjectName "my-debt-tracker" -DbName "my-debt-db"
```

### macOS / Linux (Bash)
```bash
chmod +x deploy.sh
./deploy.sh
```
Optional custom names:
```bash
CF_PAGES_PROJECT="my-debt-tracker" CF_D1_NAME="my-debt-db" ./deploy.sh
```

What the script does automatically:
1. Checks `npx wrangler whoami` (and opens `wrangler login` if needed).
2. Finds or creates your Cloudflare D1 database and updates `wrangler.toml` with your `database_id`.
3. Applies `schema.sql` (`tracker_state` and `state_versions` tables) to your remote D1 database.
4. Creates the Cloudflare Pages project if it does not exist yet and deploys the app.

---

## Option 2: Deploy Using Any Agentic AI

Open this repository in any AI coding agent (Antigravity, Claude Code, Cursor, Codex, Gemini CLI, etc.) and paste:

```text
Deploy this app to my Cloudflare account using the included deploy script:
1. Run `./deploy.ps1` (on Windows PowerShell) or `bash ./deploy.sh` (on macOS/Linux).
2. If Wrangler is not logged in, wait for me to complete `npx wrangler login`.
3. Verify the live site loads, `GET /api/state` returns HTTP 200 JSON, and `GET /api/versions` returns HTTP 200 JSON.
4. Report the live `.pages.dev` URL and remind me to change the default login (`admin` / `changeme`) inside Security settings.
```

---

## First-Time Login
- **Default Username:** `admin`
- **Default Password / PIN:** `changeme`
- Change both immediately after signing in via **Security** in the top bar (stored in your Cloudflare D1 database).
