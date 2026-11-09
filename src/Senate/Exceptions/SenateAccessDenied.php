<?php

namespace WiserWebSolutions\Lobbyist\Senate\Exceptions;

use WiserWebSolutions\Lobbyist\Exceptions\SourceAccessDenied;

final class SenateAccessDenied extends SourceAccessDenied
{
    public function __construct(public readonly string $url, public readonly ?string $referenceId = null)
    {
        parent::__construct('Senate.gov denied access to official roll-call XML (HTTP 403).'
            .($referenceId === null ? '' : ' Reference ID: '.$referenceId.'.')
            .' URL: '.$url);
    }
}
