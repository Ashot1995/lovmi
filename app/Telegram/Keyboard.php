<?php

namespace App\Telegram;

class Keyboard
{
    /**
     * @param  array<int, array<int, array{0: string, 1: string}|array{text: string, url: string}>|null>  $rows  rows of [label, callback_data] or link buttons; empty rows are dropped
     */
    public static function inline(array $rows): array
    {
        return ['inline_keyboard' => array_values(array_map(
            // A button is [label, callback_data], or ['text' => …, 'url' => …] for a link button.
            fn (array $row) => array_map(fn (array $button) => isset($button['url']) ? ['text' => (string) $button['text'], 'url' => (string) $button['url']] : self::button($button[0], $button[1]), $row),
            array_filter($rows),
        ))];
    }

    public static function button(string $label, string $data): array
    {
        if (strlen($data) > 64) {
            throw new \LengthException('callback_data exceeds 64 bytes: '.$data);
        }

        return ['text' => $label, 'callback_data' => $data];
    }

    /** @param  list<list<string|array>>  $rows */
    public static function reply(array $rows, bool $oneTime = false): array
    {
        return [
            'keyboard' => array_map(fn (array $row) => array_map(fn ($button) => is_array($button) ? $button : ['text' => $button], $row), $rows),
            'resize_keyboard' => true,
            'one_time_keyboard' => $oneTime,
        ];
    }

    public static function remove(): array
    {
        return ['remove_keyboard' => true];
    }
}
