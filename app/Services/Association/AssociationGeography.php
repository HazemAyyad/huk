<?php

namespace App\Services\Association;

use App\Models\AppAccount;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Laravel\Sanctum\PersonalAccessToken;

final class AssociationGeography
{
    private ?array $countries = null;

    private function countries(): array
    {
        return $this->countries ??= json_decode(file_get_contents(resource_path('association/countries.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    public function options(): array
    {
        $options = [];
        $arabicNames = ['PS' => 'فلسطين', 'EG' => 'مصر', 'PK' => 'باكستان', 'TR' => 'تركيا'];
        foreach ($this->countries() as $code => $country) {
            $options[] = ['code' => $code, 'name' => $country['name'], 'name_ar' => $arabicNames[$code] ?? (class_exists(\Locale::class) ? \Locale::getDisplayRegion('en_'.$code, 'ar') : $country['name'])];
        }
        usort($options, fn ($a, $b) => strcmp($a['name'], $b['name']));
        return $options;
    }

    public function allowed(): array
    {
        $stored = Schema::hasTable('association_preferences') ? DB::table('association_preferences')->where('key', 'system.beneficiary_allowed_countries')->value('value') : null;
        return $stored === null ? config('association.beneficiary_allowed_countries', []) : (json_decode($stored, true, 512, JSON_THROW_ON_ERROR) ?? []);
    }

    public function required(AppAccount $account): bool
    {
        return (bool) ($account->association_enabled && $account->user_id && User::whereKey($account->user_id)->whereNotNull('telegram_user_id')->exists() && $this->allowed());
    }

    public function authorized(AppAccount $account, ?PersonalAccessToken $token): bool
    {
        if (! $this->required($account)) { return true; }
        foreach ($token?->abilities ?? [] as $ability) {
            if (preg_match('/^association-country:([A-Z]{2}):(\d+)$/D', $ability, $parts) && (int) $parts[2] > now()->timestamp && in_array($parts[1], $this->allowed(), true)) { return true; }
        }
        return false;
    }

    private function insideRing(float $x, float $y, array $ring): bool
    {
        $inside = false;
        $anchor = $ring[0][0];
        if ($x - $anchor > 180) { $x -= 360; }
        if ($x - $anchor < -180) { $x += 360; }
        for ($i = 0, $j = count($ring) - 1; $i < count($ring); $j = $i++) {
            [$xi, $yi] = $ring[$i]; [$xj, $yj] = $ring[$j];
            // Unwrap longitude near the test point for antimeridian polygons.
            if ($xi - $anchor > 180) { $xi -= 360; }
            if ($xi - $anchor < -180) { $xi += 360; }
            if ($xj - $anchor > 180) { $xj -= 360; }
            if ($xj - $anchor < -180) { $xj += 360; }
            if (($yi > $y) !== ($yj > $y) && $x < ($xj - $xi) * ($y - $yi) / ($yj - $yi) + $xi) { $inside = ! $inside; }
        }
        return $inside;
    }

    public function country(float $latitude, float $longitude, array $allowed): ?string
    {
        foreach ($allowed as $code) {
            foreach ($this->countries()[$code]['polygons'] ?? [] as $polygon) {
                if (! $this->insideRing($longitude, $latitude, $polygon[0])) { continue; }
                foreach (array_slice($polygon, 1) as $hole) { if ($this->insideRing($longitude, $latitude, $hole)) { continue 2; } }
                return $code;
            }
        }
        return null;
    }

    public function eligibility(array $input): array
    {
        if (! config('association.enabled') || ! config('haq_app.enabled')) { return ['location_required' => false, 'eligible' => false]; }
        $allowed = $this->allowed();
        if (! $allowed) { return ['location_required' => false, 'eligible' => true]; }
        if (! isset($input['latitude'], $input['longitude'], $input['captured_at'])) {
            return ['location_required' => true, 'eligible' => false];
        }
        $country = $this->countryForLocation($input, $allowed);
        return ['location_required' => true, 'eligible' => $country !== null,
            'ticket' => $country ? Crypt::encryptString(json_encode(['country' => $country, 'until' => now()->addMinutes(30)->timestamp, 'purpose' => 'association-enrollment'], JSON_THROW_ON_ERROR)) : null];
    }

    public function requireEligibility(?string $ticket): void
    {
        $allowed = $this->allowed();
        if (! $allowed) { return; }
        try {
            $proof = $ticket ? json_decode(Crypt::decryptString($ticket), true, 512, JSON_THROW_ON_ERROR) : null;
        } catch (\Illuminate\Contracts\Encryption\DecryptException|\JsonException) {
            $proof = null;
        }
        abort_unless(is_array($proof) && ($proof['purpose'] ?? null) === 'association-enrollment'
            && ($proof['until'] ?? 0) > now()->timestamp && in_array($proof['country'] ?? null, $allowed, true), 403, 'association_country_not_allowed');
    }

    private function countryForLocation(array $input, array $allowed): ?string
    {
        $data = Validator::make($input, ['latitude' => 'required|numeric|between:-90,90', 'longitude' => 'required|numeric|between:-180,180', 'captured_at' => 'required|date'])->validate();
        $captured = \Carbon\CarbonImmutable::parse($data['captured_at']);
        abort_if(abs($captured->timestamp - now()->timestamp) > 300, 422, 'association_location_stale');
        return $this->country((float) $data['latitude'], (float) $data['longitude'], $allowed);
    }

    public function verify(AppAccount $account, PersonalAccessToken $token, array $input): array
    {
        if (! $this->required($account)) { return ['authorized' => true]; }
        $country = $this->countryForLocation($input, $this->allowed());
        $abilities = array_values(array_filter($token->abilities, fn ($ability) => ! str_starts_with($ability, 'association-country:')));
        if ($country) { $abilities[] = 'association-country:'.$country.':'.now()->addHours(12)->timestamp; }
        $token->forceFill(['abilities' => $abilities])->save();
        abort_unless($country, 403, 'association_country_not_allowed');
        return ['authorized' => true, 'country' => $country];
    }
}
