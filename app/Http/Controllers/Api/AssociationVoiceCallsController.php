<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Association\AssociationVoiceCalls;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use App\Models\AppAccount;

final class AssociationVoiceCallsController extends Controller
{
    public function start(Request $request, int $thread, AssociationVoiceCalls $calls)
    {
        return response()->json(['data' => $calls->start($request->user(), $thread, $request->all())]);
    }

    public function show(Request $request, string $call, AssociationVoiceCalls $calls)
    {
        return response()->json(['data' => $calls->show($request->user(), $call)])->header('Cache-Control', 'no-store');
    }

    public function media(Request $request, string $call, AssociationVoiceCalls $calls)
    {
        return response()->json(['data' => $calls->media($request->user(), $call)])->header('Cache-Control', 'no-store');
    }

    public function respond(Request $request, string $call, AssociationVoiceCalls $calls)
    {
        $data = $request->validate(['action' => 'required|in:ring,accept,reject,leave']);
        return response()->json(['data' => $calls->respond($request->user(), $call, $data['action'])]);
    }

    public function invitation(Request $request, string $call, AssociationVoiceCalls $calls)
    {
        $data = $request->validate(['action' => 'required|in:ring,accept,reject,leave', 'invitation' => 'required|string|max:4096']);
        try {
            $grant = json_decode(Crypt::decryptString($data['invitation']), true, flags: JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            abort(403);
        }
        $deadline = $data['action'] === 'leave' ? ($grant['end_until'] ?? 0) : ($grant['until'] ?? 0);
        abort_unless(($grant['call'] ?? '') === $call && $deadline >= now()->timestamp, 403);
        $device = DB::table('association_devices')->where('id', $grant['device'] ?? 0)
            ->where('account_id', $grant['account'] ?? 0)->whereNull('revoked_at')->whereNotNull('fcm_token')->first();
        abort_unless($device && $device->fcm_hash && hash_equals($device->fcm_hash, $grant['push'] ?? ''), 403);
        $account = AppAccount::whereKey($device->account_id)->where('active', true)->firstOrFail();
        return response()->json(['data' => $calls->respond($account, $call, $data['action'])])->header('Cache-Control', 'no-store');
    }
}
