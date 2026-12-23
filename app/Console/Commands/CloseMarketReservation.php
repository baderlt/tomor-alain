<?php

namespace App\Console\Commands;

use App\Services\Storefront\MarketStockClosure;
use Illuminate\Console\Command;

class CloseMarketReservation extends Command
{
    protected $signature = 'market-stock:close {order : One staged order ID} {reason : cancelled or expired} {--apply : Apply explicit closure; default is read-only}';
    protected $description = 'Check or close an eligible private staged stock reservation. Never handles live merchant payments.';

    public function handle(MarketStockClosure $service): int
    {
        $id = filter_var($this->argument('order'), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        if ($id === false) { $this->error('A positive order ID is required.'); return self::FAILURE; }
        try {
            $this->info($service->close($id, (string) $this->argument('reason'), (bool) $this->option('apply')));
            return self::SUCCESS;
        } catch (\DomainException|\Illuminate\Contracts\Encryption\DecryptException) {
            $this->error('Ineligible or unresolved payment; stock has not been changed.');
            return self::FAILURE;
        }
    }
}
