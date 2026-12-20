<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Association\AssociationVoiceCalls;
use Illuminate\Http\Request;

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
}
