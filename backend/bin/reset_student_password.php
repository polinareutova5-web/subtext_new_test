<?php
declare(strict_types=1);
require_once __DIR__ . '/../app/bootstrap.php';

if(PHP_SAPI!=='cli'){fwrite(STDERR,"CLI only.\n");exit(1);}
if($argc!==3){fwrite(STDERR,"Usage: php reset_student_password.php <student-legacy-id> <absolute-private-output.csv>\n");exit(2);}
$legacyId=trim($argv[1]);$outputPath=$argv[2];$normalized=str_replace('\\','/',$outputPath);
if($legacyId===''||!str_starts_with($outputPath,DIRECTORY_SEPARATOR)||preg_match('~/(public|public_html|www)(/|$)~i',$normalized)){
    fwrite(STDERR,"Student ID and an absolute output path outside the public web root are required.\n");exit(2);
}
$out=@fopen($outputPath,'x');if(!$out){fwrite(STDERR,"Output file already exists or cannot be created.\n");exit(2);}
@chmod($outputPath,0600);$pdo=db();$pdo->beginTransaction();
try{
    $q=$pdo->prepare('SELECT id,legacy_id,display_name FROM student_profiles WHERE legacy_id=? AND is_active=1 FOR UPDATE');
    $q->execute([$legacyId]);$student=$q->fetch();
    if(!$student)throw new RuntimeException('Active student was not found.');
    $password=bin2hex(random_bytes(16));$hash=password_hash($password,PASSWORD_DEFAULT);
    $account=$pdo->prepare('SELECT id FROM auth_accounts WHERE student_id=? FOR UPDATE');$account->execute([$student['id']]);$accountId=$account->fetchColumn();
    if($accountId){
        $pdo->prepare('UPDATE auth_accounts SET password_hash=?,must_change_password=1,is_active=1,password_changed_at=NULL WHERE id=?')->execute([$hash,$accountId]);
        $pdo->prepare('DELETE FROM auth_sessions WHERE account_id=?')->execute([$accountId]);
    }else{
        $pdo->prepare('INSERT INTO auth_accounts(id,login_normalized,password_hash,account_type,student_id,must_change_password,is_active) VALUES(?,?,?,"student",?,1,1)')
            ->execute([uuid(),mb_strtolower((string)$student['legacy_id']),$hash,$student['id']]);
    }
    $pdo->prepare('INSERT INTO audit_log(id,actor_account_id,action,entity_type,entity_id,metadata) VALUES(?,NULL,?,?,?,?)')->execute([uuid(),'student.password_reset','student',$student['id'],json_encode(['method'=>'cli'],JSON_THROW_ON_ERROR)]);
    fputcsv($out,['student_id','student_name','temporary_password']);
    fputcsv($out,[$student['legacy_id'],$student['display_name'],$password]);
    fflush($out);$pdo->commit();fclose($out);@chmod($outputPath,0600);
    echo "Temporary password reset for one active student. Distribute the private export securely and delete it after delivery.\n";
}catch(Throwable $e){
    if($pdo->inTransaction())$pdo->rollBack();
    fclose($out);@unlink($outputPath);
    fwrite(STDERR,"Password reset failed; transaction rolled back: ".$e->getMessage()."\n");exit(1);
}
