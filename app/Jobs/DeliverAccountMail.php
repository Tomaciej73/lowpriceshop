<?php

namespace App\Jobs;

use App\Services\Accounts\AccountMailOutbox;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class DeliverAccountMail implements ShouldQueue
{
    use Queueable;

    public $tries = 1;

    public function __construct(public int $deliveryId) {}

    public function handle(AccountMailOutbox $outbox): void
    {
        $outbox->deliver($this->deliveryId);
    }
}
