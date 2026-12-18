<?php
declare(strict_types=1);
require_once __DIR__.'/../../app/bootstrap.php';
require_once __DIR__.'/../../app/teacher_api.php';
try{
 if(appConfig()['env']==='production'&&(empty($_SERVER['HTTPS'])||$_SERVER['HTTPS']==='off')){http_response_code(400);exit('HTTPS required');}
 if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET'){http_response_code(405);exit('Method not allowed');}
 $teacher=currentTeacher();
 $id=trim((string)($_GET['id']??''));if($id===''){http_response_code(400);exit('Missing file id');}
 $q=db()->prepare('SELECT h.storage_path,h.file_name,h.course_id FROM homework_submissions h WHERE h.id=? LIMIT 1');$q->execute([$id]);$row=$q->fetch();
 if(!$row){http_response_code(404);exit('File not found');}
 $courses=teacherAllowedCourses($teacher);$ids=array_column($courses,'id');
 if(!in_array($row['course_id'],$ids,true)){http_response_code(403);exit('Forbidden');}
 $root=appConfig()['homework_storage_path'];$relative=(string)($row['storage_path']??'');
 if($root===''||$relative===''||str_contains($relative,'..')||str_starts_with($relative,'/')||str_contains($relative,'\\')){http_response_code(404);exit('File not found');}
 $base=realpath($root);$path=realpath(rtrim($root,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$relative);
 if(!$base||!$path||!str_starts_with($path,$base.DIRECTORY_SEPARATOR)||!is_file($path)){http_response_code(404);exit('File not found');}
 $name=(string)($row['file_name']?:'homework-file');$name=preg_replace('/[^A-Za-z0-9._-]+/','_',basename($name))?:'homework-file';
 $ext=strtolower(pathinfo($name,PATHINFO_EXTENSION));$types=['pdf'=>'application/pdf','jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','doc'=>'application/msword','docx'=>'application/vnd.openxmlformats-officedocument.wordprocessingml.document','ppt'=>'application/vnd.ms-powerpoint','pptx'=>'application/vnd.openxmlformats-officedocument.presentationml.presentation'];
 header('Content-Type: '.($types[$ext]??'application/octet-stream'));header('Content-Length: '.filesize($path));header('Content-Disposition: attachment; filename="'.$name.'"');header('X-Content-Type-Options: nosniff');header('Cache-Control: private, no-store');
 readfile($path);exit;
}catch(Throwable $e){error_log('Subtext teacher file download: '.$e->getMessage());http_response_code(500);exit('Unable to download file');}
