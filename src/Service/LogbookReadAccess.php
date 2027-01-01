<?php

declare(strict_types=1);

namespace VonNeumannGame\Service;

enum LogbookReadAccess
{
    case Owner;
    case PublicPages;
    case Suspended;
}
