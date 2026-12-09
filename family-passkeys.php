<?php
declare(strict_types=1);

const PASSKEY_DOMAIN = 'desmetvanwambeke.woodsmid.be';

function passkeyTables(): void {
    q("CREATE TABLE IF NOT EXISTS family_passkeys (
        id INT AUTO_INCREMENT PRIMARY KEY, member_id INT NOT NULL,
        credential_hash CHAR(64) NOT NULL UNIQUE, credential_id VARBINARY(1024) NOT NULL,
        public_key TEXT NOT NULL, user_handle CHAR(64) NOT NULL, counter BIGINT UNSIGNED NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY(member_id) REFERENCES members(id) ON DELETE CASCADE
    ) ENGINE=InnoDB");
}

function passkeyControl($me): void {
    echo '<section class="card" data-passkey data-csrf="'.h($_SESSION['csrf']).'">';
    if ($me) {
        passkeyTables();
        echo '<h2>Mijn passkeys</h2><p>Meld je op je toestel aan met Face ID, Touch ID of je toestelcode.</p>';
        foreach (q('SELECT id,created_at FROM family_passkeys WHERE member_id=? ORDER BY id',[$me['id']]) as $key) {
            echo '<form method="post">';
            fields('pk_remove');
            echo '<input type="hidden" name="id" value="'.(int)$key['id'].'">Passkey van '.h($key['created_at']).' <button class="secondary">Verwijderen</button></form>';
        }
        echo '<label>Bevestig je wachtwoord om een passkey toe te voegen<input type="password" data-current autocomplete="current-password"></label>';
    }
    echo '<button type="button" class="secondary" data-mode="'.($me?'create':'get').'" hidden>'.($me?'Passkey toevoegen':'Aanmelden met een passkey').'</button><p role="status"></p></section><script src="family-passkeys.js?v=2" defer></script>';
}

function passkeyReply($data): never {
    header('Content-Type: application/json');
    echo json_encode($data,JSON_THROW_ON_ERROR);
    exit;
}

function passkeyBinary(string $name): string {
    $str=$_POST[$name]??'';
    if (!is_string($str) || strlen($str)>65536 || !preg_match('/^[A-Za-z0-9_-]+$/D',$str)) throw new RuntimeException();
    $bytes=base64_decode(strtr($str,'-_','+/'),true);
    if ($bytes===false) throw new RuntimeException();
    return $bytes;
}

function passkeyAction($me,string $action): void {
    if (!in_array($action,['pk_remove','pk_create','pk_get','pk_finish'],true)) return;
    passkeyTables();
    if ($action==='pk_remove') {
        if (!$me) fail('Meld je eerst aan.');
        q('DELETE FROM family_passkeys WHERE member_id=? AND id=?',[$me['id'],(int)($_POST['id']??0)]);
        go('profile');
    }
    global $db;
    try {
        require_once __DIR__.'/lib/webauthn/src/WebAuthn.php';
        $web=new \lbuchs\WebAuthn\WebAuthn('Ons familiehuis',PASSKEY_DOMAIN,['none'],true);
        if ($action!=='pk_finish') {
            unset($_SESSION['passkey']);
            $handle=null;
            if ($action==='pk_create') {
                if (!$me) throw new RuntimeException();
                $ip=hash('sha256',$_SERVER['REMOTE_ADDR']??'');
                $email=hash('sha256',strtolower($me['email']));
                $recent=q('SELECT COUNT(*) FROM login_attempts WHERE (ip_hash=? OR email_hash=?) AND created_at>NOW()-INTERVAL 15 MINUTE',[$ip,$email])->fetchColumn();
                if ($recent>=10) {
                    http_response_code(429);passkeyReply(['error'=>'Te veel pogingen. Probeer over een kwartier opnieuw.']);
                }
                if (!password_verify((string)($_POST['current']??''),$me['password_hash'])) {
                    q('INSERT INTO login_attempts(ip_hash,email_hash) VALUES(?,?)',[$ip,$email]);
                    http_response_code(403);passkeyReply(['error'=>'Controleer je huidige wachtwoord.']);
                }
                $keys=q('SELECT credential_id,user_handle FROM family_passkeys WHERE member_id=?',[$me['id']])->fetchAll();
                $handle=$keys[0]['user_handle']??bin2hex(random_bytes(32));
                $options=$web->getCreateArgs(hex2bin($handle),$me['email'],$me['name'],90,true,true,null,array_column($keys,'credential_id'));
            } else {
                if ($me) throw new RuntimeException();
                $options=$web->getGetArgs([],90,true,true,true,true,true,true);
            }
            $_SESSION['passkey']=['challenge'=>$web->getChallenge()->getBinaryString(),'action'=>$action,
                'member'=>$me?(int)$me['id']:0,'handle'=>$handle,'end'=>time()+120];
            passkeyReply($options);
        }
        $pending=$_SESSION['passkey']??null;
        unset($_SESSION['passkey']);
        if (!$pending || time()>$pending['end'] || $pending['member']!==($me?(int)$me['id']:0)) throw new RuntimeException();
        $client=passkeyBinary('client');
        $origin=json_decode($client,true,16,JSON_THROW_ON_ERROR);
        if (($origin['origin']??null)!=='https://'.PASSKEY_DOMAIN || ($origin['crossOrigin']??false)) throw new RuntimeException();
        $id=passkeyBinary('id');
        if (strlen($id)>1024) throw new RuntimeException();
        if ($pending['action']==='pk_create') {
            $result=$web->processCreate($client,passkeyBinary('attestation'),$pending['challenge'],true);
            if (!hash_equals($result->credentialId,$id)) throw new RuntimeException();
            q('INSERT INTO family_passkeys(member_id,credential_hash,credential_id,public_key,user_handle,counter) VALUES(?,?,?,?,?,?)',
                [$me['id'],hash('sha256',$id),$id,$result->credentialPublicKey,$pending['handle'],$result->signatureCounter??0]);
            passkeyReply(['page'=>'profile']);
        }
        $db->beginTransaction();
        $key=q('SELECT * FROM family_passkeys WHERE credential_hash=? FOR UPDATE',[hash('sha256',$id)])->fetch();
        if (!$key || !hash_equals(hex2bin($key['user_handle']),passkeyBinary('handle'))) throw new RuntimeException();
        $u=user($key['member_id']);
        if (!$u || $u['must_change']) throw new RuntimeException();
        $web->processGet($client,passkeyBinary('auth'),passkeyBinary('signature'),$key['public_key'],$pending['challenge'],(int)$key['counter'],true);
        q('UPDATE family_passkeys SET counter=? WHERE id=?',[$web->getSignatureCounter()??0,$key['id']]);
        $db->commit();
        familySignIn($u);
        $shared=familySharedNews();unset($_SESSION['shared_news']);passkeyReply(['page'=>'home','news'=>$shared]);
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        http_response_code(400);
        passkeyReply(['error'=>'De passkey kon niet worden bevestigd. Probeer opnieuw of meld je aan met je wachtwoord.']);
    }
}
