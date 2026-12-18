<?php
declare(strict_types=1);
require_once __DIR__ . '/../app/bootstrap.php';
if($argc!==2)throw new RuntimeException('Pass the password reset export path.');
$path=$argv[1];if((fileperms($path)&0777)!==0600)throw new RuntimeException('Reset export must have 0600 permissions.');
$fp=fopen($path,'r');fgetcsv($fp);$row=fgetcsv($fp);$extra=fgetcsv($fp);fclose($fp);
if(!$row||$extra!==false)throw new RuntimeException('Expected one reset credential row.');
[$legacyId,$name,$password]=$row;
$q=db()->prepare('SELECT a.id,a.password_hash,a.must_change_password FROM auth_accounts a JOIN student_profiles s ON s.id=a.student_id WHERE s.legacy_id=?');
$q->execute([$legacyId]);$account=$q->fetch();
if(!$account||!password_verify($password,$account['password_hash'])||(int)$account['must_change_password']!==1)throw new RuntimeException('Reset password was not correctly hashed or first-login reset was not required.');
$q=db()->prepare('SELECT COUNT(*) FROM auth_sessions WHERE account_id=?');$q->execute([$account['id']]);
if((int)$q->fetchColumn()!==0)throw new RuntimeException('Existing sessions were not revoked.');
$q=db()->prepare('SELECT COUNT(*) FROM audit_log WHERE action=? AND entity_id=(SELECT id FROM student_profiles WHERE legacy_id=?)');
$q->execute(['student.password_reset',$legacyId]);
if((int)$q->fetchColumn()!==1)throw new RuntimeException('Password reset audit entry is missing.');
echo "Student password reset smoke test passed.\n";
