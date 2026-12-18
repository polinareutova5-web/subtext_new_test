<?php
declare(strict_types=1);
require_once __DIR__.'/../app/bootstrap.php';
if(!extension_loaded('curl'))throw new RuntimeException('cURL extension required.');
$courseQ=db()->prepare('SELECT id FROM course_catalog WHERE code="english"');$courseQ->execute();$courseId=(string)$courseQ->fetchColumn();
$studentQ=db()->prepare('SELECT id,legacy_id FROM student_profiles WHERE legacy_id="student-1" LIMIT 1');$studentQ->execute();$student=$studentQ->fetch();
if(!$student||!$courseId)throw new RuntimeException('Synthetic student/course missing.');
$teacherId=uuid();$accountId=uuid();$login='teacher-smoke';$password='Temporary-Teacher-Password';
db()->prepare('INSERT INTO teacher_profiles(id,display_name,legacy_login,role) VALUES(?,?,?,"teacher")')->execute([$teacherId,'Synthetic Teacher',$login]);
db()->prepare('INSERT INTO auth_accounts(id,login_normalized,password_hash,account_type,teacher_id,must_change_password,is_active) VALUES(?,?,?,"teacher",?,0,1)')
 ->execute([$accountId,$login,password_hash($password,PASSWORD_DEFAULT),$teacherId]);
db()->prepare('INSERT INTO teacher_courses(id,teacher_id,course_id,access_level,is_active) VALUES(?,?,?,"edit",1)')->execute([uuid(),$teacherId,$courseId]);
$messageId=uuid();
db()->prepare('INSERT INTO support_messages(id,student_id,course_id,question) VALUES(?,?,?,?)')->execute([$messageId,$student['id'],$courseId,'Synthetic teacher support request']);
db()->prepare('INSERT INTO support_message_recipients(message_id,teacher_id,status) VALUES(?,?,"new")')->execute([$messageId,$teacherId]);

function teacherRequest(array $body,array $cookies=[],?string $csrf=null):array{
 $ch=curl_init('http://127.0.0.1:8080/api/index.php');$headers=['Accept: application/json','Content-Type: application/json'];
 if($csrf!==null)$headers[]='X-CSRF-Token: '.$csrf;
 $cookieParts=[];foreach($cookies as $k=>$v)$cookieParts[]=$k.'='.$v;
 curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HEADER=>true,CURLOPT_POST=>true,CURLOPT_HTTPHEADER=>$headers,CURLOPT_COOKIE=>implode('; ',$cookieParts),CURLOPT_POSTFIELDS=>json_encode($body),CURLOPT_TIMEOUT=>15]);
 $raw=curl_exec($ch);if($raw===false)throw new RuntimeException(curl_error($ch));
 $status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);$size=(int)curl_getinfo($ch,CURLINFO_HEADER_SIZE);$head=substr($raw,0,$size);$data=json_decode(substr($raw,$size),true);curl_close($ch);
 if(!is_array($data))throw new RuntimeException('Teacher API returned non-JSON: '.$status);
 $set=[];if(preg_match_all('/^Set-Cookie:\s*([^=;]+)=([^;]*)/mi',$head,$matches,PREG_SET_ORDER))foreach($matches as $m)$set[$m[1]]=$m[2];
 return ['status'=>$status,'data'=>$data,'cookies'=>$set];
}
function teacherAssert(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
$loginResponse=teacherRequest(['action'=>'teacher_login','login'=>$login,'password'=>$password]);
teacherAssert($loginResponse['status']===200&&($loginResponse['data']['success']??false),'Teacher login failed.');
$cookies=$loginResponse['cookies'];teacherAssert(isset($cookies['subtext_session'],$cookies['subtext_csrf']),'Teacher session cookies missing.');
$noCsrf=teacherRequest(['action'=>'teacher_reply_support','messageId'=>$messageId,'answer'=>'No CSRF'],$cookies);
teacherAssert($noCsrf['status']===419,'Teacher write request must require CSRF.');
$dashboard=teacherRequest(['action'=>'teacher_get_dashboard'],$cookies,$cookies['subtext_csrf']);
teacherAssert($dashboard['status']===200&&count($dashboard['data']['courses']??[])===1,'Teacher course scope is incorrect.');
$students=teacherRequest(['action'=>'teacher_get_students','course'=>'english'],$cookies,$cookies['subtext_csrf']);
teacherAssert($students['status']===200&&count($students['data']['students']??[])>=1,'Teacher student list failed.');
$forbidden=teacherRequest(['action'=>'teacher_get_students','course'=>'biology'],$cookies,$cookies['subtext_csrf']);
teacherAssert($forbidden['status']===403,'Teacher must not access an unassigned course.');
$homeworkList=teacherRequest(['action'=>'teacher_get_homework','course'=>'english'],$cookies,$cookies['subtext_csrf']);
teacherAssert($homeworkList['status']===200&&count($homeworkList['data']['homework']??[])>=1,'Teacher homework queue failed.');
$homeworkId=(string)($homeworkList['data']['homework'][0]['id']??'');
$review=teacherRequest(['action'=>'teacher_review_homework','course'=>'english','homeworkId'=>$homeworkId,'status'=>'Проверено','feedback'=>'Synthetic teacher feedback'],$cookies,$cookies['subtext_csrf']);
teacherAssert($review['status']===200,'Teacher homework review failed.');
$support=teacherRequest(['action'=>'teacher_get_support'],$cookies,$cookies['subtext_csrf']);
teacherAssert($support['status']===200&&count($support['data']['messages']??[])===1,'Teacher support queue failed.');
$reply=teacherRequest(['action'=>'teacher_reply_support','messageId'=>$messageId,'answer'=>'Synthetic reply'],$cookies,$cookies['subtext_csrf']);
teacherAssert($reply['status']===200&&($reply['data']['success']??false),'Teacher support reply failed.');
$check=db()->prepare('SELECT answer FROM support_messages WHERE id=?');$check->execute([$messageId]);
teacherAssert($check->fetchColumn()==='Synthetic reply','Teacher reply was not stored.');

$content=teacherRequest(['action'=>'teacher_get_content','course'=>'english'],$cookies,$cookies['subtext_csrf']);
teacherAssert($content['status']===200,'Teacher content read failed.');
$lesson=teacherRequest(['action'=>'teacher_save_lesson','course'=>'english','lessonNumber'=>'ci-teacher-lesson','title'=>'Teacher-created lesson','lessonUrl'=>'https://example.test/lesson'],$cookies,$cookies['subtext_csrf']);
teacherAssert($lesson['status']===200&&($lesson['data']['success']??false),'Teacher lesson creation failed.');
$material=teacherRequest(['action'=>'teacher_save_material','course'=>'english','title'=>'Teacher-created material','url'=>'https://example.test/material'],$cookies,$cookies['subtext_csrf']);
teacherAssert($material['status']===200,'Teacher material creation failed.');
$shop=teacherRequest(['action'=>'teacher_save_shop_item','course'=>'english','title'=>'Teacher-created item','price'=>10,'description'=>'CI test'],$cookies,$cookies['subtext_csrf']);
teacherAssert($shop['status']===200,'Teacher shop item creation failed.');
$achievement=teacherRequest(['action'=>'teacher_save_achievement','course'=>'english','title'=>'Teacher-created achievement'],$cookies,$cookies['subtext_csrf']);
teacherAssert($achievement['status']===200,'Teacher achievement creation failed.');
$progress=teacherRequest(['action'=>'teacher_update_progress','course'=>'english','studentProfileId'=>$student['id'],'progress'=>55,'level'=>'B1','schoolRank'=>'2'],$cookies,$cookies['subtext_csrf']);
teacherAssert($progress['status']===200,'Teacher progress update failed.');
$slot=teacherRequest(['action'=>'teacher_save_individual_slot','course'=>'english','date'=>'2027-01-10','time'=>'12:00'],$cookies,$cookies['subtext_csrf']);
teacherAssert($slot['status']===200,'Teacher individual slot creation failed.');
$group=teacherRequest(['action'=>'teacher_save_group_slot','course'=>'english','date'=>'2027-01-11','time'=>'13:00','title'=>'CI teacher group','capacity'=>2],$cookies,$cookies['subtext_csrf']);
teacherAssert($group['status']===200,'Teacher group slot creation failed.');
$orders=teacherRequest(['action'=>'teacher_get_orders','course'=>'english'],$cookies,$cookies['subtext_csrf']);
teacherAssert($orders['status']===200,'Teacher order list failed.');
if(!empty($orders['data']['orders'][0]['id'])){
 $orderUpdate=teacherRequest(['action'=>'teacher_update_order','course'=>'english','orderId'=>$orders['data']['orders'][0]['id'],'status'=>'В обработке'],$cookies,$cookies['subtext_csrf']);
 teacherAssert($orderUpdate['status']===200,'Teacher order status update failed.');
}
$logout=teacherRequest(['action'=>'teacher_logout'],$cookies,$cookies['subtext_csrf']);
teacherAssert($logout['status']===200,'Teacher logout failed.');
$after=teacherRequest(['action'=>'teacher_get_dashboard'],$cookies,$cookies['subtext_csrf']);
teacherAssert($after['status']===401,'Teacher session was not revoked.');
echo "Teacher API authorization smoke test passed.\n";
