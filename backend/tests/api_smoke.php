<?php
declare(strict_types=1);
require_once __DIR__ . '/../app/bootstrap.php';

if($argc!==2)throw new RuntimeException('Pass the one-time credential CSV path.');
if(!extension_loaded('curl'))throw new RuntimeException('cURL extension is required for the API smoke test.');
$csv=fopen($argv[1],'r');fgetcsv($csv);$credential=fgetcsv($csv);fclose($csv);
if(!$credential)throw new RuntimeException('Missing synthetic student credentials.');
[$legacyId,$studentName,$temporaryPassword]=$credential;
$courseQ=db()->prepare('SELECT id FROM course_catalog WHERE code="english"');$courseQ->execute();$courseId=(string)$courseQ->fetchColumn();
$secondStudentId=uuid();
db()->prepare('INSERT INTO student_profiles(id,legacy_id,display_name,coins,is_active) VALUES(?,?,?,0,1)')
    ->execute([$secondStudentId,'student-2','Other Synthetic Student']);
db()->prepare('INSERT INTO student_courses(id,student_id,course_id,status) VALUES(?,?,?,"active")')
    ->execute([uuid(),$secondStudentId,$courseId]);
$prebookedGroup=db()->prepare('SELECT id FROM group_slots WHERE course_id=? LIMIT 1');$prebookedGroup->execute([$courseId]);$prebookedGroupId=(string)$prebookedGroup->fetchColumn();
db()->prepare('DELETE FROM group_bookings WHERE group_slot_id=?')->execute([$prebookedGroupId]);
db()->prepare('INSERT INTO group_bookings(group_slot_id,student_id) VALUES(?,?)')->execute([$prebookedGroupId,$secondStudentId]);

function apiRequest(string $path,string $method='GET',?array $body=null,array $cookies=[],?string $csrf=null): array {
    $url='http://127.0.0.1:8080/api/index.php'.$path;
    $ch=curl_init($url);$headers=['Accept: application/json'];
    if($body!==null){$headers[]='Content-Type: application/json';}
    if($csrf!==null)$headers[]='X-CSRF-Token: '.$csrf;
    $cookieParts=[];foreach($cookies as $name=>$value)$cookieParts[]=$name.'='.$value;
    curl_setopt_array($ch,[
        CURLOPT_RETURNTRANSFER=>true,CURLOPT_HEADER=>true,CURLOPT_CUSTOMREQUEST=>$method,
        CURLOPT_HTTPHEADER=>$headers,CURLOPT_COOKIE=>implode('; ',$cookieParts),
        CURLOPT_POSTFIELDS=>$body!==null?json_encode($body,JSON_UNESCAPED_UNICODE):null,
        CURLOPT_TIMEOUT=>15
    ]);
    $raw=curl_exec($ch);
    if($raw===false)throw new RuntimeException('API request failed: '.curl_error($ch));
    $status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);$headerSize=(int)curl_getinfo($ch,CURLINFO_HEADER_SIZE);
    $rawHeaders=substr($raw,0,$headerSize);$responseBody=substr($raw,$headerSize);
    curl_close($ch);$data=json_decode($responseBody,true);
    if(!is_array($data))throw new RuntimeException('API returned non-JSON response: '.$status);
    $setCookies=[];
    if(preg_match_all('/^Set-Cookie:\s*([^=;]+)=([^;]*)/mi',$rawHeaders,$matches,PREG_SET_ORDER)){
        foreach($matches as $match)$setCookies[$match[1]]=$match[2];
    }
    return ['status'=>$status,'data'=>$data,'cookies'=>$setCookies];
}
function assertApi(bool $condition,string $message): void {if(!$condition)throw new RuntimeException($message);}

$login=apiRequest('', 'POST',['action'=>'login','id'=>$legacyId,'password'=>$temporaryPassword]);
assertApi($login['status']===200 && ($login['data']['must_change_password']??false)===true,'First login must require password change.');
$cookies=$login['cookies'];
assertApi(isset($cookies['subtext_session'],$cookies['subtext_csrf']),'Login must set session and CSRF cookies.');
$blocked=apiRequest('?action=get_cabinet','GET',null,$cookies);
assertApi($blocked['status']===403,'Cabinet must be blocked until the temporary password is changed.');

$newPassword='Synthetic-Student-Password-2026';
$changed=apiRequest('', 'POST',['action'=>'change_password','password'=>$newPassword],$cookies,$cookies['subtext_csrf']);
assertApi($changed['status']===200 && ($changed['data']['success']??false)===true,'First-login password change failed.');
$cookies=array_merge($cookies,$changed['cookies']);
assertApi(isset($cookies['subtext_session'],$cookies['subtext_csrf']),'Password change must rotate both cookies.');

$noCsrf=apiRequest('?action=mark_notifications_read','POST',['action'=>'mark_notifications_read'],$cookies);
assertApi($noCsrf['status']===419,'State-changing requests must reject missing CSRF token.');

$cabinet=apiRequest('?action=get_cabinet&userId=student-2','GET',null,$cookies);
assertApi($cabinet['status']===200 && ($cabinet['data']['user']['id']??'')===$legacyId,'Cabinet identity must come from the session, not userId query parameters.');
assertApi(in_array('english',$cabinet['data']['user']['courses']??[],true),'Student course list was not returned.');
assertApi((int)($cabinet['data']['user']['coins']??-1)===200 && (int)($cabinet['data']['user']['lessonsRemaining']??-1)===5,'Student balance or remaining lesson count was not returned.');
assertApi(($cabinet['data']['user']['progressByCourse']['english']??null)==35 && ($cabinet['data']['user']['levels']['english']??'')==='A2','Per-course progress and level were not returned.');
assertApi(($cabinet['data']['user']['link']??'')==='https://example.test/lesson','Legacy lesson link was not preserved.');

assertApi(count($cabinet['data']['lessons']??[])===1,'Assigned lesson was not returned.');
assertApi(count($cabinet['data']['materials']??[])===1,'Course material was not returned.');
assertApi(count($cabinet['data']['shop']??[])===1,'Shop catalogue was not returned.');
assertApi(count($cabinet['data']['achievements']??[])===1,'Student achievement was not returned.');

$slotsResponse=apiRequest('?action=get_slots&course=english','GET',null,$cookies);
assertApi(($slotsResponse['data']['slots'][0]['date']??'')==='2026-12-20T00:00:00' && ($slotsResponse['data']['slots'][0]['time']??'')==='10:00:00','Legacy slot date/time display values were not preserved.');

$slotQ=db()->prepare('SELECT id FROM individual_slots WHERE course_id=? AND status="available" LIMIT 1');$slotQ->execute([$courseId]);$slotId=(string)$slotQ->fetchColumn();
$book=apiRequest('', 'POST',['action'=>'book_slot','slotId'=>$slotId],$cookies,$cookies['subtext_csrf']);
assertApi($book['status']===200 && ($book['data']['success']??false),'Individual slot booking failed.');

$groupQ=db()->prepare('SELECT id FROM group_slots WHERE course_id=? LIMIT 1');$groupQ->execute([$courseId]);$groupId=(string)$groupQ->fetchColumn();
$group=apiRequest('', 'POST',['action'=>'book_group_slot','slotId'=>$groupId],$cookies,$cookies['subtext_csrf']);
assertApi($group['status']===200 && ($group['data']['success']??false),'Group slot booking failed: HTTP '.$group['status'].' '.json_encode($group['data']));
$groupAgain=apiRequest('', 'POST',['action'=>'book_group_slot','slotId'=>$groupId],$cookies,$cookies['subtext_csrf']);
assertApi($groupAgain['status']===409,'Duplicate group booking must be rejected.');

$afterBookings=apiRequest('?action=get_cabinet','GET',null,$cookies);
assertApi(count($afterBookings['data']['schedule']??[])===2,'Booked sessions were not added to the student schedule.');
assertApi(str_contains((string)$afterBookings['data']['schedule'][0]['date'],'2026-12-20') && ($afterBookings['data']['schedule'][0]['time']??'')==='10:00:00','Booked schedule did not preserve the original date/time strings.');

$itemQ=db()->prepare('SELECT id FROM shop_items WHERE course_id=? LIMIT 1');$itemQ->execute([$courseId]);$itemId=(string)$itemQ->fetchColumn();
$buy=apiRequest('', 'POST',['action'=>'buy_item','itemId'=>$itemId],$cookies,$cookies['subtext_csrf']);
assertApi($buy['status']===200 && ($buy['data']['success']??false),'Shop purchase failed.');
assertApi((int)($buy['data']['purchase']['coins']??-1)===150,'Shop purchase did not deduct the expected balance atomically.');

$homework=apiRequest('', 'POST',['action'=>'submit_homework','course'=>'english','lessonNum'=>'1','text'=>'Synthetic homework test'], $cookies,$cookies['subtext_csrf']);
assertApi($homework['status']===200 && ($homework['data']['success']??false),'Homework submission failed.');
$history=apiRequest('', 'POST',['action'=>'get_homework_history'],$cookies,$cookies['subtext_csrf']);
assertApi($history['status']===200 && count($history['data']['homework']??[])>=1,'Homework history request failed.');

$support=apiRequest('', 'POST',['action'=>'send_support','text'=>'Synthetic support request'], $cookies,$cookies['subtext_csrf']);
assertApi($support['status']===200 && ($support['data']['success']??false),'Support message submission failed.');
$supportHistory=apiRequest('?action=get_support','GET',null,$cookies);
assertApi(count($supportHistory['data']['messages']??[])===2,'Support history should include the imported thread and the new message.');

$read=apiRequest('', 'POST',['action'=>'mark_notifications_read'],$cookies,$cookies['subtext_csrf']);
assertApi($read['status']===200,'Notification read-state update failed.');
$notifications=apiRequest('?action=get_notifications','GET',null,$cookies);
assertApi(($notifications['data']['notifications'][0]['read']??false)===true,'Notification read state was not persisted.');

$logout=apiRequest('', 'POST',['action'=>'logout'],$cookies,$cookies['subtext_csrf']);
assertApi($logout['status']===200,'Logout failed.');
$afterLogout=apiRequest('?action=get_cabinet','GET');
assertApi($afterLogout['status']===401,'Revoked session must not access the cabinet.');

$relogin=apiRequest('', 'POST',['action'=>'login','id'=>$legacyId,'password'=>$newPassword]);
assertApi($relogin['status']===200 && ($relogin['data']['must_change_password']??true)===false,'Changed password could not be used for login.');
echo "Student API end-to-end smoke test passed.\n";
