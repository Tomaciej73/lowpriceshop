<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class WorkDiscovery extends Command
{
    protected $signature = 'cenowiec:work-discovery';
    protected $description = 'Obsługuj osobną kolejkę wyszukiwania ofert produktów';

    public function handle(): int
    {
        return $this->call('queue:work', [
            '--queue' => config('product_discovery.queue'),
            '--timeout' => (int) config('product_discovery.timeout_seconds'),
            '--memory' => (int) config('product_discovery.worker_memory_mb'),
            '--max-jobs' => (int) config('product_discovery.worker_max_jobs'),
            '--tries' => 1,
        ]);
    }
}
