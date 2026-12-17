import assert from "node:assert/strict";
import test from "node:test";

import { IOCloudAPIError, IOCloudClient } from "../dist/index.js";

// A user's skills, what their chat can reach, and their switches (platform
// ADR-024 §7, amendment of 2026-12-17): each call's path, body and answer.

const PARTNER_TOKEN = {
  data: { token: { access_token: "partner-token", token_type: "Bearer", expires_at: "2099-01-01T00:00:00Z" } },
};

const TENANT = "workspace-1";
const USER = "user-7";
const SKILL_UUID = "3f1b1f70-0000-4000-8000-0000000000c1";
const TOOL_UUID = "3f1b1f70-0000-4000-8000-0000000000b1";
const USER_SKILLS = `/v1/partner/tenants/${TENANT}/users/${USER}/skills`;
const WORKSPACE_SKILLS = `/v1/partner/tenants/${TENANT}/skills`;

const SKILL = {
  uuid: SKILL_UUID,
  scope: "user",
  name: "build-report",
  description: "Builds the weekly report.",
  instructions: "# Report\n",
  license: null,
  compatibility: null,
  metadata: { client: "web" },
  allowed_tools: ["mcp__ledger"],
  disallowed_tools: [],
  frontmatter: { "user-invocable": true },
  status: "active",
  application_uuid: "3f1b1f70-0000-4000-8000-0000000000e1",
  files: [{ path: "reference/fields.md", size: 12, sha256: "a".repeat(64), media_type: "text/markdown" }],
  created_at: "2026-12-17T09:00:00Z",
  updated_at: "2026-12-17T09:30:00Z",
};

/** Answers the token call, then delegates to `handler` for the real request. */
function partnerFetch(handler) {
  const seen = [];
  const fetch = async (input, init) => {
    const headers = new Headers(init?.headers);
    if (!headers.has("authorization")) return Response.json(PARTNER_TOKEN);
    seen.push({ url: new URL(String(input)), rawUrl: String(input), method: init?.method, body: init?.body });
    return handler(seen.at(-1));
  };
  return { fetch, seen };
}

function client(fetch) {
  return new IOCloudClient({ clientId: "id", clientSecret: "secret", baseUrl: "https://api.example.com", fetch });
}

test("it reads what a user's chat can reach", async () => {
  const { fetch, seen } = partnerFetch(() =>
    Response.json({
      data: {
        capabilities: {
          skills: [
            { name: "build-report", description: "Builds.", scope: "user", source: "mine", user_invocable: true, model_invocable: true, enabled: true, server: null },
            { name: "crm:refunds", description: "Refunds.", scope: "mcp_server", source: "system", user_invocable: true, model_invocable: false, enabled: false, server: "crm" },
          ],
          mcp_servers: [{ uuid: "3f1b1f70-0000-4000-8000-0000000000a1", name: "crm", enabled: false }],
          tools: [{ uuid: TOOL_UUID, slug: "generate_image", name: "Generate image", description: "Draws.", enabled: true, server: null, server_uuid: null }],
        },
      },
    }),
  );

  const capabilities = await client(fetch).listCapabilities({ tenantUuid: TENANT, userUuid: USER });

  assert.equal(seen[0].method, "GET");
  assert.equal(seen[0].url.pathname, `/v1/partner/tenants/${TENANT}/users/${USER}/capabilities`);
  assert.equal(capabilities.skills[0].source, "mine");
  assert.equal(capabilities.skills[1].server, "crm");
  assert.equal(capabilities.skills[1].modelInvocable, false);
  assert.equal(capabilities.skills[1].enabled, false);
  assert.equal(capabilities.mcpServers[0].enabled, false);
  assert.equal(capabilities.tools[0].slug, "generate_image");
  assert.equal(capabilities.tools[0].serverUuid, null);
});

test("a switch puts off and deletes on, its target encoded a segment at a time", async () => {
  const answers = [
    { kind: "skill", target: "Acme CRM:billing/refunds", enabled: false },
    { kind: "tool", target: TOOL_UUID, enabled: true },
  ];
  const { fetch, seen } = partnerFetch(() => Response.json({ data: { switch: answers.shift() } }));

  const off = await client(fetch).switchOff({ tenantUuid: TENANT, userUuid: USER, kind: "skill", target: "Acme CRM:billing/refunds" });
  const on = await client(fetch).switchOn({ tenantUuid: TENANT, userUuid: USER, kind: "tool", target: TOOL_UUID });

  assert.equal(seen[0].method, "PUT");
  assert.ok(seen[0].rawUrl.endsWith("/switches/skill/Acme%20CRM%3Abilling/refunds"), seen[0].rawUrl);
  assert.equal(seen[1].method, "DELETE");
  assert.equal(seen[1].url.pathname, `/v1/partner/tenants/${TENANT}/users/${USER}/switches/tool/${TOOL_UUID}`);
  assert.deepEqual(off, { kind: "skill", target: "Acme CRM:billing/refunds", enabled: false });
  assert.equal(on.enabled, true);
});

test("a switch of an unknown kind is refused before any request", async () => {
  const { fetch, seen } = partnerFetch(() => Response.json({}));

  await assert.rejects(client(fetch).switchOff({ tenantUuid: TENANT, userUuid: USER, kind: "widget", target: "x" }), TypeError);
  assert.equal(seen.length, 0);
});

test("it lists a user's own skills and parses them", async () => {
  const { fetch, seen } = partnerFetch(() =>
    Response.json({ data: { skills: { items: [SKILL], pagination: { total: 1, page: 1, per_page: 100, pages: 1 } } } }),
  );

  const [skill] = await client(fetch).listSkills({ tenantUuid: TENANT, userUuid: USER });

  assert.equal(seen[0].url.pathname, USER_SKILLS);
  assert.equal(seen[0].url.search, "?limit=100&offset=0");
  assert.equal(skill.name, "build-report");
  assert.deepEqual(skill.metadata, { client: "web" });
  assert.deepEqual(skill.allowedTools, ["mcp__ledger"]);
  assert.equal(skill.files[0].mediaType, "text/markdown");
  assert.ok(skill.createdAt instanceof Date);
});

test("it creates a workspace skill from its fields", async () => {
  const { fetch, seen } = partnerFetch(() => Response.json({ data: { skill: { ...SKILL, scope: "tenant" } } }, { status: 201 }));

  await client(fetch).createSkill({ tenantUuid: TENANT, name: "build-report", description: "Builds.", instructions: "# R\n" });

  assert.equal(seen[0].method, "POST");
  assert.equal(seen[0].url.pathname, WORKSPACE_SKILLS);
  assert.deepEqual(JSON.parse(seen[0].body), {
    name: "build-report",
    description: "Builds.",
    instructions: "# R\n",
    metadata: {},
    allowed_tools: [],
    disallowed_tools: [],
    status: "active",
  });
});

test("it imports and replaces a directory as a form upload", async () => {
  const { fetch, seen } = partnerFetch(() => Response.json({ data: { skill: SKILL } }));

  await client(fetch).importSkill({ tenantUuid: TENANT, userUuid: USER, contents: new Uint8Array([80, 75]), fileName: "r.zip", status: "disabled" });
  await client(fetch).replaceSkill({ tenantUuid: TENANT, userUuid: USER, skillUuid: SKILL_UUID, contents: "---\nname: build-report\n---\n", fileName: "SKILL.md" });

  assert.equal(seen[0].method, "POST");
  assert.equal(seen[0].url.pathname, `${USER_SKILLS}/import`);
  assert.ok(seen[0].body instanceof FormData);
  assert.equal(seen[0].body.get("file").name, "r.zip");
  assert.equal(seen[0].body.get("status"), "disabled");
  assert.equal(seen[1].method, "PUT");
  assert.equal(seen[1].url.pathname, `${USER_SKILLS}/${SKILL_UUID}/archive`);
  assert.equal(await seen[1].body.get("file").text(), "---\nname: build-report\n---\n");
});

test("it exports a skill as its zip's bytes", async () => {
  const { fetch } = partnerFetch(() => new Response(new Uint8Array([80, 75, 3, 4]), { headers: { "content-type": "application/zip" } }));

  const bytes = await client(fetch).exportSkill({ tenantUuid: TENANT, userUuid: USER, skillUuid: SKILL_UUID });

  assert.deepEqual([...bytes], [80, 75, 3, 4]);
});

test("an update sends only what changes, by the request's names, and needs something", async () => {
  const { fetch, seen } = partnerFetch(() => Response.json({ data: { skill: { ...SKILL, status: "disabled" } } }));

  const skill = await client(fetch).updateSkill({ tenantUuid: TENANT, userUuid: USER, skillUuid: SKILL_UUID, status: "disabled", allowedTools: [] });

  assert.equal(seen[0].method, "PATCH");
  assert.deepEqual(JSON.parse(seen[0].body), { allowed_tools: [], status: "disabled" });
  assert.equal(skill.status, "disabled");
  await assert.rejects(client(fetch).updateSkill({ tenantUuid: TENANT, skillUuid: SKILL_UUID }), TypeError);
});

test("a taken name raises the platform's code", async () => {
  const { fetch } = partnerFetch(() => Response.json({ code: "SKILL_NAME_EXISTS", message: "Taken." }, { status: 409 }));

  await assert.rejects(
    client(fetch).importSkill({ tenantUuid: TENANT, contents: "x", fileName: "SKILL.md" }),
    (error) => error instanceof IOCloudAPIError && error.statusCode === 409 && error.code === "SKILL_NAME_EXISTS",
  );
});
