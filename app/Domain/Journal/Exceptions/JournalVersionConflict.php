<?php

namespace App\Domain\Journal\Exceptions;

use RuntimeException;

final class JournalVersionConflict extends RuntimeException
{
    public function __construct(string $message = 'This entry changed on another device. Your draft has not been saved.')
    {
        parent::__construct($message);
    }
}
