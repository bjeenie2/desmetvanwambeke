<?php
// Separate parent-child links allow an adult to remain a child of their own parents.
function connectionsSchema(): void {
 connectionMembershipSchema();
 q("CREATE TABLE IF NOT EXISTS family_parent_links(parent_id INT NOT NULL,child_id INT NOT NULL,PRIMARY KEY(parent_id,child_id),INDEX(child_id),FOREIGN KEY(parent_id) REFERENCES family_people(id) ON DELETE CASCADE,FOREIGN KEY(child_id) REFERENCES family_people(id) ON DELETE CASCADE)");
}
function connectionMembershipSchema(): void {
 q("CREATE TABLE IF NOT EXISTS family_memberships(person_id INT NOT NULL,family_id INT NOT NULL,PRIMARY KEY(person_id,family_id),INDEX(family_id),FOREIGN KEY(person_id) REFERENCES family_people(id) ON DELETE CASCADE,FOREIGN KEY(family_id) REFERENCES families(id) ON DELETE CASCADE)");
 q("INSERT IGNORE INTO family_memberships(person_id,family_id) SELECT id,family_id FROM family_people WHERE family_id IS NOT NULL");
}
function connectionGo($a,$b): never {
 header('Location: ?page=connections&parent1='.(int)$a.'&parent2='.(int)$b,true,303);exit;
}
function connectionActions($me,$action): void {
 if(!in_array($action,['connection_add','connection_remove','connection_household','connection_select'],true))return;
 phaseAdmin($me);global $db;
 $a=(int)($_POST['parent1']??0);$b=(int)($_POST['parent2']??0);$child=(int)($_POST['child']??0);
 $parents=array_values(array_unique(array_filter([$a,$b])));
 if(!$parents)fail('Kies minstens één ouder.');
 $db->beginTransaction();
 try{
  $people=[];foreach(q('SELECT id,account_id,name,family_id FROM family_people WHERE archived=0 ORDER BY id FOR UPDATE') as $p)$people[(int)$p['id']]=$p;
  foreach($parents as $id)if(!isset($people[$id]))throw new RuntimeException('Onbekende ouder.');
  $links=q('SELECT parent_id,child_id FROM family_parent_links FOR UPDATE')->fetchAll();
  $graph=[];foreach($links as $l)$graph[(int)$l['parent_id']][]=(int)$l['child_id'];
  if(count($parents)===2&&in_array($action,['connection_select','connection_household','connection_add'],true)){ $pair=$parents;sort($pair);q('INSERT IGNORE INTO family_partners VALUES(?,?)',$pair); }
  if($action==='connection_select'){ /* selecting two parents explicitly saves a partner pair */ }
  elseif($action==='connection_household'){
   $ids=$parents;foreach($parents as $id)foreach($graph[$id]??[] as $c)if(isset($people[$c]))$ids[]=$c;
   $ids=array_unique($ids);$family=(int)($_POST['family']??0);$name=trim($_POST['family_name']??'');
   if(!$family){if(!$name||strlen($name)>120)throw new RuntimeException('Vul een gezinsnaam in.');q('INSERT INTO families(name) VALUES(?)',[$name]);$family=(int)$db->lastInsertId();}
   elseif(!q('SELECT id FROM families WHERE id=?',[$family])->fetch())throw new RuntimeException('Onbekend gezin.');
   foreach($ids as $id){q('INSERT IGNORE INTO family_memberships(person_id,family_id) VALUES(?,?)',[$id,$family]);q('UPDATE family_people SET family_id=COALESCE(family_id,?) WHERE id=?',[$family,$id]);if($people[$id]['account_id'])q('UPDATE members SET family_id=COALESCE(family_id,?) WHERE id=?',[$family,$people[$id]['account_id']]);}
  }else{
   if(!isset($people[$child])||in_array($child,$parents,true))throw new RuntimeException('Kies een ander familielid als kind.');
   if($action==='connection_add'){
    $seen=[];$stack=[$child];while($stack){$v=array_pop($stack);if(isset($seen[$v]))continue;$seen[$v]=true;foreach($graph[$v]??[] as $next)$stack[]=$next;}
    $target=(int)($_POST['link_parent']??0);if($target&&!in_array($target,$parents,true))throw new RuntimeException('Ongeldige ouder.');$targets=$target?[$target]:$parents;
    foreach($targets as $id){if(isset($seen[$id]))throw new RuntimeException('Deze koppeling zou een kring in de stamboom maken.');q('INSERT IGNORE INTO family_parent_links(parent_id,child_id) VALUES(?,?)',[$id,$child]);}
   }else{ $parent=(int)($_POST['remove_parent']??0);if(!in_array($parent,$parents,true))throw new RuntimeException('Ouder niet geselecteerd.');q('DELETE FROM family_parent_links WHERE parent_id=? AND child_id=?',[$parent,$child]);}
  }
  $db->commit();$_SESSION['connection_notice']='Opgeslagen.';
 }catch(Throwable $e){$db->rollBack();$_SESSION['connection_notice']=$e instanceof RuntimeException&&!($e instanceof PDOException)?$e->getMessage():'Niet opgeslagen. Controleer het gezin en probeer opnieuw.';}
 connectionGo($a,$b);
}
function connectionsPage($me): bool {
 phaseAdmin($me);
 $people=[];foreach(q('SELECT id,name,birthday,family_id FROM family_people WHERE archived=0 ORDER BY name,birthday') as $p)$people[(int)$p['id']]=$p;
 $a=(int)($_GET['parent1']??0);$b=(int)($_GET['parent2']??0);if(!isset($people[$a]))$a=0;if(!isset($people[$b])||$a===$b)$b=0;
 $parents=array_values(array_filter([$a,$b]));$links=[];foreach(q('SELECT parent_id,child_id FROM family_parent_links') as $l)if(isset($people[$l['child_id']])&&in_array((int)$l['parent_id'],$parents,true))$links[(int)$l['child_id']][]=(int)$l['parent_id'];
 $memberships=[];foreach(q('SELECT fm.person_id,f.name FROM family_memberships fm JOIN families f ON f.id=fm.family_id ORDER BY f.name') as $m)$memberships[(int)$m['person_id']][]=$m['name'];
 $label=fn($p)=>$p['name'].($p['birthday']?' · '.date('Y',strtotime($p['birthday'])):'');
 $opts=function($selected)use($people,$label){echo '<option value="0">— Kies een persoon —</option>';foreach($people as $id=>$p)echo '<option value="'.$id.'" '.($id===$selected?'selected':'').'>'.h($label($p)).'</option>';};
 $hidden=function($action)use($a,$b){fields($action);echo '<input type="hidden" name="parent1" value="'.$a.'"><input type="hidden" name="parent2" value="'.$b.'">';};
 echo '<h1>Gezinnen verbinden</h1><p>Kies één of twee ouders. Twee geselecteerde ouders worden als partners opgeslagen wanneer je het gezin laadt. Kies per kind de daadwerkelijke ouder(s), ook bij samengestelde gezinnen.</p>';
 if(isset($_SESSION['connection_notice'])){echo '<p class="card" role="status">'.h($_SESSION['connection_notice']).'</p>';unset($_SESSION['connection_notice']);}
 echo '<section class="card"><form method="post" class="connection-parents">';fields('connection_select');echo '<label>Ouder 1<select name="parent1">';$opts($a);echo '</select></label><label>Ouder 2 (optioneel)<select name="parent2">';$opts($b);echo '</select></label><button>Gezin laden / partners opslaan</button></form></section>';
 if(!$parents){echo '<section class="card"><h2>Kies eerst de ouders</h2><p>Daarna verschijnen de familieleden die je kunt koppelen.</p></section>';return true;}
 echo '<div class="connections-board"><section class="card"><h2>Familieleden</h2><label>Zoeken<input id="connection-search" type="search" placeholder="Naam zoeken"></label><p class="muted">Sleep of klik op +.</p><div class="connection-list" id="connection-source">';
 foreach($people as $id=>$p){if(in_array($id,$parents,true)||!empty($links[$id]))continue;echo '<form class="connection-person" method="post" draggable="true" data-person="'.$id.'" data-name="'.h($label($p)).'">';$hidden('connection_add');echo '<input type="hidden" name="child" value="'.$id.'"><span>'.h($label($p)).'</span>';if(count($parents)===2){echo '<select name="link_parent" aria-label="Ouder van '.h($p['name']).'"><option value="0">Beide ouders</option>';foreach($parents as $parent)echo '<option value="'.$parent.'">'.h($people[$parent]['name']).'</option>';echo '</select>';}echo '<button aria-label="Koppel '.h($p['name']).'">+</button></form>';}
 echo '</div></section><section class="card connection-target" id="connection-target"><h2>';echo h(implode(' & ',array_map(fn($id)=>$people[$id]['name'],$parents)));echo '</h2>';foreach($parents as $id)echo '<p class="muted">'.h($people[$id]['name']).': '.h(implode(' · ',$memberships[$id]??[])?:'Nog geen gezinsgroep').'</p>';echo '<p class="connection-drop">↓ Sleep kinderen naar dit vak</p><h3>Gekoppelde kinderen ('.count($links).')</h3>';
 if(!$links)echo '<p class="muted">Nog geen kinderen gekoppeld.</p>';
 foreach($links as $id=>$ps){echo '<div class="connection-child"><strong>'.h($label($people[$id])).'</strong>';foreach($ps as $parent){echo '<form method="post">';$hidden('connection_remove');echo '<input type="hidden" name="child" value="'.$id.'"><input type="hidden" name="remove_parent" value="'.$parent.'"><span>'.h($people[$parent]['name']).'</span><button class="secondary" aria-label="Ontkoppel '.h($people[$id]['name'].' van '.$people[$parent]['name']).'">×</button></form>';}foreach(array_diff($parents,$ps) as $parent){echo '<form method="post">';$hidden('connection_add');echo '<input type="hidden" name="child" value="'.$id.'"><input type="hidden" name="link_parent" value="'.$parent.'"><span>Ook kind van '.h($people[$parent]['name']).'</span><button class="secondary" aria-label="Koppel ook aan '.h($people[$parent]['name']).'">+</button></form>';}echo '</div>';}
 echo '</section></div><section class="card"><h2>Optioneel: zet dit gezin ook in de ledenlijst</h2><p>Hiermee groepeer je de gekozen ouders en hun gekoppelde kinderen in een bestaand of nieuw huishouden. Een persoon kan bij meerdere gezinnen horen: eerdere gezinskoppelingen blijven behouden.</p><form method="post">';$hidden('connection_household');echo '<label>Bestaand gezin<select name="family">';families();echo '</select></label><label>Of nieuw gezin aanmaken<input name="family_name" maxlength="120" placeholder="Naam gezin"></label><button>Gezinsgroep bewaren</button></form></section>';
 return true;
}
