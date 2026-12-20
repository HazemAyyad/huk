<?php

namespace App\Http\Middleware;

use App\Services\Association\AssociationLegacyForms;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

final class AssociationLegacyFormSession
{
    public function __construct(private AssociationLegacyForms $forms) {}

    public function handle(Request $request, Closure $next)
    {
        $session = $request->session()->get('association_legacy_form');
        if (! $session || $request->routeIs('association.legacy.open')) { return $next($request); }
        abort_unless($this->forms->permits($session['form'], $request->path(), $request->method()), 403);
        $user = $this->forms->owner($session);
        Auth::guard('web')->setUser($user);
        $person = $user->telegramUser;
        $path = preg_replace('~^(ar|en)/~', '', $request->path());
        if (in_array($path, ['wheelchair/check-id', 'wheelchair/register', 'photographer-ad/form', 'meat-check'], true)) {
            abort_unless((string) $request->input('national_id') === (string) $person->national_id, 403, 'beneficiary_identity_mismatch');
        }
        if (in_array($path, ['meat-register', 'meat-submit'], true)) {
            abort_unless((string) $request->session()->get('allowed_national_id') === (string) $person->national_id, 403);
        }
        if ($request->isMethod('POST') && $path === 'detail-cases/orphans/store') {
            abort_if($person->orphanCase && in_array($person->orphanCase->status, ['pending', 'approved'], true), 409);
            $owned = $person->familyMembers()->pluck('family_members.id')->map(fn ($id) => (int) $id)->all();
            foreach ((array) $request->input('members', []) as $member) {
                abort_unless(is_array($member) && in_array((int) ($member['family_member_id'] ?? 0), $owned, true), 403);
            }
        }
        if ($request->isMethod('POST') && $path === 'detail-cases/amputation/store') {
            abort_if($person->amputationDetailCase && in_array($person->amputationDetailCase->status, ['pending', 'approved'], true), 409);
        }
        $isSubmission = $request->isMethod('POST') && (str_ends_with($path, '/store') || in_array($path, ['wheelchair/register', 'photographer-ad/form', 'meat-submit'], true));
        if ($isSubmission) {
            $response = Cache::lock('association:legacy-submit:'.$session['account'].':'.$session['form'], 120)->block(5, function () use ($session, $next, $request) {
                $account = \App\Models\AppAccount::findOrFail($session['account']);
                $item = collect($this->forms->items($account))->firstWhere('key', $session['form']);
                abort_unless($item && $item['can_open'] && ! in_array($item['status'], ['pending', 'approved', 'accepted'], true), 409, 'legacy_form_already_submitted');
                return $next($request);
            });
        } else {
            $response = $next($request);
        }
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }
}
