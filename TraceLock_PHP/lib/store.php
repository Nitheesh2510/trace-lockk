<?php
declare(strict_types=1);

function fresh_state(): array {
    return ['events'=>[], 'incidents'=>[], 'patterns'=>[], 'approvals'=>[], 'quarantine'=>[], 'ledger'=>[], 'sessions'=>[], 'keywords'=>[], 'version'=>1, 'next'=>1];
}
function encode_state(array $s): string { return json_encode($s, JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE); }
function event_counts(array $events): array {
    $c=['total'=>0,'allowed'=>0,'blocked'=>0,'pending'=>0];
    foreach ($events as $e) {
        $k=strtolower($e['status']);
        if (in_array($k,['allowed','blocked','pending'],true)) { ++$c[$k]; ++$c['total']; }
    }
    return $c;
}
function state_metadata(array &$s): void {
    $s['_event_counts'] ??= event_counts($s['events'] ?? []);
    $s['_revision'] ??= 'legacy';
}
function finish_state(array &$s, array $new): void {
    foreach (event_counts($new) as $k=>$v) $s['_event_counts'][$k]+=$v;
    $s['_revision']=bin2hex(random_bytes(16));
}
function local_state(array $cfg, bool $write, callable $fn) {
    if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'cli-server' && getenv('TRACELOCK_CONTAINER_FILE') !== '1') throw new RuntimeException('File storage is local only');
    $p=$cfg['state_file']; $lock=$p.'.lock';
    if (is_link($p)||is_link($lock)) throw new RuntimeException('Invalid state path');
    $h=fopen($lock,'c+'); if (!$h) throw new RuntimeException('Storage unavailable'); chmod($lock,0600);
    try {
        if (!flock($h,$write?LOCK_EX:LOCK_SH)) throw new RuntimeException('Lock failed');
        $raw=file_exists($p)?file_get_contents($p):'';
        if ($raw===false) throw new RuntimeException('Read failed');
        $s=$raw===''?fresh_state():json_decode($raw,true,512,JSON_THROW_ON_ERROR);
        state_metadata($s); $offset=count($s['events']); $out=$fn($s);
        if ($write) {
            finish_state($s,array_slice($s['events'],$offset));
            $encoded=encode_state($s); $tmp=tempnam(dirname($p),'tl-state-');
            if ($tmp===false) throw new RuntimeException('Temporary file failed');
            try {
                chmod($tmp,0600);
                if (file_put_contents($tmp,$encoded)!==strlen($encoded)||!rename($tmp,$p)) throw new RuntimeException('Write failed');
            } finally { if (file_exists($tmp)) unlink($tmp); }
        }
        return $out;
    } finally { flock($h,LOCK_UN); fclose($h); }
}
function state_pdo(array $cfg): PDO {
    return new PDO('mysql:host='.$cfg['db_host'].';dbname='.$cfg['db_name'].';charset=utf8mb4',$cfg['db_user'],$cfg['db_pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
}
function insert_events(PDO $pdo,array $events): void {
    if (!$events) return;
    $q=$pdo->prepare('INSERT INTO tracelock_events_v3(id,body) VALUES(?,?)');
    foreach ($events as $e) $q->execute([$e['id'],encode_state($e)]);
}
function persist_compact(PDO $pdo,array $s): void {
    unset($s['events']);
    $q=$pdo->prepare('UPDATE tracelock_state_v2 SET body=? WHERE id=1');
    $q->execute([encode_state($s)]);
}
function migrate_event_store(PDO $pdo): void {
    $pdo->exec('CREATE TABLE IF NOT EXISTS tracelock_state_v2 (id INT PRIMARY KEY, body LONGTEXT NOT NULL) ENGINE=InnoDB');
    $pdo->exec('CREATE TABLE IF NOT EXISTS tracelock_events_v3 (id BIGINT UNSIGNED PRIMARY KEY, body LONGTEXT NOT NULL) ENGINE=InnoDB');
    $q=$pdo->prepare('INSERT IGNORE INTO tracelock_state_v2(id,body) VALUES(1,?)'); $q->execute([encode_state(fresh_state())]);
    $pdo->beginTransaction();
    try {
        $s=json_decode((string)$pdo->query('SELECT body FROM tracelock_state_v2 WHERE id=1 FOR UPDATE')->fetchColumn(),true,512,JSON_THROW_ON_ERROR);
        if (($s['_event_storage']??0)!==3) {
            if ((int)$pdo->query('SELECT COUNT(*) FROM tracelock_events_v3')->fetchColumn()!==0) throw new RuntimeException('Event migration conflict');
            $events=$s['events']??[];
            insert_events($pdo,$events);
            $s['_event_counts']=event_counts($events);
            $s['_event_tail']=$events?end($events):null;
            $s['_event_storage']=3;
            $s['_revision']=bin2hex(random_bytes(16));
            persist_compact($pdo,$s);
        }
        $pdo->commit();
    } catch(Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}
function mysql_state(array $cfg,bool $write,string $mode,callable $fn,?string $since=null) {
    $pdo=state_pdo($cfg);
    for ($attempt=0;$attempt<2;$attempt++) {
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $pdo->beginTransaction();
        try {
            try { $raw=$pdo->query('SELECT body FROM tracelock_state_v2 WHERE id=1'.($write?' FOR UPDATE':''))->fetchColumn(); }
            catch(PDOException $e) { if ($attempt!==0||$e->getCode()!=='42S02') throw $e; $raw=false; }
            $s=$raw===false?fresh_state():json_decode((string)$raw,true,512,JSON_THROW_ON_ERROR);
            if (($s['_event_storage']??0)!==3) {
                $pdo->rollBack();
                if ($attempt!==0) throw new RuntimeException('Event migration did not complete');
                migrate_event_store($pdo); continue;
            }
            $s['events']=[];
            if ($write) {
                if ($s['_event_tail']!==null) $s['events'][]=$s['_event_tail'];
                $offset=count($s['events']);
                $out=$fn($s);
                $new=array_slice($s['events'],$offset);
                insert_events($pdo,$new);
                if ($new) $s['_event_tail']=end($new);
                finish_state($s,$new); persist_compact($pdo,$s);
            } else {
                if ($mode==='all'||($mode==='recent'&&$since!==$s['_revision'])) {
                    $sql=$mode==='all'?'SELECT body FROM tracelock_events_v3 ORDER BY id ASC':'SELECT body FROM tracelock_events_v3 ORDER BY id DESC LIMIT 200';
                    $q=$pdo->query($sql);
                    while (($row=$q->fetchColumn())!==false) $s['events'][]=json_decode((string)$row,true,512,JSON_THROW_ON_ERROR);
                    if ($mode==='recent') $s['events']=array_reverse($s['events']);
                }
                $out=$fn($s);
            }
            $pdo->commit(); return $out;
        } catch(Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    }
    throw new RuntimeException('Storage unavailable');
}
function state_read(array $cfg,string $mode='all',?string $since=null): array {
    if (!in_array($mode,['all','recent','none'],true)) throw new InvalidArgumentException('Invalid event mode');
    $read=static function(array &$s) use($mode): array {
        if ($mode==='none') $s['events']=[];
        elseif ($mode==='recent') $s['events']=array_slice($s['events'],-200);
        return $s;
    };
    return $cfg['storage']==='file'?local_state($cfg,false,$read):mysql_state($cfg,false,$mode,$read,$since);
}
function state_tx(array $cfg,callable $fn) {
    return $cfg['storage']==='file'?local_state($cfg,true,$fn):mysql_state($cfg,true,'none',$fn);
}
