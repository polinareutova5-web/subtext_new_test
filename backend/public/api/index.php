<?php
declare(strict_types=1);
require_once __DIR__ . '/../../app/bootstrap.php';
require_once __DIR__ . '/../../app/teacher_api.php';

function issueSession(string $accountId, string $accountType = 'student'): void {
    $token = bin2hex(random_bytes(32));
    $csrf = bin2hex(random_bytes(32));
    $expires = time() + appConfig()['session_ttl_hours'] * 3600;
    db()->prepare('DELETE FROM auth_sessions WHERE account_id=? OR expires_at<=UTC_TIMESTAMP(6)')->execute([$accountId]);
    db()->prepare('INSERT INTO auth_sessions(id,account_id,token_hash,csrf_hash,expires_at) VALUES(?,?,?,?,FROM_UNIXTIME(?))')
        ->execute([uuid(), $accountId, hash('sha256', $token), hash('sha256', $csrf), $expires]);
    setSessionCookie($token, $expires, $accountType);
    setCsrfCookie($csrf, $expires, $accountType);
}

function throttleLogin(string $login): bool {
    $pdo=db();$lh=loginHash($login);$ih=clientIpHash();
    $pdo->beginTransaction();
    try{
        $pdo->prepare('INSERT IGNORE INTO auth_rate_limits(login_hash,ip_hash,window_started_at,attempts) VALUES(?,?,UTC_TIMESTAMP(6),0)')
            ->execute([$lh,$ih]);
        $q=$pdo->prepare('SELECT * FROM auth_rate_limits WHERE login_hash=? AND ip_hash=? FOR UPDATE');
        $q->execute([$lh,$ih]);$row=$q->fetch();
        $started=strtotime((string)$row['window_started_at']);
        if($started<time()-900){
            $pdo->prepare('UPDATE auth_rate_limits SET window_started_at=UTC_TIMESTAMP(6),attempts=1,blocked_until=NULL WHERE login_hash=? AND ip_hash=?')
                ->execute([$lh,$ih]);
            $allowed=true;
        }else{
            $attempts=(int)$row['attempts']+1;
            $blocked=$attempts>8?date('Y-m-d H:i:s',time()+900):($row['blocked_until']??null);
            $pdo->prepare('UPDATE auth_rate_limits SET attempts=?,blocked_until=? WHERE login_hash=? AND ip_hash=?')
                ->execute([$attempts,$blocked,$lh,$ih]);
            $allowed=$attempts<=8&&(!$blocked||strtotime((string)$blocked)<=time());
        }
        $pdo->commit();return $allowed;
    }catch(Throwable $e){$pdo->rollBack();throw $e;}
}

function loginStudent(array $input): never {
    $login = trim((string)($input['id'] ?? $input['login'] ?? ''));
    $password = (string)($input['password'] ?? '');
    if ($login === '' || $password === '' || strlen($password) > 256) {
        jsonResponse(['success'=>false,'error'=>'Введите ID и пароль.'], 400);
    }
    if (!throttleLogin($login)) {
        jsonResponse(['success'=>false,'error'=>'Слишком много попыток. Попробуйте позже.'], 429);
    }
    $q = db()->prepare('SELECT a.*,s.id AS profile_id,s.legacy_id,s.display_name
        FROM auth_accounts a JOIN student_profiles s ON s.id=a.student_id
        WHERE a.login_normalized=? AND a.account_type="student" AND a.is_active=1 AND s.is_active=1 LIMIT 1');
    $q->execute([mb_strtolower($login)]);
    $account = $q->fetch();
    if (!$account || !password_verify($password, (string)$account['password_hash'])) {
        jsonResponse(['success'=>false,'error'=>'Неверный ID или пароль.'], 401);
    }
    if (password_needs_rehash((string)$account['password_hash'], PASSWORD_DEFAULT)) {
        db()->prepare('UPDATE auth_accounts SET password_hash=? WHERE id=?')
            ->execute([password_hash($password, PASSWORD_DEFAULT), $account['id']]);
    }
    issueSession((string)$account['id']);
    audit((string)$account['id'], 'student.login', 'student', (string)$account['profile_id']);
    jsonResponse([
        'success'=>true,
        'user'=>['id'=>$account['legacy_id'],'username'=>$account['display_name']],
        'must_change_password'=>(bool)$account['must_change_password']
    ]);
}

function changeStudentPassword(array $input): never {
    $student = currentStudent(true);
    $password = (string)($input['password'] ?? '');
    if (strlen($password) < 10 || strlen($password) > 128) {
        jsonResponse(['success'=>false,'error'=>'Пароль должен содержать от 10 до 128 символов.'], 400);
    }
    $hash = password_hash($password, PASSWORD_DEFAULT);
    db()->beginTransaction();
    try {
        db()->prepare('UPDATE auth_accounts SET password_hash=?,must_change_password=0,password_changed_at=UTC_TIMESTAMP(6) WHERE id=?')
            ->execute([$hash, $student['account_id']]);
        db()->prepare('DELETE FROM auth_sessions WHERE account_id=?')->execute([$student['account_id']]);
        db()->commit();
    } catch (Throwable $e) {
        db()->rollBack();
        throw $e;
    }
    issueSession((string)$student['account_id']);
    audit((string)$student['account_id'], 'student.password_changed', 'student', (string)$student['student_id']);
    jsonResponse(['success'=>true]);
}

function logoutStudent(): never {
    $token = (string)($_COOKIE['subtext_student_session'] ?? '');
    if ($token !== '') {
        db()->prepare('DELETE FROM auth_sessions WHERE token_hash=?')->execute([hash('sha256', $token)]);
    }
    clearSessionCookie('student');
    jsonResponse(['success'=>true]);
}

function placeholders(int $count): string { return implode(',', array_fill(0, $count, '?')); }

require_once __DIR__ . '/../../app/file_validation.php';

function courseIds(array $enrollments): array {
    return array_values(array_unique(array_column($enrollments, 'course_id')));
}

function courseFilter(array $enrollments, string $alias = ''): array {
    $ids = courseIds($enrollments);
    if (!$ids) return ['1=0', []];
    return [($alias ? $alias.'.' : '').'course_id IN ('.placeholders(count($ids)).')', $ids];
}

function cabinetPayload(array $student, array $enrollments): array {
    $pdo = db();
    $courseIds = courseIds($enrollments);
    [$filter,$filterArgs] = courseFilter($enrollments);
    $progress=[]; $lessons=[]; $materials=[]; $shop=[]; $achievements=[]; $schedule=[];
    if ($courseIds) {
        $q=$pdo->prepare('SELECT p.*,c.code FROM course_progress p JOIN course_catalog c ON c.id=p.course_id WHERE p.student_id=? AND p.course_id IN ('.placeholders(count($courseIds)).')');
        $q->execute(array_merge([$student['student_id']],$courseIds));
        foreach($q->fetchAll() as $p) $progress[$p['code']]=['progress'=>(float)$p['progress'],'level'=>$p['level'] ?? '', 'rank'=>$p['school_rank'], 'topText'=>$p['school_top_text'] ?? ''];

        $q=$pdo->prepare('SELECT l.* FROM lessons l WHERE '.$filter.' ORDER BY l.lesson_number');$q->execute($filterArgs);$lessonRows=$q->fetchAll();
        if($lessonRows) {
            $lessonIds=array_column($lessonRows,'id');
            $a=$pdo->prepare('SELECT lesson_id,student_id FROM lesson_assignments WHERE lesson_id IN ('.placeholders(count($lessonIds)).')');
            $a->execute($lessonIds);$assignedBy=[];
            foreach($a->fetchAll() as $as)$assignedBy[$as['lesson_id']][]=$as['student_id'];
            foreach($lessonRows as $l) {
                $assigned=$assignedBy[$l['id']] ?? [];
                if($assigned && !in_array($student['student_id'],$assigned,true)) continue;
                $course='';foreach($enrollments as $e)if($e['course_id']===$l['course_id']){$course=$e['course_code'];break;}
                $lessons[]=['id'=>$l['id'],'num'=>$l['lesson_number'],'courseId'=>$l['course_id'],'title'=>$l['title'] ?? '', 'link'=>$l['lesson_url'] ?? '', 'hwLink'=>$l['homework_url'] ?? '', 'subject'=>$l['subject_label'] ?? '', 'course'=>$course];
            }
        }

        $q=$pdo->prepare('SELECT h.id,h.course_id,h.lesson_number,h.accepted_lesson_id,h.file_name,h.file_url,h.storage_path,h.status,h.comment,h.teacher_feedback,h.submitted_at FROM homework_submissions h WHERE h.student_id=? AND h.course_id IN ('.placeholders(count($courseIds)).') AND h.status<>"Удалено" ORDER BY h.submitted_at DESC');
        $q->execute(array_merge([$student['student_id']],$courseIds));
        $submittedHomework=[];
        foreach($q->fetchAll() as $hw){
            $downloadUrl=!empty($hw['storage_path'])?'../api/student-homework-file.php?id='.rawurlencode($hw['id']):((string)($hw['file_url']??''));
            $scheme=strtolower((string)parse_url($downloadUrl,PHP_URL_SCHEME));
            if(!str_starts_with($downloadUrl,'../api/')&&!in_array($scheme,['https','http'],true))continue;
            $submittedAt='';
            if(!empty($hw['submitted_at'])){
                $submittedAt=(new DateTimeImmutable((string)$hw['submitted_at'],new DateTimeZone('UTC')))
                    ->setTimezone(new DateTimeZone(appConfig()['timezone']))->format('d.m.Y H:i');
            }
            $submittedHomework[]=['id'=>$hw['id'],'courseId'=>$hw['course_id'],'lessonNumber'=>trim((string)$hw['lesson_number']),
                'acceptedLessonId'=>$hw['accepted_lesson_id'],'fileName'=>$hw['file_name'],'url'=>$downloadUrl,
                'comment'=>$hw['comment'] ?? '','teacherFeedback'=>$hw['teacher_feedback'] ?? '',
                'submittedAt'=>$submittedAt,'status'=>$hw['status']];
        }
        foreach($lessons as &$lesson){
            $lesson['completedHomework']=[];
            foreach($submittedHomework as $hw){
                $sameAssignedLesson=!empty($hw['acceptedLessonId'])&&$hw['acceptedLessonId']===$lesson['id'];
                $sameLessonNumber=empty($hw['acceptedLessonId'])&&$hw['courseId']===$lesson['courseId']&&$hw['lessonNumber']===(string)$lesson['num'];
                if($sameAssignedLesson||$sameLessonNumber)$lesson['completedHomework'][]=$hw;
            }
        }
        unset($lesson);

        $q=$pdo->prepare('SELECT m.* FROM materials m WHERE '.$filter.' ORDER BY m.sort_order,m.id');$q->execute($filterArgs);
        foreach($q->fetchAll() as $m){$course='';foreach($enrollments as $e)if($e['course_id']===$m['course_id']){$course=$e['course_code'];break;}$materials[]=['id'=>$m['id'],'title'=>$m['title'],'link'=>$m['url'],'sort'=>$m['category'] ?? '', 'course'=>$course];}

        $q=$pdo->prepare('SELECT s.* FROM shop_items s WHERE '.$filter.' AND s.is_active=1 ORDER BY s.created_at DESC');$q->execute($filterArgs);
        foreach($q->fetchAll() as $item){$course='';foreach($enrollments as $e)if($e['course_id']===$item['course_id']){$course=$e['course_code'];break;}$shop[]=['id'=>$item['id'],'name'=>$item['title'],'description'=>$item['description'] ?? '', 'price'=>(int)$item['price'],'image'=>$item['image_url'] ?? '', 'course'=>$course];}

        $q=$pdo->prepare('SELECT a.* FROM achievements a JOIN student_achievements sa ON sa.achievement_id=a.id WHERE '.$filter.' AND sa.student_id=?');
        $q->execute([...$filterArgs,$student['student_id']]);
        foreach($q->fetchAll() as $a){$course='';foreach($enrollments as $e)if($e['course_id']===$a['course_id']){$course=$e['course_code'];break;}$achievements[]=['id'=>$a['id'],'title'=>$a['title'],'image'=>$a['image_url'] ?? '', 'course'=>$course];}

        $q=$pdo->prepare('SELECT se.*,c.code FROM schedule_entries se JOIN course_catalog c ON c.id=se.course_id WHERE se.student_id=? AND se.course_id IN ('.placeholders(count($courseIds)).') ORDER BY se.starts_at');
        $q->execute(array_merge([$student['student_id']],$courseIds));
        foreach($q->fetchAll() as $entry){
            $localStart=(new DateTimeImmutable((string)$entry['starts_at'],new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(appConfig()['timezone']));
            $schedule[]=['id'=>$entry['id'],'date'=>$entry['display_date_text'] ?: $localStart->format('Y-m-d'),
                'time'=>$entry['display_time_text'] ?: $localStart->format('H:i'),'starts_at'=>$entry['starts_at'],
                'title'=>$entry['title'] ?: 'Занятие','course'=>$entry['code'],'link'=>$entry['description'] ?? '',
                'status'=>$entry['status'] ?? 'booked','source'=>$entry['source'] ?? 'manual'];
        }
    }
    $lessonCount=count($lessons);
    $badges=[];
    if($lessonCount>=1)$badges[]=['key'=>'first_lesson','title'=>'Первый урок','icon'=>'🌱'];
    for($milestone=10;$milestone<=$lessonCount;$milestone+=10)$badges[]=['key'=>'lessons_'.$milestone,'title'=>$milestone.' уроков','icon'=>'🏅'];
    $manual=db()->prepare('SELECT badge_key,title,icon FROM student_badges WHERE student_id=? ORDER BY awarded_at');
    $manual->execute([$student['student_id']]);
    foreach($manual->fetchAll() as $badge)$badges[]=$badge;
    $notifications=notificationList($student,$enrollments);
    $courses=array_values(array_unique(array_column($enrollments,'course_code')));
    $progressByCourse=[];$levels=[];$ranks=[];
    foreach($progress as $code=>$p){$progressByCourse[$code]=$p['progress'];$levels[$code]=$p['level'];$ranks[$code]=$p['topText']!==''?$p['topText']:($p['rank'] ?? '');}
    return [
        'success'=>true,
        'user'=>[
            'id'=>$student['legacy_id'],'username'=>$student['display_name'],'avatarUrl'=>$student['avatar_url'] ?? '',
            'coins'=>(int)$student['coins'],'lessonsRemaining'=>$student['lessons_remaining'],
            'courses'=>$courses,'levels'=>$levels,'progress'=>$progressByCourse,'progressByCourse'=>$progressByCourse,'ranks'=>$ranks,
            'link'=>$student['legacy_lesson_link'] ?? '', 'schedule'=>$student['legacy_schedule_text'] ?? ''
        ],
        'progress'=>$progress,'lessons'=>$lessons,'materials'=>$materials,'shop'=>$shop,'achievements'=>$achievements,
        'schedule'=>$schedule,'notifications'=>$notifications,'badges'=>$badges,'lessonCount'=>$lessonCount
    ];
}

function notificationList(array $student, array $enrollments): array {
    $ids=courseIds($enrollments);
    if(!$ids) return [];
    $q=db()->prepare('SELECT n.id,n.course_id,n.title,n.body,n.sound,n.created_at,nr.read_at
        FROM notifications n JOIN notification_recipients nr ON nr.notification_id=n.id AND nr.student_id=?
        WHERE (n.course_id IS NULL OR n.course_id IN ('.placeholders(count($ids)).'))
        ORDER BY n.created_at DESC LIMIT 100');
    $q->execute(array_merge([$student['student_id']],$ids));
    return array_map(fn($n)=>['id'=>$n['id'],'title'=>$n['title'],'text'=>$n['body'],'date'=>$n['created_at'],'sound'=>(bool)$n['sound'],'read'=>$n['read_at']!==null],$q->fetchAll());
}

function runAction(string $action, array $input, array $student, array $enrollments): never {
    $pdo=db(); $studentId=$student['student_id']; $courseIds=courseIds($enrollments);
    [$filter,$filterArgs]=courseFilter($enrollments);
    if(in_array($action,['get_cabinet','get_student','get_data'],true)) jsonResponse(cabinetPayload($student,$enrollments));

    if($action==='update_avatar') {
        $data=(string)($input['image'] ?? '');
        if(!preg_match('#^data:image/(jpeg|png|webp);base64,#',$data,$match)) {
            jsonResponse(['success'=>false,'error'=>'Загрузите изображение JPG, PNG или WEBP.'],415);
        }
        $encoded=substr($data,strlen($match[0]));
        $bytes=base64_decode($encoded,true);
        if($bytes===false || strlen($bytes)===0) jsonResponse(['success'=>false,'error'=>'Не удалось прочитать изображение.'],400);
        if(strlen($bytes)>1572864) jsonResponse(['success'=>false,'error'=>'Изображение должно быть не больше 1,5 МБ.'],413);
        $imageInfo=@getimagesizefromstring($bytes);
        $mime=$imageInfo['mime'] ?? '';
        $extensions=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'];
        if(!$imageInfo || !isset($extensions[$mime]) || $mime!=='image/'.$match[1] && !($match[1]==='jpeg' && $mime==='image/jpeg')) {
            jsonResponse(['success'=>false,'error'=>'Файл не является поддерживаемым изображением.'],415);
        }
        if(($imageInfo[0] ?? 0)>4000 || ($imageInfo[1] ?? 0)>4000) {
            jsonResponse(['success'=>false,'error'=>'Слишком большое разрешение изображения.'],413);
        }
        $directory=dirname(__DIR__).'/uploads/avatars';
        if(!is_dir($directory) && !mkdir($directory,0755,true) && !is_dir($directory)) {
            jsonResponse(['success'=>false,'error'=>'Не удалось создать папку для аватаров.'],500);
        }
        $guard=$directory.'/.htaccess';
        if(!is_file($guard)) @file_put_contents($guard,"Options -Indexes\n<FilesMatch \"\\.(php|phtml|phar)$\">\nRequire all denied\n</FilesMatch>\n");
        $extension=$extensions[$mime];
        $filename=bin2hex(random_bytes(16)).'.'.$extension;
        $target=$directory.'/'.$filename;
        if(file_put_contents($target,$bytes,LOCK_EX)===false) jsonResponse(['success'=>false,'error'=>'Не удалось сохранить изображение.'],500);
        $avatarUrl='/uploads/avatars/'.$filename;
        $pdo->prepare('UPDATE student_profiles SET avatar_url=? WHERE id=? AND is_active=1')->execute([$avatarUrl,$studentId]);
        $oldAvatar=(string)($student['avatar_url'] ?? '');
        if(str_starts_with($oldAvatar,'/uploads/avatars/')) {
            $oldName=basename($oldAvatar);
            if($oldName!=='' && $oldName!==$filename) @unlink($directory.'/'.$oldName);
        }
        audit((string)$student['account_id'],'student.avatar_updated','student',(string)$studentId);
        jsonResponse(['success'=>true,'avatarUrl'=>$avatarUrl]);
    }
    if($action==='get_notifications') jsonResponse(['success'=>true,'notifications'=>notificationList($student,$enrollments)]);
    if($action==='mark_notifications_read') {
        if(!$courseIds) jsonResponse(['success'=>true]);
        $q=$pdo->prepare('UPDATE notification_recipients nr JOIN notifications n ON n.id=nr.notification_id SET nr.read_at=COALESCE(nr.read_at,UTC_TIMESTAMP(6)) WHERE nr.student_id=? AND (n.course_id IS NULL OR n.course_id IN ('.placeholders(count($courseIds)).'))');
        $q->execute(array_merge([$studentId],$courseIds));jsonResponse(['success'=>true]);
    }
    if($action==='get_homework_history') {
        if(!$courseIds)jsonResponse(['success'=>true,'homework'=>[]]);
        $q=$pdo->prepare('SELECT h.id,h.lesson_number,h.comment,h.file_name,h.status,h.teacher_feedback,h.submitted_at,h.accepted_lesson_id,c.code AS course
            FROM homework_submissions h JOIN course_catalog c ON c.id=h.course_id
            WHERE h.student_id=? AND h.course_id IN ('.placeholders(count($courseIds)).') AND h.status<>"Удалено"
            ORDER BY h.submitted_at DESC LIMIT 50');
        $q->execute(array_merge([$studentId],$courseIds));
        jsonResponse(['success'=>true,'homework'=>$q->fetchAll()]);
    }
    if($action==='get_support') {
        $q=$pdo->prepare('SELECT id,question,answer,created_at FROM support_messages WHERE student_id=? ORDER BY created_at');$q->execute([$studentId]);
        jsonResponse(['success'=>true,'messages'=>array_map(fn($m)=>['id'=>$m['id'],'question'=>$m['question'],'answer'=>$m['answer'] ?? '', 'date'=>$m['created_at']],$q->fetchAll())]);
    }
    if($action==='send_support') {
        $message=trim((string)($input['text'] ?? ''));
        if($message==='' || mb_strlen($message)>10000)jsonResponse(['success'=>false,'error'=>'Введите сообщение (до 10 000 символов).'],400);
        $messageId=uuid();
        $pdo->beginTransaction();
        try{
            $pdo->prepare('INSERT INTO support_messages(id,student_id,question) VALUES(?,?,?)')->execute([$messageId,$studentId,$message]);
            if($courseIds){
                $teachers=$pdo->prepare('SELECT DISTINCT teacher_id FROM teacher_courses WHERE is_active=1 AND course_id IN ('.placeholders(count($courseIds)).')');
                $teachers->execute($courseIds);
                $recipient=$pdo->prepare('INSERT IGNORE INTO support_message_recipients(message_id,teacher_id) VALUES(?,?)');
                foreach($teachers->fetchAll() as $teacher)$recipient->execute([$messageId,$teacher['teacher_id']]);
            }
            $pdo->commit();
        }catch(Throwable $e){$pdo->rollBack();throw $e;}
        $emailSent=false;
        if(function_exists('mail')){
            $to=appConfig()['support_email_to'];
            $subject='Новое обращение Subtext · ученик '.$student['legacy_id'];
            $body="Новое сообщение в техподдержку Subtext.\n\nID ученика: ".$student['legacy_id']."\nИмя: ".$student['display_name']."\nДата: ".gmdate('d.m.Y H:i:s')." UTC\n\nСообщение:\n".$message;
            $headers=['Content-Type: text/plain; charset=UTF-8'];
            $from=appConfig()['support_email_from'];
            if($from)$headers[]='From: '.$from;
            try{$emailSent=mail($to,$subject,$body,implode("\r\n",$headers));}catch(Throwable $e){error_log('Subtext support email failed: '.$e->getMessage());}
        }
        audit((string)$student['account_id'],'student.support_sent','support_message',$messageId,['email_sent'=>$emailSent]);
        jsonResponse(['success'=>true,'emailNotification'=>$emailSent?'sent':'failed']);
    }
    if($action==='get_booking_history') {
        $q=$pdo->prepare('SELECT se.id,se.starts_at,se.display_date_text,se.display_time_text,se.title,se.status,
            c.code AS course,c.name AS course_name
            FROM schedule_entries se JOIN course_catalog c ON c.id=se.course_id
            WHERE se.student_id=? ORDER BY se.starts_at DESC LIMIT 500');
        $q->execute([$studentId]);
        jsonResponse(['success'=>true,'bookings'=>$q->fetchAll()]);
    }
    if($action==='get_slots') {
        if(!$courseIds)jsonResponse(['success'=>true,'slots'=>[]]);
        $q=$pdo->prepare('SELECT id,starts_at,legacy_date_text,legacy_time_text,status FROM individual_slots WHERE '.$filter.' AND status="available" ORDER BY starts_at');$q->execute($filterArgs);
        jsonResponse(['success'=>true,'slots'=>array_map(fn($slot)=>['id'=>$slot['id'],'date'=>$slot['legacy_date_text'] ?: $slot['starts_at'],'time'=>$slot['legacy_time_text'] ?: '','status'=>'free'],$q->fetchAll())]);
    }
    if($action==='book_slot') {
        $slotId=(string)($input['slotId'] ?? '');
        $pdo->beginTransaction();
        try{
            $q=$pdo->prepare('SELECT * FROM individual_slots WHERE id=? FOR UPDATE');$q->execute([$slotId]);$slot=$q->fetch();
            if(!$slot || $slot['status']!=='available' || !in_array($slot['course_id'],$courseIds,true))throw new DomainException('Слот уже недоступен.');
            $pdo->prepare('UPDATE individual_slots SET status="booked",booked_by_student_id=?,booked_at=UTC_TIMESTAMP(6) WHERE id=? AND status="available"')->execute([$studentId,$slotId]);
            $pdo->prepare('INSERT IGNORE INTO schedule_entries(id,student_id,course_id,starts_at,display_date_text,display_time_text,title,source,source_id) VALUES(?,?,?,?,?,?,"Индивидуальное занятие","individual_slot",?)')->execute([uuid(),$studentId,$slot['course_id'],$slot['starts_at'],$slot['legacy_date_text'],$slot['legacy_time_text'],$slotId]);
            $pdo->commit();jsonResponse(['success'=>true]);
        }catch(DomainException $e){$pdo->rollBack();jsonResponse(['success'=>false,'error'=>$e->getMessage()],409);}catch(Throwable $e){$pdo->rollBack();throw $e;}
    }
    if($action==='get_group_slots') {
        if(!$courseIds)jsonResponse(['success'=>true,'slots'=>[]]);
        $q=$pdo->prepare('SELECT g.id,g.title,g.starts_at,g.legacy_date_text,g.legacy_time_text,g.capacity,GREATEST(COUNT(b.student_id), COALESCE(g.legacy_booked_count,0)) AS booked_count FROM group_slots g LEFT JOIN group_bookings b ON b.group_slot_id=g.id WHERE '.$filter.' AND g.status="open" GROUP BY g.id ORDER BY g.starts_at');$q->execute($filterArgs);
        jsonResponse(['success'=>true,'slots'=>array_map(fn($g)=>['id'=>$g['id'],'title'=>$g['title'],'date'=>$g['legacy_date_text'] ?: $g['starts_at'],'time'=>$g['legacy_time_text'] ?: '','capacity'=>(int)$g['capacity'],'bookedCount'=>(int)$g['booked_count']],$q->fetchAll())]);
    }
    if($action==='book_group_slot') {
        $slotId=(string)($input['slotId'] ?? '');
        $pdo->beginTransaction();
        try{
            $q=$pdo->prepare('SELECT * FROM group_slots WHERE id=? FOR UPDATE');$q->execute([$slotId]);$slot=$q->fetch();
            if(!$slot || $slot['status']!=='open' || !in_array($slot['course_id'],$courseIds,true))throw new DomainException('Групповое занятие недоступно.');
            $q=$pdo->prepare('SELECT GREATEST(COUNT(*), COALESCE((SELECT legacy_booked_count FROM group_slots WHERE id=?),0)) FROM group_bookings WHERE group_slot_id=?');$q->execute([$slotId,$slotId]);
            if((int)$q->fetchColumn()>=(int)$slot['capacity'])throw new DomainException('Мест больше нет. Обновите список групповых занятий.');
            $pdo->prepare('INSERT INTO group_bookings(group_slot_id,student_id) VALUES(?,?)')->execute([$slotId,$studentId]);
            $pdo->prepare('INSERT IGNORE INTO schedule_entries(id,student_id,course_id,starts_at,display_date_text,display_time_text,title,source,source_id) VALUES(?,?,?,?,?,?,?,"group_slot",?)')->execute([uuid(),$studentId,$slot['course_id'],$slot['starts_at'],$slot['legacy_date_text'],$slot['legacy_time_text'],$slot['title'],$slotId]);
            $pdo->commit();jsonResponse(['success'=>true]);
        }catch(DomainException $e){$pdo->rollBack();jsonResponse(['success'=>false,'error'=>$e->getMessage()],409);}catch(Throwable $e){$pdo->rollBack();if((int)$e->getCode()===1062 || $e->getCode()==='23000')jsonResponse(['success'=>false,'error'=>'Вы уже записаны на это занятие.'],409);throw $e;}
    }
    if($action==='buy_item') {
        $itemId=(string)($input['itemId'] ?? '');
        $pdo->beginTransaction();
        try{
            $q=$pdo->prepare('SELECT coins FROM student_profiles WHERE id=? AND is_active=1 FOR UPDATE');$q->execute([$studentId]);$coins=$q->fetchColumn();
            $q=$pdo->prepare('SELECT * FROM shop_items WHERE id=? AND is_active=1 FOR UPDATE');$q->execute([$itemId]);$item=$q->fetch();
            if(!$item || !in_array($item['course_id'],$courseIds,true))throw new DomainException('Товар недоступен.');
            if((int)$coins<(int)$item['price'])throw new DomainException('Недостаточно монет.');
            $pdo->prepare('UPDATE student_profiles SET coins=coins-? WHERE id=?')->execute([(int)$item['price'],$studentId]);
            $pdo->prepare('INSERT INTO shop_orders(id,student_id,course_id,item_id,item_title,price,status) VALUES(?,?,?,?,?,?,"Новый")')->execute([uuid(),$studentId,$item['course_id'],$item['id'],$item['title'],(int)$item['price']]);
            $pdo->commit();$q=$pdo->prepare('SELECT coins FROM student_profiles WHERE id=?');$q->execute([$studentId]);
            jsonResponse(['success'=>true,'purchase'=>['coins'=>(int)$q->fetchColumn()]]);
        }catch(DomainException $e){$pdo->rollBack();jsonResponse(['success'=>false,'error'=>$e->getMessage()],409);}catch(Throwable $e){$pdo->rollBack();throw $e;}
    }
    if($action==='submit_homework') {
        $course=normalizeCourse((string)($input['course'] ?? ''));
        $matches=array_values(array_filter($enrollments,fn($e)=>$e['course_code']===$course));
        if(!$matches)jsonResponse(['success'=>false,'error'=>'Предмет не привязан к аккаунту.'],403);
        $text=mb_substr((string)($input['text'] ?? ''),0,10000);
        $lesson=mb_substr((string)($input['lessonNum'] ?? ''),0,80);
        $fileName=mb_substr((string)($input['fileName'] ?? ''),0,255);
        $storagePath=null;$base64=(string)($input['fileBase64'] ?? '');
        if($base64!==''){
            $bytes=base64_decode($base64,true);
            if($bytes===false)jsonResponse(['success'=>false,'error'=>'Файл не удалось прочитать.'],400);
            if(strlen($bytes)>10*1024*1024)jsonResponse(['success'=>false,'error'=>'Файл больше 10 МБ.'],413);
            $ext=strtolower(pathinfo($fileName,PATHINFO_EXTENSION));$allowed=['pdf','doc','docx','ppt','pptx','jpg','jpeg','png'];
            if(!in_array($ext,$allowed,true)||!validHomeworkBytes($bytes,$ext))jsonResponse(['success'=>false,'error'=>'Файл имеет неподдерживаемый формат или повреждён.'],415);
            $root=appConfig()['homework_storage_path'];
            if($root===''||!is_dir($root)||!is_writable($root))jsonResponse(['success'=>false,'error'=>'Хранилище файлов пока не настроено.'],503);
            $studentDir=rtrim($root,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$studentId;
            if(!is_dir($studentDir)&&!mkdir($studentDir,0700,true))jsonResponse(['success'=>false,'error'=>'Не удалось сохранить файл.'],500);
            $storagePath=$studentId.'/'.bin2hex(random_bytes(16)).'.'.$ext;
            if(file_put_contents(rtrim($root,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$storagePath,$bytes,LOCK_EX)===false)jsonResponse(['success'=>false,'error'=>'Не удалось сохранить файл.'],500);
        }
        $e=$matches[0];
        $pdo->prepare('INSERT INTO homework_submissions(id,student_id,course_id,lesson_number,comment,file_name,storage_path,status) VALUES(?,?,?,?,?,?,?,"На проверке")')
            ->execute([uuid(),$studentId,$e['course_id'],$lesson,$text,$fileName ?: null,$storagePath]);
        jsonResponse(['success'=>true]);
    }
    jsonResponse(['success'=>false,'error'=>'Неизвестное действие.'],404);
}

try {
    $method=$_SERVER['REQUEST_METHOD'] ?? 'GET';
    if($method==='OPTIONS'){http_response_code(204);exit;}
    if(appConfig()['env']==='production' && (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS']==='off')) jsonResponse(['success'=>false,'error'=>'Для работы кабинета требуется HTTPS.'],400);
    if(!in_array($method,['GET','POST'],true)) jsonResponse(['success'=>false,'error'=>'Метод не поддерживается.'],405);
    $input=$method==='POST'?requestData():[];
    $action=(string)($input['action'] ?? $_GET['action'] ?? 'get_cabinet');
    if(str_starts_with($action,'teacher_')) teacherApi($action,$input);
    if($action==='login') loginStudent($input);
    if($action==='logout') { currentStudent(true); logoutStudent(); }
    if($action==='change_password') changeStudentPassword($input);
    $student=currentStudent($action==='change_password');
    $course=isset($input['course'])?(string)$input['course']:(isset($_GET['course'])?(string)$_GET['course']:null);
    $enrollments=activeEnrollments((string)$student['student_id'],$course);
    runAction($action,$input,$student,$enrollments);
} catch(Throwable $e) {
    error_log('Subtext API error: '.$e->getMessage());
    jsonResponse(['success'=>false,'error'=>'Не удалось выполнить запрос. Попробуйте ещё раз.'],500);
}
