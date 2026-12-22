<?php

namespace App\Console\Commands;

use App\Services\CrmAutomationService;
use Illuminate\Console\Command;

class CrmGenerateRemindersCommand extends Command
{
    protected $signature = 'crm:generate-reminders';

    protected $description = 'Genera campañas de recordatorio de CRM por vencimiento próximo, vencido y recompra';

    public function handle(CrmAutomationService $crmAutomationService): int
    {
        $crmAutomationService->generateScheduledReminders();

        $this->info('Recordatorios de CRM generados.');

        return self::SUCCESS;
    }
}
