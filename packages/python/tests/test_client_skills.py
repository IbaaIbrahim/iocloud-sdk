"""A user's skills, what their chat can reach, and their switches (platform ADR-024 §7, 2026-12-17)."""

import json
import unittest
from uuid import UUID

import httpx

from iocloud_sdk import Capabilities, IOCloudAPIError, IOCloudClient, Skill

_PARTNER_TOKEN = {
    "data": {"token": {"access_token": "partner-token", "token_type": "Bearer", "expires_at": "2099-01-01T00:00:00Z"}}
}

_TENANT = "workspace-1"
_USER = "user-7"
_SKILL_UUID = "3f1b1f70-0000-4000-8000-0000000000c1"
_TOOL_UUID = "3f1b1f70-0000-4000-8000-0000000000b1"
_USER_SKILLS = f"/v1/partner/tenants/{_TENANT}/users/{_USER}/skills"
_WORKSPACE_SKILLS = f"/v1/partner/tenants/{_TENANT}/skills"

_SKILL = {
    "uuid": _SKILL_UUID,
    "scope": "user",
    "name": "build-report",
    "description": "Builds the weekly report.",
    "instructions": "# Report\n",
    "license": None,
    "compatibility": None,
    "metadata": {"client": "web"},
    "allowed_tools": ["mcp__ledger"],
    "disallowed_tools": [],
    "frontmatter": {"user-invocable": True},
    "status": "active",
    "application_uuid": "3f1b1f70-0000-4000-8000-0000000000e1",
    "files": [{"path": "reference/fields.md", "size": 12, "sha256": "a" * 64, "media_type": "text/markdown"}],
    "created_at": "2026-12-17T09:00:00Z",
    "updated_at": "2026-12-17T09:30:00Z",
}


def _client(reply) -> tuple[IOCloudClient, list[httpx.Request]]:
    seen: list[httpx.Request] = []

    def handler(request: httpx.Request) -> httpx.Response:
        if request.url.path == "/v1/partner/auth/token":
            return httpx.Response(200, json=_PARTNER_TOKEN)
        seen.append(request)
        return reply(request)

    client = IOCloudClient(
        client_id="client-id",
        client_secret="client-secret",
        base_url="https://api.example.com/",
        http_client=httpx.Client(transport=httpx.MockTransport(handler)),
    )
    return client, seen


class CapabilitiesTest(unittest.TestCase):
    def test_it_reads_what_a_users_chat_can_reach(self) -> None:
        payload = {
            "skills": [
                {"name": "build-report", "description": "Builds.", "scope": "user", "source": "mine",
                 "user_invocable": True, "model_invocable": True, "enabled": True, "server": None},
                {"name": "crm:refunds", "description": "Refunds.", "scope": "mcp_server", "source": "system",
                 "user_invocable": True, "model_invocable": False, "enabled": False, "server": "crm"},
            ],
            "mcp_servers": [{"uuid": "3f1b1f70-0000-4000-8000-0000000000a1", "name": "crm", "enabled": False}],
            "tools": [{"uuid": _TOOL_UUID, "slug": "generate_image", "name": "Generate image", "description": "Draws.",
                       "enabled": True, "server": None, "server_uuid": None}],
        }
        client, seen = _client(lambda _r: httpx.Response(200, json={"data": {"capabilities": payload}}))

        capabilities = client.list_capabilities(_TENANT, _USER)

        self.assertIsInstance(capabilities, Capabilities)
        self.assertEqual(seen[0].method, "GET")
        self.assertEqual(seen[0].url.path, f"/v1/partner/tenants/{_TENANT}/users/{_USER}/capabilities")
        self.assertTrue(capabilities.skills[0].is_mine)
        self.assertEqual(capabilities.skills[1].server, "crm")
        self.assertEqual([skill.name for skill in capabilities.invocable_skills()], ["build-report"])
        self.assertFalse(capabilities.mcp_servers[0].enabled)
        self.assertEqual(capabilities.tools[0].uuid, UUID(_TOOL_UUID))
        self.assertIsNone(capabilities.tools[0].server_uuid)


class SwitchesTest(unittest.TestCase):
    def test_a_switch_puts_off_and_deletes_on_its_target_encoded_a_segment_at_a_time(self) -> None:
        answers = [
            {"kind": "skill", "target": "Acme CRM:billing/refunds", "enabled": False},
            {"kind": "tool", "target": _TOOL_UUID, "enabled": True},
        ]
        client, seen = _client(lambda _r: httpx.Response(200, json={"data": {"switch": answers.pop(0)}}))

        off = client.switch_off(_TENANT, _USER, kind="skill", target="Acme CRM:billing/refunds")
        on = client.switch_on(_TENANT, _USER, kind="tool", target=_TOOL_UUID)

        self.assertEqual(seen[0].method, "PUT")
        self.assertTrue(str(seen[0].url).endswith("/switches/skill/Acme%20CRM%3Abilling/refunds"), str(seen[0].url))
        self.assertEqual(seen[1].method, "DELETE")
        self.assertEqual(seen[1].url.path, f"/v1/partner/tenants/{_TENANT}/users/{_USER}/switches/tool/{_TOOL_UUID}")
        self.assertFalse(off.enabled)
        self.assertEqual(off.target, "Acme CRM:billing/refunds")
        self.assertTrue(on.enabled)

    def test_an_unknown_kind_is_refused_before_any_request(self) -> None:
        client, seen = _client(lambda _r: httpx.Response(200, json={}))

        with self.assertRaises(ValueError):
            client.switch_off(_TENANT, _USER, kind="widget", target="x")
        self.assertEqual(seen, [])


class SkillsTest(unittest.TestCase):
    def test_it_lists_a_users_own_skills_and_parses_them(self) -> None:
        listing = {"skills": {"items": [_SKILL], "pagination": {"total": 1, "page": 1, "per_page": 100, "pages": 1}}}
        client, seen = _client(lambda _r: httpx.Response(200, json={"data": listing}))

        [skill] = client.list_skills(_TENANT, user_uuid=_USER)

        self.assertEqual(seen[0].url.path, _USER_SKILLS)
        self.assertEqual(dict(seen[0].url.params), {"limit": "100", "offset": "0"})
        self.assertIsInstance(skill, Skill)
        self.assertEqual(skill.metadata, {"client": "web"})
        self.assertEqual(skill.allowed_tools, ["mcp__ledger"])
        self.assertEqual(skill.files[0].media_type, "text/markdown")
        self.assertTrue(skill.is_active)

    def test_it_creates_a_workspace_skill_from_its_fields(self) -> None:
        client, seen = _client(lambda _r: httpx.Response(201, json={"data": {"skill": {**_SKILL, "scope": "tenant"}}}))

        client.create_skill(_TENANT, name="build-report", description="Builds.", instructions="# R\n")

        self.assertEqual(seen[0].method, "POST")
        self.assertEqual(seen[0].url.path, _WORKSPACE_SKILLS)
        self.assertEqual(
            json.loads(seen[0].content),
            {"name": "build-report", "description": "Builds.", "instructions": "# R\n", "metadata": {},
             "allowed_tools": [], "disallowed_tools": [], "status": "active"},
        )

    def test_it_imports_and_replaces_a_directory_as_a_file_upload(self) -> None:
        client, seen = _client(lambda _r: httpx.Response(200, json={"data": {"skill": _SKILL}}))

        client.import_skill(_TENANT, b"PK-zip", file_name="r.zip", user_uuid=_USER, status="disabled")
        client.replace_skill(_TENANT, _SKILL_UUID, b"---\nname: build-report\n---\n", file_name="SKILL.md")

        self.assertEqual(seen[0].method, "POST")
        self.assertEqual(seen[0].url.path, f"{_USER_SKILLS}/import")
        self.assertIn("multipart/form-data", seen[0].headers["content-type"])
        body = seen[0].read()
        self.assertIn(b'filename="r.zip"', body)
        self.assertIn(b"PK-zip", body)
        self.assertIn(b'name="status"', body)
        self.assertIn(b"disabled", body)
        self.assertEqual(seen[1].method, "PUT")
        self.assertEqual(seen[1].url.path, f"{_WORKSPACE_SKILLS}/{_SKILL_UUID}/archive")
        self.assertIn(b'filename="SKILL.md"', seen[1].read())

    def test_it_exports_a_skill_as_its_zips_bytes(self) -> None:
        client, _seen = _client(lambda _r: httpx.Response(200, content=b"PK\x03\x04zip", headers={"content-type": "application/zip"}))

        self.assertEqual(client.export_skill(_TENANT, _SKILL_UUID, user_uuid=_USER), b"PK\x03\x04zip")

    def test_an_update_sends_only_what_changes_and_needs_something_it_knows(self) -> None:
        client, seen = _client(lambda _r: httpx.Response(200, json={"data": {"skill": {**_SKILL, "status": "disabled"}}}))

        skill = client.update_skill(_TENANT, _SKILL_UUID, {"status": "disabled"}, user_uuid=_USER)

        self.assertEqual(seen[0].method, "PATCH")
        self.assertEqual(json.loads(seen[0].content), {"status": "disabled"})
        self.assertFalse(skill.is_active)
        with self.assertRaises(ValueError):
            client.update_skill(_TENANT, _SKILL_UUID, {}, user_uuid=_USER)
        with self.assertRaises(ValueError):
            client.update_skill(_TENANT, _SKILL_UUID, {"colour": "red"}, user_uuid=_USER)

    def test_a_taken_name_raises_the_platforms_code(self) -> None:
        client, _seen = _client(lambda _r: httpx.Response(409, json={"code": "SKILL_NAME_EXISTS", "message": "Taken."}))

        with self.assertRaises(IOCloudAPIError) as caught:
            client.import_skill(_TENANT, b"x", file_name="SKILL.md")
        self.assertEqual(caught.exception.status_code, 409)
        self.assertEqual(caught.exception.code, "SKILL_NAME_EXISTS")


if __name__ == "__main__":
    unittest.main()
