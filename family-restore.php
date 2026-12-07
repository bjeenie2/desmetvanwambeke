<?php
declare(strict_types=1);
// CLI: php family-restore.php YYYY-MM-DD
// family-private/restore-config.php must select a separate, empty test database.
if (PHP_SAPI!=='cli') {http_response_code(404); exit;}
require __DIR__.'/family-backup.php';
umask(0077);
$day=$argv[1]??'';
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$day)) throw new RuntimeException('Geef de back-updatum op');
$private=dirname(__DIR__).'/family-private';
$dir=familyBackupDir().'/'.$day;
$manifest=json_decode(file_get_contents($dir.'/manifest.json'),true,512,JSON_THROW_ON_ERROR);
$config=require $private.'/restore-config.php';
$db=new PDO($config['dsn'],$config['user'],$config['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
if (!$db->query('SELECT DATABASE()')->fetchColumn() || $db->query('SHOW TABLES')->fetch()) throw new RuntimeException('Herstel vereist een lege, aparte database');
$db->exec('SET FOREIGN_KEY_CHECKS=0');
try {
    foreach ($manifest['tables'] as $name=>$meta) {
        $db->exec($meta['ddl']);
        $in=gzopen($dir.'/'.basename($meta['file']),'rb');
        if (!$in) throw new RuntimeException('Tabelbestand ontbreekt');
        $digest=hash_init('sha256');
        $stmt=null;
        while (($line=gzgets($in))!==false) {
            hash_update($digest,$line);
            $row=json_decode($line,true,512,JSON_THROW_ON_ERROR);
            $stmt??=$db->prepare('INSERT INTO '.familyIdentifier($name).' VALUES('.implode(',',array_fill(0,count($row),'?')).')');
            $stmt->execute(array_map(fn($v)=>$v===null?null:base64_decode($v,true),$row));
        }
        gzclose($in);
        if(hash_final($digest)!==$meta['digest'] || (int)$db->query('SELECT COUNT(*) FROM '.familyIdentifier($name))->fetchColumn()!==$meta['rows']) throw new RuntimeException('Herstelcontrole mislukt');
    }
    foreach($manifest['files'] as $name=>$digest) {
        $src=$dir.'/'.basename($name);
        if(hash_file('sha256',$src)!==$digest) throw new RuntimeException('Bestandscontrole mislukt');
        $target=tempnam($private,'restored-cover-');
        if(!$target || !copy($src,$target) || hash_file('sha256',$target)!==$digest) throw new RuntimeException('Herstel familiefoto mislukt');
        echo "Herstelde familiefoto: $target\n";
    }
} finally {$db->exec('SET FOREIGN_KEY_CHECKS=1');}
echo "Herstel naar testdatabase voltooid.\n";
