<?php
function familyExtrasSchema(): void {
 $columns=q('SHOW COLUMNS FROM family_people')->fetchAll(PDO::FETCH_COLUMN);
 $adds=['deceased'=>'TINYINT NOT NULL DEFAULT 0','death_date'=>'DATE NULL','pending_role'=>"VARCHAR(10) NOT NULL DEFAULT 'member'"];
 foreach($adds as $k=>$v)if(!in_array($k,$columns,true))q("ALTER TABLE family_people ADD COLUMN IF NOT EXISTS $k $v");
 q("CREATE TABLE IF NOT EXISTS family_person_photos(person_id INT PRIMARY KEY,mime VARCHAR(30) NOT NULL,image MEDIUMBLOB NOT NULL,FOREIGN KEY(person_id) REFERENCES family_people(id) ON DELETE CASCADE) ENGINE=InnoDB");
 q("CREATE TABLE IF NOT EXISTS family_events(id INT AUTO_INCREMENT PRIMARY KEY,author_id INT NOT NULL,title VARCHAR(160) NOT NULL,description TEXT NOT NULL,location VARCHAR(250) NOT NULL,starts_at DATETIME NOT NULL,ends_at DATETIME NULL,cancelled TINYINT NOT NULL DEFAULT 0,created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,INDEX(starts_at,cancelled)) ENGINE=InnoDB");
 q("CREATE TABLE IF NOT EXISTS family_event_rsvps(event_id INT NOT NULL,member_id INT NOT NULL,response VARCHAR(10) NOT NULL,adults INT NOT NULL DEFAULT 0,children INT NOT NULL DEFAULT 0,updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,PRIMARY KEY(event_id,member_id),FOREIGN KEY(event_id) REFERENCES family_events(id) ON DELETE CASCADE,FOREIGN KEY(member_id) REFERENCES members(id) ON DELETE CASCADE) ENGINE=InnoDB");
}
function familyPrimaryAdmin(): int {return (int)q("SELECT MIN(id) FROM members WHERE role='admin' AND active=1")->fetchColumn();}
function familyPhotoData(bool $standalone=false): ?array {
 try {
 $f=$_FILES['person_photo']??null;if(!$f||$f['error']===UPLOAD_ERR_NO_FILE)$f=$_FILES['person_camera']??null;if(!$f||$f['error']===UPLOAD_ERR_NO_FILE)return null;
 if($f['error']!==UPLOAD_ERR_OK||!is_uploaded_file($f['tmp_name'])||$f['size']>5000000)throw new RuntimeException('Kies een geldige foto tot 5 MB.');
 $mime=(new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);$size=@getimagesize($f['tmp_name']);if(!in_array($mime,['image/jpeg','image/png','image/webp'],true)||!$size||$size[0]*$size[1]>25000000)throw new RuntimeException('Gebruik JPG, PNG of WebP.');
 return [$mime,file_get_contents($f['tmp_name'])];
 } catch(RuntimeException $e){if($standalone)throw $e;fail($e->getMessage());}
}
function familyStorePhoto($id,$photo): void {
 if(!$photo)return;
 global $db;
 $stmt=$db->prepare('INSERT INTO family_person_photos(person_id,mime,image) VALUES(?,?,?) ON DUPLICATE KEY UPDATE mime=VALUES(mime),image=VALUES(image)');
 $stmt->bindValue(1,$id,PDO::PARAM_INT);
 $stmt->bindValue(2,$photo[0]);
 $stmt->bindValue(3,$photo[1],PDO::PARAM_LOB);
 $stmt->execute();
}
function familyDeathInput($birthday): array {
 $dead=isset($_POST['deceased'])?1:0;$date=trim((string)($_POST['death_date']??''));if(!$dead)$date='';
 if($date&&(!validBirthday($date)||($birthday&&$date<$birthday)))fail('Controleer de overlijdensdatum.');
 return [$dead,$date?:null];
}
function familyLifeLabel($p): string {
 $birth=$p['birthday']??null;$death=$p['death_date']??null;$dead=!empty($p['deceased']);
 if($dead){$age=$birth&&$death?(new DateTimeImmutable($birth))->diff(new DateTimeImmutable($death))->y:null;return 'Overleden'.($death?' · '.date('d/m/Y',strtotime($death)):'').($age!==null?' · '.$age.' jaar':'');}
 return $birth?(new DateTimeImmutable($birth))->diff(new DateTimeImmutable('today'))->y.' jaar':'';
}
function familyPhotoUrl($p): string {return '?page=person_photo&id='.(int)$p['id'];}
function familyPersonPhotoExists($id): bool {return (bool)q('SELECT person_id FROM family_person_photos WHERE person_id=?',[$id])->fetchColumn();}
function familyExtraMedia($page,$me): void {
 if($page==='person_photo'){communityMember($me);$id=(int)($_GET['id']??0);$p=q('SELECT p.id,p.account_id,f.mime,f.image FROM family_people p LEFT JOIN family_person_photos f ON f.person_id=p.id WHERE p.id=? AND p.archived=0',[$id])->fetch();if(!$p){http_response_code(404);exit;}$mime=$p['mime'];$image=$p['image'];if(!$image&&$p['account_id']){$m=q('SELECT photo,photo_type FROM members WHERE id=? AND active=1',[$p['account_id']])->fetch();if($m){$mime=$m['photo_type'];$image=$m['photo'];}}if(!$image||!in_array($mime,['image/jpeg','image/png','image/webp'],true)){http_response_code(404);exit;}header('Content-Type: '.$mime);header('Content-Length: '.strlen($image));echo $image;exit;}
 if($page==='event_ics'){communityMember($me);$e=q('SELECT * FROM family_events WHERE id=? AND cancelled=0 AND approval_status=\'approved\'',[(int)($_GET['id']??0)])->fetch();if(!$e){http_response_code(404);exit;}$escape=fn($s)=>str_replace(["\\","\r\n","\n","\r",",",";"],["\\\\","\\n","\\n","\\n","\\,","\\;"],(string)$s);$utc=fn($s)=>(new DateTimeImmutable($s,new DateTimeZone('Europe/Brussels')))->setTimezone(new DateTimeZone('UTC'))->format('Ymd\\THis\\Z');header('Content-Type: text/calendar; charset=utf-8');header('Content-Disposition: attachment; filename="familie-activiteit.ics"');echo implode("\r\n",['BEGIN:VCALENDAR','VERSION:2.0','PRODID:-//Familie Desmet Van Wambeke//Agenda//NL','BEGIN:VEVENT','UID:family-event-'.$e['id'].'@desmetvanwambeke.woodsmid.be','DTSTAMP:'.gmdate('Ymd\\THis\\Z'),'DTSTART:'.$utc($e['starts_at']),'DTEND:'.$utc($e['ends_at']?:date('Y-m-d H:i:s',strtotime($e['starts_at'].' +1 hour'))),'SUMMARY:'.$escape($e['title']),'LOCATION:'.$escape($e['location']),'DESCRIPTION:'.$escape($e['description']),'END:VEVENT','END:VCALENDAR','']);exit;}
}
function familyExtrasFlash(): void {if(isset($_SESSION['extras_notice'])){echo '<p class="card" role="status">'.h($_SESSION['extras_notice']).'</p>';unset($_SESSION['extras_notice']);}}
function familyExtrasGo($page,$notice): never {$_SESSION['extras_notice']=$notice;go($page);}
function familyCanEditChild($me,$p): bool {
 if(!$p||$p['archived']||$p['deceased']||!$p['birthday'])return false;
 if((new DateTimeImmutable($p['birthday']))->diff(new DateTimeImmutable('today'))->y>=18)return false;
 return (bool)q('SELECT l.child_id FROM family_parent_links l JOIN family_people parent ON parent.id=l.parent_id WHERE parent.account_id=? AND parent.archived=0 AND l.child_id=?',[$me['id'],$p['id']])->fetch();
}
function familyContactInputs($p): void {
 if(empty($p['first_name'])){$parts=explode(' ',trim($p['name']??''),2);$p['first_name']=$parts[0]??'';$p['last_name']=$parts[1]??'';}
 foreach(contactColumns() as $k=>$label){if($k==='person_type')continue;echo '<label>'.h($label).'<input name="'.$k.'" type="'.($k==='birthday'?'date':(in_array($k,['email','secondary_email'],true)?'email':'text')).'" value="'.h($p[$k]??'').'" '.($k==='first_name'?'required':'').'></label>';}
 familyGenderField($p);
}
function familyPhotoInput($p): void {
 if(!empty($p['id'])&&(familyPersonPhotoExists($p['id'])||(!empty($p['account_id'])&&q('SELECT id FROM members WHERE id=? AND active=1 AND photo IS NOT NULL',[$p['account_id']])->fetch())))echo '<img class="avatar" src="'.h(familyPhotoUrl($p)).'" alt="Profielfoto" loading="lazy">';
 echo '<div class="profile-camera"><label>Profielfoto (max. 5 MB)<input type="file" name="person_photo" accept="image/*"></label><button type="button" class="secondary camera-start" hidden>📷 Maak een foto</button><label class="camera-native" hidden>Maak een foto met je camera<input type="file" name="person_camera" accept="image/*" capture="user"></label><div class="camera-panel" hidden><video autoplay muted playsinline></video><canvas hidden></canvas><div class="community-inline"><button type="button" class="camera-shot">Foto maken</button><button type="button" class="secondary camera-retry" hidden>Opnieuw</button><button type="button" class="secondary camera-close">Sluiten</button></div></div><p class="muted camera-status" role="status" aria-live="polite"></p></div>';
}
function familyAdminFields($p): void {
 echo '<label class="check"><input type="checkbox" name="deceased" '.(!empty($p['deceased'])?'checked':'').'> Overleden familielid</label><label>Overlijdensdatum (optioneel)<input type="date" name="death_date" value="'.h($p['death_date']??'').'"></label>';familyPhotoInput($p);
}
function familyRoleForm($p,$me): void {
 if(empty($p['id'])||!empty($p['archived'])||!empty($p['deceased']))return;
 $u=$p['account_id']?q('SELECT id,role,active FROM members WHERE id=?',[$p['account_id']])->fetch():null;
 echo '<section class="card"><h3>Beheerdersrechten</h3>';
 if($u&&((int)$u['id']===(int)$me['id']||(int)$u['id']===familyPrimaryAdmin()))echo '<p>Dit beheeraccount is beschermd.</p>';
 else{echo '<p>'.($u?'Wijzig de rechten van het gekoppelde account.':'De gekozen rol wordt pas actief wanneer deze persoon een account activeert.').'</p><form method="post">';fields('family_role');$role=$u?$u['role']:($p['pending_role']??'member');echo '<input type="hidden" name="id" value="'.(int)$p['id'].'"><label>Rol<select name="role"><option value="member" '.($role==='member'?'selected':'').'>Familielid</option><option value="admin" '.($role==='admin'?'selected':'').'>Beheerder</option></select></label><label class="check"><input type="checkbox" name="confirm_role" required> Ik bevestig deze rechtenwijziging.</label><button>Rol bewaren</button></form>';}
 echo '</section>';
}
function familyExtrasActions($me,$action): void {
 if(!in_array($action,['family_role','family_contact_save','family_photo_save','event_save','event_cancel','event_rsvp'],true))return;communityMember($me);global $db;
 if($action==='family_role'){
  phaseAdmin($me);if(!isset($_POST['confirm_role']))fail('Bevestig de rechtenwijziging.');$id=(int)($_POST['id']??0);$role=$_POST['role']??'';if(!in_array($role,['admin','member'],true))fail('Ongeldige rol.');
  $db->beginTransaction();try{$p=q('SELECT * FROM family_people WHERE id=? AND archived=0 AND deceased=0 FOR UPDATE',[$id])->fetch();if(!$p)throw new RuntimeException();if($p['account_id']){$u=q('SELECT id FROM members WHERE id=? FOR UPDATE',[$p['account_id']])->fetch();if(!$u||(int)$u['id']===(int)$me['id']||(int)$u['id']===familyPrimaryAdmin())throw new RuntimeException();q('UPDATE members SET role=?,auth_version=auth_version+1 WHERE id=?',[$role,$u['id']]);q('DELETE FROM remember_tokens WHERE member_id=?',[$u['id']]);}q('UPDATE family_people SET pending_role=? WHERE id=?',[$role,$id]);$db->commit();}catch(Throwable $e){if($db->inTransaction())$db->rollBack();fail('Rol kon niet worden aangepast.');}$_SESSION['extras_notice']='Rol opgeslagen.';header('Location: ?page=people&person='.$id,true,303);exit;
 }
 if($action==='family_photo_save'){
  $id=(int)($_POST['id']??0);
  $person=q('SELECT * FROM family_people WHERE id=? AND archived=0 AND deceased=0',[$id])->fetch();
  if(!$person||((int)$person['account_id']!==(int)$me['id']&&!familyCanEditChild($me,$person)))fail('Niet toegestaan.');
  try {
   $photo=familyPhotoData(true);
   if(!$photo)familyExtrasGo('profile','Selecteer eerst een foto.');
   familyStorePhoto($id,$photo);
  } catch(RuntimeException $e) {
   familyExtrasGo('profile',$e instanceof PDOException?'De foto kon niet worden opgeslagen. Probeer een kleinere foto.':$e->getMessage());
  }
  familyExtrasGo('profile','Profielfoto opgeslagen.');
 }
 if($action==='family_contact_save'){
  $id=(int)($_POST['id']??0);$p=q('SELECT * FROM family_people WHERE id=? AND archived=0',[$id])->fetch();$own=$p&&(int)$p['account_id']===(int)$me['id'];if(!$own&&!familyCanEditChild($me,$p))fail('Niet toegestaan.');
  $first=trim((string)($_POST['first_name']??''));$last=trim((string)($_POST['last_name']??''));$name=trim($first.' '.$last);$birth=trim((string)($_POST['birthday']??''));if(!$first||strlen($name)>120||!validBirthday($birth))fail('Controleer naam en geboortedatum.');
  $email=strtolower(trim((string)($_POST['email']??'')));$secondary=strtolower(trim((string)($_POST['secondary_email']??'')));foreach([$email,$secondary] as $e)if($e&&!filter_var($e,FILTER_VALIDATE_EMAIL))fail('Ongeldig contactmailadres.');
  $parts=[];foreach(['street'=>200,'house_number'=>50,'postal_code'=>30,'city'=>120,'country'=>100] as $k=>$len)$parts[$k]=substr(trim((string)($_POST[$k]??'')),0,$len);$address=contactAddress($parts);$phone=substr(trim((string)($_POST['phone']??'')),0,80);$photo=familyPhotoData();
  $family=(int)($_POST['family']??0);if($own&&$family&&!q('SELECT id FROM families WHERE id=?',[$family])->fetch())fail('Onbekend gezin.');
  $db->beginTransaction();try{q('UPDATE family_people SET name=?,first_name=?,last_name=?,birthday=?,phone=?,email=?,secondary_email=?,address=?,street=?,house_number=?,postal_code=?,city=?,country=? WHERE id=?',[$name,$first,$last,$birth?:null,$phone,$email?:null,$secondary?:null,$address,...array_values($parts),$id]);saveFamilyGender($id,$p);familyStorePhoto($id,$photo);if($p['account_id'])q('UPDATE members SET name=?,birthday=?,phone=?,address=? WHERE id=?',[$name,$birth?:null,$phone,$address,$p['account_id']]);if($own)q('UPDATE members SET requested_family_id=? WHERE id=?',[$family?:null,$me['id']]);$db->commit();}catch(Throwable $e){if($db->inTransaction())$db->rollBack();fail('Opslaan mislukt.');}familyExtrasGo('profile','Profiel opgeslagen.');
 }
 $id=(int)($_POST['id']??0);$e=$id?q('SELECT * FROM family_events WHERE id=?',[$id])->fetch():null;
 if($action==='event_save'){
  if($id&&!communityOwner($me,$e))fail('Niet toegestaan.');$title=trim((string)($_POST['title']??''));$description=trim((string)($_POST['description']??''));$location=trim((string)($_POST['location']??''));
  $parse=function($s){if(!$s)return null;$d=DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i',$s);return $d&&$d->format('Y-m-d\\TH:i')===$s?$d->format('Y-m-d H:i:s'):false;};
  $start=$parse($_POST['starts_at']??'');$end=$parse($_POST['ends_at']??'');if(!$title||strlen($title)>160||strlen($description)>12000||strlen($location)>250||!$start||$end===false||($end&&$end<=$start))fail('Controleer titel, datum, tijd en locatie.');
  $status=$me['role']==='admin'?'approved':'pending';if($id)q('UPDATE family_events SET title=?,description=?,location=?,starts_at=?,ends_at=?,approval_status=? WHERE id=?',[$title,$description,$location,$start,$end,$status,$id]);else {q('INSERT INTO family_events(author_id,title,description,location,starts_at,ends_at,approval_status) VALUES(?,?,?,?,?,?,?)',[$me['id'],$title,$description,$location,$start,$end,$status]);$id=(int)$db->lastInsertId();}
  if($status==='pending')socialAdmins('Activiteit wacht op goedkeuring: '.$title,'moderation',$id);else socialAll($me,'events','Familieactiviteit: '.$title,'events',$id);
 }elseif($action==='event_cancel'){if(!communityOwner($me,$e))fail('Niet toegestaan.');q('UPDATE family_events SET cancelled=1-cancelled WHERE id=?',[$id]);}
 else{if(!$e||$e['approval_status']!=='approved'||$e['cancelled']||strtotime($e['ends_at']?:$e['starts_at'])<time())fail('Aanmelden is niet meer mogelijk.');$response=$_POST['response']??'';if(!in_array($response,['yes','no','maybe'],true))fail('Ongeldig antwoord.');$adults=(int)($_POST['adults']??0);$children=(int)($_POST['children']??0);if($response==='no')$adults=$children=0;elseif($adults<0||$children<0||$adults+$children<1||$adults+$children>50)fail('Vul een geldig aantal personen in.');q('INSERT INTO family_event_rsvps(event_id,member_id,response,adults,children) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE response=VALUES(response),adults=VALUES(adults),children=VALUES(children)',[$id,$me['id'],$response,$adults,$children]);}
 familyExtrasGo('events','Opgeslagen.');
}
function familyStandalonePhoto($p): void {
 echo '<section class="card"><h2>Profielfoto</h2><form method="post" enctype="multipart/form-data">';
 fields('family_photo_save');
 echo '<input type="hidden" name="id" value="'.(int)$p['id'].'">';
 familyPhotoInput($p);
 echo '<button>Profielfoto opslaan</button></form></section>';
}
function familyProfilePage($me): void {
 familyExtrasFlash();echo '<h1>Mijn profiel</h1>';if(!$me['must_change'])echo '<section class="card"><h2>Onze familie-app</h2><button type="button" id="install-app" hidden>Installeer familiehuis</button><p id="install-help" class="install-help">Op iPhone: open in Safari, tik op Delen en kies Zet op beginscherm. Op Android of desktop: kies Installeren in het browsermenu indien beschikbaar.</p></section>';
 if(!$me['must_change']){$p=q('SELECT * FROM family_people WHERE account_id=? AND archived=0',[$me['id']])->fetch();if($p){echo '<section class="card"><h2>Mijn contactgegevens</h2><p class="muted">Je contactmailadres is niet hetzelfde als je loginadres. Aanmelden blijft via '.h($me['email']).'.</p><form method="post" enctype="multipart/form-data">';fields('family_contact_save');echo '<input type="hidden" name="id" value="'.(int)$p['id'].'"><div class="extras-fields">';familyContactInputs($p);echo '</div><label>Gezin aanvragen<select name="family">';families($me['requested_family_id']??$me['family_id']);echo '</select></label>';echo '<button>Opslaan</button></form></section>';familyStandalonePhoto($p);
 $children=q('SELECT c.* FROM family_parent_links l JOIN family_people c ON c.id=l.child_id WHERE l.parent_id=? AND c.archived=0 AND c.deceased=0 ORDER BY c.birthday',[$p['id']])->fetchAll();$children=array_filter($children,fn($c)=>familyCanEditChild($me,$c));if($children){echo '<h2>Mijn minderjarige kinderen</h2>';foreach($children as $c){echo '<details class="card"><summary>'.h($c['name']).'</summary><form method="post" enctype="multipart/form-data">';fields('family_contact_save');echo '<input type="hidden" name="id" value="'.(int)$c['id'].'"><div class="extras-fields">';familyContactInputs($c);echo '</div>';echo '<button>Profiel bewaren</button></form>';familyStandalonePhoto($c);echo '</details>';}}}}
 echo '<section class="card"><h2>Wachtwoord wijzigen</h2><form method="post">';fields('password');echo '<label>Huidig wachtwoord<input name="current" type="password" autocomplete="current-password" required></label><label>Nieuw wachtwoord (min. 12 tekens)<input name="password" type="password" autocomplete="new-password" minlength="12" required></label><button>Wijzigen</button></form></section>';
}
function familyContactValue(string $kind,string $value): string {
 if(in_array($kind,['email','secondary_email'],true) && filter_var($value,FILTER_VALIDATE_EMAIL))return '<a href="mailto:'.h($value).'">'.h($value).'</a>';
 if($kind!=='phone')return h($value);
 $number=preg_replace('/[\s().\/-]+/','',trim($value));
 if(str_starts_with($number,'00'))$number='+'.substr($number,2);
 if(!preg_match('/^\+?\d{7,15}$/D',$number))return h($value);
 if(str_starts_with($number,'0'))$international='32'.substr($number,1);elseif(str_starts_with($number,'+'))$international=substr($number,1);else $international='';
 $html='<details class="family-phone"><summary>'.h($value).'</summary><div class="family-contact-actions"><a class="action-link" href="tel:'.h($number).'">Bellen</a>';
 if($international!=='')$html.='<a class="action-link" href="https://wa.me/'.h($international).'" target="_blank" rel="noopener noreferrer">WhatsApp</a>';
 return $html.'</div></details>';
}
function familyDirectoryPage(): void {
 echo '<h1>Onze familie</h1><section class="card family-privacy-note"><h2>Privacy &amp; vertrouwelijkheid</h2><p>Deze website is uitsluitend bedoeld voor de familie Desmet – Van Wambeke. Alle persoonsgegevens, contactgegevens, foto’s, berichten en andere informatie zijn vertrouwelijk en enkel bestemd voor privégebruik binnen onze familie.</p><p>Het is niet toegestaan deze informatie door te geven aan derden, openbaar te maken of voor commerciële doeleinden te gebruiken. Respecteer de privacy van alle familieleden en deel links uitsluitend binnen de familie. Wij respecteren de privacybeginselen van de AVG (GDPR). Neem bij vragen, onjuiste gegevens of verzoeken tot verwijdering contact op met een beheerder.</p></section>';$type=(string)($_GET['type']??'');$types=q("SELECT DISTINCT TRIM(person_type) AS type FROM family_people WHERE archived=0 AND person_type IS NOT NULL AND TRIM(person_type)<>'' ORDER BY type")->fetchAll(PDO::FETCH_COLUMN);echo '<section class="card"><form method="get" class="community-inline"><input type="hidden" name="page" value="family"><label>Type<select name="type"><option value="">Alle types</option>';foreach($types as $t)echo '<option value="'.h($t).'" '.($type===$t?'selected':'').'>'.h($t).'</option>';echo '<option value="__none" '.($type==='__none'?'selected':'').'>Geen type opgegeven</option></select></label><button>Filteren</button></form></section><div class="dashboard">';$rows=q("SELECT p.id,p.account_id,p.name,p.person_type,p.birthday,p.deceased,p.death_date,p.phone,p.email,p.secondary_email,p.address,(f.person_id IS NOT NULL OR m.photo IS NOT NULL) AS has_photo,(SELECT GROUP_CONCAT(g.name ORDER BY g.name SEPARATOR ' · ') FROM family_memberships fm JOIN families g ON g.id=fm.family_id WHERE fm.person_id=p.id) AS family FROM family_people p LEFT JOIN members m ON m.id=p.account_id LEFT JOIN family_person_photos f ON f.person_id=p.id WHERE p.archived=0 ORDER BY p.name,p.id")->fetchAll();if($type!=='')$rows=array_values(array_filter($rows,fn($p)=>$type==='__none'?trim((string)$p['person_type'])==='':trim((string)$p['person_type'])===$type));if(!$rows)echo '<section class="card">Geen familieleden met dit type.</section>';
 foreach($rows as $p){echo '<section class="card extras-person"><div class="person">';if($p['has_photo'])echo '<img src="'.h(familyPhotoUrl($p)).'" alt="">';else echo '<span class="avatar">'.h(preg_split('//u',$p['name'],-1,PREG_SPLIT_NO_EMPTY)[0]??'?').'</span>';echo '<div><h2>'.($p['deceased']?'† ':'').h($p['name']).'</h2><p>'.h($p['family']??'Nog geen gezin').'</p><p>'.h(familyLifeLabel($p)).'</p>';if($p['birthday'])echo '<p>'.h(date('d/m/Y',strtotime($p['birthday']))).'</p>';echo '</div></div><details><summary>Contactgegevens</summary>';foreach(['phone'=>'Telefoon','email'=>'Primair mailadres','secondary_email'=>'Secundair mailadres','address'=>'Adres'] as $k=>$label)if($p[$k])echo '<div class="family-contact-value"><strong>'.h($label).': </strong>'.familyContactValue($k,(string)$p[$k]).'</div>';echo '</details></section>';}echo '</div>';
}
function familyEventForm($e=[]): void {
 echo '<form method="post">';fields('event_save');echo '<input type="hidden" name="id" value="'.(int)($e['id']??0).'"><label>Titel<input name="title" maxlength="160" required value="'.h($e['title']??'').'"></label><div class="extras-fields"><label>Begint op<input type="datetime-local" name="starts_at" required value="'.h(isset($e['starts_at'])?date('Y-m-d\\TH:i',strtotime($e['starts_at'])):'').'"></label><label>Eindigt op (optioneel)<input type="datetime-local" name="ends_at" value="'.h(!empty($e['ends_at'])?date('Y-m-d\\TH:i',strtotime($e['ends_at'])):'').'"></label></div><label>Locatie<input name="location" maxlength="250" value="'.h($e['location']??'').'"></label><label>Omschrijving<textarea name="description" rows="4">'.h($e['description']??'').'</textarea></label><button>'.($e?'Wijziging bewaren':'Activiteit aanmaken').'</button></form>';
}
function familyEventsPage($me): void {
 familyExtrasFlash();echo '<h1>Familieactiviteiten</h1><p><a href="?page=calendar">Bekijk activiteiten- en verjaardagskalender →</a></p><section class="card"><details><summary>Nieuwe activiteit</summary>';familyEventForm();echo '</details></section>';
 $events=q('SELECT e.*,m.name AS author FROM family_events e LEFT JOIN members m ON m.id=e.author_id WHERE (e.approval_status=\'approved\' OR e.author_id=? OR ?=1) ORDER BY e.cancelled, e.starts_at>=NOW() DESC,e.starts_at ASC',[$me['id'],$me['role']==='admin'?1:0])->fetchAll();
 if(!$events)echo '<section class="card"><p>Nog geen activiteiten. Plan het volgende familiefeest!</p></section>';
 $rejected=array_filter($events,fn($e)=>$e['approval_status']==='rejected');
 foreach([array_filter($events,fn($e)=>$e['approval_status']!=='rejected'),$rejected] as $groupIndex=>$group){
 if(!$group)continue;
 if($groupIndex)echo '<details class="card rejected-events"><summary>Afgewezen activiteiten ('.count($group).')</summary>';
 foreach($group as $e){$id=(int)$e['id'];$r=q('SELECT r.*,m.name FROM family_event_rsvps r JOIN members m ON m.id=r.member_id WHERE r.event_id=? ORDER BY m.name',[$id])->fetchAll();$mine=null;$a=0;$c=0;$maybe=0;$no=0;foreach($r as $v){if((int)$v['member_id']===(int)$me['id'])$mine=$v;if($v['response']==='yes'){$a+=(int)$v['adults'];$c+=(int)$v['children'];}elseif($v['response']==='maybe')$maybe++;else $no++;}
 echo '<section class="card" id="event-'.$id.'"><h2>'.h($e['title']).($e['cancelled']?' · Geannuleerd':'').($e['approval_status']==='pending'?' · Wacht op goedkeuring':($e['approval_status']==='rejected'?' · Afgewezen':'')).'</h2><p><strong>📅 '.h(date('d/m/Y · H:i',strtotime($e['starts_at']))).'</strong>'.($e['ends_at']?' – '.h(date('d/m/Y · H:i',strtotime($e['ends_at']))):'').'</p><p>📍 '.h($e['location']?:'Locatie volgt').'</p><p class="community-body">'.h($e['description']).'</p><p class="muted">Georganiseerd door '.h($e['author']??'familielid').'</p><p><strong>'.$a.' volwassenen · '.$c.' kinderen aanwezig</strong> · '.$maybe.' misschien · '.$no.' afwezig</p>';
 if(!$e['cancelled']&&$e['approval_status']==='approved')echo '<p><a href="?page=event_ics&amp;id='.$id.'">Toevoegen aan mijn agenda (.ics) →</a></p>';
 if(!$e['cancelled']&&$e['approval_status']==='approved'&&strtotime($e['ends_at']?:$e['starts_at'])>=time()){echo '<form method="post">';fields('event_rsvp');echo '<input type="hidden" name="id" value="'.$id.'"><label>Mijn antwoord<select name="response">';foreach(['yes'=>'Ik kom','maybe'=>'Misschien','no'=>'Ik kom niet'] as $k=>$label)echo '<option value="'.$k.'" '.(($mine['response']??'')===$k?'selected':'').'>'.h($label).'</option>';echo '</select></label><div class="extras-fields"><label>Volwassenen (inclusief jezelf)<input name="adults" type="number" min="0" max="50" value="'.h($mine['adults']??1).'"></label><label>Kinderen<input name="children" type="number" min="0" max="50" value="'.h($mine['children']??0).'"></label></div><button>Antwoord bewaren</button></form>';}
 if(communityOwner($me,$e)){echo '<details><summary>Deelnemers en beheer</summary>';foreach($r as $v)echo '<div class="line"><span>'.h($v['name']).'</span><span>'.h(['yes'=>'Aanwezig','no'=>'Afwezig','maybe'=>'Misschien'][$v['response']]??'').' · '.(int)$v['adults'].' volw. · '.(int)$v['children'].' kind</span></div>';familyEventForm($e);echo '<form method="post">';fields('event_cancel');echo '<input type="hidden" name="id" value="'.$id.'"><button class="secondary">'.($e['cancelled']?'Activiteit herstellen':'Activiteit annuleren').'</button></form></details>';}echo '</section>';
 }
 if($groupIndex)echo '</details>';
 }
}
function familyCalendarBirthdays(): array {return q('SELECT id,name,birthday,deceased,death_date FROM family_people WHERE archived=0 AND birthday IS NOT NULL')->fetchAll();}
function familyBirthdayAge($p,$year): string {if(!$p['deceased'])return ($year-(int)substr($p['birthday'],0,4)).' jaar';if(!$p['death_date'])return 'Leeftijd onbekend';return (new DateTimeImmutable($p['birthday']))->diff(new DateTimeImmutable($p['death_date']))->y.' jaar bij overlijden';}
function familyCalendarPage(): void {
 $year=(int)($_GET['year']??date('Y'));if($year<1900||$year>2200)$year=(int)date('Y');$months=['Januari','Februari','Maart','April','Mei','Juni','Juli','Augustus','September','Oktober','November','December'];$rows=[];foreach(familyCalendarBirthdays() as $p)if((int)substr($p['birthday'],0,4)<=$year)$rows[(int)substr($p['birthday'],5,2)][]=['day'=>(int)substr($p['birthday'],8),'text'=>($p['deceased']?'† ':'🎂 ').$p['name'].' · '.familyBirthdayAge($p,$year),'link'=>''];foreach(q('SELECT id,title,starts_at FROM family_events WHERE cancelled=0 AND approval_status=\'approved\' AND starts_at>=? AND starts_at<?',[$year.'-01-01',($year+1).'-01-01']) as $e)$rows[(int)date('n',strtotime($e['starts_at']))][]=['day'=>(int)date('j',strtotime($e['starts_at'])),'text'=>'📅 '.date('H:i',strtotime($e['starts_at'])).' · '.$e['title'],'link'=>'?page=events#event-'.$e['id']];
 echo '<h1>Familiekalender '.$year.'</h1><p><a href="?page=calendar&amp;year='.($year-1).'">← Vorig jaar</a> · <a href="?page=calendar&amp;year='.($year+1).'">Volgend jaar →</a> · <a href="?page=events">Activiteiten</a></p><div class="calendar-grid">';foreach($months as $i=>$month){echo '<section class="card"><h2>'.h($month).'</h2>';$list=$rows[$i+1]??[];usort($list,fn($a,$b)=>$a['day']<=>$b['day']);foreach($list as $p)echo '<div class="line"><span>'.$p['day'].' · '.($p['link']?'<a href="'.h($p['link']).'">'.h($p['text']).'</a>':h($p['text'])).'</span></div>';if(!$list)echo '<p class="muted">Geen activiteiten</p>';echo '</section>';}echo '</div>';
}
function familyDashboardEvents(): void {echo '<section class="card"><h2>📅 Familieactiviteiten</h2>'; $events=q('SELECT id,title,starts_at FROM family_events WHERE cancelled=0 AND approval_status=\'approved\' AND starts_at>=NOW() ORDER BY starts_at LIMIT 3')->fetchAll();foreach($events as $e)echo '<div class="line"><a href="?page=events#event-'.(int)$e['id'].'">'.h($e['title']).'</a><span>'.h(date('d/m/Y · H:i',strtotime($e['starts_at']))).'</span></div>';if(!$events)echo '<p class="muted">Nog geen geplande activiteiten.</p>';echo '<a class="action-link" href="?page=events">Alle activiteiten →</a></section>';}
