<?php

use App\Models\Interaction;
use App\Models\PbxConnection;
use App\Models\User;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    config(['services.exp_pbx.recordings_api_key' => null]);
});

function recordingViewer(array $permissions): User
{
    $user = User::factory()->create();
    foreach ($permissions as $permission) {
        $user->givePermissionTo(Permission::findOrCreate($permission));
    }

    return $user;
}

test('recording playback requires permission and visibility of the individual call', function () {
    $interaction = Interaction::factory()->create();
    $url = route('calls.recording', $interaction);

    $this->get($url)->assertRedirect(route('login'));
    $this->actingAs(recordingViewer(['view call history', 'view all cases']))->get($url)->assertForbidden();
    $this->actingAs(recordingViewer(['view call history', 'view cases']))->get($url)->assertNotFound();
});

test('playback does not look up a call from another PBX connection', function () {
    config([
        'services.exp_pbx.recordings_api_url' => 'https://pbx.example.test',
        'services.exp_pbx.recordings_api_key' => 'test-key',
    ]);
    $otherPbxCall = Interaction::factory()->create(['correlation_key' => '1796371200.11']);
    Http::preventStrayRequests();
    Http::fake();

    $this->actingAs(recordingViewer(['view pbx']))->get(route('calls.recording', $otherPbxCall))->assertNotFound();
    Http::assertNothingSent();
});

test('VitalPBX playback uses the exact call from the CDR and streams its range through Laravel', function () {
    config([
        'services.exp_pbx.recordings_api_url' => 'https://pbx.example.test',
        'services.exp_pbx.recordings_api_key' => 'test-key',
        'services.exp_pbx.recordings_api_tenant' => 'exp',
    ]);
    $pbx = PbxConnection::create(['name' => config('services.exp_pbx.connection_name'), 'host' => '127.0.0.1']);
    $call = Interaction::factory()->create(['pbx_connection_id' => $pbx->id, 'correlation_key' => '1796371200.11']);
    $media = 'https://pbx.example.test/vrecordings/2026/12/04/test.wav';

    Http::preventStrayRequests();
    Http::fake([
        'https://pbx.example.test/api/v2/cdr*' => Http::sequence()
            ->push(['status' => 'success', 'data' => [
                'result' => [[
                    'source' => '0241234567',
                    'uniqueid' => '1796371250.12',
                    'linkedid' => '1796371250.12',
                    'recording_url' => 'https://pbx.example.test/vrecordings/2026/12/04/other.wav',
                ]],
                'meta' => ['has_next' => true],
            ]])
            ->push(['status' => 'success', 'data' => [
                'result' => [[
                    'source' => '0241234567',
                    'uniqueid' => '1796371200.11',
                    'recording_url' => $media,
                ]],
            ]]),
        $media => Http::response('RIFF', 206, [
            'Content-Type' => 'audio/x-wav',
            'Content-Range' => 'bytes 0-3/48',
            'Content-Length' => '4',
            'Accept-Ranges' => 'bytes',
        ]),
    ]);

    $response = $this->actingAs(recordingViewer(['view pbx']))->get(route('calls.recording', $call), ['Range' => 'bytes=0-3']);
    $response->assertStatus(206)->assertHeader('Content-Type', 'audio/wav')->assertHeader('Content-Range', 'bytes 0-3/48');
    expect($response->streamedContent())->toBe('RIFF');
    Http::assertSent(function (ClientRequest $request): bool {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return str_starts_with($request->url(), 'https://pbx.example.test/api/v2/cdr?')
            && ($query['page'] ?? null) === '2'
            && $request->hasHeader('app-key', 'test-key')
            && $request->hasHeader('tenant', 'exp');
    });
    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === $media && $request->hasHeader('Range', 'bytes=0-3'));
    $this->assertDatabaseHas('activity_log', [
        'subject_id' => $call->id,
        'description' => 'Call recording accessed',
    ]);
});

test('recordings reported on an unconfigured host are unavailable', function () {
    config([
        'services.exp_pbx.recordings_api_url' => 'https://pbx.example.test',
        'services.exp_pbx.recordings_api_key' => 'test-key',
    ]);
    $pbx = PbxConnection::create(['name' => config('services.exp_pbx.connection_name'), 'host' => '127.0.0.1']);
    $call = Interaction::factory()->create(['pbx_connection_id' => $pbx->id, 'correlation_key' => '1796371200.11']);

    Http::preventStrayRequests();
    Http::fake(['https://pbx.example.test/api/v2/cdr*' => Http::response(['status' => 'success', 'data' => [
        'result' => [[
            'uniqueid' => $call->correlation_key,
            'recording_url' => 'https://archive.example.test/vrecordings/2026/12/04/test.wav',
        ]],
    ]])]);

    $this->actingAs(recordingViewer(['view pbx']))->get(route('calls.recording', $call))->assertNotFound();
    Http::assertSentCount(1);
});
