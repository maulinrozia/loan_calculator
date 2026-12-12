export async function sha256Hex(input) {
  const data = new TextEncoder().encode(input);
  const digest = await crypto.subtle.digest("SHA-256", data);
  return Array.from(new Uint8Array(digest))
    .map((b) => b.toString(16).padStart(2, "0"))
    .join("");
}

export function generateAgentToken() {
  const bytes = new Uint8Array(24);
  crypto.getRandomValues(bytes);
  const hex = Array.from(bytes)
    .map((b) => b.toString(16).padStart(2, "0"))
    .join("");
  return `mbdt_${hex}`;
}

export async function ensureAgentTokensTable(env) {
  await env.DB.prepare(
    `CREATE TABLE IF NOT EXISTS agent_tokens (
      id INTEGER PRIMARY KEY AUTOINCREMENT,
      label TEXT NOT NULL,
      token_hash TEXT NOT NULL UNIQUE,
      token_prefix TEXT NOT NULL,
      scope TEXT NOT NULL DEFAULT 'write',
      expires_at TEXT,
      last_used_at TEXT,
      created_at TEXT NOT NULL
    )`
  ).run();
}

export async function verifyDashboardAdmin(request, env) {
  const authHeader = request.headers.get("X-MBDT-Auth") || "";
  if (!authHeader) return false;
  let suppliedUser = "";
  let suppliedPass = "";
  try {
    const decoded = atob(authHeader);
    const idx = decoded.indexOf(":");
    if (idx === -1) return false;
    suppliedUser = decoded.slice(0, idx);
    suppliedPass = decoded.slice(idx + 1);
  } catch {
    return false;
  }

  let expectedUser = "admin";
  let expectedPass = "changeme";
  const row = await env.DB.prepare(
    "SELECT payload FROM tracker_state WHERE id = 'primary'"
  ).first();
  if (row && row.payload) {
    try {
      const parsed = JSON.parse(row.payload);
      if (parsed.credentials && parsed.credentials.username && parsed.credentials.password) {
        expectedUser = parsed.credentials.username;
        expectedPass = parsed.credentials.password;
      }
    } catch {}
  }

  return (
    suppliedUser.toLowerCase() === expectedUser.toLowerCase() &&
    suppliedPass === expectedPass
  );
}

export async function authenticateAgentToken(request, env, requireWrite = false) {
  await ensureAgentTokensTable(env);

  let rawToken = "";
  const auth = request.headers.get("Authorization") || "";
  const match = auth.match(/^\s*Bearer\s+(.+)\s*$/i);
  if (match) rawToken = match[1].trim();
  if (!rawToken) {
    rawToken = (request.headers.get("X-MBDT-Agent-Token") || "").trim();
  }
  if (!rawToken) {
    return { error: "Missing AI Agent Bearer token.", status: 401 };
  }

  const tokenHash = await sha256Hex(rawToken);
  const row = await env.DB.prepare(
    "SELECT id, scope, expires_at FROM agent_tokens WHERE token_hash = ?1 LIMIT 1"
  )
    .bind(tokenHash)
    .first();

  if (!row) {
    return { error: "Invalid or revoked AI Agent token.", status: 401 };
  }
  if (row.expires_at && Date.parse(row.expires_at) < Date.now()) {
    return { error: "AI Agent token has expired.", status: 401 };
  }
  if (requireWrite && row.scope !== "write") {
    return { error: "This AI Agent token has read-only scope.", status: 403 };
  }

  await env.DB.prepare("UPDATE agent_tokens SET last_used_at = ?1 WHERE id = ?2")
    .bind(new Date().toISOString(), row.id)
    .run();

  return { tokenId: row.id, scope: row.scope };
}

export function jsonResponse(data, status = 200) {
  return new Response(JSON.stringify(data), {
    status,
    headers: { "Content-Type": "application/json" }
  });
}
