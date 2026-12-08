<?php

namespace App\Http\Controllers;

use App\Models\Interaction;
use App\Models\PbxConnection;
use App\Models\User;
use App\Services\VitalPbxRecordings;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CallRecordingController extends Controller
{
    public function __invoke(Request $request, Interaction $interaction, VitalPbxRecordings $vitalPbx): StreamedResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User && ($user->can('view pbx')
            || ($user->can('view cases') && $user->can('view call history'))), 403);
        abort_unless(Interaction::query()->visibleInHistory($user)->whereKey($interaction->id)->exists(), 404);

        abort_unless(PbxConnection::query()
            ->whereKey($interaction->pbx_connection_id)
            ->where('name', config('services.exp_pbx.connection_name'))
            ->exists(), 404);

        $legs = $interaction->legs()->orderBy('started_at')->orderBy('id')->get(['uniqueid', 'role', 'started_at']);
        $callIds = $legs->where('role', 'caller')->pluck('uniqueid')
            ->push($interaction->correlation_key)
            ->merge($legs->pluck('uniqueid'))
            ->filter()->unique()->values()->all();
        $startTimes = $legs->pluck('started_at')->push($interaction->started_at)->filter()->values();
        $response = $vitalPbx->open(
            $callIds,
            $startTimes->map(fn (CarbonImmutable $date): int => $date->getTimestamp())->all(),
            $request->header('Range'),
        );
        abort_if($response === null, 404);

        if ($request->isMethod('GET') && (! $request->headers->has('Range') || str_starts_with((string) $request->header('Range'), 'bytes=0-'))) {
            activity('call-history')->causedBy($user)->performedOn($interaction)->log('Call recording accessed');
        }

        return $response;
    }
}
