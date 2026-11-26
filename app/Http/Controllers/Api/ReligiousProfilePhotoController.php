<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class ReligiousProfilePhotoController extends Controller
{
    public function save(Request $request)
    {
        abort_unless(Schema::hasColumn('religious_accounts', 'profile_photo_path'), 503, 'يلزم تحديث مخطط الحساب');
        $request->validate(['photo' => 'required|image|mimes:jpg,jpeg,png,webp|max:2048|dimensions:max_width=4096,max_height=4096']);
        $user = $request->user();
        $path = $request->file('photo')->store('religious-profile', 'public');
        abort_unless(is_string($path), 503, 'تعذّر حفظ الصورة');
        try {
            $previous = DB::transaction(function () use ($user, $path): ?string {
                $locked = $user->newQuery()->lockForUpdate()->findOrFail($user->getKey());
                $previous = $locked->profile_photo_path;
                $locked->profile_photo_path = $path;
                $locked->save();

                return $previous;
            });
            $user->refresh();
        } catch (\Throwable $error) {
            Storage::disk('public')->delete($path);
            throw $error;
        }
        $this->removePrevious($previous);

        return response()->json(['data' => ReligiousIdentityController::account($user)]);
    }

    public function destroy(Request $request)
    {
        abort_unless(Schema::hasColumn('religious_accounts', 'profile_photo_path'), 503, 'يلزم تحديث مخطط الحساب');
        $user = $request->user();
        $previous = DB::transaction(function () use ($user): ?string {
            $locked = $user->newQuery()->lockForUpdate()->findOrFail($user->getKey());
            $previous = $locked->profile_photo_path;
            $locked->profile_photo_path = null;
            $locked->save();

            return $previous;
        });
        $user->refresh();
        $this->removePrevious($previous);

        return response()->json(['data' => ReligiousIdentityController::account($user)]);
    }

    private function removePrevious(?string $path): void
    {
        if ($path && preg_match('~^religious-profile/[a-zA-Z0-9]+\.(jpg|jpeg|png|webp)$~D', $path)) {
            Storage::disk('public')->delete($path);
        }
    }
}
