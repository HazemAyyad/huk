<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Association\AssociationLegacyForms;
use App\Services\Association\AssociationLegacyNativeForms;
use Illuminate\Http\Request;

final class AssociationLegacyFormsController extends Controller
{
    public function index(Request $request, AssociationLegacyForms $forms)
    {
        return response()->json(['data' => ['items' => $forms->items($request->user())]])->header('Cache-Control', 'private, no-store');
    }

    public function schema(Request $request, string $form, AssociationLegacyNativeForms $forms)
    {
        return response()->json(['data' => $forms->schema($request->user(), $form)])->header('Cache-Control', 'private, no-store');
    }

    public function submit(Request $request, string $form, AssociationLegacyNativeForms $forms)
    {
        return response()->json(['data' => $forms->submit($request->user(), $form, $request)]);
    }

    public function locations(Request $request, AssociationLegacyNativeForms $forms)
    {
        $data = $request->validate(['level' => 'required|in:governorates,cities,areas', 'parent' => 'nullable|integer|min:1']);
        return response()->json(['data' => ['items' => $forms->locations($request->user(), $data['level'], $data['parent'] ?? null)]])->header('Cache-Control', 'private, no-store');
    }

}
