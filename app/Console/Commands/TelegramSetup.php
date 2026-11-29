<?php

namespace App\Console\Commands;

use App\Telegram\Router;
use App\Telegram\TelegramApiException;
use App\Telegram\TelegramClient;
use Illuminate\Console\Command;

class TelegramSetup extends Command
{
    protected $signature = 'telegram:setup {--descriptions : Also set the bot description texts}';

    protected $description = 'Register the bot commands (and optionally descriptions) in all languages via the Bot API.';

    public function handle(TelegramClient $telegram): int
    {
        try {
            $me = (array) $telegram->call('getMe');
            $this->info("Bot: @{$me['username']}");

            // The default set is English; hy and ru are served to clients using those languages.
            foreach ([null, ...config('lovmi.locales')] as $locale) {
                $language = $locale ?? config('lovmi.fallback_locale');
                $commands = array_map(fn (string $command) => [
                    'command' => $command,
                    'description' => __('bot.commands.'.$command, [], $language),
                ], Router::COMMANDS);

                $telegram->call('setMyCommands', ['commands' => $commands, 'language_code' => $locale]);

                if ($this->option('descriptions')) {
                    $telegram->call('setMyShortDescription', ['short_description' => __('bot.bot.short_description', [], $language), 'language_code' => $locale]);
                    $telegram->call('setMyDescription', ['description' => __('bot.bot.description', [], $language), 'language_code' => $locale]);
                }
                $this->line('  commands set for '.($locale ?? 'default'));
            }
        } catch (TelegramApiException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
