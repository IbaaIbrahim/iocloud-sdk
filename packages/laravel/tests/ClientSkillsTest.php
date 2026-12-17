<?php

namespace IOCloud\Laravel\Tests;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use IOCloud\Laravel\Data\Capabilities;
use IOCloud\Laravel\Data\Skill;
use IOCloud\Laravel\Exceptions\IOCloudAPIException;
use IOCloud\Laravel\IOCloudClient;

/**
 * A user's skills, what their chat can reach, and their switches (platform
 * ADR-024 §7, amendment of 2026-12-17): the paths each call takes, the bodies
 * it sends and how it reads the answer.
 */
final class ClientSkillsTest extends TestCase
{
    private const TENANT = 'workspace-1';
    private const USER = 'user-7';
    private const SKILL_UUID = '3f1b1f70-0000-4000-8000-0000000000c1';
    private const TOOL_UUID = '3f1b1f70-0000-4000-8000-0000000000b1';

    private const WORKSPACE_SKILLS = '/v1/partner/tenants/'.self::TENANT.'/skills';
    private const USER_SKILLS = '/v1/partner/tenants/'.self::TENANT.'/users/'.self::USER.'/skills';
    private const CAPABILITIES = '/v1/partner/tenants/'.self::TENANT.'/users/'.self::USER.'/capabilities';
    private const SWITCHES = '/v1/partner/tenants/'.self::TENANT.'/users/'.self::USER.'/switches';

    /** @return array<string, mixed> */
    private function skillPayload(array $overrides = []): array
    {
        return array_merge([
            'uuid' => self::SKILL_UUID,
            'scope' => 'user',
            'name' => 'build-report',
            'description' => 'Builds the weekly report.',
            'instructions' => "# Report\n",
            'license' => null,
            'compatibility' => null,
            'metadata' => ['client' => 'web'],
            'allowed_tools' => ['mcp__ledger'],
            'disallowed_tools' => [],
            'frontmatter' => ['user-invocable' => true],
            'status' => 'active',
            'application_uuid' => '3f1b1f70-0000-4000-8000-0000000000e1',
            'files' => [['path' => 'reference/fields.md', 'size' => 12, 'sha256' => str_repeat('a', 64), 'media_type' => 'text/markdown']],
            'created_at' => '2026-12-17T09:00:00Z',
            'updated_at' => '2026-12-17T09:30:00Z',
        ], $overrides);
    }

    /** @return array<string, mixed> */
    private function fakePartnerToken(): array
    {
        return [
            'api.example.com/v1/partner/auth/token' => Http::response([
                'data' => ['token' => ['access_token' => 'partner-token', 'token_type' => 'Bearer', 'expires_at' => '2099-01-01T00:00:00Z']],
            ]),
        ];
    }

    /** @return list<Request> */
    private function apiRequests(): array
    {
        return Http::recorded(fn (Request $request): bool => ! str_contains($request->url(), '/auth/token'))
            ->map(fn (array $pair): Request => $pair[0])
            ->values()
            ->all();
    }

    private function path(Request $request): string
    {
        return (string) parse_url($request->url(), PHP_URL_PATH);
    }

    private function client(): IOCloudClient
    {
        return $this->app->make(IOCloudClient::class);
    }

    public function test_it_reads_what_a_users_chat_can_reach(): void
    {
        Http::fake($this->fakePartnerToken() + [
            'api.example.com'.self::CAPABILITIES => Http::response(['data' => ['capabilities' => [
                'skills' => [
                    ['name' => 'build-report', 'description' => 'Builds.', 'scope' => 'user', 'source' => 'mine', 'user_invocable' => true, 'model_invocable' => true, 'enabled' => true, 'server' => null],
                    ['name' => 'crm:refunds', 'description' => 'Refunds.', 'scope' => 'mcp_server', 'source' => 'system', 'user_invocable' => true, 'model_invocable' => false, 'enabled' => false, 'server' => 'crm'],
                    ['name' => 'audit', 'description' => 'Audits.', 'scope' => 'platform', 'source' => 'system', 'user_invocable' => false, 'model_invocable' => true, 'enabled' => true, 'server' => null],
                ],
                'mcp_servers' => [['uuid' => '3f1b1f70-0000-4000-8000-0000000000a1', 'name' => 'crm', 'enabled' => false]],
                'tools' => [['uuid' => self::TOOL_UUID, 'slug' => 'generate_image', 'name' => 'Generate image', 'description' => 'Draws.', 'enabled' => true, 'server' => null, 'server_uuid' => null]],
            ]]]),
        ]);

        $capabilities = $this->client()->listCapabilities(self::TENANT, self::USER);

        $this->assertInstanceOf(Capabilities::class, $capabilities);
        $this->assertSame('GET', $this->apiRequests()[0]->method());
        $this->assertSame(self::CAPABILITIES, $this->path($this->apiRequests()[0]));
        $this->assertCount(3, $capabilities->skills);
        $this->assertTrue($capabilities->skills[0]->isMine());
        $this->assertSame('crm', $capabilities->skills[1]->server);
        $this->assertFalse($capabilities->skills[1]->modelInvocable);
        // A picker offers what the user may invoke and left on.
        $this->assertSame(['build-report'], array_map(fn ($skill) => $skill->name, $capabilities->invocableSkills()));
        $this->assertFalse($capabilities->mcpServers[0]->enabled);
        $this->assertSame('generate_image', $capabilities->tools[0]->slug);
        $this->assertNull($capabilities->tools[0]->serverUuid);
    }

    public function test_a_switch_puts_off_and_deletes_on_with_its_target_encoded_a_segment_at_a_time(): void
    {
        Http::fake($this->fakePartnerToken() + [
            'api.example.com'.self::SWITCHES.'/*' => Http::sequence()
                ->push(['data' => ['switch' => ['kind' => 'skill', 'target' => 'Acme CRM:billing/refunds', 'enabled' => false]]])
                ->push(['data' => ['switch' => ['kind' => 'tool', 'target' => self::TOOL_UUID, 'enabled' => true]]]),
        ]);

        $off = $this->client()->switchOff(self::TENANT, self::USER, 'skill', 'Acme CRM:billing/refunds');
        $on = $this->client()->switchOn(self::TENANT, self::USER, 'tool', self::TOOL_UUID);

        [$put, $delete] = $this->apiRequests();
        $this->assertSame('PUT', $put->method());
        $this->assertStringEndsWith('/switches/skill/Acme%20CRM%3Abilling/refunds', $put->url());
        $this->assertSame('DELETE', $delete->method());
        $this->assertSame(self::SWITCHES.'/tool/'.self::TOOL_UUID, $this->path($delete));
        $this->assertFalse($off->enabled);
        $this->assertSame('Acme CRM:billing/refunds', $off->target);
        $this->assertTrue($on->enabled);
    }

    public function test_a_switch_of_an_unknown_kind_is_refused_before_any_request(): void
    {
        Http::fake($this->fakePartnerToken());

        $this->expectException(InvalidArgumentException::class);
        try {
            $this->client()->switchOff(self::TENANT, self::USER, 'widget', 'x');
        } finally {
            $this->assertSame([], $this->apiRequests());
        }
    }

    public function test_it_lists_a_workspaces_skills_or_a_users_own(): void
    {
        $listing = fn (array $items): array => ['data' => ['skills' => ['items' => $items, 'pagination' => ['total' => count($items), 'page' => 1, 'per_page' => 100, 'pages' => 1]]]];
        Http::fake($this->fakePartnerToken() + [
            'api.example.com'.self::WORKSPACE_SKILLS.'*' => Http::response($listing([$this->skillPayload(['scope' => 'tenant'])])),
            'api.example.com'.self::USER_SKILLS.'*' => Http::response($listing([$this->skillPayload()])),
        ]);

        $workspace = $this->client()->listSkills(self::TENANT);
        $mine = $this->client()->listSkills(self::TENANT, self::USER);

        [$first, $second] = $this->apiRequests();
        $this->assertSame(self::WORKSPACE_SKILLS, $this->path($first));
        $this->assertStringContainsString('limit=100&offset=0', $first->url());
        $this->assertSame(self::USER_SKILLS, $this->path($second));
        $this->assertSame('tenant', $workspace[0]->scope);
        $skill = $mine[0];
        $this->assertInstanceOf(Skill::class, $skill);
        $this->assertSame('build-report', $skill->name);
        $this->assertSame(['client' => 'web'], $skill->metadata);
        $this->assertSame(['mcp__ledger'], $skill->allowedTools);
        $this->assertSame('reference/fields.md', $skill->files[0]->path);
        $this->assertSame('text/markdown', $skill->files[0]->mediaType);
        $this->assertTrue($skill->isActive());
    }

    public function test_it_creates_a_skill_from_its_fields(): void
    {
        Http::fake($this->fakePartnerToken() + [
            'api.example.com'.self::USER_SKILLS => Http::response(['data' => ['skill' => $this->skillPayload()]], 201),
        ]);

        $skill = $this->client()->createSkill(
            self::TENANT, 'build-report', 'Builds the weekly report.', "# Report\n", self::USER, allowedTools: ['mcp__ledger'],
        );

        $request = $this->apiRequests()[0];
        $this->assertSame('POST', $request->method());
        $this->assertSame([
            'name' => 'build-report',
            'description' => 'Builds the weekly report.',
            'instructions' => "# Report\n",
            'metadata' => [],
            'allowed_tools' => ['mcp__ledger'],
            'disallowed_tools' => [],
            'status' => 'active',
        ], json_decode($request->body(), true));
        // An empty metadata map goes as an object, which the platform's schema takes.
        $this->assertStringContainsString('"metadata":{}', $request->body());
        $this->assertSame(self::SKILL_UUID, $skill->uuid);
    }

    public function test_it_imports_and_replaces_a_directory_as_a_file_upload(): void
    {
        Http::fake($this->fakePartnerToken() + [
            'api.example.com'.self::WORKSPACE_SKILLS.'/import' => Http::response(['data' => ['skill' => $this->skillPayload(['scope' => 'tenant'])]], 201),
            'api.example.com'.self::WORKSPACE_SKILLS.'/'.self::SKILL_UUID.'/archive' => Http::response(['data' => ['skill' => $this->skillPayload(['scope' => 'tenant'])]]),
        ]);

        $this->client()->importSkill(self::TENANT, 'zip-bytes', 'build-report.zip', status: 'disabled');
        $this->client()->replaceSkill(self::TENANT, self::SKILL_UUID, "---\nname: build-report\n---\n", 'SKILL.md');

        [$import, $replace] = $this->apiRequests();
        $this->assertSame('POST', $import->method());
        $this->assertTrue($import->isMultipart());
        $parts = collect($import->data())->keyBy('name');
        $this->assertSame('zip-bytes', $parts['file']['contents']);
        $this->assertSame('build-report.zip', $parts['file']['filename']);
        $this->assertSame('disabled', $parts['status']['contents']);
        $this->assertSame('PUT', $replace->method());
        $this->assertTrue($replace->isMultipart());
        $this->assertSame('SKILL.md', collect($replace->data())->keyBy('name')['file']['filename']);
    }

    public function test_it_exports_a_skill_as_its_zips_bytes(): void
    {
        Http::fake($this->fakePartnerToken() + [
            'api.example.com'.self::USER_SKILLS.'/'.self::SKILL_UUID.'/archive' => Http::response("PK\x03\x04zip", 200, ['Content-Type' => 'application/zip']),
        ]);

        $this->assertSame("PK\x03\x04zip", $this->client()->exportSkill(self::TENANT, self::SKILL_UUID, self::USER));
    }

    public function test_an_update_sends_only_what_changes_and_needs_something(): void
    {
        Http::fake($this->fakePartnerToken() + [
            'api.example.com'.self::USER_SKILLS.'/'.self::SKILL_UUID => Http::response(['data' => ['skill' => $this->skillPayload(['status' => 'disabled'])]]),
        ]);

        $skill = $this->client()->updateSkill(self::TENANT, self::SKILL_UUID, ['status' => 'disabled'], self::USER);

        $this->assertSame('PATCH', $this->apiRequests()[0]->method());
        $this->assertSame(['status' => 'disabled'], $this->apiRequests()[0]->data());
        $this->assertFalse($skill->isActive());
        $this->expectException(InvalidArgumentException::class);
        $this->client()->updateSkill(self::TENANT, self::SKILL_UUID, [], self::USER);
    }

    public function test_a_taken_name_raises_the_platforms_code(): void
    {
        Http::fake($this->fakePartnerToken() + [
            'api.example.com'.self::USER_SKILLS.'/import' => Http::response(['code' => 'SKILL_NAME_EXISTS', 'message' => 'Taken.'], 409),
        ]);

        try {
            $this->client()->importSkill(self::TENANT, 'zip', userUuid: self::USER);
            $this->fail('the import should have been refused');
        } catch (IOCloudAPIException $exception) {
            $this->assertSame(409, $exception->statusCode);
            $this->assertSame('SKILL_NAME_EXISTS', $exception->errorCode);
        }
    }

    public function test_deleting_a_skill_is_a_delete_of_its_path(): void
    {
        Http::fake($this->fakePartnerToken() + [
            'api.example.com'.self::WORKSPACE_SKILLS.'/'.self::SKILL_UUID => Http::response(['data' => ['skill_uuid' => self::SKILL_UUID]]),
        ]);

        $this->client()->deleteSkill(self::TENANT, self::SKILL_UUID);

        $this->assertSame('DELETE', $this->apiRequests()[0]->method());
        $this->assertSame(self::WORKSPACE_SKILLS.'/'.self::SKILL_UUID, $this->path($this->apiRequests()[0]));
    }
}
