<?php
function familySecuritySchema(): void {
    q("CREATE TABLE IF NOT EXISTS family_sessions(session_hash CHAR(64) PRIMARY KEY, member_id INT NOT NULL, version INT NOT NULL, last_seen BIGINT NOT NULL, expires_epoch BIGINT NOT NULL, INDEX(member_id), FOREIGN KEY(member_id) REFERENCES members(id) ON DELETE CASCADE) ENGINE=InnoDB");
    q("CREATE TABLE IF NOT EXISTS family_admin_audit(id BIGINT AUTO_INCREMENT PRIMARY KEY, actor_id INT NOT NULL, action_name VARCHAR(80) NOT NULL, subject_id INT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB");
}
function familyTrackSession(array $me): void {
    $now=time();
    if (($_SESSION['tracked_at']??0)>$now-60) return;
    q('DELETE FROM family_sessions WHERE expires_epoch<=?',[$now]);
    q('INSERT INTO family_sessions VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE version=VALUES(version),last_seen=VALUES(last_seen),expires_epoch=VALUES(expires_epoch)',[hash('sha256',session_id()),$me['id'],$me['auth_version'],$now,$_SESSION['until']]);
    $_SESSION['tracked_at']=$now;
}
function familyAuditAction($me,string $action): void {
    if (!$me || $me['role']!=='admin' || $me['must_change'] || !preg_match('/^[a-z_]{1,80}$/D',$action)) return;
    $subject=(int)($_POST['id']??0);
    register_shutdown_function(static function() use($me,$action,$subject){
        if (http_response_code()===303) {
            try {q('INSERT INTO family_admin_audit(actor_id,action_name,subject_id) VALUES(?,?,?)',[$me['id'],$action,$subject?:null]);}
            catch(Throwable $e){error_log('Family audit write failed');}
        }
    });
}
function familySecurityPage($me): void {
    phaseAdmin($me);
    echo '<h1>Beveiliging en back-ups</h1><section class="card"><h2>Dagelijkse back-up</h2>';
    $dates=glob(familyBackupDir().'/????-??-??/manifest.json')?:[];
    echo $dates ? '<p>Laatste back-up met geslaagde herstelproef: '.h(basename(dirname(end($dates)))).'.</p>' : '<p>Er is nog geen gecontroleerde back-up beschikbaar.</p>';
    echo '<p>Bewaartermijn: 14 dagen.</p></section><section class="card"><h2>Actieve sessies</h2>';
    foreach(q('SELECT m.name,s.last_seen,s.expires_epoch FROM family_sessions s JOIN members m ON m.id=s.member_id AND m.auth_version=s.version WHERE m.active=1 AND s.expires_epoch>? ORDER BY s.last_seen DESC',[time()]) as $s)
        echo '<p>'.h($s['name']).' · laatst gezien '.h(date('d/m/Y H:i',$s['last_seen'])).' · vervalt '.h(date('d/m/Y H:i',$s['expires_epoch'])).'</p>';
    echo '</section><section class="card"><h2>Recente beheerhandelingen</h2>';
    foreach(q("SELECT a.*,m.name FROM family_admin_audit a LEFT JOIN members m ON m.id=a.actor_id ORDER BY a.id DESC LIMIT 100") as $a)
        echo '<p>'.h($a['created_at']).' · '.h($a['name']??'Voormalige beheerder').' · '.h($a['action_name']).($a['subject_id']?' #'.(int)$a['subject_id']:'').'</p>';
    echo '</section>';
}
