<?php
declare(strict_types=1);
require_once __DIR__ . '/../app/bootstrap.php';

if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
if($argc<6){
    fwrite(STDERR,"Usage: php provision_teacher_account.php <login> <display-name> <course1,course2|*> <teacher|admin|owner> <output.csv>\n");
    exit(2);
}
[$script,$login,$displayName,$courseArg,$role,$output]=$argv;
$login=trim($login);$displayName=trim($displayName);$role=strtolower(trim($role));
if($login===''||$displayName===''||!in_array($role,['teacher','admin','owner'],true)){
    fwrite(STDERR,"Invalid login, display name or role.\n");exit(2);
}
$courses=[];
if($courseArg!=='*'){
    $courses=array_values(array_unique(array_filter(array_map('trim',explode(',',$courseArg)))));
    if(!$courses){fwrite(STDERR,"Specify at least one course or * for admin/owner.\n");exit(2);}
}
if($courseArg==='*'&&!in_array($role,['admin','owner'],true)){fwrite(STDERR,"Only admin/owner may use * courses.\n");exit(2);}
if(file_exists($output)){fwrite(STDERR,"Output file already exists; choose a new private path.\n");exit(2);}
$courseRows=[];
if($courseArg==='*'){$q=db()->prepare('SELECT id,code FROM course_catalog WHERE is_active=1');$q->execute();$courseRows=$q->fetchAll();}
else{
    $q=db()->prepare('SELECT id,code FROM course_catalog WHERE is_active=1');$q->execute();$available=$q->fetchAll();
    $byCode=[];foreach($available as $c)$byCode[$c['code']]=$c;
    foreach($courses as $code){if(!isset($byCode[$code])){fwrite(STDERR,"Unknown course: {$code}\n");exit(2);}$courseRows[]=$byCode[$code];}
}
$dir=dirname($output);if(!is_dir($dir)||!is_writable($dir)){fwrite(STDERR,"Output directory must exist and be writable before creating the account.\\n");exit(1);}
$password=bin2hex(random_bytes(12));$teacherId=uuid();$accountId=uuid();
db()->beginTransaction();
try{
    $q=db()->prepare('SELECT id FROM auth_accounts WHERE login_normalized=?');$q->execute([mb_strtolower($login)]);
    if($q->fetch())throw new RuntimeException('Login already exists.');
    db()->prepare('INSERT INTO teacher_profiles(id,display_name,legacy_login,role) VALUES(?,?,?,?)')->execute([$teacherId,$displayName,$login,$role]);
    db()->prepare('INSERT INTO auth_accounts(id,login_normalized,password_hash,account_type,teacher_id,must_change_password,is_active) VALUES(?,?,?,?,?,1,1)')
        ->execute([$accountId,mb_strtolower($login),password_hash($password,PASSWORD_DEFAULT),$role,$teacherId]);
    $grant=db()->prepare('INSERT INTO teacher_courses(id,teacher_id,course_id,access_level,is_active) VALUES(?,?,?,"edit",1)');
    foreach($courseRows as $course)$grant->execute([uuid(),$teacherId,$course['id']]);
    audit($accountId,'teacher.account_provisioned','teacher',$teacherId,['role'=>$role,'courses'=>array_column($courseRows,'code')]);
    db()->commit();
}catch(Throwable $e){db()->rollBack();fwrite(STDERR,$e->getMessage()."\n");exit(1);}
$dir=dirname($output);if(!is_dir($dir)||!is_writable($dir)){fwrite(STDERR,"Output directory must exist and be writable. Account was created; use a secure writable directory for credentials.\n");exit(1);}
$fh=fopen($output,'x');if(!$fh){fwrite(STDERR,"Cannot create credential file.\n");exit(1);}
fputcsv($fh,['login','temporary_password','must_change_password']);fputcsv($fh,[$login,$password,'yes']);fclose($fh);chmod($output,0600);
echo "Teacher account created. One-time credentials: {$output}\n";
