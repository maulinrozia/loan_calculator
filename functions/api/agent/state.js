import { authenticateAgentToken, jsonResponse } from "../../../lib/agent-auth.js";

export async function onRequestGet({ request, env }) {
  try {
    const auth = await authenticateAgentToken(request, env, false);
    if (auth.error) return jsonResponse({ error: auth.error }, auth.status);

    const row = await env.DB.prepare(
      "SELECT payload FROM tracker_state WHERE id = 'primary'"
    ).first();
    if (!row || !row.payload) return jsonResponse({});

    const parsed = JSON.parse(row.payload);
    delete parsed.credentials;
    return jsonResponse(parsed);
  } catch (err) {
    return jsonResponse({ error: err.message }, 500);
  }
}

export async function onRequestPost({ request, env }) {
  try {
    const auth = await authenticateAgentToken(request, env, true);
    if (auth.error) return jsonResponse({ error: auth.error }, auth.status);

    const parsed = await request.json();
    const now = new Date().toISOString();
    const source = typeof parsed.source === "string" ? parsed.source : "ai-agent";
    const note =
      typeof parsed.versionNote === "string" && parsed.versionNote.trim()
        ? parsed.versionNote.trim()
        : "Updated by connected AI Agent";

    let existingCreds = null;
    const existing = await env.DB.prepare(
      "SELECT payload FROM tracker_state WHERE id = 'primary'"
    ).first();
    if (existing && existing.payload) {
      try {
        const prev = JSON.parse(existing.payload);
        if (prev.credentials) existingCreds = prev.credentials;
      } catch {}
    }

    const accounts = Array.isArray(parsed.accounts) ? parsed.accounts : [];
    const paymentHistory = Array.isArray(parsed.paymentHistory) ? parsed.paymentHistory : [];

    const stateObj = {
      accounts,
      paymentHistory,
      primeRate: parsed.primeRate,
      displayCurrency: parsed.displayCurrency,
      updatedAt: parsed.updatedAt || now
    };
    if (existingCreds) stateObj.credentials = existingCreds;

    const statePayload = JSON.stringify(stateObj);

    await env.DB.prepare(
      `INSERT INTO tracker_state (id, payload, updated_at)
       VALUES ('primary', ?1, ?2)
       ON CONFLICT(id) DO UPDATE SET payload = ?1, updated_at = ?2`
    )
      .bind(statePayload, now)
      .run();

    await env.DB.prepare(
      `INSERT INTO state_versions (payload, source, note, account_count, history_count, created_at)
       VALUES (?1, ?2, ?3, ?4, ?5, ?6)`
    )
      .bind(statePayload, source, note, accounts.length, paymentHistory.length, now)
      .run();

    await env.DB.prepare(
      `DELETE FROM state_versions
       WHERE id NOT IN (SELECT id FROM state_versions ORDER BY id DESC LIMIT 50)`
    ).run();

    return jsonResponse({ ok: true, updatedAt: now, versionCreated: true });
  } catch (err) {
    return jsonResponse({ error: err.message }, 500);
  }
}
