import { authenticateAgentToken, jsonResponse } from "../../../lib/agent-auth.js";

export async function onRequestGet({ request, env }) {
  try {
    const auth = await authenticateAgentToken(request, env, false);
    if (auth.error) return jsonResponse({ error: auth.error }, auth.status);

    const { results } = await env.DB.prepare(
      `SELECT id, source, note, account_count, history_count, created_at
       FROM state_versions
       ORDER BY id DESC
       LIMIT 50`
    ).all();

    return jsonResponse({ versions: results || [] });
  } catch (err) {
    return jsonResponse({ error: err.message }, 500);
  }
}

export async function onRequestPost({ request, env }) {
  try {
    const auth = await authenticateAgentToken(request, env, true);
    if (auth.error) return jsonResponse({ error: auth.error }, auth.status);

    const { versionId } = await request.json();
    if (!versionId) return jsonResponse({ error: "versionId is required" }, 400);

    const row = await env.DB.prepare(
      "SELECT id, payload, account_count, history_count FROM state_versions WHERE id = ?1"
    )
      .bind(versionId)
      .first();

    if (!row) return jsonResponse({ error: "Version not found" }, 404);

    const now = new Date().toISOString();
    await env.DB.prepare(
      `INSERT INTO tracker_state (id, payload, updated_at)
       VALUES ('primary', ?1, ?2)
       ON CONFLICT(id) DO UPDATE SET payload = ?1, updated_at = ?2`
    )
      .bind(row.payload, now)
      .run();

    await env.DB.prepare(
      `INSERT INTO state_versions (payload, source, note, account_count, history_count, created_at)
       VALUES (?1, 'restore', ?2, ?3, ?4, ?5)`
    )
      .bind(row.payload, `Restored from v${row.id} by AI Agent`, row.account_count || 0, row.history_count || 0, now)
      .run();

    const parsed = JSON.parse(row.payload);
    delete parsed.credentials;
    return jsonResponse({ ok: true, updatedAt: now, payload: parsed });
  } catch (err) {
    return jsonResponse({ error: err.message }, 500);
  }
}
