<?php
declare(strict_types=1);
require_once __DIR__ . '/../app/bootstrap.php';

if (!extension_loaded('mysqli')) throw new RuntimeException('mysqli extension is required.');
$stmt=db()->prepare('SELECT ? AS probe_value');
$stmt->execute(['subtext-mysqli-ok']);
if($stmt->fetchColumn()!=='subtext-mysqli-ok')throw new RuntimeException('Prepared statement binding/fetch failed.');
$courses=db()->query('SELECT code FROM course_catalog ORDER BY sort_order')->fetchAll();
if(count($courses)!==9)throw new RuntimeException('Expected 9 seeded course rows.');
if(normalizeCourse('español')!=='spanish'||normalizeCourse('английский')!=='english')throw new RuntimeException('Course alias normalization failed.');
$pdo=db();$pdo->beginTransaction();$pdo->rollBack();
echo "mysqli smoke test passed.\n";
