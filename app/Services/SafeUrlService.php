<?php
namespace App\Services;
/** Anti-SSRF: solo http(s) público, sin credenciales, DNS resuelto público. */
class SafeUrlService {
 public function isPublicHttpUrl(?string $url): bool {
  if (!$url || strlen($url)>2048) return false;
  $p=parse_url($url);
  if (!in_array(strtolower($p['scheme']??''),['http','https'],true)) return false;
  if (isset($p['user'])||isset($p['pass'])) return false;
  $host=strtolower(trim($p['host']??'','[]'));
  if ($host===''||$host==='localhost'||str_ends_with($host,'.local')||str_ends_with($host,'.internal')) return false;
  $ips=filter_var($host,FILTER_VALIDATE_IP)?[$host]:array_merge(gethostbynamel($host)?:[], array_map(fn($r)=>$r['ipv6']??'',dns_get_record($host,DNS_AAAA)?:[]));
  $ips=array_filter($ips);
  if ($ips===[]) return false;
  foreach($ips as $ip){ if(!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE)) return false; }
  return true;
 }
}
