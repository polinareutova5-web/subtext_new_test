<?php
declare(strict_types=1);
require_once __DIR__.'/../app/bootstrap.php';
if($argc!==2)throw new RuntimeException('Pass the owner credential CSV path.');
$path=$argv[1];
if(!is_file($path))throw new RuntimeException('Owner credential export was not created.');
$rows=file($path,FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES);
if(count($rows)!==2)throw new RuntimeException('Owner credential export must contain one account only.');
$header=str_getcsv($rows[0]);$values=str_getcsv($rows[1]);
if($header!==['login','temporary_password','must_change_password']||count($values)!==3)throw new RuntimeException('Unexpected owner credential export format.');
[$login,$password,$mustChange]=$values;
if($mustChange!=='yes'||strlen($password)<24)throw new RuntimeException('Temporary owner password is missing or first-login change is disabled.');
$q=db()->prepare('SELECT a.password_hash,a.account_type,a.must_change_password,t.role FROM auth_accounts a JOIN teacher_profiles t ON t.id=a.teacher_id WHERE a.login_normalized=?');
$q->execute([mb_strtolower($login)]);$account=$q->fetch();
if(!$account||$account['account_type']!=='owner'||$account['role']!=='owner'||(int)$account['must_change_password']!==1||!password_verify($password,$account['password_hash'])){
    throw new RuntimeException('Owner account was not securely created.');
}
$q=db()->prepare('SELECT COUNT(*) FROM teacher_courses tc JOIN teacher_profiles t ON t.id=tc.teacher_id WHERE t.legacy_login=?');
$q->execute([$login]);
if((int)$q->fetchColumn()<1)throw new RuntimeException('Owner course access was not initialized.');
$permissions=fileperms($path);
if($permissions!==false&&(($permissions&0777)!==0600))throw new RuntimeException('Credential export permissions must be 0600.');
echo "Owner account provisioning smoke test passed.\n";
