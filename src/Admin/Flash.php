<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Admin;

defined('ABSPATH') || exit;

/**
 * Messages that survive the redirect after an admin-post action and show
 * once on the plugin page, inside the page instead of as core notices.
 */
final class Flash
{
    private const KEY = 'fluko_liqpay_flash_';

    /**
     * @param 'success'|'warning'|'error' $type
     */
    public static function add(string $type, string $text): void
    {
        $messages = self::read();
        $messages[] = ['type' => $type, 'text' => $text];
        set_transient(self::KEY . get_current_user_id(), $messages, 5 * MINUTE_IN_SECONDS);
    }

    /**
     * @return list<array{type: string, text: string}>
     */
    public static function take(): array
    {
        $messages = self::read();
        delete_transient(self::KEY . get_current_user_id());

        return $messages;
    }

    public static function render(): void
    {
        foreach (self::take() as $message) {
            printf(
                '<div class="fluko-admin__message fluko-admin__message--%s" role="status"><p>%s</p></div>',
                esc_attr($message['type']),
                esc_html($message['text']),
            );
        }
    }

    /**
     * @return list<array{type: string, text: string}>
     */
    private static function read(): array
    {
        $stored = get_transient(self::KEY . get_current_user_id());
        $messages = [];

        foreach (is_array($stored) ? $stored : [] as $message) {
            if (is_array($message) && isset($message['type'], $message['text'])) {
                $messages[] = ['type' => (string) $message['type'], 'text' => (string) $message['text']];
            }
        }

        return $messages;
    }
}
