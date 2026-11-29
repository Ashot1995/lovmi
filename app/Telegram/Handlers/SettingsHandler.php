<?php

namespace App\Telegram\Handlers;

use App\Enums\UserStatus;
use App\Models\Block;
use App\Models\NotificationPreference;
use App\Models\User;
use App\Models\UserPreference;
use App\Services\BlockService;
use App\Telegram\Context;
use App\Telegram\Keyboard;

class SettingsHandler
{
    private const TIMEZONES = ['Asia/Yerevan', 'Asia/Tbilisi', 'Europe/Moscow', 'Europe/Paris', 'Europe/London', 'America/New_York', 'America/Los_Angeles', 'UTC'];

    private const QUIET_PRESETS = ['22-8', '23-7', '0-9'];

    private const SWITCHES = ['matches', 'likes', 'reminders'];

    public function __construct(private readonly BlockService $blocks) {}

    public function show(Context $ctx, ?string $argument = null): void
    {
        $prefs = $this->prefs($ctx);
        $ctx->send($ctx->t('settings.summary', [
            'interest' => $ctx->t('interest.'.($prefs->interested_in?->value ?? 'everyone')),
            'min' => $prefs->min_age,
            'max' => $prefs->max_age,
            'distance' => $prefs->max_distance_km ? $ctx->t('settings.km', ['km' => $prefs->max_distance_km]) : $ctx->t('settings.distance_any'),
            'visibility' => $ctx->t($ctx->user->status === UserStatus::Hidden ? 'settings.hidden' : 'settings.visible'),
        ]), Keyboard::inline([
            [[$ctx->t('buttons.set_interest'), 's:int'], [$ctx->t('buttons.set_age'), 's:age']],
            [[$ctx->t('buttons.set_distance'), 's:dist'], [$ctx->t('buttons.edit_location'), 'p:e:location']],
            [[$ctx->t('buttons.set_notifications'), 's:notif'], [$ctx->t('buttons.set_quiet'), 's:quiet']],
            [[$ctx->t('buttons.set_language'), 's:lang'], [$ctx->t('buttons.set_privacy'), 's:privacy']],
            [[$ctx->t('buttons.filters'), 's:f'], [$ctx->t('buttons.blocked_list'), 's:blocked']],
            [$ctx->user->status === UserStatus::Hidden ? [$ctx->t('buttons.show_profile'), 'acc:show'] : [$ctx->t('buttons.hide_profile'), 'acc:hide']],
            [[$ctx->t('buttons.delete_account'), 'acc:delete']],
        ]));
    }

    public function callback(Context $ctx, array $args): void
    {
        $action = $args[0] ?? 'main';
        $arg = $args[1] ?? '';
        $prefs = $this->prefs($ctx);
        $notify = NotificationPreference::query()->firstOrCreate(['user_id' => $ctx->user->id]);

        switch ($action) {
            case 'int':
                $ctx->setState('edit', 'interest');
                app(RegistrationFlow::class)->prompt($ctx);

                return;

            case 'age':
                $ctx->setState('settings', 'age');
                $ctx->send($ctx->t('settings.age_prompt', ['min' => $prefs->min_age, 'max' => $prefs->max_age]));

                return;

            case 'dist':
                $rows = collect(config('lovmi.discovery.distance_options_km'))
                    ->map(fn (int $km) => [$ctx->t('settings.km', ['km' => $km]), 's:d:'.$km])->chunk(3)->map->values()->map->all()->values()->all();
                $rows[] = [[$ctx->t('settings.distance_any'), 's:d:any']];
                $ctx->send($ctx->t('settings.distance_prompt'), Keyboard::inline($rows));

                return;

            case 'd':
                // Only the offered values are accepted, whatever the callback says.
                if ($arg === 'any') {
                    $prefs->update(['max_distance_km' => null]);
                } elseif (in_array((int) $arg, config('lovmi.discovery.distance_options_km'), true)) {
                    $prefs->update(['max_distance_km' => (int) $arg]);
                } else {
                    return;
                }
                $ctx->removeButtons();
                $this->show($ctx);

                return;

            case 'notif':
                $ctx->send($ctx->t('settings.notifications_prompt'), $this->notificationKeyboard($ctx, $notify));

                return;

            case 'n':
                if (in_array($arg, self::SWITCHES, true)) {
                    $notify->update([$arg => ! $notify->{$arg}]);
                    if ($id = $ctx->callbackMessageId()) {
                        $ctx->tg->editReplyMarkup($ctx->chatId, $id, $this->notificationKeyboard($ctx, $notify));
                    }
                }

                return;

            case 'quiet':
                $rows = [array_map(fn (string $preset) => [$this->quietLabel($preset), 's:q:'.$preset], self::QUIET_PRESETS)];
                $rows[] = [[$ctx->t('settings.quiet_off'), 's:q:off']];
                $rows[] = [[$ctx->t('buttons.set_timezone', ['tz' => $notify->timezone]), 's:tz']];
                $ctx->send($ctx->t('settings.quiet_prompt', [
                    'current' => $notify->quiet_start === null ? $ctx->t('settings.quiet_off') : $this->quietLabel($notify->quiet_start.'-'.$notify->quiet_end),
                    'tz' => $notify->timezone,
                ]), Keyboard::inline($rows));

                return;

            case 'q':
                if ($arg === 'off') {
                    $notify->update(['quiet_start' => null, 'quiet_end' => null]);
                } elseif (in_array($arg, self::QUIET_PRESETS, true)) {
                    [$start, $end] = array_map('intval', explode('-', $arg));
                    $notify->update(['quiet_start' => $start, 'quiet_end' => $end]);
                } else {
                    return;
                }
                $ctx->removeButtons();
                $ctx->send($ctx->t('settings.saved'));

                return;

            case 'tz':
                $rows = collect(self::TIMEZONES)->map(fn (string $tz, int $i) => [$tz, 's:tzs:'.$i])->chunk(2)->map->values()->map->all()->values()->all();
                $ctx->send($ctx->t('settings.timezone_prompt'), Keyboard::inline($rows));

                return;

            case 'tzs':
                if (isset(self::TIMEZONES[(int) $arg]) && ctype_digit($arg)) {
                    $notify->update(['timezone' => self::TIMEZONES[(int) $arg]]);
                    $ctx->removeButtons();
                    $ctx->send($ctx->t('settings.saved'));
                }

                return;

            case 'lang':
                app(LanguageHandler::class)->show($ctx);

                return;

            case 'privacy':
                $ctx->send($ctx->t('settings.privacy_prompt'), Keyboard::inline([
                    [[$ctx->t($prefs->show_distance ? 'buttons.distance_on' : 'buttons.distance_off'), 's:pd']],
                    [[$ctx->t('buttons.export_data'), 'acc:export']],
                    [[$ctx->t('buttons.read_privacy'), 'info:privacy']],
                ]));

                return;

            case 'pd':
                $prefs->update(['show_distance' => ! $prefs->show_distance]);
                $ctx->removeButtons();
                $ctx->send($ctx->t($prefs->show_distance ? 'settings.distance_shown' : 'settings.distance_hidden'));

                return;

            case 'f':
                // Advanced filters: s:f, s:f:<filter>, s:f:<filter>:<value>
                app(FiltersHandler::class)->callback($ctx, array_slice($args, 1));

                return;

            case 'blocked':
                $this->blocked($ctx);

                return;

            case 'ub':
                $target = User::query()->where('public_id', $arg)->first();
                if ($target) {
                    $this->blocks->unblock($ctx->user, $target);
                }
                $ctx->removeButtons();
                $ctx->send($ctx->t('safety.unblocked'));

                return;

            default:
                $ctx->clearState();
                $this->show($ctx);
        }
    }

    /** Free-text settings input (the age range). */
    public function message(Context $ctx): void
    {
        $state = $ctx->state();
        $min = (int) config('lovmi.min_age');
        $max = (int) config('lovmi.max_age');

        if ($state->step === 'age' && preg_match('~^\s*(\d{2,3})\s*[-–—\s]\s*(\d{2,3})\s*$~u', (string) $ctx->text(), $m)
            && (int) $m[1] >= $min && (int) $m[2] <= $max && (int) $m[1] <= (int) $m[2]) {
            $this->prefs($ctx)->update(['min_age' => (int) $m[1], 'max_age' => (int) $m[2]]);
            $ctx->clearState();
            $this->show($ctx);

            return;
        }

        $ctx->send($ctx->t('validation.age_range', ['min' => $min, 'max' => $max]));
    }

    private function blocked(Context $ctx): void
    {
        $blocks = Block::query()->where('blocker_id', $ctx->user->id)->with('blocked.profile')->latest('id')->limit(30)->get();
        if ($blocks->isEmpty()) {
            $ctx->send($ctx->t('safety.blocked_empty'));

            return;
        }

        $rows = [];
        foreach ($blocks as $block) {
            // Deleted accounts have no profile any more; they stay listed without a name.
            $name = $block->blocked?->profile?->display_name ?? $ctx->t('safety.deleted_member');
            $rows[] = [[$ctx->t('buttons.unblock', ['name' => $name]), 's:ub:'.$block->blocked->public_id]];
        }
        $ctx->send($ctx->t('safety.blocked_list'), Keyboard::inline($rows));
    }

    private function notificationKeyboard(Context $ctx, NotificationPreference $notify): array
    {
        return Keyboard::inline(array_map(
            fn (string $key) => [[($notify->{$key} ? '✅ ' : '⬜️ ').$ctx->t('settings.notify_'.$key), 's:n:'.$key]],
            self::SWITCHES,
        ));
    }

    private function quietLabel(string $preset): string
    {
        [$start, $end] = array_map('intval', explode('-', $preset));

        return sprintf('%02d:00–%02d:00', $start, $end);
    }

    private function prefs(Context $ctx): UserPreference
    {
        return UserPreference::query()->firstOrCreate(['user_id' => $ctx->user->id]);
    }
}
