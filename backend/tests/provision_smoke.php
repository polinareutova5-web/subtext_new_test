<?php
declare(strict_types=1);
require_once __DIR__ . '/../app/bootstrap.php';

if($argc!==2)throw new RuntimeException('Pass the one-time credential export path.');
$path=$argv[1];
$mode=fileperms($path)&0777;
if($mode!==0600)throw new RuntimeException('Credential export permissions must be 0600.');
$handle=fopen($path,'r');
$header=fgetcsv($handle);$row=fgetcsv($handle);$extra=fgetcsv($handle);fclose($handle);
if(!$header||!$row||$extra!==false)throw new RuntimeException('Expected exactly one synthetic student credential.');
[$legacyId,$name,$temporaryPassword]=$row;
$q=db()->prepare('SELECT a.password_hash,a.must_change_password FROM auth_accounts a JOIN student_profiles s ON s.id=a.student_id WHERE s.legacy_id=?');
$q->execute([$legacyId]);$account=$q->fetch();
if(!$account||!password_verify($temporaryPassword,$account['password_hash']))throw new RuntimeException('Temporary password is not represented by a valid password hash.');
if((int)$account['must_change_password']!==1)throw new RuntimeException('First-login password change must be required.');
if($account['password_hash']===$temporaryPassword)throw new RuntimeException('Plaintext password was stored.');
echo "Student credential provisioning smoke test passed.\n";
