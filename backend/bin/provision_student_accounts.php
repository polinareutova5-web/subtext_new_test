<?php
declare(strict_types=1);

// Run only against the staging database after student profiles have been imported.
// Example: php provision_student_accounts.php students.csv /private/path/student-initial-passwords.csv
require_once __DIR__ . '/../app/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}
if ($argc !== 3) {
    fwrite(STDERR, "Usage: php provision_student_accounts.php <students.csv> <private-output.csv>\n");
    exit(2);
}

$inputPath = $argv[1];
$outputPath = $argv[2];
if (!is_file($inputPath) || !is_readable($inputPath)) {
    fwrite(STDERR, "Input CSV is not readable.\n");
    exit(2);
}
if (!str_starts_with($outputPath, DIRECTORY_SEPARATOR) || str_contains(str_replace('\\', '/', $outputPath), '/public/')) {
    fwrite(STDERR, "Output must be an absolute path outside the public document root.\n");
    exit(2);
}
$out = @fopen($outputPath, 'x');
if (!$out) {
    fwrite(STDERR, "Output file already exists or cannot be created.\n");
    exit(2);
}
@chmod($outputPath, 0600);
$in = fopen($inputPath, 'r');
if (!$in) {
    fclose($out);
    @unlink($outputPath);
    fwrite(STDERR, "Could not open input CSV.\n");
    exit(2);
}

$pdo = db();
$created = 0;
$skipped = 0;
$pdo->beginTransaction();
try {
    fputcsv($out, ['student_id', 'student_name', 'temporary_password']);
    $header = fgetcsv($in);
    if (!$header) throw new RuntimeException('CSV must include a header row.');
    $header = array_map(static fn($v) => mb_strtolower(trim((string)$v)), $header);
    $idIndex = array_search('legacy_id', $header, true);
    $nameIndex = array_search('display_name', $header, true);
    if ($idIndex === false) $idIndex = array_search('userid', $header, true);
    if ($nameIndex === false) $nameIndex = array_search('username', $header, true);
    if ($idIndex === false) throw new RuntimeException('CSV needs legacy_id (or userId) column.');

    $find = $pdo->prepare('SELECT id,legacy_id,display_name,is_active FROM student_profiles WHERE legacy_id=? LIMIT 1 FOR UPDATE');
    $existing = $pdo->prepare('SELECT id FROM auth_accounts WHERE student_id=? LIMIT 1');
    $insert = $pdo->prepare('INSERT INTO auth_accounts(id,login_normalized,password_hash,account_type,student_id,must_change_password,is_active) VALUES(?,?,?,"student",?,1,1)');

    while (($row = fgetcsv($in)) !== false) {
        $legacyId = trim((string)($row[$idIndex] ?? ''));
        if ($legacyId === '') continue;
        $find->execute([$legacyId]);
        $student = $find->fetch();
        if (!$student || (int)$student['is_active'] !== 1) {
            $skipped++;
            continue;
        }
        $existing->execute([$student['id']]);
        if ($existing->fetchColumn()) {
            $skipped++;
            continue;
        }
        $temporaryPassword = bin2hex(random_bytes(8));
        $insert->execute([
            uuid(),
            mb_strtolower($legacyId),
            password_hash($temporaryPassword, PASSWORD_DEFAULT),
            $student['id']
        ]);
        fputcsv($out, [$legacyId, $student['display_name'], $temporaryPassword]);
        $created++;
    }
    fflush($out);
    $pdo->commit();
    fclose($in);
    fclose($out);
    @chmod($outputPath, 0600);
    echo "Created: {$created}; skipped: {$skipped}.\n";
    echo "One-time credentials exported to the protected file. Distribute securely and delete the export after delivery.\n";
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    fclose($in);
    fclose($out);
    @unlink($outputPath);
    fwrite(STDERR, "Provisioning failed: " . $e->getMessage() . "\n");
    exit(1);
}
