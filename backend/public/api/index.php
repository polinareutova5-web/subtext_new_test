<?php
declare(strict_types=1);
require_once __DIR__ . '/../../app/bootstrap.php';

function issueSession(string $accountId): void {
    $token = bin2hex(random_bytes(32));
    $csrf = bin2hex(random_bytes(32));
    $expires = time() + appConfig()['session_ttl_hours'] * 3600;
    db()->prepare('DELETE FROM auth_sessions WHERE account_id=? OR expires_at<=UTC_TIMESTAMP(6)')->execute([$accountId]);
    db()->prepare('INSERT INTO auth_sessions(id,account_id,token_hash,csrf_hash,expires_at) VALUES(?,?,?,?,FROM_UNIXTIME(?))')
        ->execute([uuid(), $accountId, hash('sha256', $token), hash('sha256', $csrf), $expires]);
    setSessionCookie($token, $expires);
    setCsrfCookie($csrf, $expires);
}

function throttleLogin(string $login): bool {
    $pdo = db();
    $lh = loginHash($login);
    $ih = clientIpHash();
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare('SELECT * FROM auth_rate_limits WHERE login_hash=? AND ip_hash=? FOR UPDATE');
        $q->execute([$lh, $ih]);
        $row = $q->fetch();
        if (!$row) {
            $pdo->prepare('INSERT INTO auth_rate_limits(login_hash,ip_hash,window_started_at,attempts) VALUES(?,?,UTC_TIMESTAMP(6),1)')
                ->execute([$lh, $ih]);
            $allowed = true;
        } else {
            $started = strtotime((string)$row['window_started_at']);
            if ($started < time() - 900) {
                $pdo->prepare('UPDATE auth_rate_limits SET window_started_at=UTC_TIMESTAMP(6),attempts=1,blocked_until=NULL WHERE login_hash=? AND ip_hash=?')
                    ->execute([$lh, $ih]);
                $allowed = true;
            } else {
                $attempts = (int)$row['attempts'] + 1;
                $blocked = $attempts > 8 ? date('Y-m-d H:i:s', time() + 900) : ($row['blocked_until'] ?? null);
                $pdo->prepare('UPDATE auth_rate_limits SET attempts=?,blocked_until=? WHERE login_hash=? AND ip_hash=?')
                    ->execute([$attempts, $blocked, $lh, $ih]);
                $allowed = $attempts <= 8 && (!$blocked || strtotime((string)$blocked) <= time());
            }
        }
        $pdo->commit();
        return $allowed;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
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
    $token = (string)($_COOKIE['subtext_session'] ?? '');
    if ($token !== '') {
        db()->prepare('DELETE FROM auth_sessions WHERE token_hash=?')->execute([hash('sha256', $token)]);
    }
    clearSessionCookie();
    jsonResponse(['success'=>true]);
}

function placeholders(int $count): string { return implode(',', array_fill(0, $count, '?')); }

function pairFilter(array $enrollments, string $alias = ''): array {
    $parts = []; $args = [];
    foreach ($enrollments as $e) {
        $parts[] = '(' . ($alias ? $alias.'.' : '') . 'teacher_id=? AND ' . ($alias ? $alias.'.' : '') . 'course_id=?)';
        $args[] = $e['teacher_id']; $args[] = $e['course_id'];
    }
    return [$parts ? '(' . implode(' OR ', $parts) . ')' : '1=0', $args];
}

function cabinetPayload(array $student, array $enrollments): array {
    $pdo = db();
    $pairs = enrollmentPairs($enrollments);
    [$filter,$pairArgs] = pairFilter($enrollments);
    $enrollmentIds = array_column($enrollments, 'enrollment_id');
    $progress = [];
    if ($enrollmentIds) {
        $q = $pdo->prepare('SELECT p.*,e.course_id,c.code FROM course_progress p JOIN enrollments e ON e.id=p.enrollment_id JOIN course_catalog c ON c.id=e.course_id WHERE p.enrollment_id IN ('.placeholders(count($enrollmentIds)).')');
        $q->execute($enrollmentIds);
        foreach ($q->fetchAll() as $p) $progress[$p['code']] = ['progress'=>(float)$p['progress'],'level'=>$p['level'] ?? '', 'rank'=>$p['school_rank'], 'topText'=>$p['school_top_text'] ?? ''];
    }
    $lessons=[]; $materials=[]; $shop=[]; $achievements=[]; $schedule=[];
    if ($enrollments) {
        $q=$pdo->prepare('SELECT l.* FROM lessons l WHERE '.$filter.' ORDER BY l.lesson_number');
        $q->execute($pairArgs); $lessonRows=$q->fetchAll();
        if ($lessonRows) {
            $ids=array_column($lessonRows,'id');
            $a=$pdo->prepare('SELECT lesson_id,student_id FROM lesson_assignments WHERE lesson_id IN ('.placeholders(count($ids)).')');
            $a->execute($ids); $assignments=$a->fetchAll(); $assignedBy=[];
            foreach($assignments as $as) $assignedBy[$as['lesson_id']][]=$as['student_id'];
            foreach($lessonRows as $l) {
                $assigned=$assignedBy[$l['id']] ?? [];
                if ($assigned && !in_array($student['student_id'],$assigned,true)) continue;
                $course='';
                foreach($enrollments as $e) if($e['teacher_id']===$l['teacher_id'] && $e['course_id']===$l['course_id']) {$course=$e['course_code'];break;}
                $lessons[]=['id'=>$l['id'],'num'=>$l['lesson_number'],'title'=>$l['title'] ?? '', 'link'=>$l['lesson_url'] ?? '', 'hwLink'=>$l['homework_url'] ?? '', 'course'=>$course];
            }
        }
        $q=$pdo->prepare('SELECT m.* FROM materials m WHERE '.$filter.' ORDER BY m.sort_order,m.id'); $q->execute($pairArgs);
        foreach($q->fetchAll() as $m) {
            $course=''; foreach($enrollments as $e) if($e['teacher_id']===$m['teacher_id'] && $e['course_id']===$m['course_id']) {$course=$e['course_code'];break;}
            $materials[]=['id'=>$m['id'],'title'=>$m['title'],'link'=>$m['url'],'sort'=>$m['category'] ?? '', 'course'=>$course];
        }
        $q=$pdo->prepare('SELECT s.* FROM shop_items s WHERE '.$filter.' AND s.is_active=1 ORDER BY s.created_at DESC'); $q->execute($pairArgs);
        foreach($q->fetchAll() as $s) {
            $course=''; foreach($enrollments as $e) if($e['teacher_id']===$s['teacher_id'] && $e['course_id']===$s['course_id']) {$course=$e['course_code'];break;}
            $shop[]=['id'=>$s['id'],'name'=>$s['title'],'description'=>$s['description'] ?? '', 'price'=>(int)$s['price'],'image'=>$s['image_url'] ?? '', 'course'=>$course];
        }
        $q=$pdo->prepare('SELECT a.* FROM achievements a JOIN student_achievements sa ON sa.achievement_id=a.id WHERE '.$filter.' AND sa.student_id=?'); $q->execute([...$pairArgs,$student['student_id']]);
        foreach($q->fetchAll() as $a) {
            $course=''; foreach($enrollments as $e) if($e['teacher_id']===$a['teacher_id'] && $e['course_id']===$a['course_id']) {$course=$e['course_code'];break;}
            $achievements[]=['id'=>$a['id'],'title'=>$a['title'],'image'=>$a['image_url'] ?? '', 'course'=>$course];
        }
        if ($enrollmentIds) {
            $q=$pdo->prepare('SELECT se.*,c.code FROM schedule_entries se JOIN enrollments e ON e.id=se.enrollment_id JOIN course_catalog c ON c.id=e.course_id WHERE se.enrollment_id IN ('.placeholders(count($enrollmentIds)).') ORDER BY se.starts_at');
            $q->execute($enrollmentIds);
            foreach($q->fetchAll() as $s) $schedule[]=['date'=>$s['starts_at'],'time'=>'','title'=>$s['title'] ?: 'Занятие','course'=>$s['code'],'link'=>$s['description'] ?? ''];
        }
    }
    $notifications = notificationList($student, $enrollments);
    $courses = array_values(array_unique(array_column($enrollments,'course_code')));
    $progressByCourse=[]; $levels=[]; $ranks=[];
    foreach($progress as $code=>$p){$progressByCourse[$code]=$p['progress'];$levels[$code]=$p['level'];$ranks[$code]=$p['rank'] ?? $p['topText'];}
    return [
        'success'=>true,
        'user'=>[
            'id'=>$student['legacy_id'],'username'=>$student['display_name'],'avatarUrl'=>$student['avatar_url'] ?? '',
            'coins'=>(int)$student['coins'],'lessonsRemaining'=>$student['lessons_remaining'],
            'courses'=>$courses,'levels'=>$levels,'progress'=>$progressByCourse,'progressByCourse'=>$progressByCourse,'ranks'=>$ranks,'link'=>$student['legacy_lesson_link'] ?? '', 'schedule'=>$student['legacy_schedule_text'] ?? ''
        ],
        'progress'=>$progress,'lessons'=>$lessons,'materials'=>$materials,'shop'=>$shop,'achievements'=>$achievements,
        'schedule'=>$schedule,'notifications'=>$notifications
    ];
}

function notificationList(array $student, array $enrollments): array {
    if (!$enrollments) return [];
    $teacherIds=array_values(array_unique(array_column($enrollments,'teacher_id')));
    $q=db()->prepare('SELECT n.id,n.teacher_id,n.course_id,n.title,n.body,n.sound,n.created_at,nr.read_at
        FROM notifications n JOIN notification_recipients nr ON nr.notification_id=n.id AND nr.student_id=?
        WHERE n.teacher_id IN ('.placeholders(count($teacherIds)).') ORDER BY n.created_at DESC LIMIT 100');
    $q->execute(array_merge([$student['student_id']],$teacherIds));
    $out=[];
    foreach($q->fetchAll() as $n) {
        if ($n['course_id'] && !isset(enrollmentPairs($enrollments)[$n['teacher_id'].'|'.$n['course_id']])) continue;
        $out[]=['id'=>$n['id'],'title'=>$n['title'],'text'=>$n['body'],'date'=>$n['created_at'],'sound'=>(bool)$n['sound'],'read'=>$n['read_at']!==null];
    }
    return $out;
}

function validHomeworkBytes(string $bytes, string $extension): bool {
    $head = substr($bytes, 0, 8);
    if ($extension === 'pdf') return str_starts_with($bytes, '%PDF-');
    if (in_array($extension, ['jpg','jpeg'], true)) return str_starts_with($bytes, "\xFF\xD8\xFF");
    if ($extension === 'png') return $head === "\x89PNG\r\n\x1A\n";
    if (in_array($extension, ['doc','ppt'], true)) return $head === "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";
    if (in_array($extension, ['docx','pptx'], true)) {
        if (!str_starts_with($bytes, "PK\x03\x04") || !class_exists(ZipArchive::class)) return false;
        $tmp = tempnam(sys_get_temp_dir(), 'subtext-check-');
        if ($tmp === false) return false;
        try {
            file_put_contents($tmp, $bytes);
            $zip = new ZipArchive();
            if ($zip->open($tmp) !== true) return false;
            $hasTypes = $zip->locateName('[Content_Types].xml') !== false;
            $required = $extension === 'docx' ? 'word/document.xml' : 'ppt/presentation.xml';
            $valid = $hasTypes && $zip->locateName($required) !== false;
            $zip->close();
            return $valid;
        } finally {
            @unlink($tmp);
        }
    }
    return false;
}

function runAction(string $action, array $input, array $student, array $enrollments): never {
    $pdo=db(); $studentId=$student['student_id'];
    [$filter,$pairArgs]=pairFilter($enrollments);
    if ($action==='get_cabinet' || $action==='get_student' || $action==='get_data') jsonResponse(cabinetPayload($student,$enrollments));
    if ($action==='get_notifications') jsonResponse(['success'=>true,'notifications'=>notificationList($student,$enrollments)]);
    if ($action==='mark_notifications_read') {
        $q=$pdo->prepare('UPDATE notification_recipients nr JOIN notifications n ON n.id=nr.notification_id SET nr.read_at=COALESCE(nr.read_at,UTC_TIMESTAMP(6)) WHERE nr.student_id=? AND n.teacher_id IN ('.placeholders(max(1,count(array_unique(array_column($enrollments,'teacher_id'))))).')');
        $teachers=array_values(array_unique(array_column($enrollments,'teacher_id')));
        if(!$teachers) jsonResponse(['success'=>true]);
        $q->execute(array_merge([$studentId],$teachers));
        jsonResponse(['success'=>true]);
    }
    if ($action==='get_support') {
        $q=$pdo->prepare('SELECT id,question,answer,created_at FROM support_messages WHERE student_id=? ORDER BY created_at');
        $q->execute([$studentId]); $unique=[];
        foreach($q->fetchAll() as $m){$key=$m['created_at'].'|'.$m['question']; if(!isset($unique[$key]) || (!$unique[$key]['answer'] && $m['answer']))$unique[$key]=$m;}
        jsonResponse(['success'=>true,'messages'=>array_values(array_map(fn($m)=>['id'=>$m['id'],'question'=>$m['question'],'answer'=>$m['answer'] ?? '', 'date'=>$m['created_at']],$unique))]);
    }
    if ($action==='send_support') {
        $message=trim((string)($input['text'] ?? ''));
        if($message==='' || mb_strlen($message)>10000) jsonResponse(['success'=>false,'error'=>'Введите сообщение (до 10 000 символов).'],400);
        if(!$enrollments) jsonResponse(['success'=>false,'error'=>'У аккаунта нет активных предметов.'],403);
        $pdo->beginTransaction();
        try { foreach(array_unique(array_column($enrollments,'teacher_id')) as $teacherId) $pdo->prepare('INSERT INTO support_messages(id,teacher_id,student_id,question) VALUES(?,?,?,?)')->execute([uuid(),$teacherId,$studentId,$message]); $pdo->commit(); }
        catch(Throwable $e){$pdo->rollBack();throw $e;}
        jsonResponse(['success'=>true]);
    }
    if ($action==='get_slots') {
        if(!$enrollments) jsonResponse(['success'=>true,'slots'=>[]]);
        $q=$pdo->prepare('SELECT s.id,s.starts_at,s.status FROM individual_slots s WHERE '.$filter.' AND s.status="available" ORDER BY s.starts_at'); $q->execute($pairArgs);
        jsonResponse(['success'=>true,'slots'=>array_map(fn($s)=>['id'=>$s['id'],'date'=>$s['starts_at'],'time'=>'','status'=>'free'],$q->fetchAll())]);
    }
    if ($action==='book_slot') {
        $slotId=(string)($input['slotId'] ?? '');
        $pdo->beginTransaction();
        try {
            $q=$pdo->prepare('SELECT * FROM individual_slots WHERE id=? FOR UPDATE');$q->execute([$slotId]);$slot=$q->fetch();
            if(!$slot || $slot['status']!=='available' || !isset(enrollmentPairs($enrollments)[$slot['teacher_id'].'|'.$slot['course_id']])) throw new DomainException('Слот уже недоступен.');
            $pdo->prepare('UPDATE individual_slots SET status="booked",booked_by_student_id=?,booked_at=UTC_TIMESTAMP(6) WHERE id=? AND status="available"')->execute([$studentId,$slotId]);
            $enrollment=null;foreach($enrollments as $e)if($e['teacher_id']===$slot['teacher_id']&&$e['course_id']===$slot['course_id']){$enrollment=$e;break;}
            if($enrollment)$pdo->prepare('INSERT IGNORE INTO schedule_entries(id,enrollment_id,starts_at,title,source,source_id) VALUES(?,?,?,"Индивидуальное занятие","individual_slot",?)')->execute([uuid(),$enrollment['enrollment_id'],$slot['starts_at'],$slotId]);
            $pdo->commit();jsonResponse(['success'=>true]);
        } catch(DomainException $e){$pdo->rollBack();jsonResponse(['success'=>false,'error'=>$e->getMessage()],409);}
          catch(Throwable $e){$pdo->rollBack();throw $e;}
    }
    if ($action==='get_group_slots') {
        if(!$enrollments) jsonResponse(['success'=>true,'slots'=>[]]);
        $q=$pdo->prepare('SELECT g.id,g.title,g.starts_at,g.capacity,COUNT(b.student_id) AS booked_count FROM group_slots g LEFT JOIN group_bookings b ON b.group_slot_id=g.id WHERE '.$filter.' AND g.status="open" GROUP BY g.id ORDER BY g.starts_at');$q->execute($pairArgs);
        jsonResponse(['success'=>true,'slots'=>array_map(fn($g)=>['id'=>$g['id'],'title'=>$g['title'],'date'=>$g['starts_at'],'time'=>'','capacity'=>(int)$g['capacity'],'bookedCount'=>(int)$g['booked_count']],$q->fetchAll())]);
    }
    if ($action==='book_group_slot') {
        $slotId=(string)($input['slotId'] ?? '');
        $pdo->beginTransaction();
        try {
            $q=$pdo->prepare('SELECT * FROM group_slots WHERE id=? FOR UPDATE');$q->execute([$slotId]);$slot=$q->fetch();
            if(!$slot || $slot['status']!=='open' || !isset(enrollmentPairs($enrollments)[$slot['teacher_id'].'|'.$slot['course_id']])) throw new DomainException('Групповое занятие недоступно.');
            $q=$pdo->prepare('SELECT COUNT(*) FROM group_bookings WHERE group_slot_id=?');$q->execute([$slotId]);
            if((int)$q->fetchColumn()>=(int)$slot['capacity']) throw new DomainException('Свободных мест больше нет.');
            $pdo->prepare('INSERT INTO group_bookings(group_slot_id,student_id) VALUES(?,?)')->execute([$slotId,$studentId]);
            $enrollment=null;foreach($enrollments as $e)if($e['teacher_id']===$slot['teacher_id']&&$e['course_id']===$slot['course_id']){$enrollment=$e;break;}
            if($enrollment)$pdo->prepare('INSERT IGNORE INTO schedule_entries(id,enrollment_id,starts_at,title,source,source_id) VALUES(?,?,?,?,"group_slot",?)')->execute([uuid(),$enrollment['enrollment_id'],$slot['starts_at'],$slot['title'],$slotId]);
            $pdo->commit();jsonResponse(['success'=>true]);
        } catch(DomainException $e){$pdo->rollBack();jsonResponse(['success'=>false,'error'=>$e->getMessage()],409);}
          catch(PDOException $e){$pdo->rollBack();if($e->getCode()==='23000')jsonResponse(['success'=>false,'error'=>'Вы уже записаны на это занятие.'],409);throw $e;}
          catch(Throwable $e){$pdo->rollBack();throw $e;}
    }
    if ($action==='buy_item') {
        $itemId=(string)($input['itemId'] ?? '');
        $pdo->beginTransaction();
        try {
            $q=$pdo->prepare('SELECT coins FROM student_profiles WHERE id=? AND is_active=1 FOR UPDATE');$q->execute([$studentId]);$coins=$q->fetchColumn();
            $q=$pdo->prepare('SELECT * FROM shop_items WHERE id=? AND is_active=1 FOR UPDATE');$q->execute([$itemId]);$item=$q->fetch();
            if(!$item || !isset(enrollmentPairs($enrollments)[$item['teacher_id'].'|'.$item['course_id']])) throw new DomainException('Товар недоступен.');
            if((int)$coins<(int)$item['price']) throw new DomainException('Недостаточно монет.');
            $pdo->prepare('UPDATE student_profiles SET coins=coins-? WHERE id=?')->execute([(int)$item['price'],$studentId]);
            $pdo->prepare('INSERT INTO shop_orders(id,teacher_id,student_id,course_id,item_id,item_title,price,status) VALUES(?,?,?,?,?,?,?,"Новый")')
                ->execute([uuid(),$item['teacher_id'],$studentId,$item['course_id'],$item['id'],$item['title'],(int)$item['price']]);
            $pdo->commit();$q=$pdo->prepare('SELECT coins FROM student_profiles WHERE id=?');$q->execute([$studentId]);
            jsonResponse(['success'=>true,'purchase'=>['coins'=>(int)$q->fetchColumn()]]);
        } catch(DomainException $e){$pdo->rollBack();jsonResponse(['success'=>false,'error'=>$e->getMessage()],409);}
          catch(Throwable $e){$pdo->rollBack();throw $e;}
    }
    if ($action==='submit_homework') {
        $course=normalizeCourse((string)($input['course'] ?? ''));
        $matches=array_values(array_filter($enrollments,fn($e)=>$e['course_code']===$course));
        if(!$matches) jsonResponse(['success'=>false,'error'=>'Предмет не привязан к аккаунту.'],403);
        $text=mb_substr((string)($input['text'] ?? ''),0,10000);
        $lesson=mb_substr((string)($input['lessonNum'] ?? ''),0,80);
        $fileName=mb_substr((string)($input['fileName'] ?? ''),0,255);
        $storagePath=null;
        $base64=(string)($input['fileBase64'] ?? '');
        if($base64!=='') {
            $bytes=base64_decode($base64,true);
            if($bytes===false) jsonResponse(['success'=>false,'error'=>'Файл не удалось прочитать.'],400);
            if(strlen($bytes)>10*1024*1024) jsonResponse(['success'=>false,'error'=>'Файл больше 10 МБ.'],413);
            $ext=strtolower(pathinfo($fileName,PATHINFO_EXTENSION));
            $allowed=['pdf','doc','docx','ppt','pptx','jpg','jpeg','png'];
            if(!in_array($ext,$allowed,true) || !validHomeworkBytes($bytes,$ext)) jsonResponse(['success'=>false,'error'=>'Файл имеет неподдерживаемый формат или повреждён.'],415);
            $root=appConfig()['homework_storage_path'];
            if($root==='' || !is_dir($root) || !is_writable($root)) jsonResponse(['success'=>false,'error'=>'Хранилище файлов пока не настроено.'],503);
            $studentDir=rtrim($root,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$studentId;
            if(!is_dir($studentDir) && !mkdir($studentDir,0700,true)) jsonResponse(['success'=>false,'error'=>'Не удалось сохранить файл.'],500);
            $storagePath=$studentId.'/'.bin2hex(random_bytes(16)).'.'.$ext;
            $target=rtrim($root,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$storagePath;
            if(file_put_contents($target,$bytes,LOCK_EX)===false) jsonResponse(['success'=>false,'error'=>'Не удалось сохранить файл.'],500);
        }
        foreach($matches as $e) $pdo->prepare('INSERT INTO homework_submissions(id,teacher_id,student_id,course_id,lesson_number,comment,file_name,storage_path,status) VALUES(?,?,?,?,?,?,?,?, "На проверке")')
            ->execute([uuid(),$e['teacher_id'],$studentId,$e['course_id'],$lesson,$text,$fileName ?: null,$storagePath]);
        jsonResponse(['success'=>true]);
    }
    jsonResponse(['success'=>false,'error'=>'Неизвестное действие.'],404);
}

try {
    $method=$_SERVER['REQUEST_METHOD'] ?? 'GET';
    if($method==='OPTIONS'){http_response_code(204);exit;}
    if(!in_array($method,['GET','POST'],true)) jsonResponse(['success'=>false,'error'=>'Метод не поддерживается.'],405);
    $input=$method==='POST'?requestData():[];
    $action=(string)($input['action'] ?? $_GET['action'] ?? 'get_cabinet');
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
