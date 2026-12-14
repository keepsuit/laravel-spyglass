<?php

namespace Keepsuit\Spyglass\Commands;

/**
 * The name of `spyglass:exceptions {fingerprint}` before 0.5.
 *
 * @internal
 */
class ExceptionCommand extends ExceptionsCommand
{
    protected $hidden = true;

    public function __construct()
    {
        $this->signature = (string) preg_replace('/^spyglass:exceptions /', 'spyglass:exception ', $this->signature);

        parent::__construct();
    }
}
