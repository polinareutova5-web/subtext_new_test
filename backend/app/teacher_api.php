<?php
declare(strict_types=1);

/**
 * Teacher API. All active teachers share access to active courses and student cabinets.
 * Platform administration remains restricted to owner/admin accounts; identities are always session-derived.
 */
function teacherIssueSession(string $accountId): void {
    issueSession($accountId, 'teacher');
}

function currentTeacher(bool $allowPasswordChange = false): array {
    $token=(string)($_COOKIE['subtext_teacher_session'] ?? '');
    if(strlen($token)<40) jsonResponse(['success'=>false,'error'=>'Требуется войти в аккаунт преподавателя.'],401);
    $q=db()->prepare('SELECT a.id AS account_id,a.account_type,a.must_change_password,a.is_active,
        t.id AS teacher_id,t.display_name,t.role,t.is_active AS teacher_active,x.csrf_hash
        FROM auth_sessions x JOIN auth_accounts a ON a.id=x.account_id
        JOIN teacher_profiles t ON t.id=a.teacher_id
        WHERE x.token_hash=? AND x.expires_at>UTC_TIMESTAMP(6)
          AND a.account_type IN ("teacher","admin","owner") AND a.is_active=1 AND t.is_active=1 LIMIT 1');
    $q->execute([hash('sha256',$token)]);$teacher=$q->fetch();
    if(!$teacher){clearSessionCookie('teacher');jsonResponse(['success'=>false,'error'=>'Сессия завершилась. Войдите снова.'],401);}
    if(($_SERVER['REQUEST_METHOD'] ?? 'GET')==='POST'){
        $header=(string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        $cookie=(string)($_COOKIE['subtext_teacher_csrf'] ?? '');
        if($header===''||$cookie===''||!hash_equals($cookie,$header)||!hash_equals((string)$teacher['csrf_hash'],hash('sha256',$header))){
            jsonResponse(['success'=>false,'error'=>'Проверка безопасности не пройдена. Обновите страницу.'],419);
        }
    }
    if(!$allowPasswordChange&&(int)$teacher['must_change_password']===1){
        jsonResponse(['success'=>false,'error'=>'Сначала установите постоянный пароль.'],403);
    }
    refreshActiveSession($token, 'teacher');
    return $teacher;
}

function teacherAllowedCourses(array $teacher): array {
    // The platform owner explicitly requested a shared teaching workspace:
    // every active teacher can access all active courses and student records.
    $q=db()->prepare('SELECT id,code,name FROM course_catalog WHERE is_active=1 ORDER BY sort_order,name');
    $q->execute();return $q->fetchAll();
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
    $token=(string)($_COOKIE['subtext_teacher_session'] ?? '');
    if($token!=='')db()->prepare('DELETE FROM auth_sessions WHERE token_hash=?')->execute([hash('sha256',$token)]);
    clearSessionCookie('teacher');jsonResponse(['success'=>true]);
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

    // Student management is shared with every teacher; platform/course/staff administration remains owner/admin only.
    if(str_starts_with($action,'teacher_admin_')){
        $studentManagementActions=['teacher_admin_get_overview','teacher_admin_create_student','teacher_admin_enroll_student',
            'teacher_admin_update_student','teacher_admin_delete_student','teacher_admin_restore_student','teacher_admin_reset_student_password','teacher_admin_get_student_detail','teacher_admin_update_student_avatar','teacher_admin_update_student_lesson_link','teacher_admin_update_homework_lesson','teacher_admin_update_booking','teacher_admin_delete_booking','teacher_admin_set_badge'];
        $isOwnerAdmin=in_array($teacher['account_type'],['owner','admin'],true);
        if(!$isOwnerAdmin&&!in_array($action,$studentManagementActions,true)){
            jsonResponse(['success'=>false,'error'=>'У вас нет доступа к этому действию.'],403);
        }
        $actor=(string)$teacher['account_id'];
        if($action==='teacher_admin_get_student_detail'){
            $studentId=trim((string)($input['studentId']??''));
            if($studentId==='')jsonResponse(['success'=>false,'error'=>'Не выбран ученик.'],400);
            $q=db()->prepare('SELECT s.id,s.legacy_id,s.display_name,s.avatar_url,s.is_active,s.coins,s.lessons_remaining,s.legacy_lesson_link,
                a.login_normalized,a.is_active AS account_active
                FROM student_profiles s LEFT JOIN auth_accounts a ON a.student_id=s.id AND a.account_type="student"
                WHERE s.id=? LIMIT 1');$q->execute([$studentId]);$student=$q->fetch();
            if(!$student)jsonResponse(['success'=>false,'error'=>'Ученик не найден.'],404);
            $q=db()->prepare('SELECT c.id AS course_id,c.code,c.name,p.progress,p.level,p.school_rank,p.school_top_text
                FROM student_courses sc JOIN course_catalog c ON c.id=sc.course_id
                LEFT JOIN course_progress p ON p.student_id=sc.student_id AND p.course_id=sc.course_id
                WHERE sc.student_id=? AND sc.status="active" ORDER BY c.sort_order,c.name');
            $q->execute([$studentId]);$coursesForStudent=$q->fetchAll();
            $courseIdsForStudent=array_column($coursesForStudent,'course_id');
            $lessonsForStudent=[];$homeworkForStudent=[];$bookingsForStudent=[];$studentBadges=[];
            if($courseIdsForStudent){
                $marks=placeholders(count($courseIdsForStudent));
                db()->prepare('UPDATE schedule_entries SET status="completed" WHERE student_id=? AND course_id IN ('.$marks.') AND status="booked" AND starts_at<UTC_TIMESTAMP(6)')
                    ->execute(array_merge([$studentId],$courseIdsForStudent));
                db()->prepare('UPDATE individual_slots i JOIN schedule_entries se ON se.source="individual_slot" AND se.source_id=i.id SET i.status="completed" WHERE se.student_id=? AND se.course_id IN ('.$marks.') AND se.status="completed" AND i.status="booked"')
                    ->execute(array_merge([$studentId],$courseIdsForStudent));
                $q=db()->prepare('SELECT l.id,l.course_id,l.lesson_number,l.title,l.lesson_url,l.homework_url,l.subject_label,c.code AS course,
                    GROUP_CONCAT(DISTINCT la.student_id) AS assigned_student_ids
                    FROM lessons l JOIN course_catalog c ON c.id=l.course_id
                    LEFT JOIN lesson_assignments la ON la.lesson_id=l.id
                    WHERE l.course_id IN ('.$marks.')
                    GROUP BY l.id,c.code
                    HAVING assigned_student_ids IS NULL OR assigned_student_ids="" OR FIND_IN_SET(?,assigned_student_ids)>0
                    ORDER BY c.sort_order,l.lesson_number');
                $q->execute([...$courseIdsForStudent,$studentId]);$lessonsForStudent=$q->fetchAll();
                $b=db()->prepare('SELECT badge_key,title,icon,awarded_at FROM student_badges WHERE student_id=? ORDER BY awarded_at');$b->execute([$studentId]);$studentBadges=$b->fetchAll();
                $q=db()->prepare('SELECT h.id,h.lesson_number,h.comment,h.file_name,h.status,h.submitted_at,h.teacher_feedback,h.accepted_lesson_id,h.coins_awarded,c.code AS course
                    FROM homework_submissions h JOIN course_catalog c ON c.id=h.course_id
                    WHERE h.student_id=? AND h.course_id IN ('.$marks.') ORDER BY h.submitted_at DESC LIMIT 100');
                $q->execute(array_merge([$studentId],$courseIdsForStudent));$homeworkForStudent=$q->fetchAll();
            }
            $historyCourseIds=array_column(teacherAllowedCourses($teacher),'id');
            if($historyCourseIds){
                $historyMarks=placeholders(count($historyCourseIds));
                $q=db()->prepare('SELECT se.id,se.starts_at,se.display_date_text,se.display_time_text,se.title,se.status,c.code AS course
                    FROM schedule_entries se JOIN course_catalog c ON c.id=se.course_id
                    WHERE se.student_id=? AND se.course_id IN ('.$historyMarks.') ORDER BY se.starts_at DESC LIMIT 200');
                $q->execute(array_merge([$studentId],$historyCourseIds));$bookingsForStudent=$q->fetchAll();
            }
            jsonResponse(['success'=>true,'student'=>$student,'courses'=>$coursesForStudent,'lessons'=>$lessonsForStudent,
                'homework'=>$homeworkForStudent,'bookings'=>$bookingsForStudent,'badges'=>$studentBadges,'lesson_count'=>count($lessonsForStudent)]);
        }

        if($action==='teacher_admin_set_badge'){
            $studentId=trim((string)($input['studentId']??''));
            $badgeKey=trim((string)($input['badgeKey']??''));
            $enabled=!empty($input['enabled']);
            $catalog=[
                'trial_lesson'=>['Пробный урок','🌟'],
                'level_up'=>['Новый уровень','🏆']
            ];
            if($studentId===''||!isset($catalog[$badgeKey]))jsonResponse(['success'=>false,'error'=>'Не удалось определить достижение.'],400);
            $q=db()->prepare('SELECT id FROM student_profiles WHERE id=?');$q->execute([$studentId]);
            if(!$q->fetchColumn())jsonResponse(['success'=>false,'error'=>'Ученик не найден.'],404);
            if($enabled){
                [$title,$icon]=$catalog[$badgeKey];
                db()->prepare('INSERT INTO student_badges(student_id,badge_key,title,icon,awarded_by) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE title=VALUES(title),icon=VALUES(icon),awarded_by=VALUES(awarded_by)')
                    ->execute([$studentId,$badgeKey,$title,$icon,$actor]);
            }else{
                db()->prepare('DELETE FROM student_badges WHERE student_id=? AND badge_key=?')->execute([$studentId,$badgeKey]);
            }
            audit($actor,'teacher.student_badge_updated','student',$studentId,['badge_key'=>$badgeKey,'enabled'=>$enabled]);
            jsonResponse(['success'=>true]);
        }

        if($action==='teacher_admin_update_booking'){
            $bookingId=trim((string)($input['bookingId']??''));$studentId=trim((string)($input['studentId']??''));$date=trim((string)($input['date']??''));$time=trim((string)($input['time']??''));$status=trim((string)($input['status']??''));
            $teacherBookingCourses=teacherAllowedCourses($teacher);$bookingCourseIds=array_map('strval',array_column($teacherBookingCourses,'id'));
            $studentQuery=db()->prepare('SELECT id FROM student_profiles WHERE id=? LIMIT 1');$studentQuery->execute([$studentId]);
            if($studentId===''||!$studentQuery->fetchColumn()||!$bookingCourseIds)jsonResponse(['success'=>false,'error'=>'Ученик или доступные предметы не найдены.'],404);
            if($bookingId===''||!preg_match('/^\\d{4}-\\d{2}-\\d{2}$/',$date)||!preg_match('/^\\d{2}:\\d{2}$/',$time)||!in_array($status,['booked','completed','cancelled','missed'],true))jsonResponse(['success'=>false,'error'=>'Проверьте дату, время и статус записи.'],400);
            $q=db()->prepare('SELECT se.id,se.course_id,se.source,se.source_id FROM schedule_entries se WHERE se.id=? AND se.student_id=? LIMIT 1');$q->execute([$bookingId,$studentId]);$booking=$q->fetch();
            if(!$booking||!in_array((string)$booking['course_id'],$bookingCourseIds,true))jsonResponse(['success'=>false,'error'=>'Запись не найдена или нет доступа.'],404);
            $zone=new DateTimeZone('Europe/Moscow');$dt=DateTimeImmutable::createFromFormat('!Y-m-d H:i',$date.' '.$time,$zone);
            if(!$dt||$dt->format('Y-m-d H:i')!==$date.' '.$time)jsonResponse(['success'=>false,'error'=>'Некорректная дата или время.'],400);
            $utcStart=$dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            db()->prepare('UPDATE schedule_entries SET starts_at=?,display_date_text=?,display_time_text=?,status=? WHERE id=? AND student_id=?')
                ->execute([$utcStart,$dt->format('d.m.Y'),$time,$status,$bookingId,$studentId]);
            if($booking['source_id']??null){
                $slotStatus=$status==='cancelled'?'cancelled':($status==='completed'||$status==='missed'?'completed':'booked');
                if(($booking['source']??'')==='individual_slot'){
                    db()->prepare('UPDATE individual_slots SET starts_at=?,legacy_date_text=?,legacy_time_text=?,status=? WHERE id=?')
                        ->execute([$utcStart,$dt->format('d.m.Y'),$time,$slotStatus,$booking['source_id']]);
                }
            }
            audit($actor,'teacher.student_booking_updated','schedule_entry',$bookingId,['status'=>$status]);
            jsonResponse(['success'=>true]);
        }
        if($action==='teacher_admin_delete_booking'){
            $bookingId=trim((string)($input['bookingId']??''));$studentId=trim((string)($input['studentId']??''));
            $teacherBookingCourses=teacherAllowedCourses($teacher);$bookingCourseIds=array_map('strval',array_column($teacherBookingCourses,'id'));
            if($bookingId===''||$studentId===''||!$bookingCourseIds)jsonResponse(['success'=>false,'error'=>'Не выбрана запись или нет доступа к предметам.'],400);
            $pdo=db();$pdo->beginTransaction();
            try{
                $q=$pdo->prepare('SELECT id,course_id,source,source_id,student_id FROM schedule_entries WHERE id=? AND student_id=? AND course_id IN ('.placeholders(count($bookingCourseIds)).') FOR UPDATE');
                $q->execute(array_merge([$bookingId,$studentId],$bookingCourseIds));$booking=$q->fetch();
                if(!$booking)throw new DomainException('Запись не найдена.');
                if($booking['source']==='group_slot'&&$booking['source_id']){
                    $pdo->prepare('DELETE FROM group_bookings WHERE group_slot_id=? AND student_id=?')->execute([$booking['source_id'],$studentId]);
                }
                $pdo->prepare('DELETE FROM schedule_entries WHERE id=?')->execute([$bookingId]);
                // Do not turn a deleted booking into a new free slot.
                if($booking['source']==='individual_slot'&&$booking['source_id']){
                    $pdo->prepare('DELETE FROM individual_slots WHERE id=?')->execute([$booking['source_id']]);
                }
                audit($actor,'teacher.student_booking_deleted','schedule_entry',$bookingId);
                $pdo->commit();
            }catch(DomainException $e){if($pdo->inTransaction())$pdo->rollBack();jsonResponse(['success'=>false,'error'=>$e->getMessage()],404);}
            catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
            jsonResponse(['success'=>true]);
        }

        if($action==='teacher_admin_update_homework_lesson'){
            $homeworkId=trim((string)($input['homeworkId']??''));$lessonId=trim((string)($input['lessonId']??''));
            if($homeworkId==='')jsonResponse(['success'=>false,'error'=>'Не выбрана домашняя работа.'],400);
            $q=db()->prepare('SELECT id,student_id,course_id,status FROM homework_submissions WHERE id=? LIMIT 1');
            $q->execute([$homeworkId]);$homework=$q->fetch();
            if(!$homework)jsonResponse(['success'=>false,'error'=>'Работа не найдена.'],404);
            $enrol=db()->prepare('SELECT 1 FROM student_courses WHERE student_id=? AND course_id=? AND status="active" LIMIT 1');
            $enrol->execute([$homework['student_id'],$homework['course_id']]);
            if(!$enrol->fetchColumn())jsonResponse(['success'=>false,'error'=>'Предмет этой работы больше не назначен ученику.'],403);
            if($homework['status']!=='Проверено')jsonResponse(['success'=>false,'error'=>'Сначала примите домашнюю работу.'],409);
            $targetLesson=null;
            if($lessonId!==''){
                $q=db()->prepare('SELECT l.id FROM lessons l
                    WHERE l.id=? AND l.course_id=?
                    AND (NOT EXISTS(SELECT 1 FROM lesson_assignments la0 WHERE la0.lesson_id=l.id)
                         OR EXISTS(SELECT 1 FROM lesson_assignments la1 WHERE la1.lesson_id=l.id AND la1.student_id=?))
                    LIMIT 1');
                $q->execute([$lessonId,$homework['course_id'],$homework['student_id']]);$targetLesson=$q->fetchColumn();
                if(!$targetLesson)jsonResponse(['success'=>false,'error'=>'Этот урок не относится к предмету ученика или недоступен ему.'],400);
            }
            try {
                db()->prepare('UPDATE homework_submissions SET accepted_lesson_id=? WHERE id=? AND student_id=? AND status="Проверено"')
                    ->execute([$targetLesson,$homeworkId,$homework['student_id']]);
            } catch(Throwable $e) {
                error_log('Subtext homework lesson link database update failed: '.$e->getMessage());
                jsonResponse(['success'=>false,'error'=>'Не удалось сохранить привязку к уроку. Техническая ошибка записана в журнал.'],500);
            }
            try {
                audit($actor,'teacher.homework_lesson_link_updated','homework_submission',$homeworkId,['lesson_id'=>$targetLesson]);
            } catch(Throwable $e) {
                error_log('Subtext homework lesson link audit failed: '.$e->getMessage());
            }
            jsonResponse(['success'=>true,'lessonId'=>$targetLesson]);
        }

        if($action==='teacher_admin_update_student_lesson_link'){
            $studentId=trim((string)($input['studentId']??''));$url=trim((string)($input['lessonLink']??''));
            if($studentId==='')jsonResponse(['success'=>false,'error'=>'Не выбран ученик.'],400);
            if($url!==''&&(!filter_var($url,FILTER_VALIDATE_URL)||!in_array(strtolower((string)parse_url($url,PHP_URL_SCHEME)),['http','https'],true)))jsonResponse(['success'=>false,'error'=>'Укажите корректную ссылку, начинающуюся с http:// или https://.'],400);
            $q=db()->prepare('UPDATE student_profiles SET legacy_lesson_link=? WHERE id=? AND is_active=1');
            $q->execute([$url!==''?$url:null,$studentId]);
            if($q->rowCount()===0){$q=db()->prepare('SELECT id FROM student_profiles WHERE id=? AND is_active=1');$q->execute([$studentId]);if(!$q->fetch())jsonResponse(['success'=>false,'error'=>'Активный ученик не найден.'],404);}
            audit($actor,'teacher.student_lesson_link_updated','student',$studentId);
            jsonResponse(['success'=>true,'lessonLink'=>$url]);
        }

        if($action==='teacher_admin_update_student_avatar'){
            $studentId=trim((string)($input['studentId']??''));
            $reset=(bool)($input['reset']??false);
            $q=db()->prepare('SELECT id,avatar_url FROM student_profiles WHERE id=? AND is_active=1');$q->execute([$studentId]);$targetStudent=$q->fetch();
            if(!$targetStudent)jsonResponse(['success'=>false,'error'=>'Активный ученик не найден.'],404);
            if($reset){
                db()->prepare('UPDATE student_profiles SET avatar_url=NULL WHERE id=?')->execute([$studentId]);
                $old=(string)($targetStudent['avatar_url']??'');
                if(str_starts_with($old,'/uploads/avatars/')){@unlink(dirname(__DIR__).'/public/uploads/avatars/'.basename($old));}
                audit($actor,'teacher.student_avatar_reset','student',$studentId);
                jsonResponse(['success'=>true,'avatarUrl'=>'']);
            }
            $data=(string)($input['image']??'');
            if(!preg_match('#^data:image/(jpeg|png|webp);base64,#',$data,$match))jsonResponse(['success'=>false,'error'=>'Загрузите изображение JPG, PNG или WEBP.'],415);
            $bytes=base64_decode(substr($data,strlen($match[0])),true);
            if($bytes===false||strlen($bytes)===0)jsonResponse(['success'=>false,'error'=>'Не удалось прочитать изображение.'],400);
            if(strlen($bytes)>1572864)jsonResponse(['success'=>false,'error'=>'Изображение должно быть не больше 1,5 МБ.'],413);
            $info=@getimagesizefromstring($bytes);$mime=$info['mime']??'';
            $extensions=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'];
            if(!$info||!isset($extensions[$mime])||($mime!=='image/'.$match[1]&&!($match[1]==='jpeg'&&$mime==='image/jpeg')))jsonResponse(['success'=>false,'error'=>'Файл не является поддерживаемым изображением.'],415);
            if(($info[0]??0)>4000||($info[1]??0)>4000)jsonResponse(['success'=>false,'error'=>'Слишком большое разрешение изображения.'],413);
            $directory=dirname(__DIR__).'/public/uploads/avatars';
            if(!is_dir($directory)&&!mkdir($directory,0755,true)&&!is_dir($directory))jsonResponse(['success'=>false,'error'=>'Не удалось создать папку для аватаров.'],500);
            if(!is_file($directory.'/.htaccess'))@file_put_contents($directory.'/.htaccess',"Options -Indexes\n<FilesMatch \\.(php|phtml|phar)$>\nRequire all denied\n</FilesMatch>\n");
            $filename=bin2hex(random_bytes(16)).'.'.$extensions[$mime];$target=$directory.'/'.$filename;
            if(file_put_contents($target,$bytes,LOCK_EX)===false)jsonResponse(['success'=>false,'error'=>'Не удалось сохранить изображение.'],500);
            $avatarUrl='/uploads/avatars/'.$filename;
            db()->prepare('UPDATE student_profiles SET avatar_url=? WHERE id=?')->execute([$avatarUrl,$studentId]);
            $old=(string)($targetStudent['avatar_url']??'');
            if(str_starts_with($old,'/uploads/avatars/')){@unlink($directory.'/'.basename($old));}
            audit($actor,'teacher.student_avatar_updated','student',$studentId);
            jsonResponse(['success'=>true,'avatarUrl'=>$avatarUrl]);
        }

        if($action==='teacher_admin_get_overview'){
            $q=db()->prepare('SELECT id,code,name,sort_order FROM course_catalog WHERE is_active=1 ORDER BY sort_order,name');$q->execute();$adminCourses=$q->fetchAll();
            $q=db()->prepare('SELECT s.id,s.legacy_id,s.display_name,s.is_active,s.coins,s.lessons_remaining,
                GROUP_CONCAT(DISTINCT c.name ORDER BY c.sort_order SEPARATOR ", ") AS courses,
                GROUP_CONCAT(DISTINCT c.code ORDER BY c.sort_order SEPARATOR ",") AS course_codes
                FROM student_profiles s LEFT JOIN student_courses sc ON sc.student_id=s.id AND sc.status="active"
                LEFT JOIN course_catalog c ON c.id=sc.course_id AND c.is_active=1
                GROUP BY s.id ORDER BY s.display_name LIMIT 1000');$q->execute();$adminStudents=$q->fetchAll();
            $adminTeachers=[];
            if($isOwnerAdmin){
                $q=db()->prepare('SELECT t.id,t.display_name,t.legacy_login,t.role,t.is_active,a.account_type,a.is_active AS account_active,
                    GROUP_CONCAT(DISTINCT c.name ORDER BY c.sort_order SEPARATOR ", ") AS courses
                    FROM teacher_profiles t LEFT JOIN auth_accounts a ON a.teacher_id=t.id
                    LEFT JOIN teacher_courses tc ON tc.teacher_id=t.id AND tc.is_active=1
                    LEFT JOIN course_catalog c ON c.id=tc.course_id AND c.is_active=1
                    GROUP BY t.id,a.account_type,a.is_active ORDER BY t.display_name LIMIT 500');$q->execute();$adminTeachers=$q->fetchAll();
            }
            jsonResponse(['success'=>true,'courses'=>$adminCourses,'students'=>$adminStudents,'teachers'=>$adminTeachers]);
        }

        if($action==='teacher_admin_create_course'){
            $code=strtolower(trim((string)($input['code']??'')));$name=trim((string)($input['name']??''));
            if(!preg_match('/^[a-z][a-z0-9_-]{1,63}$/',$code)||$name===''||mb_strlen($name)>120){
                jsonResponse(['success'=>false,'error'=>'Код предмета: латинские буквы и цифры, от 2 до 64 символов. Название — до 120 символов.'],400);
            }
            $q=db()->prepare('SELECT id FROM course_catalog WHERE code=?');$q->execute([$code]);
            if($q->fetch())jsonResponse(['success'=>false,'error'=>'Такой код предмета уже существует.'],409);
            $q=db()->prepare('SELECT COALESCE(MAX(sort_order),0)+10 FROM course_catalog');$q->execute();$sort=(int)$q->fetchColumn();
            $id=uuid();db()->prepare('INSERT INTO course_catalog(id,code,name,sort_order,is_active) VALUES(?,?,?,?,1)')->execute([$id,$code,$name,$sort]);
            db()->prepare('INSERT INTO course_aliases(alias_normalized,course_id) VALUES(?,?)')->execute([$code,$id]);
            audit($actor,'admin.course_created','course',$id,['code'=>$code]);
            jsonResponse(['success'=>true,'course'=>['id'=>$id,'code'=>$code,'name'=>$name]]);
        }

        if($action==='teacher_admin_create_student'){
            $legacyId=trim((string)($input['legacyId']??''));$displayName=trim((string)($input['displayName']??''));$courseCodes=$input['courseCodes']??[];
            if(!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{1,99}$/',$legacyId)||$displayName===''||mb_strlen($displayName)>190||!is_array($courseCodes)||!$courseCodes){
                jsonResponse(['success'=>false,'error'=>'Укажите корректный ID, имя ученика и хотя бы один предмет.'],400);
            }
            $courseCodes=array_values(array_unique(array_map(fn($v)=>strtolower(trim((string)$v)),$courseCodes)));
            if(count($courseCodes)>30)jsonResponse(['success'=>false,'error'=>'Слишком много предметов в одном запросе.'],400);
            $q=db()->prepare('SELECT id,code FROM course_catalog WHERE is_active=1 AND code IN ('.placeholders(count($courseCodes)).')');$q->execute($courseCodes);$selected=$q->fetchAll();
            if(count($selected)!==count($courseCodes))jsonResponse(['success'=>false,'error'=>'Один или несколько выбранных предметов не найдены.'],400);
            $login=mb_strtolower($legacyId);$q=db()->prepare('SELECT id FROM auth_accounts WHERE login_normalized=?');$q->execute([$login]);
            if($q->fetch())jsonResponse(['success'=>false,'error'=>'Этот ID уже используется как логин.'],409);
            $q=db()->prepare('SELECT id FROM student_profiles WHERE legacy_id=?');$q->execute([$legacyId]);
            if($q->fetch())jsonResponse(['success'=>false,'error'=>'Ученик с таким ID уже существует.'],409);
            $studentId=uuid();$accountId=uuid();$temporaryPassword=bin2hex(random_bytes(16));
            db()->beginTransaction();
            try{
                db()->prepare('INSERT INTO student_profiles(id,legacy_id,display_name,is_active) VALUES(?,?,?,1)')->execute([$studentId,$legacyId,$displayName]);
                db()->prepare('INSERT INTO auth_accounts(id,login_normalized,password_hash,account_type,student_id,must_change_password,is_active) VALUES(?,?,?,"student",?,1,1)')
                    ->execute([$accountId,$login,password_hash($temporaryPassword,PASSWORD_DEFAULT),$studentId]);
                $enrol=db()->prepare('INSERT INTO student_courses(id,student_id,course_id,status) VALUES(?,?,?,"active")');
                foreach($selected as $course)$enrol->execute([uuid(),$studentId,$course['id']]);
                audit($actor,'admin.student_created','student',$studentId,['courses'=>array_column($selected,'code')]);
                db()->commit();
            }catch(Throwable $e){db()->rollBack();throw $e;}
            jsonResponse(['success'=>true,'student'=>['id'=>$studentId,'legacyId'=>$legacyId,'displayName'=>$displayName],
                'temporaryPassword'=>$temporaryPassword,'mustChangePassword'=>true]);
        }

        if($action==='teacher_admin_update_student'){
            $studentId=trim((string)($input['studentId']??''));$legacyId=trim((string)($input['legacyId']??''));
            $displayName=trim((string)($input['displayName']??''));$courseCodes=$input['courseCodes']??[];
            $coins=filter_var($input['coins']??0,FILTER_VALIDATE_INT);$lessonsRaw=$input['lessonsRemaining']??null;
            $lessonsRemaining=($lessonsRaw===null||$lessonsRaw==='')?null:filter_var($lessonsRaw,FILTER_VALIDATE_INT);
            if($studentId===''||!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{1,99}$/',$legacyId)||$displayName===''||
                mb_strlen($displayName)>190||!is_array($courseCodes)||count($courseCodes)>30||
                $coins===false||$coins<0||$coins>100000000||($lessonsRaw!==null&&$lessonsRaw!==''&&($lessonsRemaining===false||$lessonsRemaining<0||$lessonsRemaining>1000000))){
                jsonResponse(['success'=>false,'error'=>'Проверьте ID, имя и список предметов ученика.'],400);
            }
            $courseCodes=array_values(array_unique(array_map(fn($v)=>strtolower(trim((string)$v)),$courseCodes)));
            $q=db()->prepare('SELECT id FROM student_profiles WHERE id=?');$q->execute([$studentId]);
            if(!$q->fetch())jsonResponse(['success'=>false,'error'=>'Ученик не найден.'],404);
            $q=db()->prepare('SELECT id FROM student_profiles WHERE legacy_id=? AND id<>?');$q->execute([$legacyId,$studentId]);
            if($q->fetch())jsonResponse(['success'=>false,'error'=>'Этот ID уже занят другим учеником.'],409);
            $login=mb_strtolower($legacyId);
            $q=db()->prepare('SELECT id FROM auth_accounts WHERE login_normalized=? AND student_id<>?');$q->execute([$login,$studentId]);
            if($q->fetch())jsonResponse(['success'=>false,'error'=>'Этот логин уже используется.'],409);
            if($courseCodes){
                $q=db()->prepare('SELECT id,code FROM course_catalog WHERE is_active=1 AND code IN ('.placeholders(count($courseCodes)).')');
                $q->execute($courseCodes);$selected=$q->fetchAll();
                if(count($selected)!==count($courseCodes))jsonResponse(['success'=>false,'error'=>'Один или несколько предметов не найдены.'],400);
            }else{$selected=[];}
            db()->beginTransaction();
            try{
                db()->prepare('UPDATE student_profiles SET legacy_id=?,display_name=?,coins=?,lessons_remaining=?,legacy_lesson_link=? WHERE id=?')->execute([$legacyId,$displayName,$coins,$lessonsRemaining,trim((string)($input['lessonLink']??'')) ?: null,$studentId]);
                db()->prepare('UPDATE auth_accounts SET login_normalized=? WHERE student_id=?')->execute([$login,$studentId]);
                db()->prepare('UPDATE student_courses SET status="inactive" WHERE student_id=?')->execute([$studentId]);
                $enrol=db()->prepare('INSERT INTO student_courses(id,student_id,course_id,status) VALUES(?,?,?,"active")
                    ON DUPLICATE KEY UPDATE status="active"');
                foreach($selected as $course)$enrol->execute([uuid(),$studentId,$course['id']]);
                audit($actor,'teacher.student_updated','student',$studentId,['courses'=>array_column($selected,'code')]);
                db()->commit();
            }catch(Throwable $e){db()->rollBack();throw $e;}
            jsonResponse(['success'=>true]);
        }

        if($action==='teacher_admin_delete_student'||$action==='teacher_admin_restore_student'){
            $studentId=trim((string)($input['studentId']??''));
            if($studentId==='')jsonResponse(['success'=>false,'error'=>'Не выбран ученик.'],400);
            $active=$action==='teacher_admin_restore_student'?1:0;
            db()->beginTransaction();
            try{
                $q=db()->prepare('SELECT id FROM student_profiles WHERE id=? FOR UPDATE');$q->execute([$studentId]);
                if(!$q->fetch())jsonResponse(['success'=>false,'error'=>'Ученик не найден.'],404);
                db()->prepare('UPDATE student_profiles SET is_active=? WHERE id=?')->execute([$active,$studentId]);
                db()->prepare('UPDATE auth_accounts SET is_active=? WHERE student_id=?')->execute([$active,$studentId]);
                if(!$active)db()->prepare('DELETE x FROM auth_sessions x JOIN auth_accounts a ON a.id=x.account_id WHERE a.student_id=?')->execute([$studentId]);
                audit($actor,$active?'teacher.student_restored':'teacher.student_archived','student',$studentId);
                db()->commit();
            }catch(Throwable $e){if(db()->inTransaction())db()->rollBack();throw $e;}
            jsonResponse(['success'=>true,'active'=>(bool)$active,'deleted'=>!$active]);
        }

        if($action==='teacher_admin_reset_student_password'){
            $studentId=trim((string)($input['studentId']??''));
            if($studentId==='')jsonResponse(['success'=>false,'error'=>'Не выбран ученик.'],400);
            $q=db()->prepare('SELECT a.id FROM auth_accounts a JOIN student_profiles s ON s.id=a.student_id
                WHERE a.student_id=? AND a.account_type="student" AND a.is_active=1 AND s.is_active=1 LIMIT 1');
            $q->execute([$studentId]);$accountId=$q->fetchColumn();
            if(!$accountId)jsonResponse(['success'=>false,'error'=>'Активный аккаунт ученика не найден.'],404);
            $temporaryPassword=bin2hex(random_bytes(16));
            db()->beginTransaction();
            try{
                db()->prepare('UPDATE auth_accounts SET password_hash=?,must_change_password=1,password_changed_at=NULL WHERE id=?')
                    ->execute([password_hash($temporaryPassword,PASSWORD_DEFAULT),$accountId]);
                db()->prepare('DELETE FROM auth_sessions WHERE account_id=?')->execute([$accountId]);
                audit($actor,'teacher.student_password_reset','student',$studentId);
                db()->commit();
            }catch(Throwable $e){db()->rollBack();throw $e;}
            jsonResponse(['success'=>true,'temporaryPassword'=>$temporaryPassword,'mustChangePassword'=>true]);
        }

        if($action==='teacher_admin_enroll_student'){
            $studentId=trim((string)($input['studentId']??''));$courseCode=strtolower(trim((string)($input['courseCode']??'')));
            if($studentId===''||$courseCode==='')jsonResponse(['success'=>false,'error'=>'Выберите ученика и предмет.'],400);
            $q=db()->prepare('SELECT id FROM student_profiles WHERE id=? AND is_active=1');$q->execute([$studentId]);
            if(!$q->fetch())jsonResponse(['success'=>false,'error'=>'Ученик не найден или отключён.'],404);
            $q=db()->prepare('SELECT id FROM course_catalog WHERE code=? AND is_active=1');$q->execute([$courseCode]);$courseId=$q->fetchColumn();
            if(!$courseId)jsonResponse(['success'=>false,'error'=>'Предмет не найден.'],404);
            db()->prepare('INSERT INTO student_courses(id,student_id,course_id,status) VALUES(?,?,?,"active") ON DUPLICATE KEY UPDATE status="active"')
                ->execute([uuid(),$studentId,$courseId]);
            audit($actor,'admin.student_course_assigned','student',$studentId,['course'=>$courseCode]);
            jsonResponse(['success'=>true]);
        }

        if($action==='teacher_admin_create_teacher'){
            $login=trim((string)($input['login']??''));$displayName=trim((string)($input['displayName']??''));$role=strtolower(trim((string)($input['role']??'teacher')));$courseCodes=$input['courseCodes']??[];
            if(!preg_match('/^[A-Za-z0-9][A-Za-z0-9._@-]{2,189}$/',$login)||$displayName===''||mb_strlen($displayName)>190||!in_array($role,['teacher','admin'],true)||!is_array($courseCodes)){
                jsonResponse(['success'=>false,'error'=>'Проверьте логин, имя, роль и список предметов.'],400);
            }
            if($role==='admin'&&$teacher['account_type']!=='owner')jsonResponse(['success'=>false,'error'=>'Создавать администраторов может только владелец.'],403);
            $loginNormalized=mb_strtolower($login);$q=db()->prepare('SELECT id FROM auth_accounts WHERE login_normalized=?');$q->execute([$loginNormalized]);
            if($q->fetch())jsonResponse(['success'=>false,'error'=>'Такой логин уже существует.'],409);
            if($role==='admin'){
                $q=db()->prepare('SELECT id,code FROM course_catalog WHERE is_active=1');$q->execute();$selected=$q->fetchAll();
            }else{
                $courseCodes=array_values(array_unique(array_map(fn($v)=>strtolower(trim((string)$v)),$courseCodes)));
                if(!$courseCodes)jsonResponse(['success'=>false,'error'=>'Назначьте преподавателю хотя бы один предмет.'],400);
                $q=db()->prepare('SELECT id,code FROM course_catalog WHERE is_active=1 AND code IN ('.placeholders(count($courseCodes)).')');$q->execute($courseCodes);$selected=$q->fetchAll();
                if(count($selected)!==count($courseCodes))jsonResponse(['success'=>false,'error'=>'Один или несколько выбранных предметов не найдены.'],400);
            }
            $teacherId=uuid();$accountId=uuid();$temporaryPassword=bin2hex(random_bytes(16));
            db()->beginTransaction();
            try{
                db()->prepare('INSERT INTO teacher_profiles(id,display_name,legacy_login,role,is_active) VALUES(?,?,?,?,1)')->execute([$teacherId,$displayName,$login,$role]);
                db()->prepare('INSERT INTO auth_accounts(id,login_normalized,password_hash,account_type,teacher_id,must_change_password,is_active) VALUES(?,?,?,?,?,1,1)')
                    ->execute([$accountId,$loginNormalized,password_hash($temporaryPassword,PASSWORD_DEFAULT),$role,$teacherId]);
                $grant=db()->prepare('INSERT INTO teacher_courses(id,teacher_id,course_id,access_level,is_active) VALUES(?,?,?,"edit",1)');
                foreach($selected as $course)$grant->execute([uuid(),$teacherId,$course['id']]);
                audit($actor,'admin.teacher_created','teacher',$teacherId,['role'=>$role,'courses'=>array_column($selected,'code')]);
                db()->commit();
            }catch(Throwable $e){db()->rollBack();throw $e;}
            jsonResponse(['success'=>true,'teacher'=>['id'=>$teacherId,'login'=>$login,'displayName'=>$displayName,'role'=>$role],
                'temporaryPassword'=>$temporaryPassword,'mustChangePassword'=>true]);
        }


        if($action==='teacher_admin_reset_teacher_password'){
            if($teacher['account_type']!=='owner')jsonResponse(['success'=>false,'error'=>'Сбрасывать пароли преподавателей может только владелец.'],403);
            $teacherId=trim((string)($input['teacherId']??''));
            if($teacherId===''||$teacherId===(string)$teacher['teacher_id'])jsonResponse(['success'=>false,'error'=>'Выберите другого преподавателя.'],400);
            $q=db()->prepare('SELECT a.id FROM auth_accounts a JOIN teacher_profiles t ON t.id=a.teacher_id
                WHERE t.id=? AND t.role IN ("teacher","admin") AND a.account_type IN ("teacher","admin") AND a.is_active=1 AND t.is_active=1 LIMIT 1');
            $q->execute([$teacherId]);$accountId=$q->fetchColumn();
            if(!$accountId)jsonResponse(['success'=>false,'error'=>'Активный аккаунт преподавателя не найден.'],404);
            $temporaryPassword=bin2hex(random_bytes(16));
            db()->beginTransaction();
            try{
                db()->prepare('UPDATE auth_accounts SET password_hash=?,must_change_password=1,password_changed_at=NULL WHERE id=?')
                    ->execute([password_hash($temporaryPassword,PASSWORD_DEFAULT),$accountId]);
                db()->prepare('DELETE FROM auth_sessions WHERE account_id=?')->execute([$accountId]);
                audit($actor,'admin.teacher_password_reset','teacher',$teacherId);
                db()->commit();
            }catch(Throwable $e){db()->rollBack();throw $e;}
            jsonResponse(['success'=>true,'temporaryPassword'=>$temporaryPassword,'mustChangePassword'=>true]);
        }

        if($action==='teacher_admin_set_teacher_active'){
            if($teacher['account_type']!=='owner')jsonResponse(['success'=>false,'error'=>'Управлять аккаунтами преподавателей может только владелец.'],403);
            $teacherId=trim((string)($input['teacherId']??''));$active=!empty($input['active'])?1:0;
            if($teacherId===''||$teacherId===(string)$teacher['teacher_id'])jsonResponse(['success'=>false,'error'=>'Нельзя отключить собственный аккаунт.'],400);
            $q=db()->prepare('SELECT t.id,a.id AS account_id FROM teacher_profiles t JOIN auth_accounts a ON a.teacher_id=t.id
                WHERE t.id=? AND t.role IN ("teacher","admin") AND a.account_type IN ("teacher","admin") LIMIT 1');
            $q->execute([$teacherId]);$target=$q->fetch();
            if(!$target)jsonResponse(['success'=>false,'error'=>'Аккаунт преподавателя не найден.'],404);
            db()->beginTransaction();
            try{
                db()->prepare('UPDATE teacher_profiles SET is_active=? WHERE id=?')->execute([$active,$teacherId]);
                db()->prepare('UPDATE auth_accounts SET is_active=? WHERE id=?')->execute([$active,$target['account_id']]);
                if(!$active)db()->prepare('DELETE FROM auth_sessions WHERE account_id=?')->execute([$target['account_id']]);
                audit($actor,$active?'admin.teacher_restored':'admin.teacher_deactivated','teacher',$teacherId);
                db()->commit();
            }catch(Throwable $e){db()->rollBack();throw $e;}
            jsonResponse(['success'=>true,'active'=>(bool)$active]);
        }

        jsonResponse(['success'=>false,'error'=>'Неизвестное действие администратора.'],404);
    }

    $courseCode=normalizeCourse((string)($input['course'] ?? $_GET['course'] ?? ''));
    $courses=teacherCourseScope($teacher,$courseCode);
    $courseIds=array_column($courses,'id');
    $filter=$courseIds?'course_id IN ('.placeholders(count($courseIds)).')':'1=0';

    if($action==='teacher_me'||$action==='teacher_get_dashboard'){
        $counts=['students'=>0,'homework'=>0,'support'=>0,'bookings'=>0];
        if($courseIds){
            $q=db()->prepare('SELECT COUNT(DISTINCT sc.student_id) FROM student_courses sc WHERE sc.status="active" AND sc.course_id IN ('.placeholders(count($courseIds)).')');$q->execute($courseIds);$counts['students']=(int)$q->fetchColumn();
            $q=db()->prepare('SELECT COUNT(*) FROM homework_submissions WHERE '.$filter.' AND status="На проверке"');$q->execute($courseIds);$counts['homework']=(int)$q->fetchColumn();
            $q=db()->prepare('SELECT COUNT(*) FROM support_messages WHERE answer IS NULL OR answer=""');$q->execute();$counts['support']=(int)$q->fetchColumn();
            $q=db()->prepare('SELECT COUNT(*) FROM individual_slots WHERE '.$filter.' AND status="booked"');$q->execute($courseIds);$counts['bookings']=(int)$q->fetchColumn();
        }
        jsonResponse(['success'=>true,'teacher'=>['name'=>$teacher['display_name'],'role'=>$teacher['role'],'accountType'=>$teacher['account_type']],'courses'=>$courses,'counts'=>$counts]);
    }

    if($action==='teacher_assign_lesson_to_student'){
        $studentId=trim((string)($input['studentId']??''));$lessonId=trim((string)($input['lessonId']??''));
        if($studentId===''||$lessonId==='')jsonResponse(['success'=>false,'error'=>'Выберите ученика и урок.'],400);
        $q=db()->prepare('SELECT l.id,l.course_id FROM lessons l JOIN student_courses sc ON sc.course_id=l.course_id AND sc.student_id=? AND sc.status="active" WHERE l.id=? LIMIT 1');
        $q->execute([$studentId,$lessonId]);$lesson=$q->fetch();
        if(!$lesson)jsonResponse(['success'=>false,'error'=>'Урок не найден для предметов этого ученика.'],404);
        $q=db()->prepare('SELECT COUNT(*) FROM lesson_assignments WHERE lesson_id=?');$q->execute([$lessonId]);
        if((int)$q->fetchColumn()===0)jsonResponse(['success'=>true,'alreadyGlobal'=>true]);
        db()->prepare('INSERT IGNORE INTO lesson_assignments(lesson_id,student_id) VALUES(?,?)')->execute([$lessonId,$studentId]);
        audit((string)$teacher['account_id'],'teacher.lesson_assigned','lesson',$lessonId,['student_id'=>$studentId]);
        jsonResponse(['success'=>true,'alreadyGlobal'=>false]);
    }

    if($action==='teacher_get_students'){
        if(!$courseIds)jsonResponse(['success'=>true,'students'=>[]]);
        $q=db()->prepare('SELECT s.id,s.legacy_id,s.display_name,s.avatar_url,s.coins,s.lessons_remaining,c.code AS course,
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
        $q=db()->prepare('SELECT h.id,h.student_id AS student_profile_id,h.course_id,h.accepted_lesson_id,h.coins_awarded,h.lesson_number,h.comment,h.file_name,h.file_url,h.storage_path IS NOT NULL AS has_private_file,h.status,h.submitted_at,h.teacher_feedback,
            s.legacy_id AS student_id,s.display_name,c.code AS course
            FROM homework_submissions h JOIN student_profiles s ON s.id=h.student_id JOIN course_catalog c ON c.id=h.course_id
            WHERE '.$filter.' ORDER BY h.submitted_at DESC LIMIT 300');$q->execute($courseIds);
        $rows=$q->fetchAll();
        foreach($rows as &$row){
            $url=(string)($row['file_url']??'');$scheme=strtolower((string)parse_url($url,PHP_URL_SCHEME));$host=strtolower((string)parse_url($url,PHP_URL_HOST));
            $row['legacy_file_url']=($scheme==='https'&&in_array($host,['drive.google.com','docs.google.com','drive.usercontent.google.com'],true))?$url:'';
            unset($row['file_url']);
        }
        unset($row);
        jsonResponse(['success'=>true,'homework'=>$rows]);
    }

    if($action==='teacher_review_homework'){
        $id=trim((string)($input['homeworkId']??''));$status=(string)($input['status']??'');$feedback=trim((string)($input['feedback']??''));
        if($id==='')jsonResponse(['success'=>false,'error'=>'Не выбрана работа.'],400);
        $pdo=db();$pdo->beginTransaction();$deleteStoragePath=null;
        try{
            $q=$pdo->prepare('SELECT id,student_id,course_id,status,storage_path,coins_awarded FROM homework_submissions WHERE id=? FOR UPDATE');$q->execute([$id]);$row=$q->fetch();
            if(!$row||!in_array($row['course_id'],$courseIds,true))throw new DomainException('Работа не найдена или нет доступа.');
            if($status==='Проверено'){
                $alreadyAccepted=$row['status']==='Проверено';$award=$alreadyAccepted?(int)$row['coins_awarded']:10;
                $pdo->prepare('UPDATE homework_submissions SET status=?,accepted_lesson_id=NULL,coins_awarded=?,teacher_feedback=?,reviewed_at=UTC_TIMESTAMP(6) WHERE id=?')
                    ->execute([$status,$award,$feedback!==''?$feedback:null,$id]);
                if(!$alreadyAccepted)$pdo->prepare('UPDATE student_profiles SET coins=coins+10 WHERE id=?')->execute([$row['student_id']]);
            }elseif($status==='Не принято'){
                if($row['status']==='Проверено')throw new DomainException('Уже принятое задание нельзя отклонить без отдельной корректировки.');
                $pdo->prepare('UPDATE homework_submissions SET status=?,accepted_lesson_id=NULL,coins_awarded=0,teacher_feedback=?,reviewed_at=UTC_TIMESTAMP(6) WHERE id=?')
                    ->execute([$status,$feedback!==''?$feedback:null,$id]);
            }elseif($status==='Удалено'){
                if($row['status']==='Проверено')throw new DomainException('Принятую работу нельзя удалить: сначала нужна отдельная корректировка начисленных монет.');
                $deleteStoragePath=(string)($row['storage_path']??'');
                $pdo->prepare('DELETE FROM homework_submissions WHERE id=?')->execute([$id]);
            }else{
                throw new DomainException('Недопустимое действие с домашним заданием.');
            }
            audit((string)$teacher['account_id'],'teacher.homework_reviewed','homework',$id,['status'=>$status,'coins_awarded'=>$status==='Проверено'?10:0]);
            $pdo->commit();
        }catch(DomainException $e){if($pdo->inTransaction())$pdo->rollBack();jsonResponse(['success'=>false,'error'=>$e->getMessage()],400);}
        catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
        if($deleteStoragePath!==''){
            $root=appConfig()['homework_storage_path'];$base=$root!==''?realpath($root):false;
            $file=$base?realpath(rtrim($root,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$deleteStoragePath):false;
            if($base&&$file&&str_starts_with($file,$base.DIRECTORY_SEPARATOR)&&is_file($file))@unlink($file);
        }
        jsonResponse(['success'=>true,'coinsAwarded'=>$status==='Проверено'&&!$alreadyAccepted?10:0]);
    }

    if($action==='teacher_save_individual_slots'){
        if(count($courses)!==1)jsonResponse(['success'=>false,'error'=>'Выберите один предмет.'],400);
        $courseId=$courses[0]['id'];$date=(string)($input['date']??'');$times=$input['times']??[];
        if(!preg_match('/^\\d{4}-\\d{2}-\\d{2}$/',$date)||!is_array($times)||!$times||count($times)>40)jsonResponse(['success'=>false,'error'=>'Укажите дату и от 1 до 40 времён.'],400);
        $pdo=db();$created=[];$skipped=[];
        foreach(array_unique(array_map('strval',$times)) as $time){
            if(!preg_match('/^\\d{2}:\\d{2}$/',$time))jsonResponse(['success'=>false,'error'=>'Проверьте формат времени ЧЧ:ММ.'],400);
            $dt=DateTimeImmutable::createFromFormat('!Y-m-d H:i',"$date $time",new DateTimeZone(appConfig()['timezone']));
            if(!$dt)jsonResponse(['success'=>false,'error'=>'Некорректная дата или время.'],400);
            $utc=$dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            $q=$pdo->prepare('SELECT id FROM individual_slots WHERE course_id=? AND starts_at=? LIMIT 1');$q->execute([$courseId,$utc]);
            if($q->fetch()){$skipped[]=$time;continue;}
            $id=uuid();$pdo->prepare('INSERT INTO individual_slots(id,course_id,starts_at,legacy_date_text,legacy_time_text,status) VALUES(?,?,?,?,?,"available")')->execute([$id,$courseId,$utc,$date,$time]);$created[]=$time;
        }
        audit((string)$teacher['account_id'],'teacher.individual_slots_created','course',$courseId,['date'=>$date,'times'=>$created]);
        jsonResponse(['success'=>true,'created'=>$created,'skipped'=>$skipped]);
    }

    if($action==='teacher_copy_individual_day'){
        if(count($courses)!==1)jsonResponse(['success'=>false,'error'=>'Выберите один предмет.'],400);
        $courseId=$courses[0]['id'];$sourceDate=(string)($input['sourceDate']??'');$targetDates=$input['targetDates']??[];
        if(!preg_match('/^\\d{4}-\\d{2}-\\d{2}$/',$sourceDate)||!is_array($targetDates)||!$targetDates||count($targetDates)>31)jsonResponse(['success'=>false,'error'=>'Укажите исходную дату и даты для копирования.'],400);
        $q=db()->prepare('SELECT legacy_time_text FROM individual_slots WHERE course_id=? AND legacy_date_text=? ORDER BY starts_at');$q->execute([$courseId,$sourceDate]);$times=array_values(array_unique(array_filter(array_column($q->fetchAll(),'legacy_time_text'))));
        if(!$times)jsonResponse(['success'=>false,'error'=>'На выбранную дату нет слотов для копирования.'],404);
        $created=0;$skipped=0;$tz=new DateTimeZone(appConfig()['timezone']);$pdo=db();
        foreach(array_unique(array_map('strval',$targetDates)) as $date){
            if(!preg_match('/^\\d{4}-\\d{2}-\\d{2}$/',$date))jsonResponse(['success'=>false,'error'=>'Проверьте даты копирования.'],400);
            foreach($times as $time){
                $dt=DateTimeImmutable::createFromFormat('!Y-m-d H:i',"$date $time",$tz);if(!$dt)continue;
                $utc=$dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
                $q=$pdo->prepare('SELECT id FROM individual_slots WHERE course_id=? AND starts_at=? LIMIT 1');$q->execute([$courseId,$utc]);
                if($q->fetch()){$skipped++;continue;}
                $pdo->prepare('INSERT INTO individual_slots(id,course_id,starts_at,legacy_date_text,legacy_time_text,status) VALUES(?,?,?,?,?,"available")')->execute([uuid(),$courseId,$utc,$date,$time]);$created++;
            }
        }
        audit((string)$teacher['account_id'],'teacher.individual_day_copied','course',$courseId,['source_date'=>$sourceDate,'created'=>$created,'skipped'=>$skipped]);
        jsonResponse(['success'=>true,'created'=>$created,'skipped'=>$skipped,'times'=>$times]);
    }

    if($action==='teacher_get_support'){
        $sql='SELECT sm.id,sm.question,sm.answer,sm.created_at,sm.answered_at,s.legacy_id AS student_id,s.display_name,c.code AS course,
            COALESCE(r.status,IF(sm.answer IS NULL OR sm.answer="","new","answered")) AS recipient_status
            FROM support_messages sm JOIN student_profiles s ON s.id=sm.student_id
            LEFT JOIN course_catalog c ON c.id=sm.course_id
            LEFT JOIN support_message_recipients r ON r.message_id=sm.id AND r.teacher_id=?
            WHERE s.is_active=1 ORDER BY sm.created_at DESC LIMIT 300';
        $q=db()->prepare($sql);$q->execute([$teacher['teacher_id']]);jsonResponse(['success'=>true,'messages'=>$q->fetchAll()]);
    }

    if($action==='teacher_reply_support'){
        $id=(string)($input['messageId'] ?? '');$answer=trim((string)($input['answer'] ?? ''));
        if($answer===''||mb_strlen($answer)>10000)jsonResponse(['success'=>false,'error'=>'Введите ответ (до 10 000 символов).'],400);
        $q=db()->prepare('SELECT id FROM support_messages WHERE id=? LIMIT 1');
        $q->execute([$id]);if(!$q->fetch())jsonResponse(['success'=>false,'error'=>'Обращение не найдено.'],404);
        db()->prepare('UPDATE support_messages SET answer=?,answered_by_teacher_id=?,answered_at=UTC_TIMESTAMP(6) WHERE id=?')
            ->execute([$answer,$teacher['teacher_id'],$id]);
        db()->prepare('INSERT INTO support_message_recipients(message_id,teacher_id,status) VALUES(?,?,"answered")
            ON DUPLICATE KEY UPDATE status="answered"')->execute([$id,$teacher['teacher_id']]);
        audit((string)$teacher['account_id'],'teacher.support_replied','support_message',$id);
        jsonResponse(['success'=>true]);
    }

    if($action==='teacher_get_booking_history'){
        if(!$courseIds)jsonResponse(['success'=>true,'bookings'=>[]]);
        $q=db()->prepare('SELECT se.id,se.student_id,se.course_id,se.starts_at,se.display_date_text,se.display_time_text,
            se.title,se.source,se.source_id,se.status,s.legacy_id AS student_login,s.display_name,c.code AS course
            FROM schedule_entries se JOIN student_profiles s ON s.id=se.student_id
            JOIN course_catalog c ON c.id=se.course_id
            WHERE se.course_id IN ('.placeholders(count($courseIds)).')
            ORDER BY se.starts_at DESC LIMIT 1000');
        $q->execute($courseIds);jsonResponse(['success'=>true,'bookings'=>$q->fetchAll()]);
    }

    if($action==='teacher_update_booking_status'){
        $bookingId=trim((string)($input['bookingId']??''));$status=(string)($input['status']??'');
        if($bookingId===''||!in_array($status,['booked','completed','cancelled','missed'],true))jsonResponse(['success'=>false,'error'=>'Проверьте запись и статус.'],400);
        $pdo=db();$pdo->beginTransaction();
        try{
            $q=$pdo->prepare('SELECT id,course_id,source,source_id,student_id,starts_at FROM schedule_entries WHERE id=? FOR UPDATE');
            $q->execute([$bookingId]);$booking=$q->fetch();
            if(!$booking||!in_array((string)$booking['course_id'],array_map('strval',$courseIds),true))throw new DomainException('Запись не найдена или нет доступа.');
            $pdo->prepare('UPDATE schedule_entries SET status=? WHERE id=?')->execute([$status,$bookingId]);
            if($booking['source']==='individual_slot'&&$booking['source_id']){
                $slotStatus=$status==='cancelled'?'cancelled':($status==='completed'||$status==='missed'||strtotime((string)$booking['starts_at'])<time()?'completed':'booked');
                $pdo->prepare('UPDATE individual_slots SET status=? WHERE id=?')->execute([$slotStatus,$booking['source_id']]);
            }
            if($booking['source']==='group_slot'&&$booking['source_id']&&$status==='cancelled'){
                $pdo->prepare('DELETE FROM group_bookings WHERE group_slot_id=? AND student_id=?')->execute([$booking['source_id'],$booking['student_id']]);
            }
            audit((string)$teacher['account_id'],'teacher.booking_status_changed','schedule_entry',$bookingId,['status'=>$status]);
            $pdo->commit();
        }catch(DomainException $e){if($pdo->inTransaction())$pdo->rollBack();jsonResponse(['success'=>false,'error'=>$e->getMessage()],404);}
        catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
        jsonResponse(['success'=>true,'status'=>$status]);
    }

    if($action==='teacher_delete_booking'){
        $bookingId=trim((string)($input['bookingId']??''));
        if($bookingId==='')jsonResponse(['success'=>false,'error'=>'Не выбрана запись.'],400);
        $pdo=db();$pdo->beginTransaction();
        try{
            $q=$pdo->prepare('SELECT id,course_id,source,source_id,student_id FROM schedule_entries WHERE id=? FOR UPDATE');
            $q->execute([$bookingId]);$booking=$q->fetch();
            if(!$booking||!in_array((string)$booking['course_id'],array_map('strval',$courseIds),true))throw new DomainException('Запись не найдена или нет доступа.');
            if($booking['source']==='individual_slot'&&$booking['source_id']){
                $pdo->prepare('UPDATE individual_slots SET status="available",booked_by_student_id=NULL,booked_at=NULL WHERE id=?')
                    ->execute([$booking['source_id']]);
            }
            if($booking['source']==='group_slot'&&$booking['source_id']){
                $pdo->prepare('DELETE FROM group_bookings WHERE group_slot_id=? AND student_id=?')->execute([$booking['source_id'],$booking['student_id']]);
            }
            $pdo->prepare('DELETE FROM schedule_entries WHERE id=?')->execute([$bookingId]);
            audit((string)$teacher['account_id'],'teacher.booking_deleted','schedule_entry',$bookingId,['source'=>$booking['source']]);
            $pdo->commit();
        }catch(DomainException $e){if($pdo->inTransaction())$pdo->rollBack();jsonResponse(['success'=>false,'error'=>$e->getMessage()],404);}
        catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
        jsonResponse(['success'=>true,'deleted'=>true]);
    }

    if($action==='teacher_get_notifications'){
        $q=db()->prepare('SELECT n.id,n.course_id,n.title,n.body,n.sound,n.created_at,c.name AS course_name,
            COUNT(nr.student_id) AS recipient_count,
            GROUP_CONCAT(DISTINCT CONCAT(s.display_name," · ID ",s.legacy_id) ORDER BY s.display_name SEPARATOR ", ") AS recipient_names
            FROM notifications n
            LEFT JOIN course_catalog c ON c.id=n.course_id
            LEFT JOIN notification_recipients nr ON nr.notification_id=n.id
            LEFT JOIN student_profiles s ON s.id=nr.student_id
            GROUP BY n.id,n.course_id,n.title,n.body,n.sound,n.created_at,c.name
            ORDER BY n.created_at DESC LIMIT 100');
        $q->execute();$rows=$q->fetchAll();
        foreach($rows as &$row){
            $row['recipient_count']=(int)$row['recipient_count'];
            $row['sound']=(bool)$row['sound'];
            $row['target_label']=$row['course_id']===null?'Всем ученикам':'Предмет: '.(string)$row['course_name'];
            if($row['recipient_count']===1&&$row['recipient_names'])$row['target_label'].=' · '.$row['recipient_names'];
        }
        unset($row);
        jsonResponse(['success'=>true,'notifications'=>$rows]);
    }

    if($action==='teacher_delete_notification'){
        $notificationId=trim((string)($input['notificationId']??''));
        if($notificationId==='')jsonResponse(['success'=>false,'error'=>'Не выбрано уведомление.'],400);
        $pdo=db();$pdo->beginTransaction();
        try{
            $q=$pdo->prepare('SELECT id FROM notifications WHERE id=? FOR UPDATE');$q->execute([$notificationId]);
            if(!$q->fetch())throw new DomainException('Уведомление уже удалено или не найдено.');
            $pdo->prepare('DELETE FROM notification_recipients WHERE notification_id=?')->execute([$notificationId]);
            $pdo->prepare('DELETE FROM notifications WHERE id=?')->execute([$notificationId]);
            $pdo->commit();
        }catch(DomainException $e){if($pdo->inTransaction())$pdo->rollBack();jsonResponse(['success'=>false,'error'=>$e->getMessage()],404);}
        catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
        audit((string)$teacher['account_id'],'teacher.notification_deleted','notification',$notificationId);
        jsonResponse(['success'=>true,'deleted'=>true]);
    }

    if($action==='teacher_send_notification'){
        $target=(string)($input['target']??'');
        $title=trim((string)($input['title']??''));
        $body=trim((string)($input['body']??''));
        $sound=!empty($input['sound'])?1:0;
        if(!in_array($target,['all','course','student'],true)||$title===''||mb_strlen($title)>255||$body===''||mb_strlen($body)>10000){
            jsonResponse(['success'=>false,'error'=>'Укажите получателей, заголовок и текст уведомления.'],400);
        }
        $recipientIds=[];$courseId=null;
        if($target==='all'){
            $q=db()->prepare('SELECT DISTINCT s.id FROM student_profiles s
                JOIN student_courses sc ON sc.student_id=s.id AND sc.status="active"
                WHERE s.is_active=1 ORDER BY s.id');
            $q->execute();$recipientIds=array_column($q->fetchAll(),'id');
        }else{
            if(count($courses)!==1)jsonResponse(['success'=>false,'error'=>'Для отправки по предмету или конкретному ученику выберите один предмет в верхнем списке.'],400);
            $courseId=(string)$courses[0]['id'];
            if($target==='course'){
                $q=db()->prepare('SELECT s.id FROM student_courses sc JOIN student_profiles s ON s.id=sc.student_id
                    WHERE sc.course_id=? AND sc.status="active" AND s.is_active=1 ORDER BY s.display_name');
                $q->execute([$courseId]);$recipientIds=array_column($q->fetchAll(),'id');
            }else{
                $studentId=trim((string)($input['studentId']??''));
                if($studentId==='')jsonResponse(['success'=>false,'error'=>'Выберите ученика.'],400);
                $q=db()->prepare('SELECT s.id FROM student_courses sc JOIN student_profiles s ON s.id=sc.student_id
                    WHERE sc.course_id=? AND sc.student_id=? AND sc.status="active" AND s.is_active=1 LIMIT 1');
                $q->execute([$courseId,$studentId]);$found=$q->fetchColumn();
                if(!$found)jsonResponse(['success'=>false,'error'=>'Ученик не записан на выбранный предмет.'],403);
                $recipientIds=[(string)$found];
            }
        }
        if(!$recipientIds)jsonResponse(['success'=>false,'error'=>'Для выбранной аудитории пока нет активных учеников.'],404);
        $notificationId=uuid();$pdo=db();$pdo->beginTransaction();
        try{
            $pdo->prepare('INSERT INTO notifications(id,course_id,title,body,sound) VALUES(?,?,?,?,?)')
                ->execute([$notificationId,$courseId,$title,$body,$sound]);
            $insert=$pdo->prepare('INSERT IGNORE INTO notification_recipients(notification_id,student_id) VALUES(?,?)');
            foreach($recipientIds as $recipientId)$insert->execute([$notificationId,$recipientId]);
            $pdo->commit();
        }catch(Throwable $e){$pdo->rollBack();throw $e;}
        audit((string)$teacher['account_id'],'teacher.notification_sent','notification',$notificationId,[
            'target'=>$target,'course_id'=>$courseId,'recipient_count'=>count($recipientIds)
        ]);
        jsonResponse(['success'=>true,'notificationId'=>$notificationId,'recipientCount'=>count($recipientIds)]);
    }

    if($action==='teacher_create_manual_booking'){
        $studentId=trim((string)($input['studentId']??''));$courseCode=normalizeCourse((string)($input['course']??''));$date=trim((string)($input['date']??''));$time=trim((string)($input['time']??''));
        if($studentId===''||$courseCode===''||!preg_match('/^\\d{4}-\\d{2}-\\d{2}$/',$date)||!preg_match('/^\\d{2}:\\d{2}$/',$time))jsonResponse(['success'=>false,'error'=>'Выберите ученика, предмет, дату и время.'],400);
        $allowed=teacherCourseScope($teacher,$courseCode);$courseId=(string)$allowed[0]['id'];
        $q=db()->prepare('SELECT s.id FROM student_profiles s JOIN student_courses sc ON sc.student_id=s.id WHERE s.id=? AND s.is_active=1 AND sc.course_id=? AND sc.status="active" LIMIT 1');
        $q->execute([$studentId,$courseId]);if(!$q->fetchColumn())jsonResponse(['success'=>false,'error'=>'Ученик не записан на выбранный предмет или неактивен.'],404);
        $zone=new DateTimeZone('Europe/Moscow');$dt=DateTimeImmutable::createFromFormat('!Y-m-d H:i',$date.' '.$time,$zone);
        if(!$dt||$dt->format('Y-m-d H:i')!==$date.' '.$time)jsonResponse(['success'=>false,'error'=>'Некорректная дата или время.'],400);
        $utcStart=$dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $pdo=db();$pdo->beginTransaction();
        try{
            $q=$pdo->prepare('SELECT id FROM schedule_entries WHERE student_id=? AND starts_at=? AND status IN ("booked","completed") LIMIT 1 FOR UPDATE');$q->execute([$studentId,$utcStart]);
            if($q->fetch())throw new DomainException('У ученика уже есть запись на это время.');
            // Reuse an existing free slot at the exact course/date/time instead of creating a duplicate.
            $q=$pdo->prepare('SELECT id FROM individual_slots WHERE course_id=? AND starts_at=? AND status="available" LIMIT 1 FOR UPDATE');$q->execute([$courseId,$utcStart]);$existingSlot=$q->fetchColumn();
            $bookingId=uuid();
            if($existingSlot){
                $pdo->prepare('UPDATE individual_slots SET status="booked",booked_by_student_id=?,booked_at=UTC_TIMESTAMP(6) WHERE id=? AND status="available"')
                    ->execute([$studentId,$existingSlot]);
                if($pdo->lastInsertId()!==false){} // The slot ID remains the stable source reference.
                $pdo->prepare('INSERT INTO schedule_entries(id,student_id,course_id,starts_at,display_date_text,display_time_text,title,source,source_id,status) VALUES(?,?,?,?,?,?,?,"individual_slot",?,"booked")')
                    ->execute([$bookingId,$studentId,$courseId,$utcStart,$dt->format('d.m.Y'),$time,'Индивидуальное занятие',$existingSlot]);
                $source='individual_slot';
            }else{
                $q=$pdo->prepare('SELECT id FROM individual_slots WHERE course_id=? AND starts_at=? LIMIT 1 FOR UPDATE');$q->execute([$courseId,$utcStart]);
                if($q->fetchColumn())throw new DomainException('Этот слот уже занят или недоступен. Обновите расписание.');
                $pdo->prepare('INSERT INTO schedule_entries(id,student_id,course_id,starts_at,display_date_text,display_time_text,title,source,status) VALUES(?,?,?,?,?,?,?,"manual","booked")')
                    ->execute([$bookingId,$studentId,$courseId,$utcStart,$dt->format('d.m.Y'),$time,'Индивидуальное занятие']);
                $source='manual';
            }
            audit((string)$teacher['account_id'],'teacher.manual_booking_created','schedule_entry',$bookingId,['student_id'=>$studentId,'course_id'=>$courseId,'source'=>$source]);
            $pdo->commit();
        }catch(DomainException $e){if($pdo->inTransaction())$pdo->rollBack();jsonResponse(['success'=>false,'error'=>$e->getMessage()],409);}
        catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
        jsonResponse(['success'=>true,'bookingId'=>$bookingId,'source'=>$source]);
    }

    if($action==='teacher_get_schedule'){
        if(!$courseIds)jsonResponse(['success'=>true,'individual'=>[],'groups'=>[]]);
        // Past booked lessons become completed in the student's permanent history.
        $pdo=db();
        $pdo->prepare('UPDATE schedule_entries SET status="completed" WHERE course_id IN ('.placeholders(count($courseIds)).') AND status="booked" AND starts_at<UTC_TIMESTAMP(6)')->execute($courseIds);
        $pdo->prepare('UPDATE individual_slots i JOIN schedule_entries se ON se.source="individual_slot" AND se.source_id=i.id SET i.status="completed" WHERE se.course_id IN ('.placeholders(count($courseIds)).') AND se.status="completed" AND i.status="booked"')->execute($courseIds);
        $q=db()->prepare('SELECT i.id,i.legacy_date_text,i.legacy_time_text,i.starts_at,
            CASE WHEN se.status="booked" THEN "booked" WHEN se.status="completed" THEN "completed" ELSE i.status END AS status,
            i.contact,s.legacy_id AS student_id,s.id AS student_profile_id,s.display_name,c.code AS course,"individual_slot" AS source,se.id AS booking_id
            FROM individual_slots i JOIN course_catalog c ON c.id=i.course_id
            LEFT JOIN schedule_entries se ON se.source="individual_slot" AND se.source_id=i.id AND se.status IN ("booked","completed")
            LEFT JOIN student_profiles s ON s.id=COALESCE(i.booked_by_student_id,se.student_id)
            WHERE '.$filter.' AND i.status IN ("available","booked","completed") AND (i.status<>"completed" OR se.status="completed") ORDER BY i.starts_at LIMIT 500');$q->execute($courseIds);$individual=$q->fetchAll();
        $manualQuery=db()->prepare('SELECT se.id,se.display_date_text AS legacy_date_text,se.display_time_text AS legacy_time_text,se.starts_at,se.status,NULL AS contact,s.legacy_id AS student_id,s.id AS student_profile_id,s.display_name,c.code AS course,se.source,se.id AS booking_id
            FROM schedule_entries se JOIN student_profiles s ON s.id=se.student_id JOIN course_catalog c ON c.id=se.course_id
            WHERE '.$filter.' AND se.source="manual" AND se.status="booked" AND se.starts_at>=UTC_TIMESTAMP(6) ORDER BY se.starts_at LIMIT 500');
        $manualQuery->execute($courseIds);$individual=array_merge($individual,$manualQuery->fetchAll());
        usort($individual,static fn($a,$b)=>strcmp((string)$a['starts_at'],(string)$b['starts_at']));
        $q=db()->prepare('SELECT g.id,g.title,g.legacy_date_text,g.legacy_time_text,g.starts_at,g.capacity,g.status,g.legacy_booked_count,c.code AS course,
            COUNT(DISTINCT b.student_id) AS bookings,
            GROUP_CONCAT(DISTINCT CONCAT(s.display_name," · ID ",s.legacy_id) ORDER BY s.display_name SEPARATOR ", ") AS booked_students
            FROM group_slots g JOIN course_catalog c ON c.id=g.course_id
            LEFT JOIN group_bookings b ON b.group_slot_id=g.id
            LEFT JOIN student_profiles s ON s.id=b.student_id
            WHERE g.'.$filter.' AND g.starts_at>=UTC_TIMESTAMP(6) GROUP BY g.id ORDER BY g.starts_at LIMIT 300');$q->execute($courseIds);$groups=$q->fetchAll();
        jsonResponse(['success'=>true,'individual'=>$individual,'groups'=>$groups]);
    }

    if($action==='teacher_get_content'){
        if(!$courseIds)jsonResponse(['success'=>true,'lessons'=>[],'materials'=>[],'shop'=>[],'achievements'=>[]]);
        $q=db()->prepare('SELECT l.id,l.lesson_number,l.title,l.lesson_url,l.homework_url,l.subject_label,c.code AS course,GROUP_CONCAT(DISTINCT la.student_id) AS assigned_student_ids FROM lessons l JOIN course_catalog c ON c.id=l.course_id LEFT JOIN lesson_assignments la ON la.lesson_id=l.id WHERE l.'.$filter.' GROUP BY l.id,c.code ORDER BY c.sort_order,l.lesson_number');$q->execute($courseIds);$lessons=$q->fetchAll();
        $q=db()->prepare('SELECT m.id,m.title,m.url,m.category,m.sort_order,c.code AS course FROM materials m JOIN course_catalog c ON c.id=m.course_id WHERE m.'.$filter.' ORDER BY c.sort_order,m.sort_order');$q->execute($courseIds);$materials=$q->fetchAll();
        $q=db()->prepare('SELECT i.id,i.title,i.description,i.price,i.image_url,i.is_active,c.code AS course FROM shop_items i JOIN course_catalog c ON c.id=i.course_id WHERE i.'.$filter.' AND i.is_active=1 ORDER BY c.sort_order,i.created_at DESC');$q->execute($courseIds);$shop=$q->fetchAll();
        $q=db()->prepare('SELECT a.id,a.title,a.description,a.image_url,c.code AS course FROM achievements a JOIN course_catalog c ON c.id=a.course_id WHERE a.'.$filter.' ORDER BY c.sort_order,a.title');$q->execute($courseIds);$achievements=$q->fetchAll();
        jsonResponse(['success'=>true,'lessons'=>$lessons,'materials'=>$materials,'shop'=>$shop,'achievements'=>$achievements]);
    }


    if($action==='teacher_update_progress'){
        $studentId=(string)($input['studentProfileId']??'');$progress=filter_var($input['progress']??null,FILTER_VALIDATE_FLOAT);
        $level=trim((string)($input['level']??''));$rank=trim((string)($input['schoolRank']??''));$top=trim((string)($input['schoolTopText']??''));
        if(count($courses)!==1||$studentId===''||$progress===false||$progress<0||$progress>100)jsonResponse(['success'=>false,'error'=>'Проверьте ученика и прогресс (0–100).'],400);
        $q=db()->prepare('SELECT sc.student_id,sc.course_id FROM student_courses sc WHERE sc.student_id=? AND sc.course_id IN ('.placeholders(count($courseIds)).') AND sc.status="active" LIMIT 1');
        $q->execute(array_merge([$studentId],$courseIds));$enrollment=$q->fetch();
        if(!$enrollment)jsonResponse(['success'=>false,'error'=>'Ученик не относится к назначенному предмету.'],403);
        $rankValue=$rank!==''&&ctype_digit($rank)?(int)$rank:null;
        db()->prepare('INSERT INTO course_progress(id,student_id,course_id,progress,level,school_rank,school_top_text)
            VALUES(?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE progress=VALUES(progress),level=VALUES(level),school_rank=VALUES(school_rank),school_top_text=VALUES(school_top_text)')
            ->execute([uuid(),$studentId,$enrollment['course_id'],$progress,$level!==''?$level:null,$rankValue,$top!==''?$top:null]);
        audit((string)$teacher['account_id'],'teacher.progress_updated','student',$studentId,['course_id'=>$enrollment['course_id'],'progress'=>$progress]);
        jsonResponse(['success'=>true]);
    }

    if($action==='teacher_save_lesson'){
        if(count($courses)!==1)jsonResponse(['success'=>false,'error'=>'Выберите один предмет.'],400);
        $courseId=$courses[0]['id'];$id=trim((string)($input['id']??''));$operation=(string)($input['operation']??'save');
        if($operation==='delete'){
            if($id==='')jsonResponse(['success'=>false,'error'=>'Не указана запись.'],400);
            db()->prepare('DELETE FROM lessons WHERE id=? AND course_id=?')->execute([$id,$courseId]);
            audit((string)$teacher['account_id'],'teacher.lesson_deleted','lesson',$id);jsonResponse(['success'=>true]);
        }
        $number=trim((string)($input['lessonNumber']??''));$title=trim((string)($input['title']??''));$url=trim((string)($input['lessonUrl']??''));$hw=trim((string)($input['homeworkUrl']??''));$subject=trim((string)($input['subject']??''));
        if($number===''||mb_strlen($number)>80||mb_strlen($title)>255)jsonResponse(['success'=>false,'error'=>'Укажите номер урока и проверьте название.'],400);
        foreach([$url,$hw] as $link)if($link!==''&&(!filter_var($link,FILTER_VALIDATE_URL)||!in_array(strtolower((string)parse_url($link,PHP_URL_SCHEME)),['https','http'],true)))jsonResponse(['success'=>false,'error'=>'Ссылка должна быть корректным HTTP(S)-адресом.'],400);
        if($id!==''){
            db()->prepare('UPDATE lessons SET lesson_number=?,title=?,lesson_url=?,homework_url=?,subject_label=? WHERE id=? AND course_id=?')
                ->execute([$number,$title!==''?$title:null,$url!==''?$url:null,$hw!==''?$hw:null,$subject!==''?$subject:null,$id,$courseId]);
            $lessonId=$id;
        }else{
            $lessonId=uuid();db()->prepare('INSERT INTO lessons(id,course_id,lesson_number,title,lesson_url,homework_url,subject_label) VALUES(?,?,?,?,?,?,?)')
                ->execute([$lessonId,$courseId,$number,$title!==''?$title:null,$url!==''?$url:null,$hw!==''?$hw:null,$subject!==''?$subject:null]);
        }
        if(isset($input['assignedStudentIds'])&&is_array($input['assignedStudentIds'])){
            $assigned=array_values(array_unique(array_filter(array_map('strval',$input['assignedStudentIds']))));
            if($assigned){
                $q=db()->prepare('SELECT student_id FROM student_courses WHERE course_id=? AND status="active" AND student_id IN ('.placeholders(count($assigned)).')');
                $q->execute(array_merge([$courseId],$assigned));$valid=array_column($q->fetchAll(),'student_id');
                if(count($valid)!==count($assigned))jsonResponse(['success'=>false,'error'=>'Список учеников содержит ID вне выбранного предмета.'],403);
            }
            db()->beginTransaction();
            try{
                db()->prepare('DELETE FROM lesson_assignments WHERE lesson_id=?')->execute([$lessonId]);
                $ins=db()->prepare('INSERT INTO lesson_assignments(lesson_id,student_id) VALUES(?,?)');
                foreach($assigned as $sid)$ins->execute([$lessonId,$sid]);
                db()->commit();
            }catch(Throwable $e){db()->rollBack();throw $e;}
        }
        audit((string)$teacher['account_id'],'teacher.lesson_saved','lesson',$lessonId,['course_id'=>$courseId]);
        jsonResponse(['success'=>true,'id'=>$lessonId]);
    }

    if($action==='teacher_save_material'){
        if(count($courses)!==1)jsonResponse(['success'=>false,'error'=>'Выберите один предмет.'],400);
        $courseId=$courses[0]['id'];$id=trim((string)($input['id']??''));$operation=(string)($input['operation']??'save');
        if($operation==='delete'){
            db()->prepare('DELETE FROM materials WHERE id=? AND course_id=?')->execute([$id,$courseId]);
            audit((string)$teacher['account_id'],'teacher.material_deleted','material',$id);jsonResponse(['success'=>true]);
        }
        $title=trim((string)($input['title']??''));$url=trim((string)($input['url']??''));$category=trim((string)($input['category']??''));$sort=(int)($input['sortOrder']??100);
        if($title===''||mb_strlen($title)>255||!filter_var($url,FILTER_VALIDATE_URL)||!in_array(strtolower((string)parse_url($url,PHP_URL_SCHEME)),['https','http'],true))jsonResponse(['success'=>false,'error'=>'Укажите название и корректную ссылку.'],400);
        if($id!=='')db()->prepare('UPDATE materials SET title=?,url=?,category=?,sort_order=? WHERE id=? AND course_id=?')->execute([$title,$url,$category!==''?$category:null,$sort,$id,$courseId]);
        else{$id=uuid();db()->prepare('INSERT INTO materials(id,course_id,title,url,category,sort_order) VALUES(?,?,?,?,?,?)')->execute([$id,$courseId,$title,$url,$category!==''?$category:null,$sort]);}
        audit((string)$teacher['account_id'],'teacher.material_saved','material',$id,['course_id'=>$courseId]);jsonResponse(['success'=>true,'id'=>$id]);
    }

    if($action==='teacher_save_shop_item'){
        if(count($courses)!==1)jsonResponse(['success'=>false,'error'=>'Выберите один предмет.'],400);
        $courseId=$courses[0]['id'];$id=trim((string)($input['id']??''));$operation=(string)($input['operation']??'save');
        if($operation==='delete'){
            db()->prepare('UPDATE shop_items SET is_active=0 WHERE id=? AND course_id=?')->execute([$id,$courseId]);
            audit((string)$teacher['account_id'],'teacher.shop_item_archived','shop_item',$id);jsonResponse(['success'=>true]);
        }
        $title=trim((string)($input['title']??''));$description=trim((string)($input['description']??''));$price=filter_var($input['price']??null,FILTER_VALIDATE_INT);$image=trim((string)($input['imageUrl']??''));$imageData=(string)($input['imageData']??'');$active=isset($input['isActive'])?(int)(bool)$input['isActive']:1;
        if($title===''||mb_strlen($title)>255||$price===false||$price<0||($image!==''&&!preg_match('#^/uploads/shop/[A-Za-z0-9._-]+$#',$image)&&(!filter_var($image,FILTER_VALIDATE_URL)||!in_array(strtolower((string)parse_url($image,PHP_URL_SCHEME)),['https','http'],true))))jsonResponse(['success'=>false,'error'=>'Проверьте название, цену и изображение.'],400);
        if($imageData!==''){
            if(!preg_match('#^data:image/(jpeg|png|webp);base64,([A-Za-z0-9+/=]+)$#',$imageData,$matches))jsonResponse(['success'=>false,'error'=>'Поддерживаются только JPG, PNG и WEBP.'],400);
            $binary=base64_decode($matches[2],true);if($binary===false||strlen($binary)>3*1024*1024)jsonResponse(['success'=>false,'error'=>'Фотография повреждена или превышает 3 МБ.'],400);
            $info=@getimagesizefromstring($binary);$mime=$info['mime']??'';$extensions=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'];
            if(!isset($extensions[$mime]))jsonResponse(['success'=>false,'error'=>'Файл не является корректным изображением JPG, PNG или WEBP.'],400);
            $directory=dirname(__DIR__).'/public/uploads/shop';if(!is_dir($directory)&&!mkdir($directory,0755,true)&&!is_dir($directory))jsonResponse(['success'=>false,'error'=>'Не удалось создать папку для фотографий магазина.'],500);
            $filename=bin2hex(random_bytes(16)).'.'.$extensions[$mime];if(file_put_contents($directory.'/'.$filename,$binary,LOCK_EX)===false)jsonResponse(['success'=>false,'error'=>'Не удалось сохранить фотографию товара.'],500);
            $image='/uploads/shop/'.$filename;
        }
        if($id!==''){
            $oldQuery=db()->prepare('SELECT image_url FROM shop_items WHERE id=? AND course_id=?');$oldQuery->execute([$id,$courseId]);$existingImage=$oldQuery->fetchColumn();
            if($image===''&&$existingImage!==false)$image=(string)$existingImage;
            db()->prepare('UPDATE shop_items SET title=?,description=?,price=?,image_url=?,is_active=? WHERE id=? AND course_id=?')->execute([$title,$description!==''?$description:null,$price,$image!==''?$image:null,$active,$id,$courseId]);
        }else{$id=uuid();db()->prepare('INSERT INTO shop_items(id,course_id,title,description,price,image_url,is_active) VALUES(?,?,?,?,?,?,?)')->execute([$id,$courseId,$title,$description!==''?$description:null,$price,$image!==''?$image:null,$active]);}
        audit((string)$teacher['account_id'],'teacher.shop_item_saved','shop_item',$id,['course_id'=>$courseId]);jsonResponse(['success'=>true,'id'=>$id]);
    }

    if($action==='teacher_save_achievement'){
        if(count($courses)!==1)jsonResponse(['success'=>false,'error'=>'Выберите один предмет.'],400);
        $courseId=$courses[0]['id'];$id=trim((string)($input['id']??''));$operation=(string)($input['operation']??'save');
        if($operation==='delete'){
            $q=db()->prepare('SELECT COUNT(*) FROM student_achievements WHERE achievement_id=?');$q->execute([$id]);
            if((int)$q->fetchColumn()>0)jsonResponse(['success'=>false,'error'=>'Нельзя удалить достижение, которое уже выдано ученикам.'],409);
            db()->prepare('DELETE FROM achievements WHERE id=? AND course_id=?')->execute([$id,$courseId]);
            audit((string)$teacher['account_id'],'teacher.achievement_deleted','achievement',$id);jsonResponse(['success'=>true]);
        }
        $title=trim((string)($input['title']??''));$description=trim((string)($input['description']??''));$image=trim((string)($input['imageUrl']??''));
        if($title===''||mb_strlen($title)>255||($image!==''&&!filter_var($image,FILTER_VALIDATE_URL)))jsonResponse(['success'=>false,'error'=>'Проверьте название и ссылку на изображение.'],400);
        if($id!=='')db()->prepare('UPDATE achievements SET title=?,description=?,image_url=? WHERE id=? AND course_id=?')->execute([$title,$description!==''?$description:null,$image!==''?$image:null,$id,$courseId]);
        else{$id=uuid();db()->prepare('INSERT INTO achievements(id,course_id,title,description,image_url) VALUES(?,?,?,?,?)')->execute([$id,$courseId,$title,$description!==''?$description:null,$image!==''?$image:null]);}
        if(isset($input['awardedStudentIds'])&&is_array($input['awardedStudentIds'])){
            $awarded=array_values(array_unique(array_filter(array_map('strval',$input['awardedStudentIds']))));
            if($awarded){
                $q=db()->prepare('SELECT student_id FROM student_courses WHERE course_id=? AND status="active" AND student_id IN ('.placeholders(count($awarded)).')');
                $q->execute(array_merge([$courseId],$awarded));$valid=array_column($q->fetchAll(),'student_id');
                if(count($valid)!==count($awarded))jsonResponse(['success'=>false,'error'=>'Список учеников содержит ID вне выбранного предмета.'],403);
            }
            db()->beginTransaction();
            try{
                db()->prepare('DELETE FROM student_achievements WHERE achievement_id=?')->execute([$id]);
                $ins=db()->prepare('INSERT INTO student_achievements(achievement_id,student_id) VALUES(?,?)');
                foreach($awarded as $sid)$ins->execute([$id,$sid]);
                db()->commit();
            }catch(Throwable $e){db()->rollBack();throw $e;}
        }
        audit((string)$teacher['account_id'],'teacher.achievement_saved','achievement',$id,['course_id'=>$courseId]);jsonResponse(['success'=>true,'id'=>$id]);
    }


    if($action==='teacher_get_orders'){
        if(!$courseIds)jsonResponse(['success'=>true,'orders'=>[]]);
        $q=db()->prepare('SELECT o.id,o.item_title,o.price,o.status,o.created_at,s.legacy_id AS student_id,s.display_name,c.code AS course
            FROM shop_orders o JOIN student_profiles s ON s.id=o.student_id JOIN course_catalog c ON c.id=o.course_id
            WHERE o.'.$filter.' ORDER BY o.created_at DESC LIMIT 300');
        $q->execute($courseIds);jsonResponse(['success'=>true,'orders'=>$q->fetchAll()]);
    }

    if($action==='teacher_save_individual_slot'){
        if(count($courses)!==1)jsonResponse(['success'=>false,'error'=>'Выберите один предмет.'],400);
        $courseId=$courses[0]['id'];$id=trim((string)($input['id']??''));$operation=(string)($input['operation']??'save');
        if($operation==='delete'){
            if($id==='')jsonResponse(['success'=>false,'error'=>'Не выбран слот.'],400);
            $pdo=db();$pdo->beginTransaction();
            try{
                $q=$pdo->prepare('SELECT id FROM individual_slots WHERE id=? AND course_id=? FOR UPDATE');$q->execute([$id,$courseId]);
                if(!$q->fetch())throw new DomainException('Слот не найден.');
                $pdo->prepare('DELETE FROM schedule_entries WHERE source="individual_slot" AND source_id=?')->execute([$id]);
                $pdo->prepare('DELETE FROM individual_slots WHERE id=? AND course_id=?')->execute([$id,$courseId]);
                audit((string)$teacher['account_id'],'teacher.individual_slot_deleted','individual_slot',$id);
                $pdo->commit();
            }catch(DomainException $e){if($pdo->inTransaction())$pdo->rollBack();jsonResponse(['success'=>false,'error'=>$e->getMessage()],404);}
            catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
            jsonResponse(['success'=>true]);
        }
        $date=(string)($input['date']??'');$time=(string)($input['time']??'');$contact=trim((string)($input['contact']??''));
        if(!preg_match('/^\\d{4}-\\d{2}-\\d{2}$/',$date)||!preg_match('/^\\d{2}:\\d{2}$/',$time))jsonResponse(['success'=>false,'error'=>'Укажите дату и время в формате ГГГГ-ММ-ДД и ЧЧ:ММ.'],400);
        $dt=DateTimeImmutable::createFromFormat('!Y-m-d H:i',"$date $time",new DateTimeZone(appConfig()['timezone']));
        if(!$dt)jsonResponse(['success'=>false,'error'=>'Некорректные дата или время.'],400);
        $utc=$dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        if($id!==''){
            $q=db()->prepare('SELECT status FROM individual_slots WHERE id=? AND course_id=?');$q->execute([$id,$courseId]);$row=$q->fetch();
            if(!$row||$row['status']==='booked')jsonResponse(['success'=>false,'error'=>'Нельзя менять забронированный слот.'],409);
            db()->prepare('UPDATE individual_slots SET starts_at=?,legacy_date_text=?,legacy_time_text=?,contact=?,status="available" WHERE id=? AND course_id=?')
                ->execute([$utc,$date,$time,$contact!==''?$contact:null,$id,$courseId]);
        }else{
            $id=uuid();db()->prepare('INSERT INTO individual_slots(id,course_id,starts_at,legacy_date_text,legacy_time_text,status,contact) VALUES(?,?,?,?,?,"available",?)')
                ->execute([$id,$courseId,$utc,$date,$time,$contact!==''?$contact:null]);
        }
        audit((string)$teacher['account_id'],'teacher.individual_slot_saved','individual_slot',$id,['course_id'=>$courseId]);jsonResponse(['success'=>true,'id'=>$id]);
    }

    if($action==='teacher_save_group_slot'){
        if(count($courses)!==1)jsonResponse(['success'=>false,'error'=>'Выберите один предмет.'],400);
        $courseId=$courses[0]['id'];$id=trim((string)($input['id']??''));$operation=(string)($input['operation']??'save');
        if($operation==='delete'){
            if($id==='')jsonResponse(['success'=>false,'error'=>'Не выбрано групповое занятие.'],400);
            $pdo=db();$pdo->beginTransaction();
            try{
                $q=$pdo->prepare('SELECT id FROM group_slots WHERE id=? AND course_id=? FOR UPDATE');$q->execute([$id,$courseId]);
                if(!$q->fetch())throw new DomainException('Групповое занятие не найдено.');
                $pdo->prepare('DELETE FROM schedule_entries WHERE source="group_slot" AND source_id=?')->execute([$id]);
                $pdo->prepare('DELETE FROM group_bookings WHERE group_slot_id=?')->execute([$id]);
                $pdo->prepare('DELETE FROM group_slots WHERE id=? AND course_id=?')->execute([$id,$courseId]);
                audit((string)$teacher['account_id'],'teacher.group_slot_deleted','group_slot',$id);
                $pdo->commit();
            }catch(DomainException $e){if($pdo->inTransaction())$pdo->rollBack();jsonResponse(['success'=>false,'error'=>$e->getMessage()],404);}
            catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
            jsonResponse(['success'=>true]);
        }
        $date=(string)($input['date']??'');$time=(string)($input['time']??'');$title=trim((string)($input['title']??''));$capacity=filter_var($input['capacity']??2,FILTER_VALIDATE_INT);
        if(!preg_match('/^\\d{4}-\\d{2}-\\d{2}$/',$date)||!preg_match('/^\\d{2}:\\d{2}$/',$time)||$title===''||mb_strlen($title)>255||$capacity===false||$capacity<1||$capacity>100)jsonResponse(['success'=>false,'error'=>'Проверьте название, дату, время и вместимость группы.'],400);
        $dt=DateTimeImmutable::createFromFormat('!Y-m-d H:i',"$date $time",new DateTimeZone(appConfig()['timezone']));
        if(!$dt)jsonResponse(['success'=>false,'error'=>'Некорректные дата или время.'],400);
        $utc=$dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        if($id!==''){
            $q=db()->prepare('SELECT COUNT(*) FROM group_bookings WHERE group_slot_id=?');$q->execute([$id]);
            $booked=(int)$q->fetchColumn();
            $q=db()->prepare('SELECT legacy_booked_count FROM group_slots WHERE id=? AND course_id=?');$q->execute([$id,$courseId]);
            $legacy=$q->fetchColumn();$booked=max($booked,$legacy===false?0:(int)$legacy);
            if($booked>$capacity)jsonResponse(['success'=>false,'error'=>'Вместимость не может быть меньше числа уже записанных учеников.'],409);
            db()->prepare('UPDATE group_slots SET starts_at=?,legacy_date_text=?,legacy_time_text=?,title=?,capacity=?,status="open" WHERE id=? AND course_id=?')
                ->execute([$utc,$date,$time,$title,$capacity,$id,$courseId]);
            db()->prepare('UPDATE schedule_entries SET starts_at=?,display_date_text=?,display_time_text=?,title=? WHERE source="group_slot" AND source_id=?')
                ->execute([$utc,$date,$time,$title,$id]);
        }else{
            $id=uuid();db()->prepare('INSERT INTO group_slots(id,course_id,starts_at,legacy_date_text,legacy_time_text,title,capacity,status) VALUES(?,?,?,?,?,?,?,"open")')
                ->execute([$id,$courseId,$utc,$date,$time,$title,$capacity]);
        }
        audit((string)$teacher['account_id'],'teacher.group_slot_saved','group_slot',$id,['course_id'=>$courseId]);jsonResponse(['success'=>true,'id'=>$id]);
    }

    if($action==='teacher_update_order'){
        $id=(string)($input['orderId']??'');$status=trim((string)($input['status']??''));
        if(!in_array($status,['Новый','В обработке','Готов к выдаче','Выполнен','Отменён'],true))jsonResponse(['success'=>false,'error'=>'Недопустимый статус заказа.'],400);
        $q=db()->prepare('SELECT course_id FROM shop_orders WHERE id=? LIMIT 1');$q->execute([$id]);$row=$q->fetch();
        if(!$row||!in_array($row['course_id'],$courseIds,true))jsonResponse(['success'=>false,'error'=>'Заказ не найден или нет доступа.'],404);
        db()->prepare('UPDATE shop_orders SET status=? WHERE id=?')->execute([$status,$id]);
        audit((string)$teacher['account_id'],'teacher.order_status_updated','shop_order',$id,['status'=>$status]);jsonResponse(['success'=>true]);
    }

    jsonResponse(['success'=>false,'error'=>'Неизвестное действие учительского кабинета.'],404);
}
