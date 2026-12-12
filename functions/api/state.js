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
    const parsed = JSON.parse(body);
    const now = new Date().toISOString();

    const source = typeof parsed.source === "string" ? parsed.source : "auto-sync";
    const note = typeof parsed.versionNote === "string" ? parsed.versionNote : "";
    const accountCount = Array.isArray(parsed.accounts) ? parsed.accounts.length : 0;
    const historyCount = Array.isArray(parsed.paymentHistory) ? parsed.paymentHistory.length : 0;

    // Store clean state payload without transient request metadata
    const stateObj = {
      accounts: Array.isArray(parsed.accounts) ? parsed.accounts : [],
      paymentHistory: Array.isArray(parsed.paymentHistory) ? parsed.paymentHistory : [],
      primeRate: parsed.primeRate,
      displayCurrency: parsed.displayCurrency,
      updatedAt: parsed.updatedAt || now
    };
    if (parsed.credentials && parsed.credentials.username && parsed.credentials.password) {
      stateObj.credentials = parsed.credentials;
    }
    const statePayload = JSON.stringify(stateObj);

    await env.DB.prepare(
      `INSERT INTO tracker_state (id, payload, updated_at)
       VALUES ('primary', ?1, ?2)
       ON CONFLICT(id) DO UPDATE SET payload = ?1, updated_at = ?2`
    ).bind(statePayload, now).run();

    const forceSnapshotSources = new Set(["import", "manual", "restore", "reset", "security"]);
    let shouldCreateVersion = forceSnapshotSources.has(source);

    if (!shouldCreateVersion) {
      const latest = await env.DB.prepare(
        "SELECT created_at FROM state_versions ORDER BY id DESC LIMIT 1"
      ).first();
      if (!latest || Date.now() - Date.parse(latest.created_at) >= 5 * 60 * 1000) {
        shouldCreateVersion = true;
      }
    }

    if (shouldCreateVersion) {
      await env.DB.prepare(
        `INSERT INTO state_versions (payload, source, note, account_count, history_count, created_at)
         VALUES (?1, ?2, ?3, ?4, ?5, ?6)`
      ).bind(statePayload, source, note, accountCount, historyCount, now).run();

      await env.DB.prepare(
        `DELETE FROM state_versions
         WHERE id NOT IN (SELECT id FROM state_versions ORDER BY id DESC LIMIT 50)`
      ).run();
    }

    return new Response(JSON.stringify({ ok: true, updatedAt: now, versionCreated: shouldCreateVersion }), {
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
