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
$dir=dirname($output);
if(!str_starts_with($output,DIRECTORY_SEPARATOR)||!is_dir($dir)||!is_writable($dir)){
    fwrite(STDERR,"Use an absolute output path in an existing private writable directory.\\n");exit(1);
}
$realDir=realpath($dir);$publicDir=realpath(__DIR__.'/../public');
if($realDir===false||($publicDir!==false&&($realDir===$publicDir||str_starts_with($realDir,$publicDir.DIRECTORY_SEPARATOR)))){
    fwrite(STDERR,"Credential export must be stored outside the public web directory.\\n");exit(1);
}
$fh=@fopen($output,'x');
if(!$fh){fwrite(STDERR,"Cannot create the one-time credential file. Choose a new private path.\\n");exit(1);}
$password=bin2hex(random_bytes(16));$teacherId=uuid();$accountId=uuid();
try{
    db()->beginTransaction();
    $q=db()->prepare('SELECT id FROM auth_accounts WHERE login_normalized=?');$q->execute([mb_strtolower($login)]);
    if($q->fetch())throw new RuntimeException('Login already exists.');
    db()->prepare('INSERT INTO teacher_profiles(id,display_name,legacy_login,role) VALUES(?,?,?,?)')->execute([$teacherId,$displayName,$login,$role]);
    db()->prepare('INSERT INTO auth_accounts(id,login_normalized,password_hash,account_type,teacher_id,must_change_password,is_active) VALUES(?,?,?,?,?,1,1)')
        ->execute([$accountId,mb_strtolower($login),password_hash($password,PASSWORD_DEFAULT),$role,$teacherId]);
    $grant=db()->prepare('INSERT INTO teacher_courses(id,teacher_id,course_id,access_level,is_active) VALUES(?,?,?, "edit",1)');
    foreach($courseRows as $course)$grant->execute([uuid(),$teacherId,$course['id']]);
    audit($accountId,'teacher.account_provisioned','teacher',$teacherId,['role'=>$role,'courses'=>array_column($courseRows,'code')]);
    if(fputcsv($fh,['login','temporary_password','must_change_password'])===false||fputcsv($fh,[$login,$password,'yes'])===false||!fflush($fh)){
        throw new RuntimeException('Could not write the one-time credential file.');
    }
    fclose($fh);$fh=null;
    if(!chmod($output,0600))throw new RuntimeException('Could not restrict credential file permissions.');
    db()->commit();
}catch(Throwable $e){
    if(db()->inTransaction())db()->rollBack();
    if(is_resource($fh))fclose($fh);
    @unlink($output);
    fwrite(STDERR,$e->getMessage()."\\n");exit(1);
}
echo "Teacher account created. One-time credentials: {$output}\\n";
