<?php
declare(strict_types=1);
require_once __DIR__ . '/../app/file_validation.php';
if($argc!==4)throw new RuntimeException('Expected DOCX, PPTX and invalid ZIP fixture paths.');
$docx=file_get_contents($argv[1]);$pptx=file_get_contents($argv[2]);$fake=file_get_contents($argv[3]);
if($docx===false||$pptx===false||$fake===false)throw new RuntimeException('Could not read file validation fixtures.');
if(!validHomeworkBytes($docx,'docx'))throw new RuntimeException('Valid DOCX structure was rejected.');
if(!validHomeworkBytes($pptx,'pptx'))throw new RuntimeException('Valid PPTX structure was rejected.');
if(validHomeworkBytes($fake,'docx'))throw new RuntimeException('Unrelated ZIP was accepted as DOCX.');
if(validHomeworkBytes($docx,'pptx'))throw new RuntimeException('DOCX was accepted as PPTX.');
if(!validHomeworkBytes('%PDF-1.7','pdf'))throw new RuntimeException('PDF signature check failed.');
if(!validHomeworkBytes("\x89PNG\r\n\x1A\n",'png'))throw new RuntimeException('PNG signature check failed.');
echo "Homework file validation smoke test passed.\n";
