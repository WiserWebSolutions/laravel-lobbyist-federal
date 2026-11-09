<?php

namespace WiserWebSolutions\Lobbyist\Govinfo\Exceptions;

use WiserWebSolutions\Lobbyist\Exceptions\SourceUnavailable;

final class GovinfoVoteNotAvailable extends SourceUnavailable
{
    public function __construct(public readonly string $identifier, string $reason)
    {
        parent::__construct('Official GovInfo Senate vote '.$identifier.' is pending: '.$reason);
    }
}
