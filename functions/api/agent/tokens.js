import {
  ensureAgentTokensTable,
  generateAgentToken,
  jsonResponse,
  sha256Hex,
  verifyDashboardAdmin
} from "../../../lib/agent-auth.js";

export async function onRequestGet({ request, env }) {
  try {
    if (!(await verifyDashboardAdmin(request, env))) {
      return jsonResponse({ error: "Unauthorized" }, 401);
    }
    await ensureAgentTokensTable(env);
    const { results } = await env.DB.prepare(
      "SELECT id, label, token_prefix, scope, expires_at, last_used_at, created_at FROM agent_tokens ORDER BY id DESC"
    ).all();
    return jsonResponse({ tokens: results || [] });
  } catch (err) {
    return jsonResponse({ error: err.message }, 500);
  }
}

export async function onRequestPost({ request, env }) {
  try {
    if (!(await verifyDashboardAdmin(request, env))) {
      return jsonResponse({ error: "Unauthorized" }, 401);
    }
    await ensureAgentTokensTable(env);
    const body = await request.json();
    const label = String(body.label || "AI Agent").trim().slice(0, 100) || "AI Agent";
    const scope = body.scope === "read" ? "read" : "write";
    const ttlDays = Number(body.ttlDays || 0);
    const now = new Date();
    const expiresAt =
      ttlDays > 0 ? new Date(now.getTime() + ttlDays * 86400 * 1000).toISOString() : null;

    const rawToken = generateAgentToken();
    const tokenHash = await sha256Hex(rawToken);
    const tokenPrefix = `${rawToken.slice(0, 12)}...`;

    await env.DB.prepare(
      `INSERT INTO agent_tokens (label, token_hash, token_prefix, scope, expires_at, created_at)
       VALUES (?1, ?2, ?3, ?4, ?5, ?6)`
    )
      .bind(label, tokenHash, tokenPrefix, scope, expiresAt, now.toISOString())
      .run();

    return jsonResponse({ ok: true, token: rawToken, tokenPrefix, scope, expiresAt });
  } catch (err) {
    return jsonResponse({ error: err.message }, 500);
  }
}

export async function onRequestDelete({ request, env }) {
  try {
    if (!(await verifyDashboardAdmin(request, env))) {
      return jsonResponse({ error: "Unauthorized" }, 401);
    }
    await ensureAgentTokensTable(env);
    const url = new URL(request.url);
    const id = Number(url.searchParams.get("id") || 0);
    if (!id) {
      return jsonResponse({ error: "Token id is required" }, 400);
    }
    await env.DB.prepare("DELETE FROM agent_tokens WHERE id = ?1").bind(id).run();
    return jsonResponse({ ok: true });
  } catch (err) {
    return jsonResponse({ error: err.message }, 500);
  }
}
