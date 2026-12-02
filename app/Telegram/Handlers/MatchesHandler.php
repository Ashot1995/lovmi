<?php

namespace App\Telegram\Handlers;

use App\Models\DatingMatch;
use App\Models\User;
use App\Monetization\Features;
use App\Services\BlockService;
use App\Services\MatchService;
use App\Services\TelegramContact;
use App\Support\Html;
use App\Telegram\Context;
use App\Telegram\Keyboard;
use App\Telegram\PhotoBrowser;
use App\Telegram\ProfileCard;
use App\Telegram\TelegramApiException;

class MatchesHandler
{
    private const PER_PAGE = 8;

    public function __construct(
        private readonly MatchService $matches,
        private readonly TelegramContact $contact,
        private readonly BlockService $blocks,
        private readonly ProfileCard $card,
    ) {}

    /** The "My matches" list and cards are a Premium section (feature switch my_matches). Checked on every request. */
    private function hasAccess(Context $ctx): bool
    {
        return app(Features::class)->includedFor('my_matches', $ctx->user);
    }

    /** Free members: the number of matches they have, what Premium shows, the price and a purchase button. */
    private function offer(Context $ctx): void
    {
        $ctx->clearState();
        $count = $this->matches->activeFor($ctx->user)->count();
        if ($count === 0) {
            // Nothing to unlock: no sales pitch for an empty list.
            $ctx->send($ctx->t('matches.empty'), Keyboard::inline([[[$ctx->t('buttons.keep_browsing'), 'menu:search']]]));

            return;
        }
        app(PremiumHandler::class)->offer($ctx, $ctx->t('offer.matches', ['count' => $count]));
    }

    public function list(Context $ctx, mixed $page = 0): void
    {
        $page = max(0, (int) $page);
        $user = $ctx->user;
        if (! $this->hasAccess($ctx)) {
            $this->offer($ctx);

            return;
        }

        $matches = $this->matches->activeFor($user)->orderByDesc('id')
            ->offset($page * self::PER_PAGE)->limit(self::PER_PAGE + 1)->get();
        $hasMore = $matches->count() > self::PER_PAGE;
        $matches = $matches->take(self::PER_PAGE);

        if ($matches->isEmpty() && $page === 0) {
            $ctx->send($ctx->t('matches.empty'), Keyboard::inline([[[$ctx->t('buttons.keep_browsing'), 'menu:search']]]));

            return;
        }

        // One query for all partners on the page.
        $partners = User::query()->with('profile')
            ->whereIn('id', $matches->map(fn (DatingMatch $match) => $match->otherUserId($user)))->get()->keyBy('id');

        $rows = [];
        foreach ($matches as $match) {
            $profile = $partners->get($match->otherUserId($user))?->profile;
            if ($profile) {
                $rows[] = [[$profile->display_name.', '.$profile->age(), 'm:view:'.$match->public_id]];
            }
        }
        $nav = [];
        if ($page > 0) {
            $nav[] = ['◀️', 'm:list:'.($page - 1)];
        }
        if ($hasMore) {
            $nav[] = ['▶️', 'm:list:'.($page + 1)];
        }
        $rows[] = $nav;
        $rows[] = [[$ctx->t('buttons.menu'), 'menu:main']];

        $ctx->send($ctx->t('matches.title'), Keyboard::inline($rows));
    }

    public function callback(Context $ctx, array $args): void
    {
        $action = $args[0] ?? '';
        $user = $ctx->user;

        if ($action === 'list') {
            $ctx->clearState();
            $this->list($ctx, $args[1] ?? 0);

            return;
        }
        // Premium on the server, for every button (also old or forged ones). Unmatch, Block and Report stay
        // possible from a card already on screen: safety and leaving a match are never behind a paywall.
        // "contact" re-sends what the free match notification already gave (name, contact, safety buttons).
        if (! in_array($action, ['contact', 'unmatch', 'unmatch_yes', 'block', 'block_yes', 'report'], true) && ! $this->hasAccess($ctx)) {
            $ctx->answer($ctx->t('offer.premium_section'), true);
            $this->offer($ctx);

            return;
        }

        // Ownership check: the match must be active and the member must be one of its two sides.
        $match = $this->matches->findFor($user, (string) ($args[1] ?? ''));
        $partner = $match ? $this->matches->partnerFor($user, $match) : null;
        if ($match === null || $partner === null) {
            $ctx->answer($ctx->t('matches.unavailable'), true);
            $ctx->removeButtons();

            return;
        }

        $id = $match->public_id;
        $name = Html::e($partner->profile->display_name);
        $confirm = fn (string $text, string $yes) => $ctx->send($text, Keyboard::inline([
            [[$ctx->t('buttons.yes'), "m:{$yes}:{$id}"], [$ctx->t('buttons.no'), "m:contact:{$id}"]],
        ]));

        switch ($action) {
            case 'contact':
                // Free for everyone: the same contact hand-over as the match notification, re-checked now
                // (e.g. after the person set a username), with Block / Report / Unmatch.
                $ctx->clearState();
                $this->contact->check($partner, true);
                $contact = $this->contact->forMatch($partner);
                $sendCard = fn (array $c) => $ctx->send($ctx->t('matches.contact_card', ['name' => $name])."\n\n".$this->contactLine($ctx, $c),
                    Keyboard::inline(self::safetyRows($ctx, $id, $c['url'])));
                try {
                    $sendCard($contact);
                } catch (TelegramApiException $e) {
                    if (! TelegramContact::isPrivacyRefusal($e)) {
                        throw $e;
                    }
                    // Telegram refuses the profile link for this person: the card goes out without it.
                    $sendCard(['username' => $contact['username'], 'url' => str_starts_with((string) $contact['url'], 'tg://') ? null : $contact['url']]);
                }

                return;

            case 'view':
                $ctx->clearState();
                $profile = $partner->profile->load(['photos', 'city']);
                $send = function (array $contact) use ($ctx, $profile, $id): void {
                    $footer = $ctx->t('matches.card_footer')."\n".$this->contactLine($ctx, $contact);
                    $ctx->sendCard($this->card->mainPhoto($profile), $this->card->caption($profile, $ctx->locale(), null, $footer), Keyboard::inline([
                        PhotoBrowser::row($ctx, "m:pv:{$id}", $profile->photos->count()),
                        $contact['url'] ? [['text' => $ctx->t('buttons.open_telegram'), 'url' => $contact['url']]] : [],
                        [[$ctx->t('buttons.unmatch'), "m:unmatch:{$id}"], [$ctx->t('buttons.block'), "m:block:{$id}"]],
                        [[$ctx->t('buttons.report'), "m:report:{$id}"], [$ctx->t('buttons.back'), 'm:list:0']],
                    ]), ['protect_content' => true]);
                };
                try {
                    $send($this->contact->forMatch($partner));
                } catch (TelegramApiException $e) {
                    if (! TelegramContact::isPrivacyRefusal($e)) {
                        throw $e;
                    }
                    // The partner tightened their privacy since the last check: re-check and show the card anyway.
                    $this->contact->check($partner, true);
                    $contact = $this->contact->forMatch($partner);
                    // Never the refused profile link again, whatever the re-check says.
                    if (str_starts_with((string) $contact['url'], 'tg://')) {
                        $contact['url'] = null;
                    }
                    $send($contact);
                }

                return;

            case 'pv':
                app(PhotoBrowser::class)->navigate($ctx, $partner->profile, (int) ($args[2] ?? 0), 'm:pv:'.$match->public_id);

                return;

            case 'photos': // buttons on cards sent before in-card browsing
                $extra = $partner->profile->photos()->limit((int) config('lovmi.profile.max_photos'))->get()->skip(1)->pluck('telegram_file_id')->values()->all();
                if ($extra !== []) {
                    $ctx->sendAlbum($extra, ['protect_content' => true]);
                }

                return;

            case 'unmatch':
                $confirm($ctx->t('matches.unmatch_confirm', ['name' => $name]), 'unmatch_yes');

                return;

            case 'unmatch_yes':
                $ctx->removeButtons();
                $this->matches->end($match, $user, 'unmatch');
                $ctx->clearState();
                $ctx->send($ctx->t('matches.unmatched', ['name' => $name]));

                return;

            case 'block':
                $confirm($ctx->t('safety.block_confirm', ['name' => $name]), 'block_yes');

                return;

            case 'block_yes':
                $ctx->removeButtons();
                $this->blocks->block($user, $partner);
                $ctx->clearState();
                $ctx->send($ctx->t('safety.blocked'));

                return;

            case 'report':
                app(SafetyHandler::class)->begin($ctx, $partner, 'match');

                return;
        }
    }

    /**
     * "@username on Telegram", or an explanation when the partner has no reachable contact right now.
     *
     * @param  array{username: string|null, url: string|null}  $contact
     */
    private function contactLine(Context $ctx, array $contact): string
    {
        return match (true) {
            $contact['username'] !== null => $ctx->t('matches.contact_username', ['username' => Html::e($contact['username'])]),
            $contact['url'] !== null => $ctx->t('matches.contact_link'),
            default => $ctx->t('matches.contact_unavailable'),
        };
    }

    /**
     * Buttons for a match outside the Premium list (match notification, contact card): the Telegram profile,
     * "check again" when no contact is available yet, and Block / Report / Unmatch, which are always free.
     *
     * @return list<list<array{0: string, 1: string}|array{text: string, url: string}>>
     */
    public static function safetyRows(Context|\Closure $t, string $matchId, ?string $url, ?string $name = null): array
    {
        $tr = $t instanceof Context ? fn (string $k, array $r = []) => $t->t($k, $r) : $t;

        return [
            $url !== null
                ? [['text' => $name !== null ? $tr('buttons.open_telegram_of', ['name' => $name]) : $tr('buttons.open_telegram'), 'url' => $url]]
                : [[$tr('buttons.contact_check_again'), 'm:contact:'.$matchId]],
            [[$tr('buttons.block'), 'm:block:'.$matchId], [$tr('buttons.report'), 'm:report:'.$matchId]],
            [[$tr('buttons.unmatch'), 'm:unmatch:'.$matchId]],
        ];
    }
}
