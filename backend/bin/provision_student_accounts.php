<?php
declare(strict_types=1);

// Create an individual first-login credential for every active student without an account.
// The plaintext export is created once outside the public web root; only password hashes enter MySQL.
require_once __DIR__ . '/../app/bootstrap.php';

if (PHP_SAPI !== 'cli') { fwrite(STDERR, "CLI only.\n"); exit(1); }
if ($argc !== 2) {
    fwrite(STDERR, "Usage: php provision_student_accounts.php <absolute-private-output.csv>\n");
    exit(2);
}
$outputPath=$argv[1];
$normalized=str_replace('\\','/',$outputPath);
if (!str_starts_with($outputPath,DIRECTORY_SEPARATOR) || preg_match('~/(public|public_html|www)(/|$)~i',$normalized)) {
    fwrite(STDERR,"Output must be an absolute path outside the public web root.\n");exit(2);
}
$out=@fopen($outputPath,'x');
if(!$out){fwrite(STDERR,"Output file already exists or cannot be created.\n");exit(2);}
@chmod($outputPath,0600);
$pdo=db();$created=0;$skipped=0;
$pdo->beginTransaction();
try{
    fputcsv($out,['student_id','student_name','temporary_password']);
    $students=$pdo->query('SELECT id,legacy_id,display_name FROM student_profiles WHERE is_active=1 ORDER BY legacy_id FOR UPDATE')->fetchAll();
    $exists=$pdo->prepare('SELECT id FROM auth_accounts WHERE student_id=? LIMIT 1');
    $insert=$pdo->prepare('INSERT INTO auth_accounts(id,login_normalized,password_hash,account_type,student_id,must_change_password,is_active) VALUES(?,?,?,"student",?,1,1)');
    foreach($students as $student){
        $exists->execute([$student['id']]);
        if($exists->fetchColumn()){$skipped++;continue;}
        $temporaryPassword=bin2hex(random_bytes(16));
        $insert->execute([uuid(),mb_strtolower((string)$student['legacy_id']),password_hash($temporaryPassword,PASSWORD_DEFAULT),$student['id']]);
        fputcsv($out,[$student['legacy_id'],$student['display_name'],$temporaryPassword]);
        $created++;
    }
    fflush($out);$pdo->commit();fclose($out);@chmod($outputPath,0600);
    echo "Active students: ".count($students)."; accounts created: {$created}; existing accounts skipped: {$skipped}.\n";
    echo "One-time credentials exported. Distribute securely and permanently delete the export after delivery.\n";
}catch(Throwable $e){
    if($pdo->inTransaction())$pdo->rollBack();
    fclose($out);@unlink($outputPath);
    fwrite(STDERR,"Provisioning failed; transaction rolled back: ".$e->getMessage()."\n");exit(1);
}
