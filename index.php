<?php
declare(strict_types=1);
date_default_timezone_set('Europe/Brussels');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Strict-Transport-Security: max-age=31536000');
header('Permissions-Policy: microphone=(), geolocation=(), camera=(self)');
header("Content-Security-Policy: default-src 'self'; img-src 'self' blob:; style-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'; object-src 'none'");
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
ini_set('session.use_strict_mode','1');
session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Lax']);
session_start();
function h($v): string{return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
function go($p='home'): never {header('Location: ?page='.rawurlencode($p),true,303);exit;}
function token(): string{return bin2hex(random_bytes(32));}
// Keep form tokens stable across restoration of the same remembered login.
function familyRememberCsrf(string $secret): string{return hash_hmac('sha256','family-form-csrf-v1',$secret);}
function cookie($v,$expiry): void {setcookie('family_remember',$v,['expires'=>$expiry,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Lax']);}
function fail($s): never {http_response_code(400);exit(h($s));}
$themes=['home'=>'Ons familiehuis','album'=>'Het familiealbum','modern'=>'Modern familieportaal','roots'=>'Onze familiewortels','together'=>'Samen'];
$configFile=dirname(__DIR__).'/family-private/config.php';
try {
 if(!is_file($configFile))throw new RuntimeException();
 $config=require $configFile;
 $db=new PDO($config['dsn'],$config['user'],$config['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
} catch(Throwable $e){http_response_code(503);echo '<!doctype html><html lang="nl"><meta charset="utf-8"><meta name="viewport" content="width=device-width"><link rel="stylesheet" href="style.css?v=20261209-1"><main class="shell"><section class="card"><h1>Ons familiehuis</h1><p>De besloten familiewebsite wordt voorbereid. Binnenkort kan je aanmelden.</p></section></main>';exit;}
function q($sql,$args=[]){global $db;$s=$db->prepare($sql);$s->execute($args);return $s;}
// One-time provisioning requires a private server-side file; no public setup form.
$bootstrap=dirname(__DIR__).'/family-private/bootstrap.php';
if(is_file($bootstrap) && (int)q("SELECT COUNT(*) FROM members")->fetchColumn()===0){
 if((int)q("SELECT GET_LOCK('dvw_initial_admin',5)")->fetchColumn()===1){
  try {
   if(is_file($bootstrap) && (int)q("SELECT COUNT(*) FROM members")->fetchColumn()===0){
    $b=require $bootstrap;
    if(is_array($b) && filter_var($b['email']??'',FILTER_VALIDATE_EMAIL) && is_string($b['password']??null) && strlen($b['password'])>=12 && strlen($b['password'])<=72 && $b['password']!=='KIES_EEN_UNIEK_TIJDELIJK_WACHTWOORD'){
     q("INSERT INTO members(name,email,password_hash,role,must_change) VALUES(?,?,?,'admin',1)",[$b['name']??'Beheerder',strtolower(trim($b['email'])),password_hash($b['password'],PASSWORD_DEFAULT)]);
     @unlink($bootstrap);
    }
   }
  } finally {q("SELECT RELEASE_LOCK('dvw_initial_admin')");}
 }
}
require __DIR__.'/phase23.php';
phaseSchema();
require __DIR__.'/connections.php';
connectionsSchema();
require __DIR__.'/community.php';
communitySchema();
require __DIR__.'/account-mail.php';
accountMailSchema();
require __DIR__.'/family-extras.php';
familyExtrasSchema();
require __DIR__.'/family-social.php';
socialSchema();
require __DIR__.'/family-push.php';
pushSchema();
require __DIR__.'/family-backup.php';
require __DIR__.'/family-security.php';
familySecuritySchema();
require __DIR__.'/family-passkeys.php';
if(PHP_SAPI==='cli' && in_array('--family-push',$argv??[],true)){
 try { pushRun(); } finally { umask(0077); familyDailyBackup($db); }
 exit;
}

function familySignIn($u): void {
    if(isset($_COOKIE['family_remember']))q('DELETE FROM remember_tokens WHERE token_hash=?',[hash('sha256',$_COOKIE['family_remember'])]);cookie('',time()-3600);session_regenerate_id(true);$_SESSION['csrf']=token();$_SESSION['uid']=$u['id'];$_SESSION['version']=$u['auth_version'];$_SESSION['until']=time()+86400*($u['must_change']?1:(!empty($_POST['remember'])?90:1));
    if(!empty($_POST['remember'])&&!$u['must_change']){$t=token();q('INSERT INTO remember_tokens(member_id,token_hash,auth_version,expires_at,expires_epoch) VALUES(?,?,?,?,?)',[$u['id'],hash('sha256',$t),$u['auth_version'],date('Y-m-d H:i:s',$_SESSION['until']),$_SESSION['until']]);cookie($t,$_SESSION['until']);$_SESSION['csrf']=familyRememberCsrf($t);}
    socialFirstLogin($u);
}
function user($id){return q('SELECT * FROM members WHERE id=? AND active=1',[$id])->fetch();}
$me=null;
if(isset($_SESSION['uid'],$_SESSION['until']) && $_SESSION['until']>=time()){
 $me=user($_SESSION['uid']);if($me && (int)$me['auth_version']!==(int)($_SESSION['version']??0))$me=null;
}
if(!$me && preg_match('/^[a-f0-9]{64}$/D',$_COOKIE['family_remember']??'')){
 $hash=hash('sha256',$_COOKIE['family_remember']);
 $r=q('SELECT * FROM remember_tokens WHERE token_hash=? AND expires_epoch>?',[$hash,time()])->fetch();
 if($r && ($u=user($r['member_id'])) && (int)$u['auth_version']===(int)$r['auth_version']){
  session_regenerate_id(true);$_SESSION['uid']=$u['id'];$_SESSION['version']=$u['auth_version'];$_SESSION['until']=(int)$r['expires_epoch'];$_SESSION['csrf']=familyRememberCsrf($_COOKIE['family_remember']);$me=$u;
 }
}
if($me) familyTrackSession($me);
if(!$me){unset($_SESSION['uid'],$_SESSION['until'],$_SESSION['version']);}
$_SESSION['csrf']??=token();
$page=$_GET['page']??'home';$err='';
if(!$me && $page==='news' && isset($_GET['bericht']) && is_string($_GET['bericht']) && ctype_digit($_GET['bericht']) && (int)$_GET['bericht']>0) $_SESSION['shared_news']=(int)$_GET['bericht'];
function familySharedNews(): int {return (int)($_SESSION['shared_news']??0);}
function familyAfterLogin($u): never { if($u['must_change'])go('profile'); if($id=familySharedNews()){unset($_SESSION['shared_news']);header('Location: ?page=news&bericht='.$id,true,303);exit;} go('home');}
if($_SERVER['REQUEST_METHOD']==='POST'){
 if($me && !$_POST && !$_FILES && (int)($_SERVER['CONTENT_LENGTH']??0)>0)familyExtrasGo('profile','Het bestand is te groot voor de server. Kies een kleinere foto.');
 if(!is_string($_POST['csrf']??null))fail('Formuliergegevens onvolledig ontvangen (F01). Kopieer je tekst en probeer opnieuw zonder foto’s.');
 if(!hash_equals($_SESSION['csrf'],$_POST['csrf']))fail('Beveiligingstoken komt niet overeen (F02). Kopieer je tekst, vernieuw de pagina en probeer opnieuw.');
 $action=$_POST['action']??'';
 if($me && $me['must_change'] && !in_array($action,['password','logout'],true)) fail('Wijzig eerst je wachtwoord.');
 familyAuditAction($me,$action);
 passkeyAction($me,$action);
 pushActions($me,$action);
 socialActions($me,$action);
 familyExtrasActions($me,$action);
 accountMailActions($me,$action);
 communityActions($me,$action);
 connectionActions($me,$action);
 phaseActions($me,$action);
 if($action==='login'&&!$me){
  $email=strtolower(trim($_POST['email']??''));$ip=hash('sha256',$_SERVER['REMOTE_ADDR']??'');
  q('DELETE FROM login_attempts WHERE created_at < NOW()-INTERVAL 1 DAY');
  $count=q('SELECT COUNT(*) FROM login_attempts WHERE (ip_hash=? OR email_hash=?) AND created_at>NOW()-INTERVAL 15 MINUTE',[$ip,hash('sha256',$email)])->fetchColumn();
  if($count>=10){$err='Te veel pogingen. Probeer later opnieuw.';}
  else{
   q('INSERT INTO login_attempts(ip_hash,email_hash) VALUES(?,?)',[$ip,hash('sha256',$email)]);
   $u=q('SELECT * FROM members WHERE email=? AND active=1',[$email])->fetch();
   if($u && password_verify($_POST['password']??'',$u['password_hash'])){
    familySignIn($u);familyAfterLogin($u);
   } $err='E-mailadres of wachtwoord is onjuist.';
  }
 }elseif($me){
  if($action==='logout'){q('DELETE FROM family_sessions WHERE session_hash=?',[hash('sha256',session_id())]);if(isset($_COOKIE['family_remember']))q('DELETE FROM remember_tokens WHERE token_hash=?',[hash('sha256',$_COOKIE['family_remember'])]);cookie('',time()-3600);$_SESSION=[];session_destroy();go('login');}
  if($action==='password'){
   $pw=$_POST['password']??'';if(!password_verify($_POST['current']??'',$me['password_hash'])||strlen($pw)<12||strlen($pw)>72)$err='Controleer je huidige wachtwoord. Minstens 12 tekens voor het nieuwe.';
   else{q('UPDATE members SET password_hash=?,must_change=0,auth_version=auth_version+1 WHERE id=?',[password_hash($pw,PASSWORD_DEFAULT),$me['id']]);q('DELETE FROM remember_tokens WHERE member_id=?',[$me['id']]);q('DELETE FROM family_password_resets WHERE member_id=?',[$me['id']]);cookie('',time()-3600);$_SESSION['version']=(int)$me['auth_version']+1;$_SESSION['until']=time()+86400;familyAfterLogin(['must_change'=>false]);}
  }elseif($me['must_change']){go('profile');}
  elseif($action==='theme'){if(isset($themes[$_POST['theme']??'']))q('UPDATE members SET theme=? WHERE id=?',[$_POST['theme'],$me['id']]);go();}
  elseif($action==='profile'){
   $name=trim($_POST['name']??'');if(!$name||strlen($name)>120)fail('Ongeldige naam.');
   $birthday=$_POST['birthday']??'';if(!validBirthday($birthday))fail('Ongeldige datum.');
   $family=(int)($_POST['family']??0);if($family&&!q('SELECT id FROM families WHERE id=?',[$family])->fetch())fail('Onbekend gezin.');
   q('UPDATE members SET name=?,birthday=?,phone=?,address=?,requested_family_id=? WHERE id=?',[$name,$birthday?:null,substr($_POST['phone']??'',0,80),substr($_POST['address']??'',0,500),$family?:null,$me['id']]);
   if(!empty($_FILES['photo']['tmp_name'])){
    $f=$_FILES['photo'];$type=(new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);$size=getimagesize($f['tmp_name']);
    if($f['error']!==UPLOAD_ERR_OK||$f['size']>5000000||!in_array($type,['image/jpeg','image/png','image/webp'],true)||!$size||$size[0]*$size[1]>25000000)fail('Kies een geldige foto tot 5 MB.');
    q('UPDATE members SET photo=?,photo_type=? WHERE id=?',[file_get_contents($f['tmp_name']),$type,$me['id']]);
   }q('UPDATE family_people SET name=?,birthday=?,phone=?,address=? WHERE account_id=?',[$name,$birthday?:null,substr($_POST['phone']??'',0,80),substr($_POST['address']??'',0,500),$me['id']]);$person=q('SELECT id,gender FROM family_people WHERE account_id=?',[$me['id']])->fetch();if($person)saveFamilyGender($person['id'],$person);go('profile');
  }elseif($me['role']==='admin'){
   if($action==='cover_upload'){
    $f=$_FILES['cover']??null;
    if(!$f||$f['error']!==UPLOAD_ERR_OK||$f['size']>5000000)fail('Kies een foto tot 5 MB.');
    $type=(new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);$size=@getimagesize($f['tmp_name']);
    if(!in_array($type,['image/jpeg','image/png','image/webp'],true)||!$size||$size[0]*$size[1]>25000000)fail('Ongeldige foto.');
    $dest=dirname(__DIR__).'/family-private/cover.jpg';if(!move_uploaded_file($f['tmp_name'],$dest))fail('Upload mislukt.');
    chmod($dest,0600);go('admin');
   }
   if($action==='family'){$name=trim($_POST['name']??'');if(!$name||strlen($name)>120)fail('Ongeldig gezin.');q('INSERT INTO families(name) VALUES(?)',[$name]);go('admin');}
   if($action==='add'){
    $email=strtolower(trim($_POST['email']??''));$name=trim($_POST['name']??'');$pw=$_POST['password']??'';
    if(!filter_var($email,FILTER_VALIDATE_EMAIL)||!$name||strlen($name)>120||strlen($pw)<12||strlen($pw)>72)fail('Controleer naam, e-mail en tijdelijk wachtwoord.');
    if(q('SELECT id FROM members WHERE email=?',[$email])->fetch())fail('E-mailadres bestaat al.');
    q('INSERT INTO members(name,email,password_hash,must_change) VALUES(?,?,?,1)',[$name,$email,password_hash($pw,PASSWORD_DEFAULT)]);go('admin');
   }
   if(in_array($action,['manage','reset'],true)){
    $id=(int)($_POST['id']??0);$u=q('SELECT * FROM members WHERE id=?',[$id])->fetch();if(!$u||$id==(int)$me['id']||$id===familyPrimaryAdmin())fail('Niet toegestaan.');
    if($action==='reset'){$pw=$_POST['password']??'';if(strlen($pw)<12||strlen($pw)>72)fail('Minstens 12 tekens.');q('UPDATE members SET password_hash=?,must_change=1,auth_version=auth_version+1 WHERE id=?',[password_hash($pw,PASSWORD_DEFAULT),$id]);}
    else{$role=($_POST['role']??'')==='admin'?'admin':'member';$active=isset($_POST['active'])?1:0;$family=(int)($_POST['family']??0);if($family&&!q('SELECT id FROM families WHERE id=?',[$family])->fetch())fail('Onbekend gezin.');q('UPDATE members SET role=?,active=?,family_id=?,requested_family_id=NULL,auth_version=auth_version+1 WHERE id=?',[$role,$active,$family?:null,$id]);}
    if($action==='manage')q('UPDATE family_people SET family_id=? WHERE account_id=?',[$family?:null,$id]);q('DELETE FROM remember_tokens WHERE member_id=?',[$id]);go('admin');
   }
  }else fail('Niet toegestaan.');
 }
}
familyExtraMedia($page,$me);
communityMedia($page,$me);
$cover=dirname(__DIR__).'/family-private/cover.jpg';
$hasCover=is_file($cover);
if($page==='cover'&&$hasCover&&(($me&&!$me['must_change'])||!empty($config['public_cover']))){$mime=(new finfo(FILEINFO_MIME_TYPE))->file($cover);if(in_array($mime,['image/jpeg','image/png','image/webp'],true)){header('Content-Type: '.$mime);readfile($cover);exit;}}
$forgotMode=!$me&&in_array($page,['forgot','forgot_reset'],true)?$page:'';
$restoreCode='';if($forgotMode==='forgot_reset'&&preg_match('/^[a-f0-9]{64}$/D',$_GET['code']??'')&&q('SELECT token_hash FROM family_password_resets WHERE token_hash=? AND expires_epoch>?',[hash('sha256',$_GET['code']),time()])->fetch())$restoreCode=$_GET['code'];
$inviteCode='';if(!$me&&$page==='invite'&&preg_match('/^[a-f0-9]{64}$/D',$_GET['code']??'')&&q('SELECT token_hash FROM family_invites WHERE token_hash=? AND expires_epoch>?',[hash('sha256',$_GET['code']),time()])->fetch())$inviteCode=$_GET['code'];
if(!$me)$page='login';elseif($me['must_change'])$page='profile';
if($page==='photo'&&$me&&!$me['must_change']){$p=q('SELECT photo,photo_type FROM members WHERE id=? AND active=1',[(int)($_GET['id']??0)])->fetch();if(!$p||!$p['photo']){http_response_code(404);exit;}header('Content-Type: '.$p['photo_type']);echo $p['photo'];exit;}

if($me && $page==='login')$page='home';
if(!in_array($page,['login','home','profile','family','admin','people','import','birthdays','connections','news','photos','tree','invitations','events','calendar','notifications','moderation','security'],true))$page='home';
if(in_array($page,['admin','people','import','connections','invitations','moderation','security'],true)&&(!$me||$me['role']!=='admin')){http_response_code(403);exit;}
$theme=$me&&isset($themes[$me['theme']])?$me['theme']:'home';
function fields($action){echo '<input type="hidden" name="csrf" value="'.h($_SESSION['csrf']).'"><input type="hidden" name="action" value="'.h($action).'">';}
function families($selected=null){echo '<option value="0">Geen gezin</option>';foreach(q('SELECT * FROM families ORDER BY name') as $f)echo '<option value="'.h($f['id']).'" '.($selected==$f['id']?'selected':'').'>'.h($f['name']).'</option>';}
?>
<!doctype html><html lang="nl" data-theme="<?=h($theme)?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Ons familiehuis</title><meta name="theme-color" content="#536344"><link rel="manifest" href="/manifest.webmanifest?v=3"><link rel="apple-touch-icon" href="/app-icon.php?size=192&amp;v=3"><link rel="icon" type="image/png" sizes="32x32" href="/app-icon.php?size=32&amp;v=3"><link rel="stylesheet" href="style.css?v=20261209-1"><link rel="stylesheet" href="connections.css?v=1"><script src="connections.js?v=1" defer></script><link rel="stylesheet" href="community.css?v=11"><script src="community.js?v=8" defer></script><script src="account-mail.js?v=1" defer></script><script src="profile-camera.js?v=2" defer></script><script src="family-app.js?v=2" defer></script><script src="family-push.js?v=1" defer></script></head><body>
<div class="site-stage">
<section class="masthead" aria-label="Familiewebsite">
  <div class="masthead-inner"><span class="crest" aria-hidden="true"></span><h1>Desmet – Van Wambeke</h1><div class="masthead-sub"><?=h($themes[$theme])?></div><p>Onze familie, onze verhalen, onze momenten.</p></div>
</section>
<div class="portal-scroll"><?php if(!$me): ?><main class="login"><section class="cover"><?php if($hasCover&&!empty($config['public_cover'])): ?><img src="?page=cover" alt="Familiefoto"><?php else: ?><div class="tree">🌿</div><?php endif; ?><div><span class="eyebrow">Samen verbonden</span><h1>Desmet – Van Wambeke</h1><p>Onze familie, onze verhalen, onze momenten.</p></div></section><section class="card loginform"><span class="eyebrow">Besloten familieportaal</span><h1>Welkom thuis.</h1><p class="family-privacy-note"><strong>Enkel voor onze familie.</strong> Deze besloten website is uitsluitend toegankelijk voor de familie Desmet – Van Wambeke. Alle informatie is privé en alleen bestemd voor familieleden.</p><?php accountMailFlash(); ?><p><?= $inviteCode?'Kies je eigen wachtwoord om je uitnodiging te aanvaarden.':($forgotMode?'Wachtwoord vergeten?':'Meld je aan om verder te gaan.')?></p><?php if($forgotMode==='forgot_reset'&&$restoreCode): ?><form method="post"><?php fields('forgot_accept')?><input type="hidden" name="code" value="<?=h($restoreCode)?>"><label>Nieuw wachtwoord<input type="password" name="password" minlength="12" maxlength="72" required autocomplete="new-password"></label><label>Herhaal wachtwoord<input type="password" name="password_confirm" minlength="12" maxlength="72" required autocomplete="new-password"></label><button>Wachtwoord instellen</button></form><p><a href="?page=login">Terug naar aanmelden</a></p><?php elseif($forgotMode): ?><?php if($forgotMode==='forgot_reset'): ?><p class="error">Deze herstellink is verlopen of ongeldig.</p><?php endif; ?><form method="post"><?php fields('forgot_request')?><label>E-mailadres<input type="email" name="email" required autocomplete="username"></label><button>Herstellink aanvragen</button></form><p><a href="?page=login">Terug naar aanmelden</a></p><?php elseif($inviteCode): ?><form method="post"><?php fields('invite_accept')?><input type="hidden" name="invite" value="<?=h($inviteCode)?>"><label>Nieuw wachtwoord<input type="password" name="password" minlength="12" maxlength="72" required autocomplete="new-password"></label><label>Herhaal wachtwoord<input type="password" name="password_confirm" minlength="12" maxlength="72" required autocomplete="new-password"></label><button>Account activeren</button></form><?php else: ?><?php if($err): ?><p class="error"><?=h($err)?></p><?php endif; ?><form method="post"><?php fields('login')?><label>E-mailadres<input type="email" name="email" required autocomplete="username"></label><label>Wachtwoord<input type="password" name="password" required autocomplete="current-password"></label><label class="check"><input type="checkbox" name="remember"> Onthoud mij (max. 90 dagen)</label><button>Aanmelden →</button></form><?php passkeyControl(false); ?><p class="muted"><a href="?page=forgot">Wachtwoord vergeten?</a></p><?php endif;?></section></main>
<?php else: ?><header><a class="brand" href="?page=home"><span class="brand-title">Desmet – Van Wambeke</span><span><?=h(strtoupper($themes[$theme]))?></span></a><?php if(!$me['must_change']): ?><button class="mobile-menu" id="mobile-menu" type="button" aria-expanded="false">☰ Menu</button><nav><a href="?page=home">Home</a><a href="?page=family">Familie</a><a href="?page=birthdays">Verjaardagen</a><a href="?page=news">Nieuws</a><a href="?page=photos">Foto’s</a><a href="?page=tree">Stamboom</a><a href="?page=events">Activiteiten</a><a href="?page=profile">Mijn profiel</a><a href="?page=notifications">🔔 Meldingen <?php $unread=socialNoticeCount($me);if($unread): ?><span class="notification-count"><?=$unread?></span><?php endif; ?></a><?php if($me['role']==='admin'): ?><a href="?page=admin">Beheer</a><?php endif; ?></nav><form method="post" class="theme"><?php fields('theme')?><label>Stijl<select name="theme"><?php foreach($themes as $k=>$v): ?><option value="<?=h($k)?>" <?=$theme===$k?'selected':''?>><?=h($v)?></option><?php endforeach;?></select></label><button>Toepassen</button></form><?php endif; ?><form method="post"><?php fields('logout')?><button class="secondary">Uitloggen</button></form></header><main class="shell">
<?php if($err): ?><p class="error"><?=h($err)?></p><?php endif; ?>
<?php if($me['role']==='admin'&&(in_array($page,['admin','people','import','connections','invitations','moderation','security'],true)||($page==='tree'&&isset($_GET['manage'])))): ?><nav class="admin-nav" aria-label="Beheernavigatie"><a href="?page=security">Beveiliging</a><a href="?page=admin" <?=$page==='admin'?'aria-current="page"':''?>>Overzicht</a><a href="?page=people" <?=$page==='people'?'aria-current="page"':''?>>Ledenbeheer</a><a href="?page=connections" <?=$page==='connections'?'aria-current="page"':''?>>Gezinnen verbinden</a><a href="?page=tree&amp;manage=1" <?=$page==='tree'?'aria-current="page"':''?>>Partners beheren</a><a href="?page=invitations" <?=$page==='invitations'?'aria-current="page"':''?>>Uitnodigingen</a><a href="?page=import" <?=$page==='import'?'aria-current="page"':''?>>Importeren</a><a href="?page=moderation" <?=$page==='moderation'?'aria-current="page"':''?>>Activiteiten goedkeuren</a></nav><?php endif; ?>
<?php if($page==='security'): familySecurityPage($me); ?><?php elseif($page==='notifications'): socialNotificationsPage($me); ?><?php elseif($page==='moderation'): socialModerationPage($me); ?><?php elseif($page==='events'): familyEventsPage($me); ?><?php elseif($page==='calendar'): familyCalendarPage(); ?><?php elseif($page==='invitations'): accountMailPage($me); ?><?php elseif($page==='connections'&&connectionsPage($me)): ?><?php elseif(communityPages($page,$me)): ?><?php elseif(phasePages($page,$me)): ?><?php elseif($page==='home'): ?><?php socialBirthdayDashboard($me); ?><section class="hero"><div><span class="eyebrow">Ons familiehuis</span><h1>Welkom, <?=h(explode(' ',$me['name'])[0])?>!</h1><?php if($me['birthday']&&substr($me['birthday'],5)===date('m-d')): ?><p>🎉 Proficiat met je verjaardag!</p><?php else: ?><p>Fijn dat je er bent. Hier blijven we verbonden.</p><?php endif; ?></div><?php if($hasCover): ?><figure class="hero-art photo-frame"><img src="?page=cover" alt="Onze familie samen"></figure><?php else: ?><div class="hero-art" aria-hidden="true"><span class="hero-emblem"></span><span>Onze familie<br><small>Samen verbonden</small></span></div><?php endif; ?></section><div class="dashboard"><section class="card notice"><span class="section-kicker">Samen beleven</span><h2>📌 Prikbord</h2><?php communityPinned($me); ?></section><section class="card birthdays"><h2>🎂 Verjaardagen binnenkort</h2><?php $up=upcomingPeople();foreach(array_slice($up,0,5) as $b): ?><div class="line"><?=h($b['name'])?><span><?= $b['days']===0?'Vandaag':'Over '.h($b['days']).' dagen'?> · <?=h($b['age'])?> jaar</span></div><?php endforeach;if(!$up): ?><p class="muted">Nog geen verjaardagen ingevuld.</p><?php endif;?><a class="action-link" href="?page=birthdays">Alle verjaardagen →</a></section><section class="card news"><h2>Laatste nieuws</h2><?php communityLatest($me); ?></section><section class="card accent spotlight"><h2>📷 Foto in de kijker</h2><?php if(communitySpotlight()): ?><?php elseif($hasCover): ?><img class="spotlight-photo" src="?page=cover" alt="Onze familie samen"><p>Onze familie samen</p><?php else: ?><p>Hier verschijnt straks onze familiefoto.</p><?php endif; ?></section><?php communityRandomAlbum(); familyDashboardEvents(); ?></div>
<?php elseif($page==='profile'): familyProfilePage($me); if(!$me['must_change']) passkeyControl($me); ?>
<?php elseif($page==='family'): familyDirectoryPage(); ?>
<?php elseif($page==='admin'): ?><h1>Familiebeheer</h1><section class="card"><h2>Familiefoto</h2><p>De foto wordt beveiligd opgeslagen en verschijnt op het dashboard. De inlogpagina toont ze alleen wanneer publieke weergave expliciet is ingesteld.</p><form method="post" enctype="multipart/form-data"><?php fields('cover_upload')?><label>Groepsfoto<input type="file" name="cover" accept="image/jpeg,image/png,image/webp" required></label><button>Foto opslaan</button></form></section><div class="dashboard"><section class="card"><h2>Lid toevoegen</h2><form method="post"><?php fields('add')?><label>Naam<input name="name" required></label><label>E-mail<input name="email" type="email" required></label><label>Tijdelijk wachtwoord<input type="password" name="password" minlength="12" required></label><button>Toevoegen</button></form></section><section class="card"><h2>Gezin toevoegen</h2><form method="post"><?php fields('family')?><label>Naam gezin<input name="name" required></label><button>Toevoegen</button></form></section></div><?php foreach(q('SELECT id,name,email,role,active,family_id,requested_family_id FROM members ORDER BY name') as $u): ?><section class="card"><h2><?=h($u['name'])?></h2><p><?=h($u['email'])?></p><?php if($u['id']==$me['id']): ?><p>Jouw account</p><?php else: ?><form method="post"><?php fields('manage')?><input type="hidden" name="id" value="<?=$u['id']?>"><label>Rol<select name="role"><option value="member">Lid</option><option value="admin" <?=$u['role']==='admin'?'selected':''?>>Beheerder</option></select></label><label>Gezin (inclusief aanvraag)<select name="family"><?php families($u['requested_family_id']??$u['family_id'])?></select></label><label class="check"><input type="checkbox" name="active" <?=$u['active']?'checked':''?>> Actief</label><button>Bewaren</button></form><form method="post"><?php fields('reset')?><input type="hidden" name="id" value="<?=$u['id']?>"><label>Nieuw tijdelijk wachtwoord<input type="password" name="password" minlength="12" required></label><button class="secondary">Reset wachtwoord</button></form><?php endif;?></section><?php endforeach;?>
<?php endif;?></main><?php endif;?><footer class="site-footer"><div class="footer-inner"><span class="footer-emblem" aria-hidden="true"></span><div><strong>Samen beleven · Samen delen · Samen familie</strong><small>Desmet – Van Wambeke · Onze besloten familieplek</small></div></div></footer></div></div></body></html>
