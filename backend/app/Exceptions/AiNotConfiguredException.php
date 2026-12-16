<?php

namespace App\Exceptions;

use RuntimeException;

class AiNotConfiguredException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The AI advisor is not configured.');
    }
}
