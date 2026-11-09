<?php

namespace WiserWebSolutions\Lobbyist\Congress\Exceptions;

use WiserWebSolutions\Lobbyist\Exceptions\SourceRateLimited;

class FederalRateLimited extends SourceRateLimited
{
    public function __construct(int $retryAfter)
    {
        parent::__construct($retryAfter);
    }
}
