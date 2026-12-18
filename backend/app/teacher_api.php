<?php
declare(strict_types=1);

/**
 * Teacher API. Every data query is scoped to server-side teacher_courses.
 * The browser never supplies an access level or a trusted teacher identity.
 */
function teacherIssueSession(string $accountId): void {
    issueSession($accountId);
}

function currentTeacher(bool $allowPasswordChange = false): array {
    $token=(string)($_COOKIE['subtext_session'] ?? '');
    if(strlen($token)<40) jsonResponse(['success'=>false,'error'=>'Требуется войти в аккаунт преподавателя.'],401);
    $q=db()->prepare('SELECT a.id AS account_id,a.account_type,a.must_change_password,a.is_active,
        t.id AS teacher_id,t.display_name,t.role,t.is_active AS teacher_active,x.csrf_hash
        FROM auth_sessions x JOIN auth_accounts a ON a.id=x.account_id
        JOIN teacher_profiles t ON t.id=a.teacher_id
        WHERE x.token_hash=? AND x.expires_at>UTC_TIMESTAMP(6)
          AND a.account_type IN ("teacher","admin","owner") AND a.is_active=1 AND t.is_active=1 LIMIT 1');
    $q->execute([hash('sha256',$token)]);$teacher=$q->fetch();
    if(!$teacher){clearSessionCookie();jsonResponse(['success'=>false,'error'=>'Сессия завершилась. Войдите снова.'],401);}
    if(($_SERVER['REQUEST_METHOD'] ?? 'GET')==='POST'){
        $header=(string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        $cookie=(string)($_COOKIE['subtext_csrf'] ?? '');
        if($header===''||$cookie===''||!hash_equals($cookie,$header)||!hash_equals((string)$teacher['csrf_hash'],hash('sha256',$header))){
            jsonResponse(['success'=>false,'error'=>'Проверка безопасности не пройдена. Обновите страницу.'],419);
        }
    }
    if(!$allowPasswordChange&&(int)$teacher['must_change_password']===1){
        jsonResponse(['success'=>false,'error'=>'Сначала установите постоянный пароль.'],403);
    }
    db()->prepare('UPDATE auth_sessions SET last_seen_at=UTC_TIMESTAMP(6) WHERE token_hash=?')->execute([hash('sha256',$token)]);
    return $teacher;
}

function teacherAllowedCourses(array $teacher): array {
    if(in_array($teacher['account_type'],['owner','admin'],true)){
        return db()->prepare('SELECT id,code,name FROM course_catalog WHERE is_active=1 ORDER BY sort_order,name')->execute([]) ? db()->prepare('SELECT id,code,name FROM course_catalog WHERE is_active=1 ORDER BY sort_order,name')->fetchAll() : [];
    }
    $q=db()->prepare('SELECT c.id,c.code,c.name FROM teacher_courses tc JOIN course_catalog c ON c.id=tc.course_id
        WHERE tc.teacher_id=? AND tc.is_active=1 AND c.is_active=1 ORDER BY c.sort_order,c.name');
    $q->execute([$teacher['teacher_id']]);return $q->fetchAll();
}

function teacherCourseScope(array $teacher, string $requestedCode=''): array {
    $courses=teacherAllowedCourses($teacher);
    if($requestedCode!==''){
        $courses=array_values(array_filter($courses,fn($c)=>$c['code']===normalizeCourse($requestedCode)));
        if(!$courses)jsonResponse(['success'=>false,'error'=>'Нет доступа к выбранному предмету.'],403);
    }
    return $courses;
}

function teacherLogout(): never {
    $token=(string)($_COOKIE['subtext_session'] ?? '');
    if($token!=='')db()->prepare('DELETE FROM auth_sessions WHERE token_hash=?')->execute([hash('sha256',$token)]);
    clearSessionCookie();jsonResponse(['success'=>true]);
}

function teacherApi(string $action,array $input): never {
    if($action==='teacher_login'){
        if(($_SERVER['REQUEST_METHOD'] ?? 'GET')!=='POST')jsonResponse(['success'=>false,'error'=>'Используйте POST для входа.'],405);
        $login=trim((string)($input['login'] ?? ''));$password=(string)($input['password'] ?? '');
        if($login===''||$password===''||strlen($password)>256)jsonResponse(['success'=>false,'error'=>'Введите логин и пароль.'],400);
        if(!throttleLogin($login))jsonResponse(['success'=>false,'error'=>'Слишком много попыток. Попробуйте позже.'],429);
        $q=db()->prepare('SELECT a.*,t.id AS profile_id,t.display_name,t.role
            FROM auth_accounts a JOIN teacher_profiles t ON t.id=a.teacher_id
            WHERE a.login_normalized=? AND a.account_type IN ("teacher","admin","owner")
              AND a.is_active=1 AND t.is_active=1 LIMIT 1');
        $q->execute([mb_strtolower($login)]);$account=$q->fetch();
        if(!$account||!password_verify($password,(string)$account['password_hash']))jsonResponse(['success'=>false,'error'=>'Неверный логин или пароль.'],401);
        if(password_needs_rehash((string)$account['password_hash'],PASSWORD_DEFAULT)){
            db()->prepare('UPDATE auth_accounts SET password_hash=? WHERE id=?')->execute([password_hash($password,PASSWORD_DEFAULT),$account['id']]);
        }
        teacherIssueSession((string)$account['id']);
        audit((string)$account['id'],'teacher.login','teacher',(string)$account['profile_id']);
        jsonResponse(['success'=>true,'teacher'=>['name'=>$account['display_name'],'role'=>$account['role']],'must_change_password'=>(bool)$account['must_change_password']]);
    }

    if($action==='teacher_logout'){currentTeacher(true);teacherLogout();}
    if($action==='teacher_change_password'){
        $teacher=currentTeacher(true);$password=(string)($input['password'] ?? '');
        if(strlen($password)<12||strlen($password)>128)jsonResponse(['success'=>false,'error'=>'Пароль должен содержать от 12 до 128 символов.'],400);
        db()->beginTransaction();
        try{
            db()->prepare('UPDATE auth_accounts SET password_hash=?,must_change_password=0,password_changed_at=UTC_TIMESTAMP(6) WHERE id=?')
                ->execute([password_hash($password,PASSWORD_DEFAULT),$teacher['account_id']]);
            db()->prepare('DELETE FROM auth_sessions WHERE account_id=?')->execute([$teacher['account_id']]);
            db()->commit();
        }catch(Throwable $e){db()->rollBack();throw $e;}
        teacherIssueSession((string)$teacher['account_id']);
        audit((string)$teacher['account_id'],'teacher.password_changed','teacher',(string)$teacher['teacher_id']);
        jsonResponse(['success'=>true]);
    }

    $teacher=currentTeacher();
    $courseCode=normalizeCourse((string)($input['course'] ?? $_GET['course'] ?? ''));
    $courses=teacherCourseScope($teacher,$courseCode);
    $courseIds=array_column($courses,'id');
    $filter=$courseIds?'course_id IN ('.placeholders(count($courseIds)).')':'1=0';

    if($action==='teacher_me'||$action==='teacher_get_dashboard'){
        $counts=['students'=>0,'homework'=>0,'support'=>0,'bookings'=>0];
        if($courseIds){
            $q=db()->prepare('SELECT COUNT(DISTINCT sc.student_id) FROM student_courses sc WHERE sc.status="active" AND sc.course_id IN ('.placeholders(count($courseIds)).')');$q->execute($courseIds);$counts['students']=(int)$q->fetchColumn();
            $q=db()->prepare('SELECT COUNT(*) FROM homework_submissions WHERE '.$filter.' AND status="На проверке"');$q->execute($courseIds);$counts['homework']=(int)$q->fetchColumn();
            $q=db()->prepare('SELECT COUNT(DISTINCT sm.id) FROM support_messages sm JOIN support_message_recipients r ON r.message_id=sm.id WHERE r.teacher_id=? AND r.status<>"answered"');$q->execute([$teacher['teacher_id']]);$counts['support']=(int)$q->fetchColumn();
            $q=db()->prepare('SELECT COUNT(*) FROM individual_slots WHERE '.$filter.' AND status="booked"');$q->execute($courseIds);$counts['bookings']=(int)$q->fetchColumn();
        }
        jsonResponse(['success'=>true,'teacher'=>['name'=>$teacher['display_name'],'role'=>$teacher['role'],'accountType'=>$teacher['account_type']],'courses'=>$courses,'counts'=>$counts]);
    }

    if($action==='teacher_get_students'){
        if(!$courseIds)jsonResponse(['success'=>true,'students'=>[]]);
        $q=db()->prepare('SELECT s.id,s.legacy_id,s.display_name,s.coins,s.lessons_remaining,c.code AS course,
            p.progress,p.level,p.school_rank,p.school_top_text
            FROM student_courses sc JOIN student_profiles s ON s.id=sc.student_id
            JOIN course_catalog c ON c.id=sc.course_id
            LEFT JOIN course_progress p ON p.student_id=s.id AND p.course_id=sc.course_id
            WHERE sc.status="active" AND sc.course_id IN ('.placeholders(count($courseIds)).')
            ORDER BY s.display_name,c.name');$q->execute($courseIds);
        jsonResponse(['success'=>true,'students'=>$q->fetchAll()]);
    }

    if($action==='teacher_get_homework'){
        if(!$courseIds)jsonResponse(['success'=>true,'homework'=>[]]);
        $q=db()->prepare('SELECT h.id,h.lesson_number,h.comment,h.file_name,h.storage_path,h.file_url,h.status,h.submitted_at,h.teacher_feedback,
            s.legacy_id AS student_id,s.display_name,c.code AS course
            FROM homework_submissions h JOIN student_profiles s ON s.id=h.student_id JOIN course_catalog c ON c.id=h.course_id
            WHERE '.$filter.' ORDER BY h.submitted_at DESC LIMIT 300');$q->execute($courseIds);
        jsonResponse(['success'=>true,'homework'=>$q->fetchAll()]);
    }

    if($action==='teacher_review_homework'){
        $id=(string)($input['homeworkId'] ?? '');$status=(string)($input['status'] ?? '');$feedback=trim((string)($input['feedback'] ?? ''));
        if(!in_array($status,['На проверке','Проверено','Нужна доработка'],true))jsonResponse(['success'=>false,'error'=>'Недопустимый статус работы.'],400);
        $q=db()->prepare('SELECT h.id,h.course_id FROM homework_submissions h WHERE h.id=? LIMIT 1');$q->execute([$id]);$row=$q->fetch();
        if(!$row||!in_array($row['course_id'],$courseIds,true))jsonResponse(['success'=>false,'error'=>'Работа не найдена или нет доступа.'],404);
        db()->prepare('UPDATE homework_submissions SET status=?,teacher_feedback=?,reviewed_at=UTC_TIMESTAMP(6) WHERE id=?')
            ->execute([$status,$feedback!==''?$feedback:null,$id]);
        audit((string)$teacher['account_id'],'teacher.homework_reviewed','homework',$id,['status'=>$status]);
        jsonResponse(['success'=>true]);
    }

    if($action==='teacher_get_support'){
        $sql='SELECT sm.id,sm.question,sm.answer,sm.created_at,sm.answered_at,s.legacy_id AS student_id,s.display_name,c.code AS course,r.status AS recipient_status
            FROM support_message_recipients r JOIN support_messages sm ON sm.id=r.message_id
            JOIN student_profiles s ON s.id=sm.student_id LEFT JOIN course_catalog c ON c.id=sm.course_id
            WHERE r.teacher_id=? ORDER BY sm.created_at DESC LIMIT 300';
        $q=db()->prepare($sql);$q->execute([$teacher['teacher_id']]);jsonResponse(['success'=>true,'messages'=>$q->fetchAll()]);
    }

    if($action==='teacher_reply_support'){
        $id=(string)($input['messageId'] ?? '');$answer=trim((string)($input['answer'] ?? ''));
        if($answer===''||mb_strlen($answer)>10000)jsonResponse(['success'=>false,'error'=>'Введите ответ (до 10 000 символов).'],400);
        $q=db()->prepare('SELECT sm.id FROM support_messages sm JOIN support_message_recipients r ON r.message_id=sm.id WHERE sm.id=? AND r.teacher_id=? LIMIT 1');
        $q->execute([$id,$teacher['teacher_id']]);if(!$q->fetch())jsonResponse(['success'=>false,'error'=>'Обращение не найдено или нет доступа.'],404);
        db()->prepare('UPDATE support_messages SET answer=?,answered_by_teacher_id=?,answered_at=UTC_TIMESTAMP(6) WHERE id=?')
            ->execute([$answer,$teacher['teacher_id'],$id]);
        db()->prepare('UPDATE support_message_recipients SET status="answered" WHERE message_id=? AND teacher_id=?')->execute([$id,$teacher['teacher_id']]);
        audit((string)$teacher['account_id'],'teacher.support_replied','support_message',$id);
        jsonResponse(['success'=>true]);
    }

    if($action==='teacher_get_schedule'){
        if(!$courseIds)jsonResponse(['success'=>true,'individual'=>[],'groups'=>[]]);
        $q=db()->prepare('SELECT i.id,i.legacy_date_text,i.legacy_time_text,i.starts_at,i.status,i.contact,s.legacy_id AS student_id,s.display_name,c.code AS course
            FROM individual_slots i LEFT JOIN student_profiles s ON s.id=i.booked_by_student_id JOIN course_catalog c ON c.id=i.course_id
            WHERE '.$filter.' ORDER BY i.starts_at LIMIT 500');$q->execute($courseIds);$individual=$q->fetchAll();
        $q=db()->prepare('SELECT g.id,g.title,g.legacy_date_text,g.legacy_time_text,g.starts_at,g.capacity,g.status,g.legacy_booked_count,c.code AS course,
            COUNT(b.student_id) AS bookings
            FROM group_slots g JOIN course_catalog c ON c.id=g.course_id LEFT JOIN group_bookings b ON b.group_slot_id=g.id
            WHERE g.'.$filter.' GROUP BY g.id ORDER BY g.starts_at LIMIT 300');$q->execute($courseIds);$groups=$q->fetchAll();
        jsonResponse(['success'=>true,'individual'=>$individual,'groups'=>$groups]);
    }

    if($action==='teacher_get_content'){
        if(!$courseIds)jsonResponse(['success'=>true,'lessons'=>[],'materials'=>[],'shop'=>[],'achievements'=>[]]);
        $q=db()->prepare('SELECT l.id,l.lesson_number,l.title,l.lesson_url,l.homework_url,l.subject_label,c.code AS course FROM lessons l JOIN course_catalog c ON c.id=l.course_id WHERE l.'.$filter.' ORDER BY c.sort_order,l.lesson_number');$q->execute($courseIds);$lessons=$q->fetchAll();
        $q=db()->prepare('SELECT m.id,m.title,m.url,m.category,m.sort_order,c.code AS course FROM materials m JOIN course_catalog c ON c.id=m.course_id WHERE m.'.$filter.' ORDER BY c.sort_order,m.sort_order');$q->execute($courseIds);$materials=$q->fetchAll();
        $q=db()->prepare('SELECT i.id,i.title,i.description,i.price,i.is_active,c.code AS course FROM shop_items i JOIN course_catalog c ON c.id=i.course_id WHERE i.'.$filter.' ORDER BY c.sort_order,i.created_at DESC');$q->execute($courseIds);$shop=$q->fetchAll();
        $q=db()->prepare('SELECT a.id,a.title,a.description,a.image_url,c.code AS course FROM achievements a JOIN course_catalog c ON c.id=a.course_id WHERE a.'.$filter.' ORDER BY c.sort_order,a.title');$q->execute($courseIds);$achievements=$q->fetchAll();
        jsonResponse(['success'=>true,'lessons'=>$lessons,'materials'=>$materials,'shop'=>$shop,'achievements'=>$achievements]);
    }

    jsonResponse(['success'=>false,'error'=>'Неизвестное действие учительского кабинета.'],404);
}
