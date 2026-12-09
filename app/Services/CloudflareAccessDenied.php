<?php

namespace App\Services;

/** A Cloudflare Access token that does not pass (CloudflareAccess::verify). */
class CloudflareAccessDenied extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('Cloudflare Access token refused: '.$reason);
    }
}
