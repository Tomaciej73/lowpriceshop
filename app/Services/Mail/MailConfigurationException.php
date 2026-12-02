<?php

namespace App\Services\Mail;

use RuntimeException;

class MailConfigurationException extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct(MailDeliveryFailure::reason($reason));
    }
}
