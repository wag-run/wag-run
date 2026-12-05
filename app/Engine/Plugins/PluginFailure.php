<?php

namespace App\Engine\Plugins;

use RuntimeException;

/**
 * A plugin step that ended without a result: it threw, ran past its time
 * or memory limit, returned something the contract doesn't allow, or the
 * host couldn't run it at all.
 */
class PluginFailure extends RuntimeException
{
    public const TIMEOUT = 'timeout';

    public const MEMORY_LIMIT = 'memory_limit';

    public const PLUGIN_ERROR = 'plugin_error';

    public const BAD_BUNDLE = 'bad_bundle';

    public const CONTRACT = 'contract';

    public const OUTPUT_TOO_LARGE = 'output_too_large';

    public const HOST_UNAVAILABLE = 'host_unavailable';

    public function __construct(public readonly string $kind, string $message)
    {
        parent::__construct($message);
    }

    /**
     * Whether trying the step again could help. A thrown error or a slow
     * step might; a broken bundle, a contract violation, or a step that
     * needs more memory than it may have won't.
     */
    public function retryable(): bool
    {
        return in_array($this->kind, [self::PLUGIN_ERROR, self::TIMEOUT, self::HOST_UNAVAILABLE], true);
    }
}
