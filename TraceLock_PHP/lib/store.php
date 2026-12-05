<?php
declare(strict_types=1);
function fresh_state(): array { return ['events'=>[], 'incidents'=>[], 'patterns'=>[], 'approvals'=>[], 'quarantine'=>[], 'ledger'=>[], 'sessions'=>[], 'keywords'=>[], 'version'=>1, 'next'=>1]; }
function state_read(array $cfg): array {
 if ($cfg['storage']==='file') {
  if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'cli-server' && getenv('TRACELOCK_CONTAINER_FILE') !== '1') throw new RuntimeException('File storage is local only');
  $p=$cfg['state_file']; if (is_link($p)) throw new RuntimeException('Invalid state path');
  if (!file_exists($p)) return fresh_state();
  $h=fopen($p,'r'); if (!$h) throw new RuntimeException('Storage unavailable');
  try { if (!flock($h,LOCK_SH)) throw new RuntimeException('Lock failed'); $raw=stream_get_contents($h); return $raw===''||$raw===false?fresh_state():json_decode($raw,true,512,JSON_THROW_ON_ERROR); } finally {flock($h,LOCK_UN); fclose($h);}
 }
 $pdo=new PDO('mysql:host='.$cfg['db_host'].';dbname='.$cfg['db_name'].';charset=utf8mb4',$cfg['db_user'],$cfg['db_pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
 $pdo->exec('CREATE TABLE IF NOT EXISTS tracelock_state_v2 (id INT PRIMARY KEY, body LONGTEXT NOT NULL) ENGINE=InnoDB');
 $raw=$pdo->query('SELECT body FROM tracelock_state_v2 WHERE id=1')->fetchColumn();
 return $raw===false?fresh_state():json_decode((string)$raw,true,512,JSON_THROW_ON_ERROR);
}
function state_tx(array $cfg, callable $fn) {
 if ($cfg['storage']==='file') {
  if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'cli-server' && getenv('TRACELOCK_CONTAINER_FILE') !== '1') throw new RuntimeException('File storage is local only');
  $p=$cfg['state_file']; if (is_link($p)) throw new RuntimeException('Invalid state path');
  $h=fopen($p,'c+'); if (!$h) throw new RuntimeException('Storage unavailable'); chmod($p,0600);
  try { if (!flock($h,LOCK_EX)) throw new RuntimeException('Lock failed'); $raw=stream_get_contents($h); $s=$raw===''?fresh_state():json_decode($raw,true,512,JSON_THROW_ON_ERROR); $out=$fn($s); $encoded=json_encode($s,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE); rewind($h); if (!ftruncate($h,0) || fwrite($h,$encoded)!==strlen($encoded)) throw new RuntimeException('Write failed'); fflush($h); return $out; } finally {flock($h,LOCK_UN); fclose($h);}
 }
 $pdo=new PDO('mysql:host='.$cfg['db_host'].';dbname='.$cfg['db_name'].';charset=utf8mb4',$cfg['db_user'],$cfg['db_pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
 $pdo->exec('CREATE TABLE IF NOT EXISTS tracelock_state_v2 (id INT PRIMARY KEY, body LONGTEXT NOT NULL) ENGINE=InnoDB');
 $q=$pdo->prepare('INSERT IGNORE INTO tracelock_state_v2(id,body) VALUES(1,?)'); $q->execute([json_encode(fresh_state(),JSON_THROW_ON_ERROR)]);
 $pdo->beginTransaction();
 try { $s=json_decode($pdo->query('SELECT body FROM tracelock_state_v2 WHERE id=1 FOR UPDATE')->fetchColumn(),true,512,JSON_THROW_ON_ERROR); $out=$fn($s); $q=$pdo->prepare('UPDATE tracelock_state_v2 SET body=? WHERE id=1'); $q->execute([json_encode($s,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE)]); $pdo->commit(); return $out; } catch(Throwable $e) {if ($pdo->inTransaction()) $pdo->rollBack(); throw $e;}
}
