<?php

namespace App\Telegram\Handlers;

use App\Models\AdCampaign;
use App\Models\AdImpression;
use App\Monetization\AdService;
use App\Support\Html;
use App\Telegram\Context;
use App\Telegram\Keyboard;
use Illuminate\Support\Facades\Storage;

/** Sponsored cards: always labelled, link opened only after the member taps (click tracked). */
class AdHandler
{
    public function render(Context $ctx, AdCampaign $campaign, AdImpression $impression): void
    {
        $head = '<b>'.$ctx->t('ads.label').'</b>'.($campaign->advertiser ? ' · '.Html::e($campaign->advertiser) : '')."\n\n";
        $body = (string) $campaign->text;
        if ($campaign->kind === 'image') {
            // Photo captions are limited to 1024 characters (after entity parsing): keep the label and shorten the text.
            $room = 1024 - mb_strlen(strip_tags($head)) - 1;
            $body = mb_strlen($body) > $room ? mb_substr($body, 0, max(0, $room - 1)).'…' : $body;
        }
        $text = $head.Html::e($body);
        $markup = filled($campaign->url)
            ? Keyboard::inline([[[($campaign->button_label ?: $ctx->t('ads.open')), 'ad:c:'.$impression->public_id]]])
            : null;

        if ($campaign->kind === 'image' && ($campaign->image_file_id || $campaign->image_path)) {
            $fileId = $campaign->image_file_id;
            if ($fileId === null && Storage::disk('local')->exists($campaign->image_path)) {
                // First delivery uploads the image; Telegram's file id is cached for later.
                $sent = $ctx->tg->call('sendPhoto', ['chat_id' => $ctx->chatId, 'caption' => $text, 'parse_mode' => 'HTML',
                    'reply_markup' => $markup ? json_encode($markup) : null], 30, ['photo' => ['contents' => Storage::disk('local')->get($campaign->image_path), 'filename' => basename($campaign->image_path)]]);
                $sizes = $sent['photo'] ?? [];
                if (is_array($sizes) && $sizes !== []) {
                    // Only if the campaign still has the image that was uploaded (an admin may have replaced it meanwhile).
                    AdCampaign::query()->whereKey($campaign->id)->where('image_path', $campaign->image_path)->whereNull('image_file_id')
                        ->update(['image_file_id' => end($sizes)['file_id'] ?? null, 'updated_at' => now()]);
                }

                return;
            }
            if ($fileId !== null) {
                $ctx->sendPhoto($fileId, $text, $markup);

                return;
            }
            // The image file is missing: the sponsored card is shown as text rather than failing discovery.
        }

        $ctx->send($text, $markup);
    }

    public function callback(Context $ctx, array $args): void
    {
        if (($args[0] ?? '') !== 'c') {
            return;
        }
        $url = app(AdService::class)->click($ctx->user, (string) ($args[1] ?? ''));
        if ($url === null) {
            $ctx->answer($ctx->t('ads.expired'), true);

            return;
        }
        $ctx->send($ctx->t('ads.link_intro'), ['inline_keyboard' => [[['text' => $ctx->t('ads.open'), 'url' => $url]]]]);
    }
}
