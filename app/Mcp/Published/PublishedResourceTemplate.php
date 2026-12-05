<?php

namespace App\Mcp\Published;

use Laravel\Mcp\Server\Contracts\HasUriTemplate;
use Laravel\Mcp\Support\UriTemplate;

/**
 * A resource whose address has {placeholders}, such as orders://{id}: one
 * entry that answers every address of that shape.
 */
class PublishedResourceTemplate extends PublishedResource implements HasUriTemplate
{
    public function uriTemplate(): UriTemplate
    {
        return new UriTemplate($this->resource['uri']);
    }
}
