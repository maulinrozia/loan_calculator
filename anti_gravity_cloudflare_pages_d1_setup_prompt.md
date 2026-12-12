# Anti Gravity Start-to-Finish Setup & Deployment Prompt

## Step 1: Prepare Your Workspace Folder
1. Create a new empty folder on your computer (e.g., `C:\Projects\multi-bank-debt-tracker` or `~/projects/multi-bank-debt-tracker`).
2. Download or copy the full code from your **`debt_tracker.html`** canvas and save it inside that folder as **`index.html`**.
3. Open that folder in **Anti Gravity** and paste the prompt below.

---

## Step 2: Copy & Paste This Complete Prompt into Anti Gravity

```text
I want you to take my existing single-file frontend (`index.html`) in this workspace and set up, verify, and deploy the complete full-stack application on Cloudflare Pages with a Cloudflare D1 SQLite database from start to finish.

Here is the context of `index.html`:
- It is a Multi-Bank Debt & Payment Tracker supporting multi-country profiles (Canada CAD, USA USD, India INR, UK GBP, Europe EUR), Canadian Bank Prime Rate + personal spread auto-calculation, configurable credit card/LOC billing rules, a Hidden Bank Trap Detector (residual trailing interest, promo rate cliffs, minimum-payment traps), a Smart Avalanche Payment Allocator, a searchable payment audit log, and a login lock screen.
- `index.html` already contains frontend sync functions (`hydrateFromCloudflareD1()` and `syncToCloudflareD1()`) that call `GET /api/state` and `POST /api/state` with JSON payloads `{ accounts, paymentHistory, primeRate, displayCurrency, updatedAt }`, and gracefully fall back to `localStorage` when offline.

Please execute all of the following steps from start to finish:

### 1. Scaffold Project & Backend Files
Verify `index.html` is at the project root, then create:
- `schema.sql`:
  CREATE TABLE IF NOT EXISTS tracker_state (
    id TEXT PRIMARY KEY,
    payload TEXT NOT NULL,
    updated_at TEXT NOT NULL
  );

- `functions/api/state.js` (Cloudflare Pages Function bound to `env.DB`):
  - `onRequestGet({ env })`: Query `SELECT payload FROM tracker_state WHERE id = 'primary'`. If found, return `row.payload` with status `200` and `Content-Type: application/json`; if no row exists yet, return `{}` with status `200`. Wrap in `try/catch` returning HTTP `500` JSON on error.
  - `onRequestPost({ request, env })`: Read raw body text (`await request.text()`), validate it parses as JSON, upsert into `tracker_state` (`INSERT INTO tracker_state (id, payload, updated_at) VALUES ('primary', ?1, ?2) ON CONFLICT(id) DO UPDATE SET payload = ?1, updated_at = ?2`) with `new Date().toISOString()`, and return `{ "ok": true, "updatedAt": "<iso>" }` with status `200`.

- `wrangler.toml`:
  name = "multi-bank-debt-tracker"
  pages_build_output_dir = "."
  compatibility_date = "2026-12-01"

  [[d1_databases]]
  binding = "DB"
  database_name = "debt-tracker-db"
  database_id = "<TO_BE_FILLED_BY_WRANGLER>"

- `.gitignore`: Ignore `.wrangler/`, `node_modules/`, and `.DS_Store`.

### 2. Provision Cloudflare D1 & Apply Schema
- Check Wrangler authentication (`npx wrangler whoami`). If not logged in, prompt me to complete `npx wrangler login`.
- Create the D1 database: `npx wrangler d1 create debt-tracker-db`
- Capture the resulting `database_id` UUID and write it into `wrangler.toml`.
- Apply `schema.sql` to both local and remote D1 instances:
  - `npx wrangler d1 execute debt-tracker-db --local --file=./schema.sql`
  - `npx wrangler d1 execute debt-tracker-db --remote --file=./schema.sql`

### 3. Local End-to-End Smoke Test
- Start Cloudflare Pages locally with D1 bound (`npx wrangler pages dev . --d1=DB=debt-tracker-db --port=8788`).
- Test `GET http://localhost:8788/api/state` and `POST http://localhost:8788/api/state` to confirm HTTP `200` responses and SQLite persistence, then stop the local dev server.

### 4. Deploy to Cloudflare Pages & Verify Live Sync
- Deploy the project to Cloudflare Pages:
  `npx wrangler pages deploy . --project-name=multi-bank-debt-tracker`
- Ensure the `DB` D1 binding is attached to the production environment of `multi-bank-debt-tracker` (via `wrangler.toml` or Cloudflare Pages binding configuration).
- Test `GET` and `POST` against the deployed `https://multi-bank-debt-tracker.pages.dev/api/state` endpoint to confirm HTTP `200`.
- Report back the live HTTPS URL, confirm that the top-left header badge switches from "Local Browser Storage" to "Cloudflare D1 Synced", and remind me to change the default login (`admin` / `changeme`) inside the app's **Security** settings after first sign-in.
```

---

## Reference File Contents (If Needed)

### `functions/api/state.js`
```javascript
export async function onRequestGet({ env }) {
  try {
    const row = await env.DB.prepare(
      "SELECT payload FROM tracker_state WHERE id = 'primary'"
    ).first();

    return new Response(row ? row.payload : JSON.stringify({}), {
      status: 200,
      headers: { "Content-Type": "application/json" }
    });
  } catch (err) {
    return new Response(JSON.stringify({ error: err.message }), {
      status: 500,
      headers: { "Content-Type": "application/json" }
    });
  }
}

export async function onRequestPost({ request, env }) {
  try {
    const body = await request.text();
    JSON.parse(body); // Ensure valid JSON before storing
    const now = new Date().toISOString();

    await env.DB.prepare(
      `INSERT INTO tracker_state (id, payload, updated_at)
       VALUES ('primary', ?1, ?2)
       ON CONFLICT(id) DO UPDATE SET payload = ?1, updated_at = ?2`
    ).bind(body, now).run();

    return new Response(JSON.stringify({ ok: true, updatedAt: now }), {
      status: 200,
      headers: { "Content-Type": "application/json" }
    });
  } catch (err) {
    return new Response(JSON.stringify({ error: err.message }), {
      status: 500,
      headers: { "Content-Type": "application/json" }
    });
  }
}
```

### `schema.sql`
```sql
CREATE TABLE IF NOT EXISTS tracker_state (
  id TEXT PRIMARY KEY,
  payload TEXT NOT NULL,
  updated_at TEXT NOT NULL
);
```