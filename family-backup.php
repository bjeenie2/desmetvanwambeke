<?php
declare(strict_types=1);

function familyBackupDir(): string {
    return dirname(__DIR__).'/family-private/backups';
}

function familyIdentifier(string $name): string {
    return chr(96).str_replace(chr(96),chr(96).chr(96),$name).chr(96);
}

// A dated package becomes visible only after a complete export and verification.
function familyDailyBackup(PDO $db): void {
    $dir = familyBackupDir();
    $day = date('Y-m-d');
    if (is_dir("$dir/$day")) return;
    if (!is_dir($dir) && !mkdir($dir,0700,true) && !is_dir($dir)) throw new RuntimeException('Back-upmap ontbreekt');
    $lock = fopen("$dir/worker.lock",'c');
    if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) return;
    $stage = "$dir/.stage";
    try {
        if (is_dir("$dir/$day")) return;
        if (!is_dir($stage) && !mkdir($stage,0700)) throw new RuntimeException('Geen stagingmap');
        foreach (glob("$stage/*") as $old) unlink($old);
        $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $db->beginTransaction();
        $tables = $db->query("SHOW FULL TABLES WHERE Table_type='BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN);
        $manifest = ['tables'=>[], 'files'=>[]];
        foreach ($tables as $table) {
            $id = familyIdentifier($table);
            $file = hash('sha256',$table).'.rows.gz';
            $ddl = $db->query("SHOW CREATE TABLE $id")->fetch(PDO::FETCH_NUM)[1];
            $out = gzopen("$stage/$file",'wb6');
            if (!$out) throw new RuntimeException('Kan back-up niet schrijven');
            $rows = 0;
            $digest = hash_init('sha256');
            $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,false);
            try {
                $cursor = $db->query("SELECT * FROM $id");
                while ($row = $cursor->fetch(PDO::FETCH_NUM)) {
                    $line = json_encode(array_map(fn($v)=>$v===null?null:base64_encode((string)$v),$row),JSON_THROW_ON_ERROR)."\n";
                    if (gzwrite($out,$line)!==strlen($line)) throw new RuntimeException('Onvolledige back-up');
                    hash_update($digest,$line);
                    ++$rows;
                }
                $cursor->closeCursor();
            } finally {
                gzclose($out);
                $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,true);
            }
            $manifest['tables'][$table] = ['ddl'=>$ddl,'file'=>$file,'rows'=>$rows,'digest'=>hash_final($digest)];
        }
        $db->commit();
        foreach (['cover.jpg'] as $name) {
            $source = dirname($dir).'/'.$name;
            if (is_file($source)) {
                if (!copy($source,"$stage/$name") || hash_file('sha256',$source)!==hash_file('sha256',"$stage/$name")) throw new RuntimeException('Kopie familiefoto mislukt');
                $manifest['files'][$name]=hash_file('sha256',"$stage/$name");
            }
        }
        familyVerifyBackup($db,$stage,$manifest);
        $json=json_encode($manifest,JSON_THROW_ON_ERROR);
        if (file_put_contents("$stage/manifest.json",$json)!==strlen($json) || !rename($stage,"$dir/$day")) throw new RuntimeException('Publicatie back-up mislukt');
        foreach(glob("$dir/????-??-??",GLOB_ONLYDIR) as $old) {
            if (basename($old)>=date('Y-m-d',strtotime('-13 days'))) continue;
            foreach(glob("$old/*") as $file) unlink($file);
            rmdir($old);
        }
    } finally {
        if ($db->inTransaction()) $db->rollBack();
        fclose($lock);
    }
}

function familyVerifyBackup(PDO $db,string $path,array $manifest): void {
    foreach ($manifest['tables'] as $table=>$meta) {
        $id=familyIdentifier($table);
        // Temporary tables are private to this connection and disappear on close.
        $db->exec("CREATE TEMPORARY TABLE dvw_restore_probe LIKE $id");
        $in=gzopen($path.'/'.$meta['file'],'rb');
        if (!$in) throw new RuntimeException('Herstelbestand ontbreekt');
        try {
            $stmt=null;
            $digest=hash_init('sha256');
            while (($line=gzgets($in))!==false) {
                hash_update($digest,$line);
                $row=json_decode($line,true,512,JSON_THROW_ON_ERROR);
                $stmt??=$db->prepare('INSERT INTO dvw_restore_probe VALUES('.implode(',',array_fill(0,count($row),'?')).')');
                $stmt->execute(array_map(fn($v)=>$v===null?null:base64_decode($v,true),$row));
            }
            if (hash_final($digest)!==$meta['digest'] || (int)$db->query('SELECT COUNT(*) FROM dvw_restore_probe')->fetchColumn()!==$meta['rows']) throw new RuntimeException('Herstelcontrole mislukt');
        } finally {
            gzclose($in);
            $db->exec('DROP TEMPORARY TABLE dvw_restore_probe');
        }
    }
}
