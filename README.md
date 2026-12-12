<div align="center">

<img src="assets/hero-banner.jpg" alt="Multi-Bank Debt & Payment Tracker Hero Banner" width="100%" />

# Multi-Bank Debt & Payment Tracker

**A zero-dependency, single-file debt payoff dashboard with Cloudflare Pages Functions & Cloudflare D1 versioned persistence.**

[![Cloudflare Pages](https://img.shields.io/badge/Cloudflare-Pages-F38020?style=for-the-badge&logo=cloudflare&logoColor=white)](https://pages.cloudflare.com/)
[![Cloudflare D1](https://img.shields.io/badge/Cloudflare-D1%20SQLite-F38020?style=for-the-badge&logo=cloudflare&logoColor=white)](https://developers.cloudflare.com/d1/)
[![WordPress Plugin](https://img.shields.io/badge/WordPress-SQL%20Plugin-21759B?style=for-the-badge&logo=wordpress&logoColor=white)](#option-2-wordpress-plugin-100-self-hosted-no-cloudflare)
[![License: GPL v2+](https://img.shields.io/badge/License-GPL%20v2%2B-blue?style=for-the-badge)](LICENSE)
[![Zero Personal Data](https://img.shields.io/badge/Repo%20Data-Zero%20Defaults-10B981?style=for-the-badge)](#privacy--zero-data-design)

</div>

---

## Why This Project?

Most debt trackers either lock your financial data in someone else's cloud or require heavy build toolchains to self-host. This tracker gives you a **full-stack personal finance app** that deploys to your own **free Cloudflare account** in under a minute — with **zero personal data** stored in Git.

## Key Features

| Capability | Description |
| :--- | :--- |
| **Multi-Country & Multi-Currency** | Supports **CAD, USD, INR, GBP, and EUR** profiles with configurable bank prime rates and personal spreads. |
| **Smart Avalanche Allocator** | Ranks credit cards and lines of credit by APR to minimize total interest paid and accelerate payoff dates. |
| **Hidden Bank Trap Detector** | Flags residual trailing interest, promotional rate cliffs, and minimum-payment traps before they cost you. |
| **Versioned Cloud Sync (D1)** | Persists accounts, payment audit logs, and lock credentials to **Cloudflare D1** with up to 50 restorable snapshots. |
| **Built-In Lock Screen** | Protects your live dashboard behind username/password authentication stored in your private D1 database. |
| **Zero-Build Frontend** | Pure HTML/JS/Tailwind frontend (`index.html`) paired with serverless Pages Functions (`functions/api/`). |

---

## Architecture

```mermaid
flowchart LR
    U[Browser / Dashboard] -->|Static UI| P[Cloudflare Pages<br/>index.html]
    U -->|GET / POST /api/state| F1[Pages Function<br/>functions/api/state.js]
    U -->|GET / POST /api/versions| F2[Pages Function<br/>functions/api/versions.js]
    F1 --> D1[(Cloudflare D1<br/>tracker_state)]
    F2 --> D1V[(Cloudflare D1<br/>state_versions)]
```

---

## Quick Start (One-Command Deploy)

### Prerequisites
- [Node.js](https://nodejs.org/) **v18+**
- A free [Cloudflare](https://dash.cloudflare.com/) account

### Windows (PowerShell)
```powershell
.\deploy.ps1
```
Optional custom project or database name:
```powershell
.\deploy.ps1 -ProjectName "my-debt-tracker" -DbName "my-debt-db"
```

### macOS / Linux (Bash)
```bash
chmod +x deploy.sh
./deploy.sh
```
Optional custom project or database name:
```bash
CF_PAGES_PROJECT="my-debt-tracker" CF_D1_NAME="my-debt-db" ./deploy.sh
```

**What the deploy script automates:**
1. Verifies Wrangler auth (`npx wrangler whoami`, launching `wrangler login` if needed).
2. Finds or creates a D1 database in **your** Cloudflare account and updates your local gitignored `wrangler.toml`.
3. Applies `schema.sql` (`tracker_state` and `state_versions`) remotely.
4. Creates the Cloudflare Pages project if missing and deploys the site.

### Updating Your Cloudflare Deployment
Whenever new fixes or features are pushed to `main`, pull and redeploy (your D1 database data is preserved):
```powershell
git pull origin main
.\deploy.ps1   # or ./deploy.sh on macOS/Linux
```

---

## Deploy with Any Agentic AI

Open this repository in **Antigravity**, **Claude Code**, **Cursor**, **Codex**, **Gemini CLI**, or any coding agent and paste:

```text
Deploy this app to my Cloudflare account using the included deploy script:
1. Run `./deploy.ps1` (on Windows PowerShell) or `bash ./deploy.sh` (on macOS/Linux).
2. If Wrangler is not logged in, wait for me to complete `npx wrangler login`.
3. Verify the live site loads, `GET /api/state` returns HTTP 200 JSON, and `GET /api/versions` returns HTTP 200 JSON.
4. Report the live `.pages.dev` URL and remind me to change the default login (`admin` / `changeme`) inside Security settings.
```

---

## Option 2: WordPress Plugin (100% Self-Hosted, No Cloudflare)

Prefer to keep everything inside your own WordPress site and SQL database with **zero external services**?

1. Download **`multi-bank-debt-tracker-wp.zip`** from the [GitHub Releases](https://github.com/maulinrozia/loan_calculator/releases) page (or zip `wordpress-plugin/multi-bank-debt-tracker`).
2. In WordPress Admin, go to **Plugins → Add New → Upload Plugin**, upload the ZIP, and click **Activate**.
3. Open **Debt Tracker** in the left WordPress Admin menu, or embed `[debt_tracker]` on any private logged-in page.

All data is saved per WordPress user inside `wp_mbdt_state` and `wp_mbdt_versions` via `$wpdb` and WordPress REST API (`/wp-json/mbdt/v1/*`) — **nothing leaves your WordPress server**.

### WordPress.org SVN Auto-Sync (Optional)
Once approved on WordPress.org, [wordpress-org-deploy.yml](.github/workflows/wordpress-org-deploy.yml) automatically pushes tagged releases (`v*`) to WordPress.org SVN when `SVN_USERNAME` and `SVN_PASSWORD` GitHub Secrets are set (with optional `WP_ORG_SLUG` repository variable, defaulting to `rozia-multi-bank-debt-payment-tracker`). It skips safely when those secrets are not configured.

---

## Privacy & Zero-Data Design

- **Empty Defaults in Git:** `DEFAULT_ACCOUNTS` and `DEFAULT_PAYMENT_HISTORY` are empty arrays (`[]`). No bank names, balances, or transaction logs exist in this repository.
- **Private Persistence:** All accounts, payment logs, version snapshots, and custom security credentials live exclusively in **your** Cloudflare D1 database.
- **First-Time Login:**
  - **Username:** `admin`
  - **Password / PIN:** `changeme`
  - Update both immediately in **Security** after your first sign-in.

---

## Repository Structure

```text
.
├── assets/
│   └── hero-banner.jpg           # GitHub repository hero banner
├── functions/
│   └── api/
│       ├── state.js              # GET/POST primary state + automatic D1 version snapshots
│       └── versions.js           # List & restore up to 50 D1 state snapshots
├── deploy.ps1                    # One-command Cloudflare Pages + D1 deploy (Windows)
├── deploy.sh                     # One-command Cloudflare Pages + D1 deploy (macOS/Linux)
├── index.html                    # Main application (single-file frontend)
├── schema.sql                    # Cloudflare D1 schema (tracker_state, state_versions)
├── wrangler.toml                 # Cloudflare Pages + D1 binding configuration
└── README.md
```
