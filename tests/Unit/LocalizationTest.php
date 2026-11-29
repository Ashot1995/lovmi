<?php

namespace Tests\Unit;

use App\Enums\Gender;
use App\Enums\InterestedIn;
use App\Enums\ReportCategory;
use App\Models\Profile;
use App\Telegram\Context;
use App\Telegram\Handlers\MenuHandler;
use App\Telegram\ProfileCard;
use App\Telegram\Router;
use Illuminate\Support\Arr;
use Tests\TestCase;

class LocalizationTest extends TestCase
{
    private function strings(string $locale): array
    {
        return Arr::dot(require base_path("lang/{$locale}/bot.php"));
    }

    public function test_every_language_has_exactly_the_same_keys(): void
    {
        $english = array_keys($this->strings('en'));

        foreach (['ru', 'hy'] as $locale) {
            $keys = array_keys($this->strings($locale));
            $this->assertSame([], array_values(array_diff($english, $keys)), "Missing in {$locale}");
            $this->assertSame([], array_values(array_diff($keys, $english)), "Extra in {$locale}");
        }
        $this->assertGreaterThan(250, count($english));
    }

    public function test_placeholders_and_markup_match_in_every_language(): void
    {
        $english = $this->strings('en');

        foreach (['ru', 'hy'] as $locale) {
            foreach ($this->strings($locale) as $key => $text) {
                $this->assertNotSame('', trim($text), "{$locale}.{$key} is empty");
                foreach (['/:[a-z_]+/', '~</?b>~'] as $pattern) {
                    preg_match_all($pattern, $english[$key], $expected);
                    preg_match_all($pattern, $text, $actual);
                    sort($expected[0]);
                    sort($actual[0]);
                    $this->assertSame(array_values(array_unique($expected[0])), array_values(array_unique($actual[0])), "{$locale}.{$key}");
                }
            }
        }
    }

    public function test_translations_are_really_translated_and_use_the_right_script(): void
    {
        $english = $this->strings('en');
        $scripts = ['ru' => '/\p{Cyrillic}/u', 'hy' => '/\p{Armenian}/u'];
        // Symbols, or the product name "Premium" which is intentionally not translated.
        $sameAllowed = ['card.verified', 'notify.message', 'menu.premium', 'buttons.premium', 'premium.title', 'products.premium_monthly.button'];

        foreach ($scripts as $locale => $script) {
            foreach ($this->strings($locale) as $key => $text) {
                if (in_array($key, $sameAllowed, true)) {
                    continue;
                }
                $this->assertMatchesRegularExpression($script, $text, "{$locale}.{$key} is not in the expected script");
                $this->assertNotSame($english[$key], $text, "{$locale}.{$key} is untranslated");
            }
        }
    }

    public function test_every_key_used_in_code_exists(): void
    {
        $english = $this->strings('en');
        $used = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path())) as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                preg_match_all("~(?:->t\(|\\\$t\(|__\('bot\.|trans_choice\('bot\.)'?([a-z_]+\.[a-z0-9_]+)'~", file_get_contents($file->getPathname()), $m);
                $used = array_merge($used, $m[1]);
            }
        }
        // Prefixes such as 'validation.photo_'.$result are covered by the dynamic-key test below.
        $used = array_filter(array_unique($used), fn (string $key) => ! str_ends_with($key, '_'));
        $this->assertGreaterThan(150, count($used));

        foreach ($used as $key) {
            $this->assertArrayHasKey($key, $english, "Translation key bot.{$key} is used in code but not defined");
        }
    }

    public function test_dynamic_keys_exist_for_every_enum_value(): void
    {
        $english = $this->strings('en');
        $expected = [
            ...array_map(fn ($c) => 'report.'.$c->value, ReportCategory::cases()),
            ...array_map(fn ($c) => 'gender.'.$c->value, Gender::cases()),
            ...array_map(fn ($c) => 'interest.'.$c->value, InterestedIn::cases()),
            ...array_map(fn ($c) => 'commands.'.$c, Router::COMMANDS),
            ...array_map(fn ($c) => 'countries.'.$c, config('lovmi.countries')),
            ...array_map(fn ($c) => 'fields.'.$c, ['name', 'birth_date', 'gender', 'interest', 'location', 'photos', 'bio']),
            ...array_map(fn ($c) => 'moderation.'.$c, ['warning', 'suspended', 'banned', 'restored', 'profile_rejected', 'profile_approved', 'photo_removed', 'appeal_accepted', 'appeal_rejected']),
            ...array_map(fn ($c) => 'validation.'.$c, ['name_length', 'name_chars', 'bio_length', 'bio_links', 'bio_spam', 'photo_invalid', 'photo_too_small', 'photo_too_large', 'photo_duplicate', 'photo_limit']),
            ...array_map(fn ($c) => 'settings.notify_'.$c, ['matches', 'likes', 'reminders']),
        ];
        foreach ($expected as $key) {
            $this->assertArrayHasKey($key, $english, $key);
        }
    }

    public function test_menu_labels_are_unique_so_they_can_be_routed(): void
    {
        $all = [];
        foreach (['en', 'ru', 'hy'] as $locale) {
            $labels = array_filter($this->strings($locale), fn ($k) => str_starts_with($k, 'menu.') && ! in_array($k, ['menu.title', 'menu.welcome_back', 'menu.hidden_note'], true), ARRAY_FILTER_USE_KEY);
            $this->assertCount(8, array_unique($labels), $locale);
            $all = array_merge($all, array_values($labels));
        }
        $handler = app(MenuHandler::class);
        foreach ($all as $label) {
            $this->assertNotNull($handler->actionForLabel($label), $label);
        }
    }

    public function test_unknown_locale_falls_back_to_english(): void
    {
        $this->assertSame(__('bot.common.cancelled', [], 'en'), __('bot.common.cancelled', [], 'de'));
        $this->assertSame('en', Context::suggestLocale('de'));
        $this->assertSame('en', Context::suggestLocale(null));
        $this->assertSame('ru', Context::suggestLocale('ru-RU'));
        $this->assertSame('hy', Context::suggestLocale('hy'));
    }

    public function test_command_descriptions_fit_telegram_limits(): void
    {
        foreach (['en', 'ru', 'hy'] as $locale) {
            foreach ($this->strings($locale) as $key => $text) {
                if (str_starts_with($key, 'commands.')) {
                    $this->assertLessThanOrEqual(256, mb_strlen($text), "{$locale}.{$key}");
                }
            }
            $this->assertLessThanOrEqual(120, mb_strlen($this->strings($locale)['bot.short_description']), $locale);
            $this->assertLessThanOrEqual(512, mb_strlen($this->strings($locale)['bot.description']), $locale);
            $this->assertLessThanOrEqual(4096, mb_strlen($this->strings($locale)['legal.privacy']), $locale);
            $this->assertLessThanOrEqual(4096, mb_strlen($this->strings($locale)['help.text']), $locale);
        }
    }

    public function test_unicode_names_and_bios_survive_card_rendering(): void
    {
        $profile = new Profile(['display_name' => 'Անի <b>', 'birth_date' => now()->subYears(30), 'bio' => 'Привет & добро пожаловать 💜']);
        $profile->setRelation('photos', collect());
        $profile->setRelation('city', null);

        $caption = app(ProfileCard::class)->caption($profile, 'hy');

        $this->assertStringContainsString('<b>Անի &lt;b&gt;, 30</b>', $caption);
        $this->assertStringContainsString('Привет &amp; добро пожаловать 💜', $caption);
    }
}
