<?php

namespace App\Engine\Search;

use App\Engine\RetryPolicy;
use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * A search service refused or couldn't answer.
 */
class SearchFailed extends RuntimeException
{
    public function __construct(string $message, public readonly bool $retryable = false)
    {
        parent::__construct($message);
    }

    /**
     * The failure for a response that wasn't a success, or null when it was.
     */
    public static function unlessSuccessful(string $service, Response $response): ?self
    {
        if ($response->successful()) {
            return null;
        }

        return new self(
            __('nodes.web_search.service_returned_status', ['service' => $service, 'status' => $response->status()]),
            RetryPolicy::isRetryableStatus($response->status()),
        );
    }
}
