<?php

namespace App\Filament\Resources\Monetization\AdCampaigns;

use App\Models\City;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/** Turns validated form data into campaign attributes, re-checking the rules that matter server-side. */
class AdCampaignSaver
{
    /** @return array<string, mixed> */
    public static function attributes(array $data): array
    {
        $attributes = array_intersect_key($data, array_flip(AdCampaignResource::FIELDS));
        foreach (['advertiser', 'button_label', 'url', 'image_path', 'country_code', 'city_id', 'max_impressions', 'starts_at', 'ends_at'] as $nullable) {
            if (array_key_exists($nullable, $attributes) && blank($attributes[$nullable])) {
                $attributes[$nullable] = null;
            }
        }

        $kind = $attributes['kind'] ?? null;
        $errors = [];
        if (! in_array($kind, ['text', 'image'], true)) {
            $errors['data.kind'] = 'Choose text or image.';
        }
        if ($kind === 'text') {
            $attributes['image_path'] = null;
        } elseif ($kind === 'image' && blank($attributes['image_path'] ?? null)) {
            $errors['data.image_path'] = 'An image campaign needs an image.';
        } elseif ($kind === 'image' && ! static::validImagePath((string) $attributes['image_path'])) {
            // The upload state is a client-controllable string: only a file Filament stored under ads/ is accepted.
            $errors['data.image_path'] = 'Upload a JPEG, PNG or WebP image.';
        }
        $text = (string) ($attributes['text'] ?? '');
        if (trim($text) === '' || mb_strlen($text) > 900) {
            $errors['data.text'] = 'The text is required and may have at most 900 characters.';
        }
        $url = $attributes['url'] ?? null;
        if ($url !== null && (! str_starts_with((string) $url, 'https://') || mb_strlen((string) $url) > 500 || filter_var($url, FILTER_VALIDATE_URL) === false)) {
            $errors['data.url'] = 'Only https:// links are allowed.';
        }
        $country = $attributes['country_code'] ?? null;
        if ($country !== null && ! in_array($country, (array) config('lovmi.countries'), true)) {
            $errors['data.country_code'] = 'Unknown country.';
        }
        if (($attributes['city_id'] ?? null) !== null) {
            $city = City::query()->find((int) $attributes['city_id']);
            if ($city === null || ($country !== null && $city->country_code !== $country)) {
                $errors['data.city_id'] = 'The city is not in the selected country.';
            }
        }
        $perDay = filter_var($attributes['max_per_user_per_day'] ?? null, FILTER_VALIDATE_INT);
        if ($perDay === false || $perDay < 1 || $perDay > 20) {
            $errors['data.max_per_user_per_day'] = 'Between 1 and 20.';
        }
        if (($attributes['starts_at'] ?? null) !== null && ($attributes['ends_at'] ?? null) !== null
            && strtotime((string) $attributes['ends_at']) <= strtotime((string) $attributes['starts_at'])) {
            $errors['data.ends_at'] = 'The end must be after the start.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $attributes;
    }

    public static function validImagePath(string $path): bool
    {
        if (preg_match('#^ads/[A-Za-z0-9._-]{1,200}\.(jpe?g|png|webp)$#i', $path) !== 1 || str_contains($path, '..')) {
            return false;
        }
        $disk = Storage::disk('local');
        if (! $disk->exists($path) || $disk->size($path) > 2 * 1024 * 1024) {
            return false;
        }

        return in_array($disk->mimeType($path), AdCampaignResource::IMAGE_TYPES, true);
    }
}
