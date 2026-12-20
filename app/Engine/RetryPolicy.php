<?php

namespace App\Engine;

/**
 * How often a failed step is retried, and how long to wait between attempts.
 */
final readonly class RetryPolicy
{
    /**
     * Seconds to wait before the first retry when a node sets none. It is
     * both the engine's default and the value the editor shows and saves, so
     * a node with retries turned on waits as long as the editor says it does.
     */
    public const DEFAULT_BACKOFF_SECONDS = 30;

    /**
     * The most retries a step may have. The editor refuses more, and merge()
     * clamps any override above it, so the two limits cannot drift apart.
     */
    public const MAX_RETRIES = 25;

    public function __construct(
        public int $maxRetries = 0,
        public int $backoffSeconds = self::DEFAULT_BACKOFF_SECONDS,
        public float $multiplier = 2.0,
    ) {}

    /**
     * Read a node's per-step override from its graph config, falling back to
     * the node class default for anything not set.
     *
     * @param  array<string, mixed>|null  $override
     */
    public function merge(?array $override): self
    {
        if (! $override) {
            return $this;
        }

        return new self(
            maxRetries: max(0, min(self::MAX_RETRIES, (int) ($override['max_retries'] ?? $this->maxRetries))),
            backoffSeconds: max(0, (int) ($override['backoff_seconds'] ?? $this->backoffSeconds)),
            multiplier: max(1.0, (float) ($override['multiplier'] ?? $this->multiplier)),
        );
    }

    /**
     * Whether a service that answered with this HTTP status may answer differently
     * if asked again: a server error, 408 Request Timeout, or 429 Too Many Requests.
     */
    public static function isRetryableStatus(int $status): bool
    {
        return $status >= 500 || $status === 408 || $status === 429;
    }

    public function allowsAnotherAttempt(int $attempt): bool
    {
        return $attempt <= $this->maxRetries;
    }

    /**
     * Seconds to wait before attempt number $attempt + 1.
     */
    public function delayAfter(int $attempt): int
    {
        return (int) round($this->backoffSeconds * ($this->multiplier ** max(0, $attempt - 1)));
    }
}
