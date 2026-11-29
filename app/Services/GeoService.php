<?php

namespace App\Services;

use App\Models\City;

class GeoService
{
    /** Rounds a coordinate to the stored precision (2 decimals ≈ 1.1 km). */
    public function coarse(float $value): float
    {
        return round($value, (int) config('lovmi.profile.coordinate_precision', 2));
    }

    public function isValid(mixed $latitude, mixed $longitude): bool
    {
        return is_numeric($latitude) && is_numeric($longitude)
            && $latitude >= -90 && $latitude <= 90 && $longitude >= -180 && $longitude <= 180
            && ! ((float) $latitude === 0.0 && (float) $longitude === 0.0);
    }

    public function distanceKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 6371 * 2 * asin(min(1, sqrt($a)));
    }

    /** Nearest known city within the configured radius, without any external geocoder. */
    public function nearestCity(float $latitude, float $longitude): ?City
    {
        $radius = (float) config('lovmi.profile.nearest_city_km', 40);
        $best = null;
        $bestDistance = INF;

        $candidates = City::query()
            ->whereBetween('latitude', [$latitude - 1, $latitude + 1])
            ->whereBetween('longitude', [$longitude - 1.5, $longitude + 1.5])
            ->get();

        foreach ($candidates as $city) {
            $distance = $this->distanceKm($latitude, $longitude, $city->latitude, $city->longitude);
            if ($distance < $bestDistance) {
                [$best, $bestDistance] = [$city, $distance];
            }
        }

        return $bestDistance <= $radius ? $best : null;
    }

    public function cityKey(?City $city, ?string $countryCode, ?string $cityName): ?string
    {
        if ($city) {
            return 'id:'.$city->id;
        }
        if ($countryCode && $cityName) {
            return $countryCode.':'.mb_strtolower(preg_replace('/\s+/u', ' ', trim($cityName)));
        }

        return null;
    }
}
