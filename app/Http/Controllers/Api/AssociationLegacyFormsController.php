<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Association\AssociationLegacyForms;
use Illuminate\Http\Request;

final class AssociationLegacyFormsController extends Controller
{
    public function index(Request $request, AssociationLegacyForms $forms)
    {
        return response()->json(['data' => ['items' => $forms->items($request->user())]])->header('Cache-Control', 'private, no-store');
    }

    public function issue(Request $request, string $form, AssociationLegacyForms $forms)
    {
        return response()->json(['data' => $forms->issue($request->user(), $form)])->header('Cache-Control', 'private, no-store');
    }

    public function open(Request $request, string $form, AssociationLegacyForms $forms)
    {
        $session = $forms->consume($form, (string) $request->header('X-Haq-Form-Ticket'));
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $request->session()->put('association_legacy_form', $session);
        return redirect('/'.$forms->definition($form)[2])->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }
}
