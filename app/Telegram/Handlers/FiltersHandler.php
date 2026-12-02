<?php

namespace App\Telegram\Handlers;

use App\Models\City;
use App\Models\UserPreference;
use App\Monetization\Features;
use App\Support\ProfileAttributes;
use App\Telegram\Context;
use App\Telegram\Keyboard;
use App\Telegram\TelegramApiException;

/**
 * Advanced discovery filters. Each filter is enabled for everyone, Premium only, or disabled in the
 * admin panel. Values a member set while Premium are kept when Premium ends, but are not applied.
 */
class FiltersHandler
{
    /** callback code => [feature key, label key] */
    private const ITEMS = [
        'city' => ['filter_city', 'filters.city'],
        'active' => ['filter_recently_active', 'filters.active'],
        'intent' => ['filter_intention', 'filters.intention'],
        'lang' => ['filter_languages', 'filters.languages'],
        'int' => ['filter_interests', 'filters.interests'],
        'height' => ['filter_height', 'filters.height'],
        'bio' => ['filter_has_bio', 'filters.bio'],
        'photos' => ['filter_min_photos', 'filters.photos'],
    ];

    private const ACTIVE_DAYS = [1, 3, 7, 30];

    private const HEIGHTS = ['150-165', '165-180', '180-195', '195-230'];

    public function __construct(private readonly Features $features) {}

    public function callback(Context $ctx, array $args): void
    {
        $item = $args[0] ?? 'menu';
        $value = $args[1] ?? null;
        $prefs = UserPreference::query()->firstOrCreate(['user_id' => $ctx->user->id]);

        if ($item === 'clear') {
            $prefs->update(['filter_city_id' => null, 'filter_active_days' => null, 'filter_intentions' => [], 'filter_languages' => [],
                'filter_interests' => [], 'filter_min_height' => null, 'filter_max_height' => null, 'filter_has_bio' => false, 'filter_min_photos' => null]);
            $this->menu($ctx, $prefs->fresh());

            return;
        }
        if (! isset(self::ITEMS[$item])) {
            $this->menu($ctx, $prefs);

            return;
        }

        [$feature] = self::ITEMS[$item];
        if ($this->features->mode($feature) === 'disabled') {
            $ctx->answer($ctx->t('filters.unavailable'), true);

            return;
        }
        if (! $this->features->includedFor($feature, $ctx->user)) {
            $ctx->answer($ctx->t('filters.premium_only'), true);

            return;
        }

        if ($value === null) {
            $this->options($ctx, $item, $prefs);

            return;
        }

        $this->apply($prefs, $item, $value, $ctx);
        in_array($item, ['intent', 'lang', 'int'], true) ? $this->options($ctx, $item, $prefs->fresh()) : $this->menu($ctx, $prefs->fresh());
    }

    public function menu(Context $ctx, ?UserPreference $prefs = null): void
    {
        $prefs ??= UserPreference::query()->firstOrCreate(['user_id' => $ctx->user->id]);
        $rows = [];
        foreach (self::ITEMS as $code => [$feature, $label]) {
            $mode = $this->features->mode($feature);
            if ($mode === 'disabled') {
                continue;
            }
            $locked = ! $this->features->includedFor($feature, $ctx->user);
            $rows[] = [[($locked ? '🔒 ' : '').$ctx->t($label).': '.$this->summary($ctx, $code, $prefs), 's:f:'.$code]];
        }
        $rows[] = [[$ctx->t('filters.clear'), 's:f:clear'], [$ctx->t('buttons.back'), 's:main']];
        $text = $ctx->t('filters.title');
        if ($id = $ctx->callbackMessageId()) {
            try {
                $ctx->tg->editText($ctx->chatId, $id, $text, Keyboard::inline($rows));

                return;
            } catch (TelegramApiException) {
            }
        }
        $ctx->send($text, Keyboard::inline($rows));
    }

    private function options(Context $ctx, string $item, UserPreference $prefs): void
    {
        $rows = match ($item) {
            'city' => [
                ...City::query()->where('country_code', $ctx->user->profile?->country_code)->orderByDesc('population')->limit(20)->get()
                    ->map(fn (City $c) => [($prefs->filter_city_id === $c->id ? '✅ ' : '').$c->name($ctx->locale()), 's:f:city:'.$c->id])
                    ->chunk(2)->map->values()->map->all()->values()->all(),
                [[$ctx->t('filters.any'), 's:f:city:0']],
            ],
            'active' => [array_map(fn (int $d) => [($prefs->filter_active_days === $d ? '✅ ' : '').$ctx->t('filters.days', ['n' => $d]), 's:f:active:'.$d], self::ACTIVE_DAYS), [[$ctx->t('filters.any'), 's:f:active:0']]],
            'intent' => $this->toggleRows($ctx, ProfileAttributes::INTENTIONS, $prefs->filter_intentions ?? [], 'attr.intention.', 'intent'),
            'lang' => $this->toggleRows($ctx, ProfileAttributes::LANGUAGES, $prefs->filter_languages ?? [], 'attr.language.', 'lang'),
            'int' => $this->toggleRows($ctx, ProfileAttributes::INTERESTS, $prefs->filter_interests ?? [], 'attr.interest.', 'int'),
            'height' => [...array_map(fn ($h) => [[$h.' cm', 's:f:height:'.$h]], self::HEIGHTS), [[$ctx->t('filters.any'), 's:f:height:0']]],
            'bio' => [[[$ctx->t($prefs->filter_has_bio ? 'filters.bio_off' : 'filters.bio_on'), 's:f:bio:toggle']]],
            'photos' => [array_map(fn (int $n) => [($prefs->filter_min_photos === $n ? '✅ ' : '').$n.'+', 's:f:photos:'.$n], range(2, (int) config('lovmi.profile.max_photos'))), [[$ctx->t('filters.any'), 's:f:photos:0']]],
        };
        $rows[] = [[$ctx->t('buttons.back'), 's:f']];
        $ctx->send($ctx->t('filters.choose', ['filter' => $ctx->t(self::ITEMS[$item][1])]), Keyboard::inline($rows));
    }

    private function apply(UserPreference $prefs, string $item, string $value, Context $ctx): void
    {
        $toggle = function (array $current, array $catalogue) use ($value): array {
            if (! in_array($value, $catalogue, true)) {
                return $current;
            }

            return in_array($value, $current, true) ? array_values(array_diff($current, [$value])) : [...$current, $value];
        };

        match ($item) {
            'city' => $prefs->update(['filter_city_id' => ctype_digit($value) && (int) $value > 0
                && City::query()->whereKey((int) $value)->where('country_code', $ctx->user->profile?->country_code)->exists() ? (int) $value : null]),
            'active' => $prefs->update(['filter_active_days' => in_array((int) $value, self::ACTIVE_DAYS, true) ? (int) $value : null]),
            'intent' => $prefs->update(['filter_intentions' => $toggle($prefs->filter_intentions ?? [], ProfileAttributes::INTENTIONS)]),
            'lang' => $prefs->update(['filter_languages' => $toggle($prefs->filter_languages ?? [], ProfileAttributes::LANGUAGES)]),
            'int' => $prefs->update(['filter_interests' => $toggle($prefs->filter_interests ?? [], ProfileAttributes::INTERESTS)]),
            'height' => in_array($value, self::HEIGHTS, true)
                ? $prefs->update(['filter_min_height' => (int) explode('-', $value)[0], 'filter_max_height' => (int) explode('-', $value)[1]])
                : $prefs->update(['filter_min_height' => null, 'filter_max_height' => null]),
            'bio' => $prefs->update(['filter_has_bio' => ! $prefs->filter_has_bio]),
            'photos' => $prefs->update(['filter_min_photos' => in_array((int) $value, range(2, (int) config('lovmi.profile.max_photos')), true) ? (int) $value : null]),
        };
    }

    private function toggleRows(Context $ctx, array $catalogue, array $selected, string $labelKey, string $code): array
    {
        return collect($catalogue)->map(fn ($v) => [(in_array($v, $selected, true) ? '✅ ' : '').$ctx->t($labelKey.$v), "s:f:{$code}:{$v}"])
            ->chunk(2)->map->values()->map->all()->values()->all();
    }

    private function summary(Context $ctx, string $code, UserPreference $prefs): string
    {
        $any = $ctx->t('filters.any');

        return match ($code) {
            'city' => $prefs->filter_city_id ? (City::query()->find($prefs->filter_city_id)?->name($ctx->locale()) ?? $any) : $any,
            'active' => $prefs->filter_active_days ? $ctx->t('filters.days', ['n' => $prefs->filter_active_days]) : $any,
            'intent' => count($prefs->filter_intentions ?? []) ?: $any,
            'lang' => count($prefs->filter_languages ?? []) ?: $any,
            'int' => count($prefs->filter_interests ?? []) ?: $any,
            'height' => $prefs->filter_min_height ? $prefs->filter_min_height.'–'.$prefs->filter_max_height.' cm' : $any,
            'bio' => $prefs->filter_has_bio ? '✓' : $any,
            // A filter saved when more photos were allowed works as the current maximum, and says so.
            'photos' => $prefs->filter_min_photos ? min((int) $prefs->filter_min_photos, (int) config('lovmi.profile.max_photos')).'+' : $any,
        };
    }
}
