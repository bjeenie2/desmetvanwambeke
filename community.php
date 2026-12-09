<?php
function communitySchema(): void {
 q("CREATE TABLE IF NOT EXISTS family_news(id INT AUTO_INCREMENT PRIMARY KEY,author_id INT NOT NULL,title VARCHAR(160) NOT NULL,body TEXT NOT NULL,pinned TINYINT NOT NULL DEFAULT 0,hidden TINYINT NOT NULL DEFAULT 0,created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,INDEX(hidden,pinned,created_at)) ENGINE=InnoDB");
 q("CREATE TABLE IF NOT EXISTS family_albums(id INT AUTO_INCREMENT PRIMARY KEY,author_id INT NOT NULL,name VARCHAR(120) NOT NULL,description VARCHAR(500) NOT NULL DEFAULT '',hidden TINYINT NOT NULL DEFAULT 0,created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB");
 q("CREATE TABLE IF NOT EXISTS family_photos(id INT AUTO_INCREMENT PRIMARY KEY,author_id INT NOT NULL,album_id INT NULL,news_id INT NULL,caption VARCHAR(250) NOT NULL DEFAULT '',mime VARCHAR(30) NOT NULL,image MEDIUMBLOB NOT NULL,hidden TINYINT NOT NULL DEFAULT 0,created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,INDEX(album_id),INDEX(news_id),FOREIGN KEY(album_id) REFERENCES family_albums(id),FOREIGN KEY(news_id) REFERENCES family_news(id)) ENGINE=InnoDB");
 q("CREATE TABLE IF NOT EXISTS family_photo_uploads(member_id INT NOT NULL,upload_key CHAR(36) NOT NULL,photo_id INT NOT NULL,PRIMARY KEY(member_id,upload_key),FOREIGN KEY(photo_id) REFERENCES family_photos(id) ON DELETE CASCADE,FOREIGN KEY(member_id) REFERENCES members(id) ON DELETE CASCADE) ENGINE=InnoDB");
 q("CREATE TABLE IF NOT EXISTS family_partners(person1 INT NOT NULL,person2 INT NOT NULL,PRIMARY KEY(person1,person2),FOREIGN KEY(person1) REFERENCES family_people(id) ON DELETE CASCADE,FOREIGN KEY(person2) REFERENCES family_people(id) ON DELETE CASCADE) ENGINE=InnoDB");
 q("CREATE TABLE IF NOT EXISTS family_tree_migrations(migration_key VARCHAR(80) PRIMARY KEY) ENGINE=InnoDB");
 if(!q("SELECT migration_key FROM family_tree_migrations WHERE migration_key='partner-backfill-v1'")->fetch()){
  global $db;$db->beginTransaction();try{
   $new=q("INSERT IGNORE INTO family_tree_migrations VALUES('partner-backfill-v1')")->rowCount();
   if($new){
    q("INSERT IGNORE INTO family_partners(person1,person2) SELECT DISTINCT p.parent_id,r.parent_id FROM family_parent_links p JOIN family_parent_links r ON p.child_id=r.child_id AND p.parent_id<r.parent_id JOIN family_people a ON a.id=p.parent_id AND a.archived=0 JOIN family_people b ON b.id=r.parent_id AND b.archived=0");
    // A previously saved two-parent family group has two members who are
    // not children of anyone in that same group, including blended families.
    $byFamily=[];foreach(q("SELECT fm.family_id,fm.person_id FROM family_memberships fm JOIN family_people p ON p.id=fm.person_id AND p.archived=0") as $m)$byFamily[(int)$m['family_id']][(int)$m['person_id']]=true;
    $parents=[];foreach(q("SELECT parent_id,child_id FROM family_parent_links") as $l)$parents[(int)$l['child_id']][]=(int)$l['parent_id'];
    foreach($byFamily as $members){$roots=[];foreach(array_keys($members) as $id){$inside=false;foreach($parents[$id]??[] as $p)if(isset($members[$p])){$inside=true;break;}if(!$inside)$roots[]=$id;}if(count($roots)===2){sort($roots);q("INSERT IGNORE INTO family_partners VALUES(?,?)",$roots);}}
   }$db->commit();
  }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
 }
}
function communityMember($me): void {if(!$me||$me['must_change']){http_response_code(403);exit;}}
function communityMessage($page,$msg): never {$_SESSION['community_notice']=$msg;go($page);}
function communityOwner($me,$row): bool {return $row&&($me['role']==='admin'||(int)$row['author_id']===(int)$me['id']);}
function communityUploads(): array {
 $f=$_FILES['photos']??null;if(!$f)return [];
 $out=[];$errors=(array)$f['error'];if(count($errors)>10)throw new RuntimeException('Maximaal 10 foto’s per keer.');
 foreach($errors as $i=>$err){if($err===UPLOAD_ERR_NO_FILE)continue;if($err!==UPLOAD_ERR_OK)throw new RuntimeException('Upload mislukt. Controleer de bestandsgrootte.');
 $tmp=$f['tmp_name'][$i];if(!is_uploaded_file($tmp)||filesize($tmp)>8*1024*1024)throw new RuntimeException('Maximaal 8 MB per foto.');
 $mime=(new finfo(FILEINFO_MIME_TYPE))->file($tmp);$size=@getimagesize($tmp);
 if(!in_array($mime,['image/jpeg','image/png','image/webp'],true)||!$size||$size[0]*$size[1]>40000000)throw new RuntimeException('Gebruik een geldige JPG, PNG of WebP (maximaal 40 megapixels).');
 $total=($total??0)+filesize($tmp);if($total>20*1024*1024)throw new RuntimeException('Maximaal 20 MB per upload.');$out[]=[$mime,file_get_contents($tmp)];}
 return $out;
}
function communityBatchUpload($me): never {
 communityMember($me);
 global $db;
 header('Content-Type: application/json; charset=utf-8');
 try {
  $album=(int)($_POST['album']??0);
  $caption=trim((string)($_POST['caption']??''));
  $key=(string)($_POST['upload_key']??'');
  if(!preg_match('/^[a-f0-9-]{36}$/D',$key)||strlen($caption)>250)throw new RuntimeException('Ongeldige upload.');
  $uploads=communityUploads();
  if(count($uploads)!==1)throw new RuntimeException('Selecteer één geldig fotobestand.');
  $db->beginTransaction();
  if($album&&!q('SELECT id FROM family_albums WHERE id=? AND hidden=0 FOR UPDATE',[$album])->fetch())throw new RuntimeException('Dit album is niet meer beschikbaar.');
  // Serialize retries for the same member, including general gallery uploads.
  q('SELECT id FROM members WHERE id=? FOR UPDATE',[$me['id']])->fetch();
  $old=q('SELECT photo_id FROM family_photo_uploads WHERE member_id=? AND upload_key=?',[$me['id'],$key])->fetchColumn();
  if(!$old){
   [$mime,$bytes]=$uploads[0];
   $stmt=$db->prepare('INSERT INTO family_photos(author_id,album_id,caption,mime,image) VALUES(?,?,?,?,?)');
   $stmt->bindValue(1,$me['id'],PDO::PARAM_INT);
   $stmt->bindValue(2,$album?:null,$album?PDO::PARAM_INT:PDO::PARAM_NULL);
   $stmt->bindValue(3,$caption);
   $stmt->bindValue(4,$mime);
   $stmt->bindValue(5,$bytes,PDO::PARAM_LOB);
   $stmt->execute();
   q('INSERT INTO family_photo_uploads VALUES(?,?,?)',[$me['id'],$key,(int)$db->lastInsertId()]);
  }
  $db->commit();
  echo json_encode(['ok'=>true]);
 }catch(Throwable $e){
  if($db->inTransaction())$db->rollBack();
  http_response_code(400);
  echo json_encode(['error'=>$e instanceof RuntimeException&&!($e instanceof PDOException)?$e->getMessage():'Foto opslaan mislukt. Probeer opnieuw.']);
 }
 exit;
}
function communityActions($me,$action): void {
 if($action==='photo_batch')communityBatchUpload($me);
 if(!in_array($action,['news_add','news_edit','news_pin','news_hide','album_add','album_edit','album_hide','photo_add','photo_edit','photo_hide','partner_add','partner_remove'],true))return;
 communityMember($me);global $db;
 $page=str_starts_with($action,'news_')?'news':(str_starts_with($action,'partner_')?'tree':'photos');
 try{
 $id=(int)($_POST['id']??0);
 if($action==='news_add'||$action==='news_edit'){
  $title=trim($_POST['title']??'');$body=trim($_POST['body']??'');if(!$title||strlen($title)>160||!$body||strlen($body)>20000)throw new RuntimeException('Vul een titel en bericht in (max. 20.000 tekens).');
  $uploads=communityUploads();$db->beginTransaction();
  if($action==='news_edit'){if(!communityOwner($me,q('SELECT author_id FROM family_news WHERE id=? AND hidden=0 FOR UPDATE',[$id])->fetch()))throw new RuntimeException('Niet toegestaan.');q('UPDATE family_news SET title=?,body=? WHERE id=?',[$title,$body,$id]);}
  else{q('INSERT INTO family_news(author_id,title,body,pinned) VALUES(?,?,?,?)',[$me['id'],$title,$body,$me['role']==='admin'&&isset($_POST['pinned'])?1:0]);$id=(int)$db->lastInsertId();}
  foreach($uploads as [$mime,$bytes])q('INSERT INTO family_photos(author_id,news_id,caption,mime,image) VALUES(?,?,?,?,?)',[$me['id'],$id,$title,$mime,$bytes]);$db->commit();if($action==='news_add')socialAll($me,'news','Nieuw familienieuws: '.$title,'news',$id);
 }elseif($action==='news_pin'){phaseAdmin($me);q('UPDATE family_news SET pinned=1-pinned WHERE id=? AND hidden=0',[$id]);}
 elseif($action==='news_hide'){$db->beginTransaction();if(!communityOwner($me,q('SELECT author_id FROM family_news WHERE id=? AND hidden=0 FOR UPDATE',[$id])->fetch()))throw new RuntimeException('Niet toegestaan.');if($me['role']!=='admin')q('UPDATE family_photos SET news_id=NULL WHERE news_id=? AND hidden=0',[$id]);q('UPDATE family_news SET hidden=1,pinned=0 WHERE id=?',[$id]);$db->commit();}
 elseif($action==='album_add'||$action==='album_edit'){
  $name=trim($_POST['name']??'');$desc=trim($_POST['description']??'');if(!$name||strlen($name)>120||strlen($desc)>500)throw new RuntimeException('Controleer de albumnaam en omschrijving.');
  if($action==='album_edit'){if(!communityOwner($me,q('SELECT author_id FROM family_albums WHERE id=? AND hidden=0',[$id])->fetch()))throw new RuntimeException('Niet toegestaan.');q('UPDATE family_albums SET name=?,description=? WHERE id=?',[$name,$desc,$id]);}
  else {q('INSERT INTO family_albums(author_id,name,description) VALUES(?,?,?)',[$me['id'],$name,$desc]);socialAll($me,'news','Nieuw fotoalbum: '.$name,'photos');}
 }elseif($action==='album_hide'){phaseAdmin($me);q('UPDATE family_albums SET hidden=1 WHERE id=?',[$id]);}
 elseif($action==='photo_add'){
  $album=(int)($_POST['album']??0);$caption=trim($_POST['caption']??'');if(strlen($caption)>250||($album&&!q('SELECT id FROM family_albums WHERE id=? AND hidden=0',[$album])->fetch()))throw new RuntimeException('Controleer album en bijschrift.');
  $uploads=communityUploads();if(!$uploads)throw new RuntimeException('Kies minstens één foto.');$db->beginTransaction();foreach($uploads as [$mime,$bytes])q('INSERT INTO family_photos(author_id,album_id,caption,mime,image) VALUES(?,?,?,?,?)',[$me['id'],$album?:null,$caption,$mime,$bytes]);$db->commit();
 }elseif($action==='photo_edit'||$action==='photo_hide'){
  if(!communityOwner($me,q('SELECT author_id FROM family_photos WHERE id=? AND hidden=0',[$id])->fetch()))throw new RuntimeException('Niet toegestaan.');
  if($action==='photo_hide'){phaseAdmin($me);q('UPDATE family_photos SET hidden=1 WHERE id=?',[$id]);}else{$caption=trim($_POST['caption']??'');$album=(int)($_POST['album']??0);if(strlen($caption)>250||($album&&!q('SELECT id FROM family_albums WHERE id=? AND hidden=0',[$album])->fetch()))throw new RuntimeException('Controleer album en bijschrift.');q('UPDATE family_photos SET caption=?,album_id=? WHERE id=?',[$caption,$album?:null,$id]);}
 }else{
  phaseAdmin($me);$a=(int)($_POST['person1']??0);$b=(int)($_POST['person2']??0);if(!$a||!$b||$a===$b||(int)q('SELECT COUNT(*) FROM family_people WHERE archived=0 AND id IN(?,?)',[$a,$b])->fetchColumn()!==2)throw new RuntimeException('Selecteer twee verschillende familieleden.');
  [$a,$b]=[min($a,$b),max($a,$b)];if($action==='partner_add')q('INSERT IGNORE INTO family_partners VALUES(?,?)',[$a,$b]);else q('DELETE FROM family_partners WHERE person1=? AND person2=?',[$a,$b]);
 }
 if($page==='tree'){$_SESSION['community_notice']='Opgeslagen.';header('Location: ?page=tree&manage=1',true,303);exit;}communityMessage($page,'Opgeslagen.');
 }catch(Throwable $e){if($db->inTransaction())$db->rollBack();communityMessage($page,$e instanceof RuntimeException&&!($e instanceof PDOException)?$e->getMessage():'Opslaan mislukt. Probeer opnieuw.');}
}
function communityPhotoFilter(): string {return "p.hidden=0 AND (p.album_id IS NULL OR EXISTS(SELECT 1 FROM family_albums a WHERE a.id=p.album_id AND a.hidden=0)) AND (p.news_id IS NULL OR EXISTS(SELECT 1 FROM family_news n WHERE n.id=p.news_id AND n.hidden=0))";}
function communityMedia($page,$me): void {
 if($page!=='family_media')return;communityMember($me);$p=q('SELECT p.mime,p.image FROM family_photos p WHERE p.id=? AND '.communityPhotoFilter(),[(int)($_GET['id']??0)])->fetch();if(!$p){http_response_code(404);exit;}header('Content-Type: '.$p['mime']);header('Content-Length: '.strlen($p['image']));echo $p['image'];exit;
}
function communityImg($p,$class=''): void {echo '<a class="community-image" href="?page=family_media&amp;id='.(int)$p['id'].'"><img loading="lazy" class="'.h($class).'" src="?page=family_media&amp;id='.(int)$p['id'].'" alt="'.h($p['caption']?:'Familiefoto').'"></a>';}
function communityPhotos($where='',$args=[],$limit=100): array{return q('SELECT p.id,p.author_id,p.album_id,p.news_id,p.caption,p.created_at FROM family_photos p WHERE '.communityPhotoFilter().$where.' ORDER BY p.created_at DESC,p.id DESC '.($limit?' LIMIT '.(int)$limit:''),$args)->fetchAll();}
function communityNews($p,$me,$compact=false): void {
 echo '<article class="community-post" id="news-'.(int)$p['id'].'"><h3>'.($p['pinned']?'📌 ':'').h($p['title']).'</h3><p class="muted">'.h($p['author']??'Familielid').' · '.h(date('d/m/Y',strtotime($p['created_at']))).'</p><p class="community-body">'.h($compact?(function_exists('mb_strimwidth')?mb_strimwidth($p['body'],0,250,'…'):$p['body']):$p['body']).'</p>';
 $photos=communityPhotos(' AND p.news_id=?',[$p['id']],$compact?1:10);if($photos){echo '<div class="community-gallery">';foreach($photos as $photo)communityImg($photo);echo '</div>';}
 $link='https://desmetvanwambeke.woodsmid.be/?page=news&bericht='.(int)$p['id'];
 $share='Een bericht op onze besloten familiewebsite: '.$link;
 echo '<details class="family-share"><summary>Bericht delen</summary><p>Deel deze link uitsluitend met familieleden. Aanmelden blijft verplicht.</p><div class="family-contact-actions"><a class="action-link" href="https://wa.me/?text='.h(rawurlencode($share)).'" target="_blank" rel="noopener noreferrer">WhatsApp</a><a class="action-link" href="mailto:?subject='.h(rawurlencode('Bericht op onze familiewebsite')).'&amp;body='.h(rawurlencode($share)).'">E-mail</a></div></details>';
 if(!$compact){socialComments($p['id'],$me);if($me['role']==='admin'){echo '<form method="post" class="community-inline">';fields('news_pin');echo '<input type="hidden" name="id" value="'.(int)$p['id'].'"><button class="secondary">'.($p['pinned']?'Losmaken':'Vastpinnen').'</button></form>';}
 if(communityOwner($me,$p)){echo '<details><summary>Bericht bewerken</summary><form method="post" action="?page=news" enctype="multipart/form-data" data-news-form>';fields('news_edit');echo '<input type="hidden" name="id" value="'.(int)$p['id'].'"><label>Titel<input name="title" maxlength="160" required value="'.h($p['title']).'"></label><label>Bericht<textarea name="body" required rows="5">'.h($p['body']).'</textarea></label>';communityUploadField();echo '<button>Opslaan</button></form><form method="post">';fields('news_hide');echo '<input type="hidden" name="id" value="'.(int)$p['id'].'"><button class="secondary" data-confirm="Dit bericht verbergen?">Bericht verbergen</button></form></details>';}}
 echo '</article>';
}
function communityUploadField(): void {echo '<label>Foto’s (max. 10, 8 MB per foto)<input type="file" name="photos[]" accept="image/jpeg,image/png,image/webp" multiple></label>';}
function communityAlbumOptions($selected=0): void {echo '<option value="0">Algemene galerij</option>';foreach(q('SELECT id,name FROM family_albums WHERE hidden=0 ORDER BY name') as $a)echo '<option value="'.(int)$a['id'].'" '.((int)$a['id']===(int)$selected?'selected':'').'>'.h($a['name']).'</option>';}
function communityNotice(): void {if(isset($_SESSION['community_notice'])){echo '<p class="card" role="status">'.h($_SESSION['community_notice']).'</p>';unset($_SESSION['community_notice']);}}
function communityPages($page,$me): bool {
 if(!in_array($page,['news','photos','tree'],true))return false;communityMember($me);communityNotice();
 if($page==='news'){
 echo '<div class="community-page-head"><h1>Familienieuws</h1><a class="community-action" href="?page=news&amp;add=1">＋ Voeg toe</a></div>';
 if(isset($_GET['add'])){echo '<section class="card"><h2>Deel een verhaal</h2><form method="post" action="?page=news" enctype="multipart/form-data" data-news-form>';fields('news_add');echo '<label>Titel<input name="title" maxlength="160" required></label><label>Bericht<textarea name="body" rows="5" required></textarea></label>';communityUploadField();if($me['role']==='admin')echo '<label class="check"><input type="checkbox" name="pinned"> Vastpinnen op het dashboard</label>';echo '<button>Bericht plaatsen</button><a href="?page=news">Annuleren</a></form></section>';}
 $shared=isset($_GET['bericht']) && is_string($_GET['bericht']) && ctype_digit($_GET['bericht']) ? (int)$_GET['bericht'] : 0;
 if($shared){echo '<p><a href="?page=news">← Alle nieuwsberichten</a></p>';$posts=q('SELECT n.*,m.name AS author FROM family_news n LEFT JOIN members m ON m.id=n.author_id WHERE n.hidden=0 AND n.id=?',[$shared])->fetchAll();if(!$posts){echo '<section class="card">Dit bericht is niet meer beschikbaar.</section>';return true;}}
 else $posts=q('SELECT n.*,m.name AS author FROM family_news n LEFT JOIN members m ON m.id=n.author_id WHERE n.hidden=0 ORDER BY n.pinned DESC,n.created_at DESC,n.id DESC LIMIT 100')->fetchAll();
 if(!$posts)echo '<section class="card"><p>Nog geen nieuws. Deel als eerste iets!</p></section>';foreach($posts as $p){echo '<section class="card">';communityNews($p,$me);echo '</section>';}return true;
 }
 if($page==='photos'){
 $raw=(string)($_GET['album']??'');$selected=(int)$raw;$albums=q('SELECT a.*, (SELECT COUNT(*) FROM family_photos p WHERE p.album_id=a.id AND '.communityPhotoFilter().') AS total FROM family_albums a WHERE a.hidden=0 ORDER BY a.created_at DESC,a.id DESC')->fetchAll();
 echo '<div class="community-page-head"><h1>Onze fotoalbums</h1><a class="community-action" href="?page=photos&amp;add=1'.($selected?'&amp;album='.$selected:'').'">＋ Voeg foto’s toe</a></div>';
 if(isset($_GET['add'])){echo '<div class="community-two"><section class="card"><h2>Foto’s toevoegen</h2><form method="post" enctype="multipart/form-data" data-batch-upload>';fields('photo_add');echo '<label>Album<select name="album">';communityAlbumOptions($selected);echo '</select></label><label>Bijschrift<input name="caption" maxlength="250"></label>';echo '<label>Foto’s (tot 100 tegelijk, maximaal 30 MB per origineel)<input type="file" name="photos[]" accept="image/*" multiple required></label><div class="batch-progress" hidden><progress max="100" value="0"></progress><p role="status" aria-live="polite"></p><ul class="batch-errors"></ul></div><button>Foto’s uploaden</button><a href="?page=photos">Annuleren</a></form></section><section class="card"><h2>Nieuw album</h2><form method="post">';fields('album_add');echo '<label>Naam<input name="name" maxlength="120" required></label><label>Omschrijving<textarea name="description" maxlength="500" rows="3"></textarea></label><button>Album maken</button></form></section></div>';return true;}
 if($raw===''){
  echo '<section class="card"><h2>Albums</h2><div class="community-albums">';
  foreach($albums as $a){echo '<div class="community-album">';communityAlbumTile($a['id'],$a['name'],$a['description'],(int)$a['total'],' AND p.album_id=?',[$a['id']]);echo '</div>';}
  $general=(int)q('SELECT COUNT(*) FROM family_photos p WHERE '.communityPhotoFilter().' AND p.album_id IS NULL')->fetchColumn();echo '<div class="community-album">';communityAlbumTile('general','Algemene galerij','Foto’s zonder album, inclusief foto’s uit nieuwsberichten.',$general,' AND p.album_id IS NULL',[]);echo '</div>';
  $all=(int)q('SELECT COUNT(*) FROM family_photos p WHERE '.communityPhotoFilter())->fetchColumn();echo '<div class="community-album">';communityAlbumTile('all','Alle foto’s','Alle albums samen.',$all,'',[]);echo '</div>';
  echo '</div></section>';return true;
 }
 $album=null;if($selected)foreach($albums as $a)if((int)$a['id']===$selected)$album=$a;
 if($selected&&!$album){echo '<section class="card">Dit album is niet beschikbaar. <a href="?page=photos">Terug naar albums</a></section>';return true;}
 echo '<p><a href="?page=photos">← Alle albums</a></p>';
 if($album){echo '<section class="card"><h2>'.h($album['name']).'</h2><p>'.h($album['description']).'</p>';if(communityOwner($me,$album)){echo '<details><summary>Album beheren</summary><form method="post">';fields('album_edit');echo '<input type="hidden" name="id" value="'.(int)$album['id'].'"><label>Naam<input name="name" required maxlength="120" value="'.h($album['name']).'"></label><label>Omschrijving<textarea name="description" maxlength="500">'.h($album['description']).'</textarea></label><button>Opslaan</button></form>';if($me['role']==='admin'){echo '<form method="post">';fields('album_hide');echo '<input type="hidden" name="id" value="'.(int)$album['id'].'"><button class="secondary" data-confirm="Album en bijbehorende foto’s verbergen?">Album verbergen</button></form>';}echo '</details>';}echo '</section>';}
 $where=$selected?' AND p.album_id=?':($raw==='general'?' AND p.album_id IS NULL':'');$photos=communityPhotos($where,$selected?[$selected]:[],0);
 echo '<section class="card"><h2>Foto’s ('.count($photos).')</h2><div class="community-gallery">';foreach($photos as $p){echo '<figure class="community-photo" id="photo-'.(int)$p['id'].'">';communityImg($p);echo '<figcaption>'.h($p['caption']).'</figcaption>';socialLike('photo',$p['id'],$me);if(communityOwner($me,$p)){echo '<details><summary>Foto beheren</summary><form method="post">';fields('photo_edit');echo '<input type="hidden" name="id" value="'.(int)$p['id'].'"><label>Bijschrift<input name="caption" maxlength="250" value="'.h($p['caption']).'"></label><label>Album<select name="album">';communityAlbumOptions($p['album_id']);echo '</select></label><button>Opslaan</button></form>';if($me['role']==='admin'){echo '<form method="post">';fields('photo_hide');echo '<input type="hidden" name="id" value="'.(int)$p['id'].'"><button class="secondary" data-confirm="Deze foto verbergen?">Foto verbergen</button></form>';}echo '</details>';}echo '</figure>';}echo '</div>';if(!$photos)echo '<p>Nog geen foto’s in dit album.</p>';echo '</section>';return true;
 }
 communityTree($me);return true;
}
function communityTree($me): void {
 $people=[];foreach(q('SELECT p.id,p.name,p.birthday,p.gender,p.deceased,p.death_date,p.account_id,(f.person_id IS NOT NULL OR m.photo IS NOT NULL) AS has_photo FROM family_people p LEFT JOIN members m ON m.id=p.account_id LEFT JOIN family_person_photos f ON f.person_id=p.id WHERE p.archived=0 ORDER BY p.name') as $p)$people[(int)$p['id']]=$p;
 $children=[];$parents=[];foreach(q('SELECT parent_id,child_id FROM family_parent_links') as $l){$a=(int)$l['parent_id'];$b=(int)$l['child_id'];if(isset($people[$a],$people[$b])){$children[$a][]=$b;$parents[$b][]=$a;}}
 $partners=[];foreach(q('SELECT person1,person2 FROM family_partners') as $l){$a=(int)$l['person1'];$b=(int)$l['person2'];if(isset($people[$a],$people[$b])){$partners[$a][]=$b;$partners[$b][]=$a;}}
 $root=(int)($_GET['root']??0);$visible=array_fill_keys(array_keys($people),true);
 if(isset($people[$root])){$visible=[];$stack=[$root];while($stack){$id=array_pop($stack);if(isset($visible[$id]))continue;$visible[$id]=true;foreach($children[$id]??[] as $c)$stack[]=$c;foreach($partners[$id]??[] as $p)$stack[]=$p;}$descendants=array_keys($visible);foreach($descendants as $id)foreach($children[$id]??[] as $c)foreach($parents[$c]??[] as $p)$visible[$p]=true;}
 $levels=[];$pending=array_keys($visible);for($round=0;$round<=count($people)&&$pending;$round++){foreach($pending as $k=>$id){$ps=array_values(array_filter($parents[$id]??[],fn($p)=>isset($visible[$p])));if(array_filter($ps,fn($p)=>!isset($levels[$p])))continue;$levels[$id]=$ps?1+max(array_map(fn($p)=>$levels[$p],$ps)):0;unset($pending[$k]);}}foreach($pending as $id)$levels[$id]=0;
 // Co-parents are not automatically assumed to be partners. Align a person
 // with unknown ancestry beside their linked co-parent or explicit partner.
 $peers=$partners;foreach($parents as $child=>$ps)foreach($ps as $a)foreach($ps as $b)if($a!==$b)$peers[$a][]=$b;
 $ancestor=function($a,$b)use($children){$seen=[];$todo=[$a];while($todo){$v=array_pop($todo);if(isset($seen[$v]))continue;$seen[$v]=true;if($v===$b)return true;foreach($children[$v]??[] as $c)$todo[]=$c;}return false;};
 for($round=0;$round<count($levels);$round++){ $changed=false;
 foreach($levels as $id=>$level)if(empty($parents[$id]))foreach(array_unique($peers[$id]??[]) as $p)if(isset($levels[$p])&&!empty($parents[$p])&&$levels[$id]<$levels[$p]&&!$ancestor($id,$p)&&!$ancestor($p,$id)){$levels[$id]=$levels[$p];$changed=true;}
 foreach($levels as $id=>$level)foreach($parents[$id]??[] as $p)if(isset($levels[$p])&&$levels[$id]<=$levels[$p]){$levels[$id]=$levels[$p]+1;$changed=true;}if(!$changed)break; }
 // Unrelated people are explicitly separated rather than presented as ancestors.
 $groups=[];$unlinked=[];foreach($people as $id=>$p)if(isset($visible[$id])){if(empty($parents[$id])&&empty($children[$id])&&empty($partners[$id]))$unlinked[]=$id;else $groups[$levels[$id]][]=$id;}ksort($groups);$position=[];
 foreach($groups as &$ids){
  $key=function($id)use($parents,$partners,$position,$people){
   $members=array_merge([$id],$partners[$id]??[]);$choices=[];
   foreach($members as $member)foreach($parents[$member]??[] as $p)if(isset($position[$p]))$choices[]=[$position[$p],$people[$member]['birthday']?:'9999-12-31',$member];
   if(!$choices)return [PHP_INT_MAX,$people[$id]['birthday']?:'9999-12-31',$id];
   sort($choices);return $choices[0];
  };
  usort($ids,fn($a,$b)=>$key($a)<=>$key($b)?:strcmp($people[$a]['name'],$people[$b]['name']));
  $ordered=[];$remaining=array_fill_keys($ids,true);
  foreach($ids as $id){if(!isset($remaining[$id]))continue;$unit=[$id];unset($remaining[$id]);foreach(array_unique($partners[$id]??[]) as $peer)if(isset($remaining[$peer])){$unit[]=$peer;unset($remaining[$peer]);}$groupPosition=count($ordered);foreach($unit as $member){$ordered[]=$member;$position[$member]=$groupPosition;}}
  $ids=$ordered;
 }unset($ids);
 echo '<h1>Onze stamboom</h1><p>Volg onze familie door de generaties. Rode lijnen verbinden partners. Groene lijnen bundelen gemeenschappelijke kinderen; bij een samengesteld gezin loopt de lijn uitsluitend vanaf de betreffende ouder.</p><section class="card"><form method="get" class="community-inline"><input type="hidden" name="page" value="tree"><label>Familietak<select name="root"><option value="0">Hele familie</option>';foreach($people as $id=>$p)echo '<option value="'.$id.'" '.($root===$id?'selected':'').'>'.h($p['name']).'</option>';echo '</select></label><button>Bekijken</button></form></section>';
 if($me['role']==='admin'&&isset($_GET['manage'])){echo '<section class="card"><details open><summary>Partners beheren</summary><form method="post" class="community-inline">';fields('partner_add');foreach(['person1'=>'Persoon','person2'=>'Partner'] as $key=>$label){echo '<label>'.h($label).'<select name="'.$key.'" required><option value="">Kies</option>';foreach($people as $id=>$p)echo '<option value="'.$id.'">'.h($p['name']).'</option>';echo '</select></label>';}echo '<button>Partner koppelen</button></form><div class="community-partners">';foreach($partners as $a=>$ps)foreach($ps as $b)if($a<$b){echo '<form method="post" class="community-inline">';fields('partner_remove');echo '<input type="hidden" name="person1" value="'.$a.'"><input type="hidden" name="person2" value="'.$b.'"><span>'.h($people[$a]['name'].' & '.$people[$b]['name']).'</span><button class="secondary">Ontkoppelen</button></form>';}echo '</div><p><a href="?page=connections">Ouders en kinderen koppelen →</a></p></details></section>';}
 echo '<section class="card tree-viewer" id="tree-viewer"><div class="tree-toolbar"><div><button type="button" id="tree-fullscreen">⛶ Volledig scherm</button><button type="button" id="tree-fit" class="secondary">Alles in beeld</button><button type="button" id="tree-print" class="secondary">Afdrukken / PDF</button></div><div><button type="button" id="tree-minus" class="secondary" aria-label="Uitzoomen">−</button><span id="tree-zoom-label" aria-live="polite">100%</span><button type="button" id="tree-plus" class="secondary" aria-label="Inzoomen">+</button><button type="button" id="tree-reset" class="secondary">100%</button></div><small>Sleep om te bewegen · gebruik +/− om te zoomen</small></div><div class="tree-scroll" id="tree-viewport" tabindex="0" aria-label="Stamboom, versleepbaar en zoombaar"><div class="tree-stage" id="tree-stage"><div class="tree-canvas" id="tree-canvas"><svg id="tree-lines" aria-hidden="true"></svg>';
 foreach($groups as $level=>$ids){
  echo '<div class="tree-generation"><h2>Generatie '.($level+1).'</h2><div class="tree-row">';
  $remaining=array_fill_keys($ids,true);
  foreach($ids as $id){if(!isset($remaining[$id]))continue;
   $unit=[];$todo=[$id];while($todo){$a=array_pop($todo);if(!isset($remaining[$a]))continue;unset($remaining[$a]);$unit[]=$a;foreach($partners[$a]??[] as $p)if(isset($remaining[$p]))$todo[]=$p;}
   if(count($unit)===2){$rank=fn($p)=>match($people[$p]['gender']??'unknown'){'male'=>0,'female'=>2,default=>1};usort($unit,fn($a,$b)=>$rank($a)<=>$rank($b)?:strcmp($people[$a]['name'],$people[$b]['name']));}
   echo '<div class="tree-unit" data-unit="'.min($unit).'" data-level="'.$level.'">';
   foreach($unit as $uid){$p=$people[$uid];echo '<article class="tree-person" id="tree-person-'.$uid.'" data-parents="'.h(implode(',',array_filter($parents[$uid]??[],fn($p)=>isset($visible[$p])))).'" data-partners="'.h(implode(',',array_filter($partners[$uid]??[],fn($p)=>isset($visible[$p])))).'">';
    if($p['has_photo'])echo '<img src="'.h(familyPhotoUrl($p)).'" alt="">';else echo '<span class="tree-avatar">'.h((preg_split('//u',$p['name'],-1,PREG_SPLIT_NO_EMPTY)[0]??'?')).'</span>';
    echo '<strong>'.h($p['name']).'</strong>';if($p['birthday'])echo '<small>'.h(date('d/m/Y',strtotime($p['birthday']))).'</small>';if($p['deceased'])echo '<small>'.h(familyLifeLabel($p)).'</small>';echo '<a href="?page=tree&amp;root='.$uid.'">Familietak</a></article>';
   }echo '</div>';
  }echo '</div></div>';
 }echo '</div></div></div>';if(!$groups)echo '<p>Nog geen relaties in deze tak. Koppel personen via Gezinnen verbinden.</p>';echo '</section>';
 if($unlinked){echo '<section class="card"><h2>Nog niet gekoppeld ('.count($unlinked).')</h2><div class="tree-unlinked">';foreach($unlinked as $id)echo '<span>'.h($people[$id]['name']).'</span>';echo '</div></section>';}
}
function communityPinned($me): void {$rows=q('SELECT n.*,m.name AS author FROM family_news n LEFT JOIN members m ON m.id=n.author_id WHERE n.hidden=0 AND n.pinned=1 ORDER BY n.created_at DESC LIMIT 3')->fetchAll();if(!$rows)echo '<p>Geen vastgepinde berichten.</p>';foreach($rows as $p)communityNews($p,$me,true);echo '<a class="action-link" href="?page=news">Naar familienieuws →</a>';}
function communityLatest($me): void {$rows=q('SELECT n.*,m.name AS author FROM family_news n LEFT JOIN members m ON m.id=n.author_id WHERE n.hidden=0 ORDER BY n.created_at DESC LIMIT 3')->fetchAll();if(!$rows)echo '<p class="muted">Deel als eerste een verhaal.</p>';foreach($rows as $p)communityNews($p,$me,true);echo '<a class="action-link" href="?page=news">Alle berichten →</a>';}
function communitySpotlight(): bool {$count=(int)q('SELECT COUNT(*) FROM family_photos p WHERE '.communityPhotoFilter())->fetchColumn();if(!$count)return false;$offset=(int)date('z')%$count;$p=q('SELECT p.id,p.caption FROM family_photos p WHERE '.communityPhotoFilter().' ORDER BY p.id LIMIT 1 OFFSET '.$offset)->fetch();if(!$p)return false;communityImg($p,'spotlight-photo');echo '<p>'.h($p['caption']?:'Een mooie familieherinnering').'</p><a class="action-link" href="?page=photos">Bekijk alle foto’s →</a>';return true;}

function communityAlbumTile($id,$name,$desc,$total,$where,$args): void {
 $photo=communityPhotos($where,$args,1)[0]??null;echo '<a class="community-album-link" href="?page=photos&amp;album='.h($id).'">';
 if($photo)echo '<img loading="lazy" src="?page=family_media&amp;id='.(int)$photo['id'].'" alt="">';else echo '<span class="album-placeholder" aria-hidden="true">▧</span>';
 echo '<strong>'.h($name).'</strong><span>'.(int)$total.' foto’s</span>';if($desc)echo '<p>'.h($desc).'</p>';echo '</a>';
}
function communityRandomAlbum(): void {
 echo '<section class="card"><h2>📚 Album in de kijker</h2>';
 $a=q('SELECT a.*, (SELECT COUNT(*) FROM family_photos p WHERE p.album_id=a.id AND '.communityPhotoFilter().') AS total FROM family_albums a WHERE a.hidden=0 ORDER BY (EXISTS(SELECT 1 FROM family_photos p WHERE p.album_id=a.id AND '.communityPhotoFilter().')) DESC,RAND() LIMIT 1')->fetch();
 if($a){communityAlbumTile($a['id'],$a['name'],$a['description'],(int)$a['total'],' AND p.album_id=?',[$a['id']]);}else{$count=(int)q('SELECT COUNT(*) FROM family_photos p WHERE '.communityPhotoFilter().' AND p.album_id IS NULL')->fetchColumn();if($count)communityAlbumTile('general','Algemene galerij','',$count,' AND p.album_id IS NULL',[]);else echo '<p class="muted">Nog geen albums aangemaakt.</p>';}echo '<p><a class="action-link" href="?page=photos">Bekijk alle fotoalbums →</a></p></section>';
}
