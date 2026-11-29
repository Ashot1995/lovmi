<?php

namespace Tests\Unit;

use App\Services\ContentFilter;
use App\Services\GeoService;
use App\Services\IdentityHasher;
use App\Telegram\Keyboard;
use Tests\TestCase;

class ContentFilterTest extends TestCase
{
    public function test_names(): void
    {
        $filter = app(ContentFilter::class);

        foreach (['Anna', 'Աննա', 'Анна-Мария', "O'Neil", 'Jean Paul'] as $ok) {
            $this->assertNull($filter->name($ok), $ok);
        }
        foreach (['A', str_repeat('a', 31), 'Anna1', '🙂🙂', 'anna.com', '@handle', 'Anna whatsapp', '<b>x</b>'] as $bad) {
            $this->assertNotNull($filter->name($bad), $bad);
        }
    }

    public function test_bios(): void
    {
        $filter = app(ContentFilter::class);

        $this->assertNull($filter->bio('I enjoy travelling, music and meeting new people. Born in 1998, 180 cm.'));
        $this->assertNull($filter->bio('Սիրում եմ ճամփորդել։ Люблю горы.'));
        $this->assertSame('bio_length', $filter->bio(str_repeat('я', 501)));
        $long = implode(' ', array_map(fn (int $i) => chr(97 + $i % 26).chr(97 + intdiv($i, 26) % 26).chr(97 + ($i * 7) % 26), range(0, 124)));
        $this->assertSame(499, mb_strlen($long));
        $this->assertNull($filter->bio($long));
        foreach (['see instagram.com/me', 'tg @my_handle', 'www.site.am', 't.me/joinchat', '+374 (91) 12-34-56', '091123456789'] as $contact) {
            $this->assertSame('bio_links', $filter->bio($contact), $contact);
        }
        $this->assertSame('bio_spam', $filter->bio('aaaaaaaaaaaaaaaaaaaa'));
        $this->assertSame('bio_spam', $filter->bio('best casino bonus for you'));
        $this->assertSame('bio_spam', $filter->bio('buy buy buy buy buy buy buy now please today'));
    }

    public function test_coordinates_are_coarsened_and_distance_is_sane(): void
    {
        $geo = app(GeoService::class);

        $this->assertSame(40.18, $geo->coarse(40.177628));
        $this->assertEqualsWithDelta(85, $geo->distanceKm(40.18, 44.51, 40.79, 43.85), 10); // Yerevan–Gyumri
        $this->assertTrue($geo->isValid(40.1, 44.5));
        foreach ([[91, 0], [0, 181], ['a', 1], [0, 0], [null, null]] as [$lat, $lng]) {
            $this->assertFalse($geo->isValid($lat, $lng));
        }
    }

    public function test_identity_hash_is_stable_keyed_and_not_reversible_by_lookup(): void
    {
        $hasher = app(IdentityHasher::class);

        $this->assertSame($hasher->hash(123456789), $hasher->hash(123456789));
        $this->assertNotSame($hasher->hash(123456789), $hasher->hash(123456788));
        $this->assertNotSame(hash('sha256', '123456789'), $hasher->hash(123456789));
        $this->assertSame(64, strlen($hasher->hash(2 ** 52 - 1)));
    }

    public function test_callback_data_longer_than_64_bytes_is_refused(): void
    {
        $this->expectException(\LengthException::class);
        Keyboard::button('x', str_repeat('a', 65));
    }
}
