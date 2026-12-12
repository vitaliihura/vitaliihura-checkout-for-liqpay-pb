<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Infrastructure\LiqPay;

defined('ABSPATH') || exit;

/**
 * Stops waiting on LiqPay when the Status API keeps failing. After a few
 * failed requests in a minute the next ones fail at once for a minute, so a
 * slow LiqPay does not hold every PHP worker of the store.
 *
 * The checkout and the background checks have a breaker each: failing
 * background checks must not pause the checkout, and a paused checkout must
 * not stop the checks. The state is a transient, written only when a request
 * fails.
 */
final class Breaker
{
    public const TRANSIENT = 'fluko_liqpay_api_trouble';
    public const BACKGROUND = 'fluko_liqpay_api_trouble_background';
    public const FAILURES = 3;
    public const WINDOW = 60;
    public const PAUSE = 60;

    public function __construct(private readonly string $transient = self::TRANSIENT) {}

    public function isOpen(): bool
    {
        $state = $this->state();

        return $state !== null && $state['until'] > time();
    }

    public function failed(): void
    {
        $now = time();
        $state = $this->state();

        if ($state === null || $state['since'] + self::WINDOW < $now) {
            $state = ['since' => $now, 'count' => 0, 'until' => 0];
        }

        ++$state['count'];

        if ($state['count'] >= self::FAILURES) {
            $state['until'] = $now + self::PAUSE;
        }

        set_transient($this->transient, $state, self::WINDOW + self::PAUSE);
    }

    public function succeeded(): void
    {
        if ($this->state() !== null) {
            delete_transient($this->transient);
        }
    }

    /**
     * @return array{since: int, count: int, until: int}|null
     */
    private function state(): ?array
    {
        $state = get_transient($this->transient);

        if (! is_array($state)) {
            return null;
        }

        return [
            'since' => (int) ($state['since'] ?? 0),
            'count' => (int) ($state['count'] ?? 0),
            'until' => (int) ($state['until'] ?? 0),
        ];
    }
}
