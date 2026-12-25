<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ReligiousAccount;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

final class ReligiousAdhanRecordingController extends Controller
{
    private function folder(ReligiousAccount $owner): string
    {
        return "religious-accounts/{$owner->id}/adhan";
    }

    public function index(Request $request)
    {
        $disk = Storage::disk('local');
        $folder = $this->folder($request->user());
        $rows = [];
        foreach ($disk->files($folder) as $path) {
            if (str_ends_with($path, '.json')) {
                $rows[] = json_decode($disk->get($path), true, flags: JSON_THROW_ON_ERROR);
            }
        }

        return response()->json(['data' => $rows]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:80',
            'recording' => 'required|file|max:20480',
        ]);
        $file = $data['recording'];
        $bytes = $file->getSize();
        $stream = fopen($file->getRealPath(), 'rb');
        try {
            $header = fread($stream, 3);
            if ($bytes < 1000 || ! (str_starts_with($header, 'ID3')
                    || (strlen($header) >= 2 && ord($header[0]) === 255 && (ord($header[1]) & 224) === 224))) {
                throw ValidationException::withMessages(['recording' => 'Invalid MP3 recording.']);
            }
            rewind($stream);
            $sha = hash_file('sha256', $file->getRealPath());
            $id = 'custom-'.substr($sha, 0, 32);
            $row = ['id' => $id, 'name' => trim($data['name']), 'sha256' => $sha, 'bytes' => $bytes];
            $owner = $request->user();
            DB::transaction(function () use ($owner, $id, $row, $stream): void {
                ReligiousAccount::query()->lockForUpdate()->findOrFail($owner->id);
                $folder = $this->folder($owner);
                $disk = Storage::disk('local');
                $meta = "$folder/$id.json";
                if (! $disk->exists("$folder/$id.mp3") && ! $disk->put("$folder/$id.mp3", $stream)) {
                    abort(503, 'Unable to save recording.');
                }
                if (! $disk->put($meta, json_encode($row, JSON_THROW_ON_ERROR))) {
                    abort(503, 'Unable to save recording metadata.');
                }
            });

            return response()->json(['data' => $row]);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    public function show(Request $request, string $recording)
    {
        $disk = Storage::disk('local');
        $folder = $this->folder($request->user());
        abort_unless($disk->exists("$folder/$recording.json") && $disk->exists("$folder/$recording.mp3"), 404);

        return $disk->download("$folder/$recording.mp3", "$recording.mp3", [
            'Content-Type' => 'audio/mpeg',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function mediaPath(Request $request, string $id): string
    {
        $owner = $request->user();
        $scope = substr(hash('sha256', "account.{$owner->id}"), 0, 16);
        abort_unless(preg_match("/^(?:dhikr-$scope-[0-9a-f]{32}|reminder-$scope-(?:(?:ar-eg|ar-gulf|en|pn-current(?:-friday)?|pn-old(?:-friday)?|pn-intro|pn-yarab|pn-road|pn-salaty|pn-light|pn-knock|pn-wake)-)?(?:fajr|dhuhr|asr|maghrib|isha))$/D", $id), 404);

        return "religious-accounts/{$owner->id}/recordings/$id";
    }

    public function recordings(Request $request)
    {
        $disk = Storage::disk('local');
        $rows = [];
        foreach ($disk->files("religious-accounts/{$request->user()->id}/recordings") as $path) {
            if (str_ends_with($path, '.json')) {
                $row = json_decode($disk->get($path), true);
                if (is_array($row)) {
                    $rows[] = $row;
                }
            }
        }

        return response()->json(['data' => $rows]);
    }

    public function saveRecording(Request $request, string $recording)
    {
        $path = $this->mediaPath($request, $recording);
        $data = $request->validate([
            'name' => 'required|string|max:80',
            'purpose' => 'required|in:cue,recitation,prayer',
            'kind' => 'nullable|in:morning,evening,sleep',
            'sha256' => 'required|regex:/^[0-9a-f]{64}$/D',
        ]);
        $purpose = $data['purpose'];
        abort_unless(($purpose === 'prayer') === str_starts_with($recording, 'reminder-'), 422);
        abort_if($purpose === 'recitation' && empty($data['kind']), 422);
        $limit = match ($purpose) {
            'prayer' => 4 * 1024 * 1024,
            'cue' => 20 * 1024 * 1024,
            default => 100 * 1024 * 1024,
        };
        $input = $request->getContent(true);
        $temp = tmpfile();
        abort_if($temp === false, 503);
        try {
            $size = stream_copy_to_stream($input, $temp, $limit + 1);
            abort_unless($size >= 1000 && $size <= $limit, 422);
            rewind($temp);
            $header = fread($temp, 3);
            abort_unless(str_starts_with($header, 'ID3') ||
                (ord($header[0]) === 255 && (ord($header[1]) & 224) === 224), 422);
            $digest = hash_file('sha256', stream_get_meta_data($temp)['uri']);
            abort_unless(hash_equals($data['sha256'], $digest), 422);
            rewind($temp);
            $row = $data + ['id' => $recording, 'bytes' => $size];
            DB::transaction(function () use ($request, $path, $temp, $row, $digest): void {
                ReligiousAccount::query()->lockForUpdate()->findOrFail($request->user()->id);
                $disk = Storage::disk('local');
                $old = $disk->exists("$path.json") ? json_decode($disk->get("$path.json"), true) : [];
                $blob = "$path-$digest.mp3";
                abort_unless($disk->exists($blob) || $disk->put($blob, $temp), 503);
                abort_unless($disk->put("$path.json", json_encode($row, JSON_THROW_ON_ERROR)), 503);
                if (! empty($old['sha256']) && $old['sha256'] !== $digest) {
                    $disk->delete("$path-{$old['sha256']}.mp3");
                }
            });

            return response()->json(['data' => $row]);
        } finally {
            if (is_resource($temp)) {
                fclose($temp);
            }
        }
    }

    public function downloadRecording(Request $request, string $recording)
    {
        $path = $this->mediaPath($request, $recording);
        $disk = Storage::disk('local');
        $row = $disk->exists("$path.json") ? json_decode($disk->get("$path.json"), true) : [];
        abort_if(empty($row['sha256']), 404);

        return $disk->download("$path-{$row['sha256']}.mp3", "$recording.mp3", [
            'Content-Type' => 'audio/mpeg', 'Cache-Control' => 'private, no-store',
        ]);
    }

    public function deleteRecording(Request $request, string $recording)
    {
        $path = $this->mediaPath($request, $recording);
        DB::transaction(function () use ($request, $path, $recording): void {
            ReligiousAccount::query()->lockForUpdate()->findOrFail($request->user()->id);
            $disk = Storage::disk('local');
            $old = $disk->exists("$path.json") ? json_decode($disk->get("$path.json"), true) : [];
            abort_unless($disk->put("$path.json", json_encode(['id' => $recording, 'deleted' => true])), 503);
            if (! empty($old['sha256'])) {
                $disk->delete("$path-{$old['sha256']}.mp3");
            }
        });

        return response()->noContent();
    }
}
