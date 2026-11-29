<?php

namespace TremulantTech\Veeqo\Exceptions;

use RuntimeException;

/**
 * The OAuth callback's state is missing or doesn't match the one sent to Veeqo, so the code is never exchanged.
 * Deliberately not a subclass of Saloon's InvalidStateException: callers catch ours, not Saloon's (ADR 0001).
 */
class InvalidState extends RuntimeException implements VeeqoException
{
    public function __construct()
    {
        parent::__construct('OAuth state is missing or does not match.');
    }
}
