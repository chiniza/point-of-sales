<?php
namespace App\Console\Commands;
use App\Services\BackupService;
use Illuminate\Console\Command;
class ErpBackupCommand extends Command {
 protected $signature='erp:backup {--disk=}';
 protected $description='Backup ERP con hash a disco privado/externo (BACKUP_DISK=s3)';
 public function handle(BackupService $s): int { $r=$s->create($this->option('disk')?:null); $this->info("Backup {$r['disk']}:{$r['path']} sha256={$r['sha256']} bytes={$r['bytes']} externo=".($r['external']?'sí':'no')); return self::SUCCESS; }
}
