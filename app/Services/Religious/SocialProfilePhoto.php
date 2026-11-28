<?php

namespace App\Services\Religious;

use App\Models\ReligiousAccount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Import a verified provider's avatar without replacing a user's own upload. */
final class SocialProfilePhoto
{
    public function import(ReligiousAccount $user, mixed $url, string $provider): void
    {
        if (! is_string($url) || $user->getAttribute('profile_photo_path') ||
            ! Schema::hasColumn('religious_accounts', 'profile_photo_path') || ! $this->allowed($url, $provider)) {
            return;
        }
        $path = null;
        try {
            $response = Http::connectTimeout(2)->timeout(5)->withOptions([
                'allow_redirects' => false, 'stream' => true, 'read_timeout' => 3,
            ])->get($url);
            if (! $response->successful() || (int) $response->header('Content-Length') > 2097152) {
                return;
            }
            $stream = $response->toPsrResponse()->getBody();
            $bytes = '';
            $deadline = microtime(true) + 5;
            try {
                while (! $stream->eof() && strlen($bytes) <= 2097152 && microtime(true) < $deadline) {
                    $chunk = $stream->read(65536);
                    if ($chunk === '') {
                        break;
                    }
                    $bytes .= $chunk;
                }
                if (! $stream->eof() || strlen($bytes) > 2097152) {
                    return;
                }
            } finally {
                $stream->close();
            }
            $info = @getimagesizefromstring($bytes);
            if (! $info || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true) ||
                $info[0] < 1 || $info[1] < 1 || $info[0] > 4096 || $info[1] > 4096) {
                return;
            }
            $source = @imagecreatefromstring($bytes);
            if ($source === false) {
                return;
            }
            $ratio = min(1, 512 / max($info[0], $info[1]));
            $image = imagecreatetruecolor(max(1, (int) round($info[0] * $ratio)), max(1, (int) round($info[1] * $ratio)));
            imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
            imagecopyresampled($image, $source, 0, 0, 0, 0, imagesx($image), imagesy($image), $info[0], $info[1]);
            ob_start();
            try {
                imagejpeg($image, null, 88);
                $encoded = ob_get_contents();
            } finally {
                ob_end_clean();
                imagedestroy($image);
                imagedestroy($source);
            }
            if (! is_string($encoded) || $encoded === '') {
                return;
            }
            $path = 'religious-profile/'.Str::random(40).'.jpg';
            if (! Storage::disk('public')->put($path, $encoded)) {
                return;
            }
            $saved = DB::transaction(function () use ($user, $path): bool {
                $locked = $user->newQuery()->lockForUpdate()->findOrFail($user->getKey());
                if ($locked->profile_photo_path) {
                    return false;
                }
                $locked->profile_photo_path = $path;
                $locked->save();

                return true;
            });
            if (! $saved) {
                Storage::disk('public')->delete($path);
            }
            $path = null;
            $user->refresh();
        } catch (\Throwable) {
            // Missing/blocked provider photos must never prevent sign-in.
            if ($path) {
                try {
                    Storage::disk('public')->delete($path);
                } catch (\Throwable) {
                    // Storage outages must not turn a valid identity into a login failure.
                }
            }
        }
    }

    private function allowed(string $url, string $provider): bool
    {
        $parts = parse_url($url);
        if (! $parts || ($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass']) ||
            isset($parts['fragment']) || (isset($parts['port']) && $parts['port'] !== 443)) {
            return false;
        }
        $host = strtolower($parts['host'] ?? '');

        return match ($provider) {
            'google' => $host === 'googleusercontent.com' || str_ends_with($host, '.googleusercontent.com'),
            'facebook' => $host === 'platform-lookaside.fbsbx.com' || str_ends_with($host, '.fbcdn.net'),
            default => false,
        };
    }
}
