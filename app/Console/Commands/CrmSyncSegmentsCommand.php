<?php

namespace App\Console\Commands;

use App\Services\CustomerSegmentationService;
use Illuminate\Console\Command;

class CrmSyncSegmentsCommand extends Command
{
    protected $signature = 'crm:sync-segments';

    protected $description = 'Actualiza las membresías de segmentos automáticos de clientes';

    public function handle(CustomerSegmentationService $segmentationService): int
    {
        $segmentationService->syncAutoSegments();

        $this->info('Segmentos automáticos de CRM sincronizados.');

        return self::SUCCESS;
    }
}
