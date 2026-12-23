<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
/**
 * Backup lógico portable (JSON por tabla) a disco configurable
 * (BACKUP_DISK=s3 para externo; default local privado, nunca public).
 * Manifest con sha256; restore verifica hash antes de tocar datos y
 * solo restaura a tablas vacías salvo force explícito del operador.
 */
class BackupService {
 public function create(?string $disk=null): array {
  $disk=$disk?:env('BACKUP_DISK','local');
  if ($disk==='public') throw new \DomainException('Backup nunca en disco público.');
  $tables=collect(Schema::getTableListing())->map(fn($t)=>str_contains($t,'.')?explode('.',$t)[1]:$t)
    ->reject(fn($t)=>in_array($t,['sessions','cache','cache_locks','jobs','job_batches','failed_jobs','password_reset_tokens'],true))->values();
  $payload=['created_at'=>now()->toIso8601String(),'tables'=>[]];
  foreach($tables as $table){ $payload['tables'][$table]=DB::table($table)->get()->map(fn($r)=>(array)$r)->all(); }
  $json=json_encode($payload,JSON_UNESCAPED_UNICODE);
  $path='backups/erp-'.now()->format('Ymd-His').'-'.substr(hash('sha256',$json),0,8).'.json';
  Storage::disk($disk)->put($path,$json);
  $row=['disk'=>$disk,'path'=>$path,'sha256'=>hash('sha256',$json),'bytes'=>strlen($json),'status'=>'completed','verified_at'=>now(),'manifest'=>json_encode(['tables'=>$tables->all(),'counts'=>collect($payload['tables'])->map(fn($r)=>count($r))->all()]),'created_at'=>now(),'updated_at'=>now()];
  if (Schema::hasTable('backup_runs')) DB::table('backup_runs')->insert($row);
  return $row+['external'=>$disk!=='local'];
 }
 public function verify(string $disk,string $path,string $sha256): bool {
  if($disk==='public'||!preg_match('#^backups/erp-[A-Za-z0-9._-]+\.json$#',$path)) return false;
  if(!Storage::disk($disk)->exists($path)) return false;
  return hash_equals($sha256,hash('sha256',Storage::disk($disk)->get($path)));
 }
 public function restore(string $disk,string $path,string $sha256,bool $force=false): array {
  if(!$this->verify($disk,$path,$sha256)) throw new \DomainException('Hash de backup no coincide; restore abortado.');
  $payload=json_decode(Storage::disk($disk)->get($path),true);
  if(!is_array($payload)||!is_array($payload['tables']??null)) throw new \DomainException('Backup corrupto: manifest inválido.');
  foreach(array_keys($payload['tables']) as $table) if(!preg_match('/^[A-Za-z0-9_]+$/',(string)$table)||!Schema::hasTable($table)) throw new \DomainException("Backup con tabla desconocida: {$table}");
  $restored=[];
  Schema::disableForeignKeyConstraints();
  try {
  DB::transaction(function() use($payload,$force,&$restored){
   if(DB::connection()->getDriverName()==='sqlite') DB::statement('PRAGMA defer_foreign_keys = ON');
   foreach(($payload['tables']??[]) as $table=>$rows){
    if($table==='backup_runs') continue;
    if(DB::table($table)->exists() && !$force) throw new \DomainException("Tabla {$table} no está vacía; restore exige force.");
    if($force) DB::table($table)->delete();
    foreach(array_chunk($rows,500) as $chunk) if($chunk) DB::table($table)->insert($chunk);
    $restored[$table]=count($rows);
   }
  });
  } finally { Schema::enableForeignKeyConstraints(); }
  return $restored;
 }
}
