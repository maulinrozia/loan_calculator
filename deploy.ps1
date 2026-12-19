param(
  [string]$ProjectName = $(if ($env:CF_PAGES_PROJECT) { $env:CF_PAGES_PROJECT } else { "multi-bank-debt-tracker" }),
  [string]$DbName = $(if ($env:CF_D1_NAME) { $env:CF_D1_NAME } else { "debt-tracker-db" }),
  [string]$Branch = "main"
)

$ErrorActionPreference = "Continue"
$scriptDir = if ($PSScriptRoot) { $PSScriptRoot } else { (Get-Location).Path }

Write-Host "==> Checking Wrangler & Cloudflare authentication..." -ForegroundColor Cyan
npx --yes wrangler whoami 2>&1 | Out-Null
if ($LASTEXITCODE -ne 0) {
  Write-Host "Not logged in to Cloudflare. Opening wrangler login..." -ForegroundColor Yellow
  npx --yes wrangler login
  if ($LASTEXITCODE -ne 0) { throw "Cloudflare login failed." }
}

function Get-ExistingD1Id([string]$Name) {
  $json = npx --yes wrangler d1 list --json 2>$null
  if ($LASTEXITCODE -ne 0 -or -not $json) { return $null }
  $dbs = $json | ConvertFrom-Json
  $match = $dbs | Where-Object { $_.name -eq $Name } | Select-Object -First 1
  if ($match) { return $match.uuid }
  return $null
}

Write-Host "==> Resolving D1 database '$DbName' in your Cloudflare account..." -ForegroundColor Cyan
$dbId = Get-ExistingD1Id $DbName
if (-not $dbId) {
  Write-Host "Creating D1 database '$DbName'..." -ForegroundColor Yellow
  $createOut = npx --yes wrangler d1 create $DbName 2>&1 | Out-String
  if ($LASTEXITCODE -ne 0) {
    Write-Host $createOut -ForegroundColor Red
    throw "Failed to create D1 database '$DbName'."
  }
  if ($createOut -match 'database_id\s*=\s*"([0-9a-f-]+)"') {
    $dbId = $Matches[1]
  } else {
    $dbId = Get-ExistingD1Id $DbName
  }
}

if (-not $dbId) { throw "Could not determine D1 database_id for '$DbName'." }
Write-Host "Using D1 database_id: $dbId" -ForegroundColor Green

$compatDate = "2026-12-01"
$wranglerToml = @"
name = "$ProjectName"
pages_build_output_dir = "."
compatibility_date = "$compatDate"

[[d1_databases]]
binding = "DB"
database_name = "$DbName"
database_id = "$dbId"
"@
[IO.File]::WriteAllText((Join-Path $scriptDir "wrangler.toml"), $wranglerToml)

Write-Host "==> Applying schema.sql to remote D1 database '$DbName'..." -ForegroundColor Cyan
$schemaPath = Join-Path $scriptDir "schema.sql"
npx --yes wrangler d1 execute $DbName --remote --file="$schemaPath"
if ($LASTEXITCODE -ne 0) { throw "Failed to apply schema.sql to D1." }

Write-Host "==> Ensuring Cloudflare Pages project '$ProjectName' exists..." -ForegroundColor Cyan
npx --yes wrangler pages project create $ProjectName --production-branch=$Branch 2>$null | Out-Null

Write-Host "==> Deploying to Cloudflare Pages..." -ForegroundColor Cyan
npx --yes wrangler pages deploy $scriptDir --project-name=$ProjectName --branch=$Branch
if ($LASTEXITCODE -ne 0) { throw "Cloudflare Pages deploy failed." }

Write-Host ""
Write-Host "Deploy complete!" -ForegroundColor Green
Write-Host "Default login: admin / changeme (change this immediately in Security settings)." -ForegroundColor Yellow
