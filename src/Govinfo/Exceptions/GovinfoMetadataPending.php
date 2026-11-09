<?php

namespace WiserWebSolutions\Lobbyist\Govinfo\Exceptions;

use WiserWebSolutions\Lobbyist\Exceptions\SourceUnavailable;

final class GovinfoMetadataPending extends SourceUnavailable
{
    public function __construct(public readonly int $retryAfter)
    {
        parent::__construct('GovInfo is generating this record\'s metadata; retry after '.$retryAfter.' seconds.');
    }
}
