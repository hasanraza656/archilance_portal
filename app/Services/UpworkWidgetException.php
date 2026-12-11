<?php

namespace App\Services;

/** kind: auth (sign-in no longer valid) | scope (Upwork has not allowed messages) | network | api */
class UpworkWidgetException extends \RuntimeException
{
    public function __construct(public string $kind, string $message)
    {
        parent::__construct($message);
    }
}
