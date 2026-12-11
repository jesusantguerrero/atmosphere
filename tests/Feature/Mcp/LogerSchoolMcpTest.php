<?php

namespace Tests\Feature\Mcp;

use App\Domains\AppCore\Models\Planner;
use App\Domains\LogerProfile\Models\LogerProfile;
use App\Domains\LogerProfile\Services\ProfileWorkspaceService;
use App\Models\User;
use App\Providers\PassportServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Passport\Passport;
use Tests\TestCase;

class LogerSchoolMcpTest extends TestCase
{
    use RefreshDatabase;

    public function test_existing_mcp_advertises_school_scope_and_supports_school_only_registration(): void
    {
        $scope = PassportServiceProvider::SCHOOL_READ_SCOPE;
        $this->getJson('/.well-known/oauth-protected-resource/mcp')->assertOk()
            ->assertJsonPath('resource', url('/mcp'))
            ->assertJsonPath('authorization_servers', [url('/')])
            ->assertJsonPath('scopes_supported', [PassportServiceProvider::READ_SCOPE, PassportServiceProvider::WRITE_SCOPE, $scope]);
        $this->getJson('/.well-known/oauth-authorization-server')->assertOk()
            ->assertJsonPath('issuer', url('/'))
            ->assertJsonPath('scopes_supported', [PassportServiceProvider::READ_SCOPE, PassportServiceProvider::WRITE_SCOPE, $scope])
            ->assertJsonPath('registration_endpoint', route('mcp.oauth.register'));
        $this->postJson('/oauth/register', [
            'client_name' => 'Test School Agent',
            'scope' => $scope,
            'redirect_uris' => ['http://localhost:33418/callback'],
        ])->assertCreated()->assertJsonPath('scope', $scope);
    }

    public function test_existing_server_lists_school_tool_and_enforces_scopes_per_call(): void
    {
        [$user, $profile] = $this->household();
        $this->postJson('/mcp', $this->rpc('tools/list'))->assertUnauthorized();

        Passport::actingAs($user, [PassportServiceProvider::SCHOOL_READ_SCOPE]);
        $tools = $this->postJson('/mcp', $this->rpc('tools/list'))->assertOk()->json('result.tools');
        $school = collect($tools)->firstWhere('name', 'list_school_events');
        $this->assertTrue($school['annotations']['readOnlyHint'] ?? false);

        $this->postJson('/mcp', $this->rpc('tools/call', [
            'name' => 'list_transactions', 'arguments' => (object) [],
        ]))->assertJsonPath('error.message', 'The token does not grant access to this tool.');

        Passport::actingAs($user, [PassportServiceProvider::READ_SCOPE]);
        $this->postJson('/mcp', $this->rpc('tools/call', [
            'name' => 'list_school_events', 'arguments' => ['profile_id' => $profile->id],
        ]))->assertJsonPath('error.message', 'The token does not grant access to this tool.');
    }

    public function test_agenda_filters_profile_household_source_and_dates_without_returning_amounts_or_notes(): void
    {
        $this->travelTo(Carbon::parse('2026-12-11 12:00:00', 'America/Santo-Domingo'));
        [$user, $profile] = $this->household();
        [$otherUser, $otherProfile] = $this->household();
        $sibling = LogerProfile::create(['name' => 'Other profile', 'team_id' => $profile->team_id, 'user_id' => $user->id]);
        $this->event($user, $profile, 'Science fair');
        $this->event($user, $profile, 'Non-school event', ['source' => 'home']);
        $this->event($user, $profile, 'Cancelled event', ['status' => Planner::STATUS_CANCELLED]);
        $this->event($user, $profile, 'Later event', ['date' => '2026-12-29']);
        $this->event($user, $sibling, 'Other profile event');
        $this->event($otherUser, $otherProfile, 'Other household event');

        Passport::actingAs($user, [PassportServiceProvider::SCHOOL_READ_SCOPE]);
        $call = fn (int $profileId) => $this->postJson('/mcp', $this->rpc('tools/call', [
            'name' => 'list_school_events', 'arguments' => ['profile_id' => $profileId, 'days' => 7],
        ]))->assertOk();
        $result = $call($profile->id)->json('result.content.0.text');
        $data = json_decode($result, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('2026-12-11', $data['from']);
        $this->assertSame('2026-12-17', $data['through']);
        $this->assertSame([['title' => 'Science fair', 'date' => '2026-12-14', 'end_date' => null]], $data['events']);
        $call($otherProfile->id)->assertJsonPath('result.isError', true);
    }

    private function household(): array
    {
        $user = User::factory()->withPersonalTeam()->create();
        $user->forceFill(['current_team_id' => $user->ownedTeams()->first()->id])->save();

        return [$user, LogerProfile::create([
            'name' => 'School profile',
            'team_id' => $user->current_team_id,
            'user_id' => $user->id,
        ])];
    }

    private function event(User $user, LogerProfile $profile, string $name, array $overrides = []): void
    {
        $event = Planner::create(array_merge([
            'name' => $name, 'team_id' => $user->current_team_id, 'user_id' => $user->id,
            'date' => '2026-12-14', 'kind' => Planner::KIND_EVENT, 'status' => Planner::STATUS_PENDING,
            'source' => 'school', 'notes' => 'Private notes', 'total' => 500,
        ], $overrides));
        app(ProfileWorkspaceService::class)->setEventProfile($event, $profile->id);
    }

    private function rpc(string $method, array $params = []): array
    {
        return ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params];
    }
}
