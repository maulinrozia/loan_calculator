export async function onRequestGet({ request }) {
  const origin = new URL(request.url).origin;
  return new Response(
    JSON.stringify({
      openapi: "3.0.3",
      info: {
        title: "Multi-Bank Debt & Payment Tracker — Cloudflare D1 AI Agent API",
        version: "1.0.0",
        description:
          "Private Cloudflare D1 API for reading/updating debt accounts, payment logs, and version snapshots."
      },
      servers: [{ url: `${origin}/api/agent` }],
      components: {
        securitySchemes: {
          bearerAuth: {
            type: "http",
            scheme: "bearer"
          }
        }
      },
      security: [{ bearerAuth: [] }],
      paths: {
        "/state": {
          get: {
            operationId: "getDebtTrackerState",
            summary: "Get accounts, paymentHistory, primeRate, and displayCurrency",
            responses: { 200: { description: "Tracker state JSON" } }
          },
          post: {
            operationId: "updateDebtTrackerState",
            summary: "Save updated accounts, paymentHistory, primeRate, and create a version snapshot",
            requestBody: {
              required: true,
              content: { "application/json": { schema: { type: "object" } } }
            },
            responses: { 200: { description: "Saved" } }
          }
        },
        "/versions": {
          get: {
            operationId: "listDebtTrackerVersions",
            summary: "List up to 50 saved D1 version snapshots",
            responses: { 200: { description: "Version list" } }
          },
          post: {
            operationId: "restoreDebtTrackerVersion",
            summary: "Restore a previous snapshot by versionId",
            requestBody: {
              required: true,
              content: {
                "application/json": {
                  schema: {
                    type: "object",
                    required: ["versionId"],
                    properties: { versionId: { type: "integer" } }
                  }
                }
              }
            },
            responses: { 200: { description: "Restored" } }
          }
        }
      }
    }),
    {
      status: 200,
      headers: { "Content-Type": "application/json" }
    }
  );
}
