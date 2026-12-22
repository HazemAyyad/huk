<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Association\AssociationProfile;
use App\Services\Association\AssociationProfileRequests;
use App\Services\Association\AssociationPortal;
use App\Services\Association\AssociationTransfers;
use App\Services\Association\AssociationGeography;
use Illuminate\Http\Request;

final class AssociationProfileController extends Controller
{
    public function issueEnrollment(Request $request, int $beneficiary, \App\Services\Association\AssociationEnrollment $enrollment) { return response()->json(['data' => $enrollment->issue($request->user(), $beneficiary)])->header('Cache-Control', 'no-store'); }
    public function eligibility(Request $request, AssociationGeography $geography) { return response()->json(['data' => $geography->eligibility($request->all())])->header('Cache-Control', 'no-store'); }
    public function enroll(Request $request, \App\Services\Association\AssociationEnrollment $enrollment, AssociationGeography $geography) { $geography->requireEligibility($request->string('location_ticket')->toString()); return response()->json(['data' => $enrollment->register($request->all())])->header('Cache-Control', 'no-store'); }
    public function enrollmentEmailCode(Request $request, \App\Services\Association\AssociationEnrollment $enrollment, AssociationGeography $geography) { $geography->requireEligibility($request->string('location_ticket')->toString()); return response()->json(['data' => $enrollment->emailCode($request->all())])->header('Cache-Control', 'no-store'); }
    public function accountCapabilities(\App\Services\Association\AssociationEmailCodes $emailCodes) { return response()->json(['data' => ['email_otp_enabled' => $emailCodes->enabled()]]); }
    public function recoveryRequest(Request $request, \App\Services\Association\AssociationEmailCodes $emailCodes, AssociationGeography $geography) { $geography->requireEligibility($request->string('location_ticket')->toString()); return response()->json(['data' => $emailCodes->recoveryRequest($request->all())]); }
    public function resetPassword(Request $request, \App\Services\Association\AssociationEmailCodes $emailCodes, AssociationGeography $geography) { $geography->requireEligibility($request->string('location_ticket')->toString()); return response()->json(['data' => $emailCodes->reset($request->all())]); }
    public function familyRequests(Request $request, AssociationProfileRequests $service) { return response()->json(['data' => $service->own($request->user())])->header('Cache-Control', 'no-store'); }
    public function submitFamily(Request $request, AssociationProfileRequests $service) { return response()->json(['data' => $service->submit($request->user(), $request->all())]); }
    public function staffFamily(Request $request, int $beneficiary, AssociationProfileRequests $service) { return response()->json(['data' => $service->staff($request->user(), $beneficiary)])->header('Cache-Control', 'no-store'); }
    public function reviewFamily(Request $request, int $beneficiary, int $familyRequest, AssociationProfileRequests $service) { return response()->json(['data' => $service->review($request->user(), $beneficiary, $familyRequest, $request->all())]); }
    public function issueCategoryCode(Request $request, int $beneficiary, AssociationProfileRequests $service) { return response()->json(['data' => $service->issueCode($request->user(), $beneficiary, $request->all())])->header('Cache-Control', 'no-store'); }
    public function redeemCategoryCode(Request $request, AssociationProfileRequests $service) { return response()->json(['data' => $service->redeemCode($request->user(), $request->all())]); }
    public function show(Request $request, AssociationProfile $profile) { return response()->json(['data' => $profile->show($request->user())])->header('Cache-Control', 'no-store'); }
    public function update(Request $request, AssociationProfile $profile) { return response()->json(['data' => $profile->update($request->user(), $request->all())]); }
    public function openFields(Request $request, int $beneficiary, AssociationProfile $profile) { return response()->json(['data' => $profile->openFields($request->user(), $beneficiary, $request->all())]); }
    public function startTransfer(Request $request, AssociationPortal $portal, AssociationTransfers $transfers)
    {
        $person = $portal->person($request->user());
        return response()->json(['data' => $transfers->start($request->user(), [...$request->all(), 'module' => 'profile', 'record_id' => $person->id, 'field' => 'personal_photo'], null, true)]);
    }
}
