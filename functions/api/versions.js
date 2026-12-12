export async function onRequestGet({ env }) {
  try {
    const { results } = await env.DB.prepare(
      `SELECT id, source, note, account_count, history_count, created_at
       FROM state_versions
       ORDER BY id DESC
       LIMIT 50`
    ).all();

    return new Response(JSON.stringify({ versions: results || [] }), {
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
    const { versionId } = await request.json();
    if (!versionId) {
      return new Response(JSON.stringify({ error: "versionId is required" }), {
        status: 400,
        headers: { "Content-Type": "application/json" }
      });
    }

    const row = await env.DB.prepare(
      "SELECT id, payload, account_count, history_count FROM state_versions WHERE id = ?1"
    ).bind(versionId).first();

    if (!row) {
      return new Response(JSON.stringify({ error: "Version not found" }), {
        status: 404,
        headers: { "Content-Type": "application/json" }
      });
    }

    const now = new Date().toISOString();
    await env.DB.prepare(
      `INSERT INTO tracker_state (id, payload, updated_at)
       VALUES ('primary', ?1, ?2)
       ON CONFLICT(id) DO UPDATE SET payload = ?1, updated_at = ?2`
    ).bind(row.payload, now).run();

    await env.DB.prepare(
      `INSERT INTO state_versions (payload, source, note, account_count, history_count, created_at)
       VALUES (?1, 'restore', ?2, ?3, ?4, ?5)`
    ).bind(
      row.payload,
      `Restored from v${row.id}`,
      row.account_count || 0,
      row.history_count || 0,
      now
    ).run();

    return new Response(
      JSON.stringify({
        ok: true,
        updatedAt: now,
        payload: JSON.parse(row.payload)
      }),
      {
        status: 200,
        headers: { "Content-Type": "application/json" }
      }
    );
  } catch (err) {
    return new Response(JSON.stringify({ error: err.message }), {
      status: 500,
      headers: { "Content-Type": "application/json" }
    });
  }
}
