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
teacherAssert($dashboard['status']===200&&count($dashboard['data']['courses']??[])>1&&in_array('english',array_column($dashboard['data']['courses'],'code'),true),'Teacher should receive all active courses.');
$students=teacherRequest(['action'=>'teacher_get_students','course'=>'english'],$cookies,$cookies['subtext_csrf']);
teacherAssert($students['status']===200&&count($students['data']['students']??[])>=1,'Teacher student list failed.');
$allCourses=teacherRequest(['action'=>'teacher_get_students','course'=>'biology'],$cookies,$cookies['subtext_csrf']);
teacherAssert($allCourses['status']===200,'Teacher should have access to all active courses.');
$homeworkList=teacherRequest(['action'=>'teacher_get_homework','course'=>'english'],$cookies,$cookies['subtext_csrf']);
teacherAssert($homeworkList['status']===200&&count($homeworkList['data']['homework']??[])>=1,'Teacher homework queue failed.');
$homeworkId=(string)($homeworkList['data']['homework'][0]['id']??'');
$review=teacherRequest(['action'=>'teacher_review_homework','course'=>'english','homeworkId'=>$homeworkId,'status'=>'Проверено','feedback'=>'Synthetic teacher feedback'],$cookies,$cookies['subtext_csrf']);
teacherAssert($review['status']===200,'Teacher homework review failed.');
$support=teacherRequest(['action'=>'teacher_get_support'],$cookies,$cookies['subtext_csrf']);
teacherAssert($support['status']===200&&in_array($messageId,array_column($support['data']['messages']??[],'id'),true),'Teacher support queue must include the student's request.');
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

// Ordinary teachers must never reach the administration endpoints.
$teacherAgain=teacherRequest(['action'=>'teacher_login','login'=>$login,'password'=>$password]);
teacherAssert($teacherAgain['status']===200,'Teacher relogin failed.');
$teacherCookies=$teacherAgain['cookies'];
$teacherStudentOverview=teacherRequest(['action'=>'teacher_admin_get_overview'],$teacherCookies,$teacherCookies['subtext_csrf']);
teacherAssert($teacherStudentOverview['status']===200&&count($teacherStudentOverview['data']['courses']??[])>=1,'Regular teacher must manage the shared student directory.');
$teacherCreateStudent=teacherRequest(['action'=>'teacher_admin_create_student','legacyId'=>'teacher-created-student','displayName'=>'Teacher Created Student','courseCodes'=>['english']],$teacherCookies,$teacherCookies['subtext_csrf']);
teacherAssert($teacherCreateStudent['status']===200,'Teacher should be able to create student accounts.');
$managedStudentId=(string)$teacherCreateStudent['data']['student']['id'];
$teacherUpdateStudent=teacherRequest(['action'=>'teacher_admin_update_student','studentId'=>$managedStudentId,'legacyId'=>'teacher-edited-student','displayName'=>'Teacher Edited Student','courseCodes'=>['biology']],$teacherCookies,$teacherCookies['subtext_csrf']);
teacherAssert($teacherUpdateStudent['status']===200,'Teacher should be able to edit student profile and course enrolments.');
$teacherResetStudent=teacherRequest(['action'=>'teacher_admin_reset_student_password','studentId'=>$managedStudentId],$teacherCookies,$teacherCookies['subtext_csrf']);
teacherAssert($teacherResetStudent['status']===200&&strlen((string)($teacherResetStudent['data']['temporaryPassword']??''))>=32,'Teacher should be able to reset a student password.');
$teacherArchiveStudent=teacherRequest(['action'=>'teacher_admin_delete_student','studentId'=>$managedStudentId],$teacherCookies,$teacherCookies['subtext_csrf']);
teacherAssert($teacherArchiveStudent['status']===200&&!$teacherArchiveStudent['data']['active'],'Teacher should be able to archive a student account.');
$teacherRestoreStudent=teacherRequest(['action'=>'teacher_admin_restore_student','studentId'=>$managedStudentId],$teacherCookies,$teacherCookies['subtext_csrf']);
teacherAssert($teacherRestoreStudent['status']===200&&$teacherRestoreStudent['data']['active'],'Teacher should be able to restore a student account.');
$teacherCannotCreateCourse=teacherRequest(['action'=>'teacher_admin_create_course','code'=>'teacher-forbidden-course','name'=>'Forbidden Course'],$teacherCookies,$teacherCookies['subtext_csrf']);
teacherAssert($teacherCannotCreateCourse['status']===403,'Regular teacher must not manage platform courses.');
teacherRequest(['action'=>'teacher_logout'],$teacherCookies,$teacherCookies['subtext_csrf']);

// A teacher without an explicit course or support-recipient grant still sees shared student requests.
$secondTeacherId=uuid();$secondAccountId=uuid();$secondLogin='teacher-global-support';$secondPassword='Temporary-Global-Support-Password';
db()->prepare('INSERT INTO teacher_profiles(id,display_name,legacy_login,role) VALUES(?,?,?,"teacher")')
 ->execute([$secondTeacherId,'Synthetic Global Teacher',$secondLogin]);
db()->prepare('INSERT INTO auth_accounts(id,login_normalized,password_hash,account_type,teacher_id,must_change_password,is_active) VALUES(?,?,?,"teacher",?,0,1)')
 ->execute([$secondAccountId,$secondLogin,password_hash($secondPassword,PASSWORD_DEFAULT),$secondTeacherId]);
$secondLoginResponse=teacherRequest(['action'=>'teacher_login','login'=>$secondLogin,'password'=>$secondPassword]);
teacherAssert($secondLoginResponse['status']===200,'Second teacher login failed.');
$secondCookies=$secondLoginResponse['cookies'];$secondCsrf=$secondCookies['subtext_csrf'];
$sharedSupport=teacherRequest(['action'=>'teacher_get_support'],$secondCookies,$secondCsrf);
teacherAssert($sharedSupport['status']===200&&in_array($messageId,array_column($sharedSupport['data']['messages'],'id'),true),'All teachers must see student support requests.');
$sharedReply=teacherRequest(['action'=>'teacher_reply_support','messageId'=>$messageId,'answer'=>'Reply from second teacher'],$secondCookies,$secondCsrf);
teacherAssert($sharedReply['status']===200,'Any teacher should be able to answer a student support request.');
teacherRequest(['action'=>'teacher_logout'],$secondCookies,$secondCsrf);

// Create a synthetic owner to verify the complete administration workflow.
$ownerTeacherId=uuid();$ownerAccountId=uuid();$ownerLogin='owner-smoke';$ownerPassword='Temporary-Owner-Password';
db()->prepare('INSERT INTO teacher_profiles(id,display_name,legacy_login,role) VALUES(?,?,?,"owner")')
 ->execute([$ownerTeacherId,'Synthetic Owner',$ownerLogin]);
db()->prepare('INSERT INTO auth_accounts(id,login_normalized,password_hash,account_type,teacher_id,must_change_password,is_active) VALUES(?,?,?,"owner",?,0,1)')
 ->execute([$ownerAccountId,$ownerLogin,password_hash($ownerPassword,PASSWORD_DEFAULT),$ownerTeacherId]);
$ownerLoginResponse=teacherRequest(['action'=>'teacher_login','login'=>$ownerLogin,'password'=>$ownerPassword]);
teacherAssert($ownerLoginResponse['status']===200,'Owner login failed.');
$ownerCookies=$ownerLoginResponse['cookies'];$ownerCsrf=$ownerCookies['subtext_csrf'];
$overview=teacherRequest(['action'=>'teacher_admin_get_overview'],$ownerCookies,$ownerCsrf);
teacherAssert($overview['status']===200&&count($overview['data']['courses']??[])>=1,'Admin overview failed.');
$newCourse=teacherRequest(['action'=>'teacher_admin_create_course','code'=>'ci-admin-course','name'=>'CI Admin Course'],$ownerCookies,$ownerCsrf);
teacherAssert($newCourse['status']===200&&($newCourse['data']['course']['code']??'')==='ci-admin-course','Admin course creation failed.');
$newStudent=teacherRequest(['action'=>'teacher_admin_create_student','legacyId'=>'admin-student-smoke','displayName'=>'Synthetic Admin Student','courseCodes'=>['english','ci-admin-course']],$ownerCookies,$ownerCsrf);
teacherAssert($newStudent['status']===200&&strlen((string)($newStudent['data']['temporaryPassword']??''))>=32,'Admin student creation or one-time password failed.');
$newStudentId=(string)$newStudent['data']['student']['id'];
$studentAccount=db()->prepare('SELECT a.password_hash,a.must_change_password,s.legacy_id FROM auth_accounts a JOIN student_profiles s ON s.id=a.student_id WHERE a.student_id=?');
$studentAccount->execute([$newStudentId]);$studentAuth=$studentAccount->fetch();
teacherAssert($studentAuth&&password_verify($newStudent['data']['temporaryPassword'],$studentAuth['password_hash'])&&(int)$studentAuth['must_change_password']===1,'New student account was not securely provisioned.');
$newTeacher=teacherRequest(['action'=>'teacher_admin_create_teacher','login'=>'admin-created-teacher','displayName'=>'Synthetic Admin-Created Teacher','role'=>'teacher','courseCodes'=>['english']],$ownerCookies,$ownerCsrf);
teacherAssert($newTeacher['status']===200&&strlen((string)($newTeacher['data']['temporaryPassword']??''))>=32,'Admin teacher account creation failed.');
$newAdmin=teacherRequest(['action'=>'teacher_admin_create_teacher','login'=>'admin-created-admin','displayName'=>'Synthetic Admin','role'=>'admin','courseCodes'=>[]],$ownerCookies,$ownerCsrf);
teacherAssert($newAdmin['status']===200,'Owner should be able to create an administrator.');
$enrol=teacherRequest(['action'=>'teacher_admin_enroll_student','studentId'=>$newStudentId,'courseCode'=>'physics'],$ownerCookies,$ownerCsrf);
teacherAssert($enrol['status']===200,'Admin student course assignment failed.');
$enrolCheck=db()->prepare('SELECT COUNT(*) FROM student_courses sc JOIN course_catalog c ON c.id=sc.course_id WHERE sc.student_id=? AND c.code="physics" AND sc.status="active"');
$enrolCheck->execute([$newStudentId]);teacherAssert((int)$enrolCheck->fetchColumn()===1,'Admin course assignment was not stored.');
$adminTeacherLogin=teacherRequest(['action'=>'teacher_login','login'=>'admin-created-admin','password'=>$newAdmin['data']['temporaryPassword']]);
teacherAssert($adminTeacherLogin['status']===200,'New administrator could not sign in.');
$adminCookies=$adminTeacherLogin['cookies'];
$adminCannotCreateAdmin=teacherRequest(['action'=>'teacher_admin_create_teacher','login'=>'forbidden-admin','displayName'=>'Forbidden Admin','role'=>'admin','courseCodes'=>[]],$adminCookies,$adminCookies['subtext_csrf']);
teacherAssert($adminCannotCreateAdmin['status']===403,'Only the owner may create administrators.');

echo "Teacher API authorization smoke test passed.\n";
