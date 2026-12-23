<?php

namespace App\Console\Commands;

use App\Services\Notifications\StagingTwilioTransport;
use Illuminate\Console\Command;

final class ReconcileMarketNotice extends Command
{
    protected $signature='market-notices:reconcile {id}';
    protected $description='Fetch status of a previously accepted regional WhatsApp message; never send or resend.';
    public function handle(StagingTwilioTransport $transport): int
    {
        $id=filter_var($this->argument('id'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if ($id===false) {return self::INVALID;}
        $state=$transport->reconcile($id);
        $this->line($state);
        return in_array($state,['accepted','delivered','not_delivered'],true)?self::SUCCESS:self::FAILURE;
    }
}
