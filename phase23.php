<?php
// Phase 2/3: independent people, invitations, birthdays and exports.
function phaseSchema(): void {
 q("CREATE TABLE IF NOT EXISTS family_people(id INT AUTO_INCREMENT PRIMARY KEY,account_id INT NULL UNIQUE,name VARCHAR(120) NOT NULL,birthday DATE NULL,email VARCHAR(254) NULL,phone VARCHAR(80) NULL,address VARCHAR(500) NULL,family_id INT NULL,archived TINYINT NOT NULL DEFAULT 0,INDEX(name,birthday),FOREIGN KEY(account_id) REFERENCES members(id) ON DELETE SET NULL,FOREIGN KEY(family_id) REFERENCES families(id) ON DELETE SET NULL)");
 q("CREATE TABLE IF NOT EXISTS family_invites(token_hash CHAR(64) PRIMARY KEY,person_id INT NOT NULL,email VARCHAR(254) NOT NULL,expires_epoch BIGINT NOT NULL,FOREIGN KEY(person_id) REFERENCES family_people(id) ON DELETE CASCADE)");
 $columns=q("SHOW COLUMNS FROM family_people")->fetchAll(PDO::FETCH_COLUMN);
 $add=['gender'=>'VARCHAR(10) NULL','gender_source'=>'VARCHAR(12) NULL','person_type'=>'VARCHAR(60) NULL','first_name'=>'VARCHAR(120) NULL','last_name'=>'VARCHAR(120) NULL','secondary_email'=>'VARCHAR(254) NULL','street'=>'VARCHAR(200) NULL','house_number'=>'VARCHAR(50) NULL','postal_code'=>'VARCHAR(30) NULL','city'=>'VARCHAR(120) NULL','country'=>'VARCHAR(100) NULL'];
 $missing=[];foreach($add as $col=>$type)if(!in_array($col,$columns,true))$missing[]="ADD COLUMN IF NOT EXISTS $col $type";
 if($missing)q("ALTER TABLE family_people ".implode(',',$missing));
 q("INSERT IGNORE INTO family_people(account_id,name,birthday,email,phone,address,family_id) SELECT id,name,birthday,email,phone,address,family_id FROM members");
 foreach(q("SELECT id,name,first_name,gender,gender_source FROM family_people WHERE gender_source IS NULL OR gender_source='inferred'") as $p){$guess=guessFamilyGender($p["first_name"]?:$p["name"]);if($p["gender_source"]===null||$p["gender"]!==$guess)q("UPDATE family_people SET gender=?,gender_source=? WHERE id=? AND (gender_source IS NULL OR gender_source='inferred')",[$guess,$guess==="unknown"?"unknown":"inferred",$p["id"]]);}
}
function guessFamilyGender($name): string {
 $first=strtolower(trim(explode(' ',trim($name))[0]??''));
 $m=explode(' ','bart bram briek broes david florian jonas lieven maarten magnus max midas paul peter pieter sander sem stijn storm thomas tim toon walter wannes');
 $f=explode(' ','annelies danielle dorine ella els fien hilde kimberly lien lieselot lore lotte marie marjan merel mie mietje nica nienke nora ode olivia sofie veerle zita');
 return in_array($first,$m,true)?'male':(in_array($first,$f,true)?'female':'unknown');
}
function familyGenderField($p): void {
 $v=$p['gender']??'unknown';echo '<label>Geslacht<select name="gender"><option value="unknown" '.($v==='unknown'?'selected':'').'>Onbekend / niet opgegeven</option><option value="male" '.($v==='male'?'selected':'').'>Man</option><option value="female" '.($v==='female'?'selected':'').'>Vrouw</option><option value="other" '.($v==='other'?'selected':'').'>Anders</option></select></label>';
 if(($p['gender_source']??'')==='inferred')echo '<p class="muted">Voorlopige inschatting op basis van de voornaam; pas gerust aan.</p>';
}
function saveFamilyGender($id,$old=null): void {
 if(!isset($_POST['gender']))return;$gender=(string)$_POST['gender'];if(!in_array($gender,['male','female','other','unknown'],true))fail('Ongeldig geslacht.');
 if($old&&($old['gender']??'unknown')===$gender)return;
 q("UPDATE family_people SET gender=?,gender_source='manual' WHERE id=?",[$gender,$id]);
}
function validBirthday($s): bool {if($s==='')return true;$d=DateTimeImmutable::createFromFormat('!Y-m-d',$s);return $d&&$d->format('Y-m-d')===$s&&$d<=new DateTimeImmutable('today');}
function nextBirthday($date): array {
 $today=new DateTimeImmutable('today');$year=(int)$today->format('Y');$m=(int)substr($date,5,2);$d=(int)substr($date,8,2);
 $make=fn($y)=>new DateTimeImmutable(sprintf('%04d-%02d-%02d',$y,$m,min($d,(int)(new DateTimeImmutable(sprintf('%04d-%02d-01',$y,$m)))->format('t'))));
 $next=$make($year);if($next<$today)$next=$make($year+1);
 return ['days'=>(int)$today->diff($next)->days,'age'=>(int)$next->format('Y')-(int)substr($date,0,4),'next'=>$next->format('Y-m-d')];
}
function upcomingPeople(): array {$items=[];foreach(q("SELECT name,birthday FROM family_people WHERE archived=0 AND deceased=0 AND birthday IS NOT NULL") as $p)$items[]=array_merge($p,nextBirthday($p['birthday']));usort($items,fn($a,$b)=>$a['days']<=>$b['days']?:strcmp($a['name'],$b['name']));return $items;}
function phaseAdmin($me): void {if(!$me||$me['role']!=='admin'||$me['must_change'])fail('Niet toegestaan.');}
function phaseInput(): array {
 $name=trim($_POST['name']??'');$birthday=trim($_POST['birthday']??'');$email=strtolower(trim($_POST['email']??''));$family=(int)($_POST['family']??0);
 if(!$name||strlen($name)>120||!validBirthday($birthday)||($email&&!filter_var($email,FILTER_VALIDATE_EMAIL))||($family&&!q('SELECT id FROM families WHERE id=?',[$family])->fetch()))fail('Controleer naam, datum, e-mail en gezin.');
 return [$name,$birthday?:null,$email?:null,substr(trim($_POST['phone']??''),0,80),substr(trim($_POST['address']??''),0,500),$family?:null];
}
function readImportRows(): array {
 $rows=[];$raw=trim($_POST['rows']??'');
 if(!empty($_FILES['sheet']['tmp_name'])){
  $file=$_FILES['sheet'];if($file['error']!==UPLOAD_ERR_OK||$file['size']>3000000)fail('Bestand te groot of ongeldig.');
  $ext=strtolower(pathinfo($file['name'],PATHINFO_EXTENSION));
  if($ext==='csv'||$ext==='txt')$raw=file_get_contents($file['tmp_name']);
  elseif($ext==='xlsx'){
   if(!class_exists('ZipArchive')||!function_exists('simplexml_load_string'))fail('Excel-import vereist ZIP en XML; gebruik CSV.');
   $z=new ZipArchive();if($z->open($file['tmp_name'])!==true)fail('Ongeldig Excelbestand.');
   $strings=[];$shared=$z->getFromName('xl/sharedStrings.xml',4000000);
   if($shared){$xml=simplexml_load_string($shared,'SimpleXMLElement',LIBXML_NONET);if($xml)foreach($xml->si as $si){$v=(string)$si->t;foreach($si->r as $run)$v.=(string)$run->t;$strings[]=$v;}}
   $data=$z->getFromName('xl/worksheets/sheet1.xml',6000000);$z->close();if(!$data)fail('Geen eerste werkblad gevonden.');
   $xml=simplexml_load_string($data,'SimpleXMLElement',LIBXML_NONET);if(!$xml)fail('Ongeldig werkblad.');
   foreach($xml->sheetData->row as $row){$line=[];foreach($row->c as $c){$ref=(string)$c['r'];preg_match('/^[A-Z]+/',$ref,$m);$idx=0;foreach(str_split($m[0]??'A') as $letter)$idx=$idx*26+ord($letter)-64;$idx--;if($idx>30)continue;$v=(string)$c->v;if((string)$c['t']==='s')$v=$strings[(int)$v]??'';if((string)$c['t']==='inlineStr')$v=(string)$c->is->t;$line[$idx]=$v;}if($line){$out=array_fill(0,max(array_keys($line))+1,'');foreach($line as $k=>$v)$out[$k]=$v;$rows[]=$out;}if(count($rows)>=500)break;}
   return $rows;
  }else fail('Gebruik CSV of XLSX.');
 }
 foreach(preg_split('/\R/u',$raw) as $line){if(trim($line)==='')continue;$sep=str_contains($line,"\t")?"\t":(str_contains($line,';')?';':',');$rows[]=str_getcsv($line,$sep,'"','');if(count($rows)>=500)break;}return $rows;
}
function importDate($v): string {
 $v=trim((string)$v);if($v==='')return '';
 if(preg_match('/^\d{4}-\d{2}-\d{2}$/D',$v))return validBirthday($v)?$v:'!';
 foreach(['!d/m/Y','!d-m-Y','!d.m.Y'] as $fmt){$d=DateTimeImmutable::createFromFormat($fmt,$v);if($d&&$d->format(substr($fmt,1))===$v&&validBirthday($d->format('Y-m-d')))return $d->format('Y-m-d');}
 if(is_numeric($v)&&(float)$v>=1&&(float)$v<60000){$d=(new DateTimeImmutable('1899-12-30'))->modify('+'.(int)$v.' days')->format('Y-m-d');return validBirthday($d)?$d:'!';}return '!';
}
function contactColumns(): array {return ['person_type'=>'Type','first_name'=>'Naam','last_name'=>'Familienaam','birthday'=>'Geboortedatum','phone'=>'Telefoon','email'=>'Primair mailadres','secondary_email'=>'Secundair mailadres','street'=>'Straat','house_number'=>'Huisnummer','postal_code'=>'Postnummer','city'=>'Gemeente','country'=>'Land'];}
function contactAddress($a): string{return trim(implode(', ',array_filter([trim(($a['street']??'').' '.($a['house_number']??'')),trim(($a['postal_code']??'').' '.($a['city']??'')),$a['country']??''],fn($v)=>$v!=='')));}
function contactHeader($r): bool {return isset($r[1],$r[2],$r[3])&&strtolower(trim($r[1]))==='naam'&&strtolower(trim($r[2]))==='familienaam'&&str_contains(strtolower(trim($r[3])),'geboorte');}
function saveContactRows($rows,$me): array {
 global $db;
 $added=0;$updated=0;$skipped=0;$doubles=0;$invalidSecondary=0;$unmatched=[];
 $db->beginTransaction();try{
 $people=q('SELECT * FROM family_people WHERE archived=0 ORDER BY id FOR UPDATE')->fetchAll();
 $emailOwners=[];foreach($people as $p)foreach(['email','secondary_email'] as $k)if(!empty($p[$k]))$emailOwners[strtolower(trim($p[$k]))]??=(int)$p['id'];
 foreach(q('SELECT id,email FROM members') as $u){$p=q('SELECT id FROM family_people WHERE account_id=?',[$u['id']])->fetch();if($p)$emailOwners[strtolower(trim($u['email']))]=(int)$p['id'];}
 foreach($rows as $i=>$row){
 if($i===0&&contactHeader($row))continue;
 $row=array_pad(array_map(fn($v)=>trim((string)$v),$row),12,'');
 [$type,$first,$last,$rawDate,$phone,$email,$secondary,$street,$house,$postcode,$city,$country]=$row;
 $date=importDate($rawDate);$name=trim($first.' '.$last);
 if(!$first||!$last||$date==='!'||!$date||strlen($name)>120){$skipped++;continue;}
 $match=array_values(array_filter($people,fn($p)=>$p['birthday']===$date&&(strcasecmp(trim($p['name']),$first)===0||strcasecmp(trim($p['name']),$name)===0||strcasecmp(trim($p['first_name']??''),$first)===0&&strcasecmp(trim($p['last_name']??''),$last)===0)));
 if(count($match)>1){$unmatched[]=$name;$skipped++;continue;}
 $p=$match[0]??null;$id=(int)($p['id']??0);
 if(($p&&$p['account_id']==$me['id'])||strcasecmp($name,$me['name'])===0&&$date===$me['birthday']||strtolower($email)===strtolower($me['email'])){$skipped++;continue;}
 $email=strtolower($email);$secondary=strtolower($secondary);
 if($email&&!filter_var($email,FILTER_VALIDATE_EMAIL)){$skipped++;continue;}
 if($secondary&&!filter_var($secondary,FILTER_VALIDATE_EMAIL)){$secondary='';$invalidSecondary++;}
 foreach(['email','secondary'] as $key){$v=$key;if($v&&isset($emailOwners[$v])&&$emailOwners[$v]!==$id){$key='';$doubles++;}}
 if($secondary===$email)$secondary='';
 $a=['street'=>$street,'house_number'=>$house,'postal_code'=>$postcode,'city'=>$city,'country'=>$country];$address=contactAddress($a);
 $values=[$name,$date,$email?:null,$phone,$address,$type,$first,$last,$secondary?:null,$street,$house,$postcode,$city,$country];
 if($id){q('UPDATE family_people SET name=?,birthday=?,email=?,phone=?,address=?,person_type=?,first_name=?,last_name=?,secondary_email=?,street=?,house_number=?,postal_code=?,city=?,country=? WHERE id=?',[...$values,$id]);$updated++;if($p['account_id'])q('UPDATE members SET name=?,birthday=?,phone=?,address=? WHERE id=?',[$name,$date,$phone,$address,$p['account_id']]);}
 else{q('INSERT INTO family_people(name,birthday,email,phone,address,person_type,first_name,last_name,secondary_email,street,house_number,postal_code,city,country) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)',$values);$id=(int)$db->lastInsertId();$added++;}
 foreach([$email,$secondary] as $e)if($e)$emailOwners[$e]=$id;
 }$db->commit();}catch(Throwable $e){$db->rollBack();fail('Import mislukt; niets opgeslagen.');}
 return [$added,$updated,$skipped,$doubles,$invalidSecondary,$unmatched];
}
function exportPeople(): never {
 $cols=contactColumns();$rows=[array_values($cols)];foreach(q("SELECT * FROM family_people WHERE archived=0 ORDER BY name") as $p){$p['first_name']=$p['first_name']?:$p['name'];$rows[]=array_map(fn($k)=>$k==='birthday'&&$p[$k]?date('d/m/Y',strtotime($p[$k])):($p[$k]??''),array_keys($cols));}
 if(!class_exists('ZipArchive')){header('Content-Type: text/csv; charset=utf-8');header('Content-Disposition: attachment; filename="familieleden.csv"');$out=fopen('php://output','w');fwrite($out,"\xEF\xBB\xBF");foreach($rows as $row)fputcsv($out,array_map(fn($v)=>preg_match('/^[=+\-@\t\r]/',(string)$v)?"'".$v:(string)$v,$row),';','"','');exit;}
 $x=fn($v)=>htmlspecialchars(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u','',(string)$v),ENT_XML1|ENT_QUOTES,'UTF-8');$sheet='<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
 foreach($rows as $i=>$row){$sheet.='<row r="'.($i+1).'">';foreach($row as $j=>$v)$sheet.='<c r="'.chr(65+$j).($i+1).'" t="inlineStr"><is><t xml:space="preserve">'.$x($v).'</t></is></c>';$sheet.='</row>';}$sheet.='</sheetData></worksheet>';
 $tmp=tempnam(sys_get_temp_dir(),'family-');$z=new ZipArchive();if($z->open($tmp,ZipArchive::OVERWRITE)!==true)fail('Export mislukt.');
 $z->addFromString('[Content_Types].xml','<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>');
 $z->addFromString('_rels/.rels','<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
 $z->addFromString('xl/workbook.xml','<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Familieleden" sheetId="1" r:id="rId1"/></sheets></workbook>');
 $z->addFromString('xl/_rels/workbook.xml.rels','<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');$z->addFromString('xl/worksheets/sheet1.xml',$sheet);$z->close();
 header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');header('Content-Disposition: attachment; filename="familieleden.xlsx"');readfile($tmp);unlink($tmp);exit;
}
function phaseActions($me,$action): void {
 global $db;
 if($action==='invite_accept'&&!$me){
  $key=$_POST['invite']??'';$pw=$_POST['password']??'';if(!preg_match('/^[a-f0-9]{64}$/D',$key)||strlen($pw)<12||strlen($pw)>72||$pw!==($_POST['password_confirm']??''))fail('Ongeldige uitnodiging of wachtwoorden komen niet overeen.');
  $db->beginTransaction();try{$i=q('SELECT * FROM family_invites WHERE token_hash=? AND expires_epoch>? FOR UPDATE',[hash('sha256',$key),time()])->fetch();if(!$i)throw new RuntimeException();$p=q('SELECT * FROM family_people WHERE id=? AND archived=0 AND deceased=0 AND account_id IS NULL FOR UPDATE',[$i['person_id']])->fetch();if(!$p||q('SELECT id FROM members WHERE email=?',[$i['email']])->fetch())throw new RuntimeException();q('INSERT INTO members(name,email,password_hash,must_change,birthday,phone,address,family_id,role) VALUES(?,?,?,0,?,?,?,?,?)',[$p['name'],$i['email'],password_hash($pw,PASSWORD_DEFAULT),$p['birthday'],$p['phone'],$p['address'],$p['family_id'],($p['pending_role']??'member')==='admin'?'admin':'member']);$id=(int)$db->lastInsertId();q('INSERT IGNORE INTO family_activation_log(member_id) VALUES(?)',[$id]);q('UPDATE family_people SET account_id=?,email=? WHERE id=?',[$id,$i['email'],$p['id']]);q('DELETE FROM family_invites WHERE person_id=?',[$p['id']]);$db->commit();}catch(Throwable $e){$db->rollBack();fail('De uitnodiging is niet meer geldig of het account bestaat al.');}go('login');
 }
 if(!in_array($action,['person_save','person_archive','person_link','invite_make','invite_revoke','import_preview','import_commit','export_people'],true))return;
 phaseAdmin($me);
 if($action==='export_people')exportPeople();
 if($action==='person_save'){
  $first=trim($_POST['first_name']??'');$last=trim($_POST['last_name']??'');$_POST['name']=trim($first.' '.$last);$secondary=strtolower(trim($_POST['secondary_email']??''));if($secondary&&!filter_var($secondary,FILTER_VALIDATE_EMAIL))fail('Ongeldig secundair mailadres.');
  $extra=[];foreach(['person_type','first_name','last_name','secondary_email','street','house_number','postal_code','city','country'] as $k)$extra[$k]=trim($_POST[$k]??'');$_POST['address']=contactAddress($extra);
  $a=phaseInput();$id=(int)($_POST['id']??0);$death=familyDeathInput($a[1]);$photo=familyPhotoData();
  if($id){$p=q('SELECT * FROM family_people WHERE id=?',[$id])->fetch();if(!$p)fail('Persoon onbekend.');q('UPDATE family_people SET name=?,birthday=?,email=?,phone=?,address=?,family_id=? WHERE id=?',[...$a,$id]);if($p['account_id'])q('UPDATE members SET name=?,birthday=?,phone=?,address=?,family_id=? WHERE id=?',[$a[0],$a[1],$a[3],$a[4],$a[5],$p['account_id']]);}
  else {q('INSERT INTO family_people(name,birthday,email,phone,address,family_id) VALUES(?,?,?,?,?,?)',$a);$id=(int)$db->lastInsertId();}
  q('UPDATE family_people SET person_type=?,first_name=?,last_name=?,secondary_email=?,street=?,house_number=?,postal_code=?,city=?,country=? WHERE id=?',[...array_values($extra),$id]);saveFamilyGender($id,$p??null);q('UPDATE family_people SET deceased=?,death_date=? WHERE id=?',[...$death,$id]);if($death[0])q('DELETE FROM family_invites WHERE person_id=?',[$id]);familyStorePhoto($id,$photo);header('Location: ?page=people&person='.$id,true,303);exit;
 }
 if($action==='person_archive'){$id=(int)($_POST['id']??0);$p=q('SELECT * FROM family_people WHERE id=?',[$id])->fetch();if(!$p||$p['account_id'])fail('Ontkoppel eerst het account.');q('UPDATE family_people SET archived=? WHERE id=?',[isset($_POST['archive'])?1:0,$id]);q('DELETE FROM family_invites WHERE person_id=?',[$id]);go('people');}
 if($action==='person_link'){
  $id=(int)($_POST['id']??0);$account=(int)($_POST['account']??0);
  $db->beginTransaction();try{$p=q('SELECT * FROM family_people WHERE id=? AND archived=0 FOR UPDATE',[$id])->fetch();$u=q('SELECT * FROM members WHERE id=? AND active=1 FOR UPDATE',[$account])->fetch();if(!$p||!$u||$p['account_id'])throw new RuntimeException();$old=q('SELECT * FROM family_people WHERE account_id=? FOR UPDATE',[$account])->fetch();if($old){q('UPDATE family_people SET account_id=NULL,archived=1 WHERE id=?',[$old['id']]);}q('UPDATE family_people SET account_id=?,email=COALESCE(email,?),phone=COALESCE(phone,?),address=COALESCE(address,?) WHERE id=?',[$account,$u['email'],$u['phone'],$u['address'],$id]);q('UPDATE members SET birthday=COALESCE(?,birthday),family_id=COALESCE(?,family_id) WHERE id=?',[$p['birthday'],$p['family_id'],$account]);q('DELETE FROM family_invites WHERE person_id=?',[$id]);$db->commit();}catch(Throwable $e){$db->rollBack();fail('Koppelen mislukt.');}go('people');
 }
 if($action==='invite_make'){
  $id=(int)($_POST['id']??0);$email=strtolower(trim($_POST['email']??''));if(!filter_var($email,FILTER_VALIDATE_EMAIL)||!q('SELECT id FROM family_people WHERE id=? AND archived=0 AND deceased=0 AND account_id IS NULL',[$id])->fetch()||q('SELECT id FROM members WHERE email=?',[$email])->fetch())fail('Controleer het profiel en e-mailadres.');
  $t=token();q('DELETE FROM family_invites WHERE person_id=?',[$id]);q('INSERT INTO family_invites VALUES(?,?,?,?)',[hash('sha256',$t),$id,$email,time()+7*86400]);$_SESSION['invite_link']='https://desmetvanwambeke.woodsmid.be/?page=invite&code='.$t;go('people');
 }
 if($action==='invite_revoke'){q('DELETE FROM family_invites WHERE person_id=?',[(int)($_POST['id']??0)]);go('people');}
 if($action==='import_preview'){$_SESSION['import_rows']=readImportRows();go('import');}
 if($action==='import_commit'){
  $rows=$_SESSION['import_rows']??[];if(isset($_POST['contact_format'])){[$a,$u,$s,$d,$n,$amb]=saveContactRows($rows,$me);unset($_SESSION['import_rows']);$_SESSION['phase_message']="$a toegevoegd, $u aangevuld, $s overgeslagen, $d dubbele mailadressen weggelaten, $n ongeldige secundaire adressen genegeerd.";go('people');}
  $rows=$_SESSION['import_rows']??[];$cols=[];foreach(['name','birthday','email','phone','address','family'] as $k)$cols[$k]=(int)($_POST['col_'.$k]??-1);if($cols['name']<0)fail('Selecteer een naamkolom.');
  $get=fn($r,$k)=>trim((string)($r[$cols[$k]]??''));$count=0;$skip=0;
  $db->beginTransaction();try{foreach($rows as $n=>$r){if($n===0&&isset($_POST['skip_header']))continue;$name=$get($r,'name');$date=importDate($get($r,'birthday'));$email=strtolower($get($r,'email'));if(!$name||strlen($name)>120||$date==='!'||($email&&!filter_var($email,FILTER_VALIDATE_EMAIL))){$skip++;continue;}
   $existing=$date?q('SELECT id FROM family_people WHERE name=? AND birthday=? AND archived=0',[$name,$date])->fetch():($email?q('SELECT id FROM family_people WHERE email=? AND archived=0',[$email])->fetch():null);if($existing){$skip++;continue;}
   $family=null;$fn=$get($r,'family');if($fn&&strlen($fn)<=120){q('INSERT IGNORE INTO families(name) VALUES(?)',[$fn]);$family=q('SELECT id FROM families WHERE name=?',[$fn])->fetchColumn();}
   q('INSERT INTO family_people(name,birthday,email,phone,address,family_id) VALUES(?,?,?,?,?,?)',[$name,$date?:null,$email?:null,substr($get($r,'phone'),0,80),substr($get($r,'address'),0,500),$family?:null]);$count++;
  }$db->commit();}catch(Throwable $e){$db->rollBack();fail('Import mislukt; niets opgeslagen.');}unset($_SESSION['import_rows']);$_SESSION['phase_message']="$count profielen toegevoegd, $skip overgeslagen (dubbel of ongeldig).";go('people');
 }
}
function phasePages($page,$me): bool {
 if($page==='birthdays'){ $months=['Januari','Februari','Maart','April','Mei','Juni','Juli','Augustus','September','Oktober','November','December'];socialWishes($me);echo '<h1>Verjaardagskalender '.date('Y').'</h1><p class="muted">† Overleden familieleden – leeftijd bij overlijden.</p><div class="calendar-grid">';$people=familyCalendarBirthdays();for($m=1;$m<=12;$m++){echo '<section class="card"><h2>'.h($months[$m-1]).'</h2>';$list=array_filter($people,fn($p)=>(int)substr($p['birthday'],5,2)===$m);usort($list,fn($a,$b)=>strcmp(substr($a['birthday'],8),substr($b['birthday'],8))?:strcmp($a['name'],$b['name']));foreach($list as $p)echo '<div class="line"><span>'.h((int)substr($p['birthday'],8)).' · '.($p['deceased']?'† ':'').h($p['name']).(!$p['deceased']?' <a class="wish-link" href="?page=birthdays&amp;person='.(int)$p['id'].'">♥ Wens</a>':'').'</span><span>'.h(familyBirthdayAge($p,(int)date('Y'))).(!$p['deceased']&&substr($p['birthday'],5)===date('m-d')?' 🎉':'').'</span></div>';if(!$list)echo '<p class="muted">Geen verjaardagen</p>';echo '</section>';}echo '</div>';return true;}
 if(!in_array($page,['people','import'],true))return false;phaseAdmin($me);
 if($page==='import'){echo '<h1>Familieleden importeren</h1><section class="card"><p>Plak puntkomma- of tabgescheiden gegevens of upload een Excel/CSV-bestand. Controleer de kolommen voordat je importeert.</p><form method="post" enctype="multipart/form-data">';fields('import_preview');echo '<label>Bestand<input type="file" name="sheet" accept=".csv,.xlsx,.txt"></label><label>Of tekstregels<textarea name="rows" rows="8" placeholder="Naam;Geboortedatum;E-mail;Telefoon;Adres;Gezin"></textarea></label><button>Voorbeeld bekijken</button></form></section>';
 $rows=$_SESSION['import_rows']??[];if($rows){$n=min(31,max(array_map('count',$rows)));echo '<section class="card"><h2>'.count($rows).' rijen ter controle</h2><div class="table-scroll"><table><thead><tr>';for($i=0;$i<$n;$i++)echo '<th>Kolom '.($i+1).'</th>';echo '</tr></thead><tbody>';foreach(array_slice($rows,0,12) as $r){echo '<tr>';for($i=0;$i<$n;$i++)echo '<td>'.h($r[$i]??'').'</td>';echo '</tr>';}echo '</tbody></table></div><form method="post">';fields('import_commit');if(contactHeader($rows[0])){echo '<input type="hidden" name="contact_format" value="1"><p>Volledige familiecontactlijst herkend. Bestaande profielen worden gematcht op voornaam en geboortedatum. Jouw account en dubbele mailadressen worden overgeslagen; gezinskoppelingen blijven behouden.</p><button>Contactlijst importeren</button></form></section>';return true;}foreach(['name'=>'Naam','birthday'=>'Geboortedatum','email'=>'E-mail','phone'=>'Telefoon','address'=>'Adres','family'=>'Gezin'] as $k=>$label){echo '<label>'.h($label).'<select name="col_'.$k.'"><option value="-1">Niet importeren</option>';for($i=0;$i<$n;$i++)echo '<option value="'.$i.'" '.(($k==='name'&&$i===0)||($k==='birthday'&&$i===1)?'selected':'').'>Kolom '.($i+1).'</option>';echo '</select></label>';}echo '<label class="check"><input type="checkbox" name="skip_header"> Eerste rij is kolomkop</label><button>Import bevestigen</button></form></section>';}return true;}
 echo '<h1>Familieleden beheren</h1><div class="phase-actions"><a class="action-link" href="?page=import">Importeren</a><form method="post">';fields('export_people');echo '<button>Excel downloaden</button></form></div>';
 if(isset($_SESSION['phase_message'])){echo '<p class="card">'.h($_SESSION['phase_message']).'</p>';unset($_SESSION['phase_message']);}
 if(isset($_SESSION['invite_link'])){echo '<section class="card"><h2>Uitnodigingslink (7 dagen geldig)</h2><p>Deel deze persoonlijk met het bedoelde familielid. Iedereen met deze link kan het account activeren.</p><input readonly value="'.h($_SESSION['invite_link']).'"></section>';unset($_SESSION['invite_link']);}
 $accounts=q('SELECT id,name FROM members WHERE active=1 ORDER BY name')->fetchAll();
 $people=q('SELECT p.*,m.name AS account_name FROM family_people p LEFT JOIN members m ON m.id=p.account_id ORDER BY p.archived,p.name,p.birthday')->fetchAll();
 $render=function($p)use($accounts,$me){$id=(int)($p['id']??0);echo '<details class="card person-detail" open><summary>'.h($id?$p['name'].($p['birthday']?' · '.$p['birthday']:'').($p['archived']?' (gearchiveerd)':''):'Nieuw familielid toevoegen').'</summary><form method="post" enctype="multipart/form-data">';fields('person_save');echo '<input type="hidden" name="id" value="'.$id.'">';if(empty($p['first_name'])){$parts=explode(' ',trim($p['name']??''),2);$p['first_name']=$parts[0]??'';$p['last_name']=$parts[1]??'';}foreach(contactColumns() as $k=>$label)echo '<label>'.h($label).'<input name="'.$k.'" type="'.($k==='birthday'?'date':(in_array($k,['email','secondary_email'],true)?'email':'text')).'" value="'.h($p[$k]??'').'" '.($k==='first_name'?'required':'').'></label>';familyGenderField($p);familyAdminFields($p);echo '<label>Gezin<select name="family">';families($p['family_id']??null);echo '</select></label><button>Opslaan</button></form>';
 if($id&&!$p['account_id']){echo '<form method="post">';fields('person_archive');echo '<input type="hidden" name="id" value="'.$id.'">'.(!$p['archived']?'<input type="hidden" name="archive" value="1">':'').'<button class="secondary">'.($p['archived']?'Herstellen':'Archiveren').'</button></form>';if(!$p['archived']){echo '<form method="post">';fields('person_link');echo '<input type="hidden" name="id" value="'.$id.'"><label>Koppel bestaand account<select name="account" required><option value="">Kies account</option>';foreach($accounts as $a)echo '<option value="'.$a['id'].'">'.h($a['name']).'</option>';echo '</select></label><button>Koppelen</button></form><form method="post">';fields('invite_make');echo '<input type="hidden" name="id" value="'.$id.'"><label>E-mail voor uitnodiging<input type="email" name="email" required value="'.h($p['email']).'"></label><button>Uitnodigingslink maken</button></form><form method="post">';fields('invite_revoke');echo '<input type="hidden" name="id" value="'.$id.'"><button class="secondary">Uitnodiging intrekken</button></form>';}}elseif($id)echo '<p>Gekoppeld account: '.h($p['account_name']).'</p>';familyRoleForm($p,$me);echo '</details>';};
 familyExtrasFlash();$selected=(int)($_GET['person']??0);echo '<section class="card"><form method="get"><input type="hidden" name="page" value="people"><label>Selecteer een familielid<select name="person"><option value="0">+ Nieuw familielid</option>';foreach($people as $p)echo '<option value="'.$p['id'].'" '.($selected==$p['id']?'selected':'').'>'.h($p['name'].($p['birthday']?' · '.date('d/m/Y',strtotime($p['birthday'])):'').($p['archived']?' (gearchiveerd)':'')).'</option>';echo '</select></label><button>Profiel laden</button></form><p>'.count($people).' profielen</p></section>';$match=null;foreach($people as $p)if((int)$p['id']===$selected)$match=$p;$render($match??[]);return true;
}
