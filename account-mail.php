<?php
function accountMailSchema(): void {
 q("CREATE TABLE IF NOT EXISTS family_invite_mail_log(id INT AUTO_INCREMENT PRIMARY KEY,person_id INT NOT NULL,address VARCHAR(254) NOT NULL,accepted TINYINT NOT NULL,created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,INDEX(person_id,created_at)) ENGINE=InnoDB");
 q("CREATE TABLE IF NOT EXISTS family_password_resets(token_hash CHAR(64) PRIMARY KEY,member_id INT NOT NULL,expires_epoch BIGINT NOT NULL,INDEX(member_id),FOREIGN KEY(member_id) REFERENCES members(id) ON DELETE CASCADE) ENGINE=InnoDB");
 q("CREATE TABLE IF NOT EXISTS family_reset_attempts(id INT AUTO_INCREMENT PRIMARY KEY,ip_hash CHAR(64) NOT NULL,email_hash CHAR(64) NOT NULL,created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,INDEX(ip_hash,created_at),INDEX(email_hash,created_at)) ENGINE=InnoDB");
}
function accountMailText(): array {
 return ['Welkom op onze familiewebsite!',"Dag [voornaam],\n\nWe hebben iets nieuws voor onze familie Desmet – Van Wambeke: een eigen, besloten familiewebsite!\n\nHet is een plek waar we allemaal verbonden kunnen blijven, familienieuwtjes en foto's kunnen delen, verjaardagen terugvinden en onze stamboom ontdekken.\n\nVia onderstaande persoonlijke link kan je jouw account activeren en zelf een wachtwoord kiezen:\n[link]\n\nDe link is 7 dagen geldig en is enkel voor jou bedoeld. Na het activeren kan je je eigen gegevens en profielfoto aanvullen. Als je 'Onthoud mij' aanvinkt, hoef je niet telkens opnieuw in te loggen (maximaal 90 dagen).\n\nDe website is uitsluitend voor onze familie toegankelijk. Heb je vragen of lukt het aanmelden niet? Laat me gerust iets weten.\n\nVeel plezier en tot binnenkort!\n\nThomas"];
}
function accountMailLink($page,$code): string {return 'https://desmetvanwambeke.woodsmid.be/?page='.$page.'&code='.$code;}
function accountMailRender($body,$p,$link): string {$first=trim((string)($p['first_name']??''));if(!$first)$first=explode(' ',trim($p['name']))[0];return strtr($body,['[voornaam]'=>$first,'[naam]'=>$p['name'],'[link]'=>$link]);}
function accountMailFrom(): string {global $config;$from=trim((string)($config['mail_from']??'info@woodsmid.be'));return filter_var($from,FILTER_VALIDATE_EMAIL)?$from:'';}
function accountMailSend($to,$subject,$body): bool {
 $from=accountMailFrom();if(!$from||!filter_var($to,FILTER_VALIDATE_EMAIL)||preg_match('/[\r\n]/',$subject)||!function_exists('mail'))return false;
 try{return @mail($to,'=?UTF-8?B?'.base64_encode($subject).'?=',$body,['From'=>'Desmet - Van Wambeke <'.$from.'>','Reply-To'=>$from,'MIME-Version'=>'1.0','Content-Type'=>'text/plain; charset=UTF-8','Content-Transfer-Encoding'=>'8bit']);}catch(Throwable $e){return false;}
}
function accountInvitePeople(): array {
 $used=[];foreach(q('SELECT email FROM members') as $m)$used[strtolower(trim($m['email']))]=true;
 $rows=q('SELECT p.id,p.name,p.first_name,p.email,p.account_id,p.deceased,p.pending_role,m.active,m.must_change,(SELECT MAX(expires_epoch) FROM family_invites i WHERE i.person_id=p.id) AS invite_expiry,(SELECT MAX(created_at) FROM family_invite_mail_log l WHERE l.person_id=p.id AND l.accepted=1) AS sent_at,(SELECT accepted FROM family_invite_mail_log l WHERE l.person_id=p.id ORDER BY id DESC LIMIT 1) AS last_result FROM family_people p LEFT JOIN members m ON m.id=p.account_id WHERE p.archived=0 ORDER BY p.name,p.id')->fetchAll();
 $counts=[];foreach($rows as $p){$e=strtolower(trim((string)$p['email']));if(!$p['account_id']&&filter_var($e,FILTER_VALIDATE_EMAIL))$counts[$e]=($counts[$e]??0)+1;}
 foreach($rows as &$p){$e=strtolower(trim((string)$p['email']));$p['email']=$e;$eligible=false;
 if($p['deceased'])$status='Overleden – niet uitnodigen';
 elseif($p['account_id'])$status=!$p['active']?'Account geblokkeerd':($p['must_change']?'Wachtwoord instellen':'Account actief');
 elseif(!filter_var($e,FILTER_VALIDATE_EMAIL))$status='Geen geldig mailadres';
 elseif(isset($used[$e])||($counts[$e]??0)>1)$status='Dubbel mailadres – controleer';
 else{$eligible=true;if($p['last_result']!==null&&!(int)$p['last_result'])$status='Laatste verzending mislukt';elseif($p['invite_expiry']&&$p['invite_expiry']>time())$status=$p['sent_at']?'Uitnodiging aangeboden':'Link voorbereid';elseif($p['invite_expiry'])$status='Link verlopen';else $status='Nog niet uitgenodigd';}
 $p['eligible']=$eligible;$p['status']=$status;
 }unset($p);return $rows;
}
function accountMailNotice($page,$text): never {$_SESSION['account_mail_notice']=$text;go($page);}
function accountMailActions($me,$action): void {
 if(!in_array($action,['invite_preview_mail','invite_send_mail','invite_test_mail','invite_cancel_mail','forgot_request','forgot_accept'],true))return;
 global $db;
 if($action==='forgot_request'){
  if($me)go('profile');$email=strtolower(trim((string)($_POST['email']??'')));$ip=hash('sha256',$_SERVER['REMOTE_ADDR']??'');$eh=hash('sha256',$email);
  q('DELETE FROM family_reset_attempts WHERE created_at < NOW()-INTERVAL 1 DAY');$recent=(int)q('SELECT COUNT(*) FROM family_reset_attempts WHERE (ip_hash=? OR email_hash=?) AND created_at>NOW()-INTERVAL 15 MINUTE',[$ip,$eh])->fetchColumn();
  if($recent<5){q('INSERT INTO family_reset_attempts(ip_hash,email_hash) VALUES(?,?)',[$ip,$eh]);if(filter_var($email,FILTER_VALIDATE_EMAIL)&&($u=q('SELECT id,email FROM members WHERE email=? AND active=1',[$email])->fetch())){
   $code=token();$hash=hash('sha256',$code);q('INSERT INTO family_password_resets VALUES(?,?,?)',[$hash,$u['id'],time()+3600]);
   $ok=accountMailSend($u['email'],'Wachtwoord opnieuw instellen',"Dag,\n\nJe vroeg een nieuw wachtwoord aan voor onze familiewebsite. Gebruik onderstaande persoonlijke link binnen één uur:\n".accountMailLink('forgot_reset',$code)."\n\nHeb je dit niet aangevraagd? Negeer deze mail.\n\nOns familiehuis");
   if($ok)q('DELETE FROM family_password_resets WHERE member_id=? AND token_hash<>?',[$u['id'],$hash]);else q('DELETE FROM family_password_resets WHERE token_hash=?',[$hash]);
  }}
  accountMailNotice('forgot','Als dit e-mailadres bij een actief account hoort, ontvang je een herstelmail. Controleer ook je spamfolder.');
 }
 if($action==='forgot_accept'){
  if($me)go('profile');$code=(string)($_POST['code']??'');$pw=(string)($_POST['password']??'');if(!preg_match('/^[a-f0-9]{64}$/D',$code)||strlen($pw)<12||strlen($pw)>72||$pw!==($_POST['password_confirm']??''))fail('Ongeldige herstelcode of wachtwoorden komen niet overeen (minimaal 12 tekens).');
  $db->beginTransaction();try{$r=q('SELECT member_id FROM family_password_resets WHERE token_hash=? AND expires_epoch>? FOR UPDATE',[hash('sha256',$code),time()])->fetch();if(!$r||!q('SELECT id FROM members WHERE id=? AND active=1 FOR UPDATE',[$r['member_id']])->fetch())throw new RuntimeException();q('UPDATE members SET password_hash=?,must_change=0,auth_version=auth_version+1 WHERE id=?',[password_hash($pw,PASSWORD_DEFAULT),$r['member_id']]);q('DELETE FROM remember_tokens WHERE member_id=?',[$r['member_id']]);q('DELETE FROM family_password_resets WHERE member_id=?',[$r['member_id']]);$db->commit();}catch(Throwable $e){if($db->inTransaction())$db->rollBack();fail('Deze herstellink is verlopen of ongeldig. Vraag een nieuwe aan.');}cookie('',time()-3600);accountMailNotice('login','Je wachtwoord is aangepast. Meld je opnieuw aan.');
 }
 phaseAdmin($me);
 if($action==='invite_cancel_mail'){unset($_SESSION['invite_mail_preview']);accountMailNotice('invitations','Voorbereiding geannuleerd. Er is niets verstuurd.');}
 if($action==='invite_preview_mail'){
  $subject=trim((string)($_POST['subject']??''));$body=trim((string)($_POST['body']??''));if(!$subject||strlen($subject)>180||preg_match('/[\r\n]/',$subject)||!str_contains($body,'[link]')||strlen($body)>12000)accountMailNotice('invitations','Controleer onderwerp en tekst. De tekst moet [link] bevatten.');
  $ids=array_unique(array_map('intval',(array)($_POST['people']??[])));if(isset($_POST['single']))$ids=[(int)$_POST['single']];
  $eligible=[];foreach(accountInvitePeople() as $p)if($p['eligible']&&in_array((int)$p['id'],$ids,true))$eligible[]=['id'=>(int)$p['id'],'email'=>$p['email'],'name'=>$p['name'],'first_name'=>$p['first_name']];
  if(!$eligible)accountMailNotice('invitations','Selecteer minstens één familielid met een geldig uniek mailadres.');
  $_SESSION['invite_mail_preview']=['subject'=>$subject,'body'=>$body,'people'=>$eligible,'nonce'=>token(),'expires'=>time()+1800];go('invitations');
 }
 if($action==='invite_test_mail'){
  if(!isset($_POST['confirm_test']))accountMailNotice('invitations','Bevestig eerst de testmail.');[$subject,$body]=accountMailText();$preview=$_SESSION['invite_mail_preview']??null;if($preview){$subject=$preview['subject'];$body=$preview['body'];}
  $ok=accountMailSend($me['email'],'[TEST] '.$subject,accountMailRender($body,$me,'https://desmetvanwambeke.woodsmid.be/')."\n\nTESTMAIL – dit is geen activatielink. Er is niemand uitgenodigd.");
  accountMailNotice('invitations',$ok?'Testmail aangeboden aan de mailserver. Controleer je inbox en spam.':'Testmail kon niet aan de mailserver worden aangeboden. Controleer de mailinstellingen.');
 }
 if($action==='invite_send_mail'){
  $preview=$_SESSION['invite_mail_preview']??null;if(!$preview||$preview['expires']<time()||!hash_equals($preview['nonce'],(string)($_POST['nonce']??''))||!isset($_POST['confirm_send']))accountMailNotice('invitations','De voorbereiding is verlopen of verzending is niet bevestigd.');
  unset($_SESSION['invite_mail_preview']);$eligible=[];foreach(accountInvitePeople() as $p)if($p['eligible'])$eligible[(int)$p['id']]=$p;
  $ok=0;$failed=0;$skip=0;foreach($preview['people'] as $p){if(!isset($eligible[$p['id']])||$eligible[$p['id']]['email']!==$p['email']){$skip++;continue;}
   $code=token();$hash=hash('sha256',$code);q('INSERT INTO family_invites VALUES(?,?,?,?)',[$hash,$p['id'],$p['email'],time()+7*86400]);
   $accepted=accountMailSend($p['email'],$preview['subject'],accountMailRender($preview['body'],$p,accountMailLink('invite',$code)));
   if($accepted){q('DELETE FROM family_invites WHERE person_id=? AND token_hash<>?',[$p['id'],$hash]);$ok++;}else{q('DELETE FROM family_invites WHERE token_hash=?',[$hash]);$failed++;}
   q('INSERT INTO family_invite_mail_log(person_id,address,accepted) VALUES(?,?,?)',[$p['id'],$p['email'],$accepted?1:0]);
  }
  accountMailNotice('invitations',"$ok mails aangeboden aan de mailserver, $failed mislukt, $skip overgeslagen. Aanbieden is geen garantie op bezorging.");
 }
}
function accountMailFlash(): void {if(isset($_SESSION['account_mail_notice'])){echo '<p class="card" role="status">'.h($_SESSION['account_mail_notice']).'</p>';unset($_SESSION['account_mail_notice']);}}
function accountMailPage($me): void {
 phaseAdmin($me);accountMailFlash();$rows=accountInvitePeople();$eligible=array_filter($rows,fn($p)=>$p['eligible']);$active=array_filter($rows,fn($p)=>$p['account_id']&&$p['active']&&!$p['must_change']);
 [$subject,$body]=accountMailText();$preview=$_SESSION['invite_mail_preview']??null;if($preview&&$preview['expires']<time()){unset($_SESSION['invite_mail_preview']);$preview=null;}if($preview){$subject=$preview['subject'];$body=$preview['body'];}
 echo '<h1>Familie uitnodigen</h1><p>Iedereen krijgt een afzonderlijke persoonlijke uitnodigingslink. Voorbereiden verstuurt niets. Je bevestigt verzending pas na de controle.</p><section class="card"><h2>Overzicht accounts</h2><div class="line"><span>Account actief</span><strong>'.count($active).'</strong></div><div class="line"><span>Beschikbaar voor uitnodiging</span><strong>'.count($eligible).'</strong></div><div class="line"><span>Familieprofielen</span><strong>'.count($rows).'</strong></div><p class="muted">Afzender: '.h(accountMailFrom()).'. Bezorging hangt af van de mailserver.</p></section>';
 if($preview){echo '<section class="card"><h2>Verzending voorbereiden · '.count($preview['people']).' ontvanger(s)</h2><p><strong>Onderwerp:</strong> '.h($subject).'</p><p class="community-body">'.h(accountMailRender($body,$preview['people'][0],'[persoonlijke link – wordt bij verzending aangemaakt]')).'</p><details><summary>Alle ontvangers bekijken</summary>';foreach($preview['people'] as $p)echo '<div class="line"><span>'.h($p['name']).'</span><span>'.h($p['email']).'</span></div>';echo '</details><form method="post">';fields('invite_send_mail');echo '<input type="hidden" name="nonce" value="'.h($preview['nonce']).'"><label class="check"><input type="checkbox" name="confirm_send" required> Ik wil deze '.count($preview['people']).' afzonderlijke mails nu echt versturen.</label><button>Uitnodigingen versturen</button></form><form method="post">';fields('invite_cancel_mail');echo '<button class="secondary">Voorbereiding annuleren</button></form></section>';}
 echo '<section class="card"><h2>Testmail naar mezelf</h2><p>Stuur alleen naar je eigen loginadres ('.h($me['email']).'). Deze testmail bevat geen geldige uitnodigingslink en activeert niemand.</p><form method="post">';fields('invite_test_mail');echo '<label class="check"><input type="checkbox" name="confirm_test" required> Verstuur één testmail naar mij.</label><button>Testmail versturen</button></form></section>';
 echo '<section class="card"><h2>Uitnodiging opstellen</h2><form method="post" id="invite-form">';fields('invite_preview_mail');echo '<label>Onderwerp<input name="subject" maxlength="180" required value="'.h($subject).'"></label><label>Mailtekst<textarea name="body" rows="14" required>'.h($body).'</textarea></label><p class="muted">[voornaam], [naam] en [link] worden persoonlijk ingevuld. De link is zeven dagen geldig.</p><div class="community-inline"><button type="button" id="invite-select-all" class="secondary">Iedereen selecteren</button><button type="button" id="invite-select-none" class="secondary">Selectie wissen</button></div><div class="table-scroll"><table><thead><tr><th>Selectie</th><th>Naam</th><th>Mailadres</th><th>Status</th><th>Individueel</th></tr></thead><tbody>';
 foreach($rows as $p){echo '<tr><td>';if($p['eligible'])echo '<input type="checkbox" name="people[]" value="'.(int)$p['id'].'" aria-label="Selecteer '.h($p['name']).'">';echo '</td><td>'.h($p['name']).'</td><td>'.h($p['email']?:'—').'</td><td>'.h($p['status']).'</td><td>';if($p['eligible'])echo '<button name="single" value="'.(int)$p['id'].'" class="secondary">Voorbereiden</button>';echo '</td></tr>';}echo '</tbody></table></div><button>Geselecteerde uitnodigingen voorbereiden</button></form></section>';
}
