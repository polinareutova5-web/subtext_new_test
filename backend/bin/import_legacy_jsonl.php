<?php
declare(strict_types=1);

// Idempotent importer for JSONL created by scripts/export_legacy_workbooks_jsonl.py.
// Default is dry-run. Writes require both --apply and the explicit --allow-legacy-import opt-in.
require_once __DIR__ . '/../app/bootstrap.php';

$importStats=[];
function statAdd(string $key,int $amount=1): void { global $importStats; $importStats[$key]=($importStats[$key]??0)+$amount; }

if (PHP_SAPI !== 'cli') { fwrite(STDERR, "CLI only.\n"); exit(1); }
if ($argc < 3) {
    fwrite(STDERR, "Usage: php import_legacy_jsonl.php <export.jsonl> <course-code> [--apply --allow-legacy-import]\n");
    exit(2);
}
$inputPath=$argv[1]; $defaultCourse=normalizeCourse($argv[2]); $apply=in_array('--apply',$argv,true);
$allowLegacyImport=in_array('--allow-legacy-import',$argv,true);
if($apply&&!$allowLegacyImport){
    fwrite(STDERR,"Legacy data import is disabled by default. Add --allow-legacy-import only for an explicitly approved migration.\n");
    exit(2);
}
if(!is_file($inputPath)||!is_readable($inputPath)){fwrite(STDERR,"JSONL file is not readable.\n");exit(2);}

function val(array $p, array $names, int $column, mixed $fallback=null): mixed {
    $normalize=static fn(string $value): string => preg_replace('/[^a-zа-яё0-9]/u','',mb_strtolower(trim($value))) ?? '';
    $wanted=array_fill_keys(array_map($normalize,$names),true);
    foreach($p as $key=>$value){
        if($key==='_columns' || str_starts_with((string)$key,'_column_'))continue;
        if(isset($wanted[$normalize((string)$key)]) && $value!==null && $value!=='')return $value;
    }
    if(isset($p['_columns']) && is_array($p['_columns']) && array_key_exists($column,$p['_columns'])){
        $value=$p['_columns'][$column];
        if($value!==null && $value!=='')return $value;
    }
    $key='_column_'.($column+1);
    return array_key_exists($key,$p) && $p[$key]!==null && $p[$key]!=='' ? $p[$key] : $fallback;
}

function listValues(mixed $value): array {
    return array_values(array_unique(array_filter(array_map('trim',preg_split('/[\\r\n,;|]+/',(string)$value) ?: []),fn($v)=>$v!=='')));
}
function courseCode(mixed $value): string {
    $v=mb_strtolower(trim((string)$value));
    $v=str_replace(['ё','  '],['е',' '],$v);
    $aliases=[
        'английский'=>'english','англ'=>'english','английский язык'=>'english',
        'английский 2'=>'english2','english 2'=>'english2','english_2'=>'english2','english-2'=>'english2',
        'французский'=>'french','французский язык'=>'french',
        'французский 2'=>'french2','french 2'=>'french2','french_2'=>'french2','french-2'=>'french2',
        'испанский'=>'spanish','испанский язык'=>'spanish','español'=>'spanish',
        'физика'=>'physics','математика'=>'math','maths'=>'math','биология'=>'biology','химия'=>'chemistry'
    ];
    return $aliases[$v] ?? $v;
}
function dateTimeValue(mixed $date, mixed $time=null): ?string {
    $dateText=trim((string)$date);$timeText=trim((string)$time);
    if($dateText==='')return null;
    try{$dateObject=new DateTimeImmutable($dateText,new DateTimeZone('UTC'));}
    catch(Throwable $e){
        if(!preg_match('/^(\\d{1,2})[.\\/](\\d{1,2})[.\\/](\\d{2,4})$/',$dateText,$m))return null;
        $year=(int)$m[3];if($year<100)$year+=2000;
        try{$dateObject=new DateTimeImmutable(sprintf('%04d-%02d-%02d',$year,(int)$m[2],(int)$m[1]),new DateTimeZone('UTC'));}
        catch(Throwable $ignored){return null;}
    }
    if($timeText!==''){
        try{$timeObject=new DateTimeImmutable($timeText,new DateTimeZone('UTC'));$timePart=$timeObject->format('H:i:s');}
        catch(Throwable $e){
            if(!preg_match('/^(\\d{1,2}):(\\d{2})(?::(\\d{2}))?$/',$timeText,$m))return null;
            $timePart=sprintf('%02d:%02d:%02d',(int)$m[1],(int)$m[2],(int)($m[3]??0));
        }
        return $dateObject->format('Y-m-d').' '.$timePart;
    }
    return $dateObject->format('Y-m-d H:i:s');
}

function courseAliases(string $code): array {
    $map=[
        'english'=>['english','английский','англ','английский язык'],
        'english2'=>['english2','english 2','english_2','english-2','английский 2'],
        'physics'=>['physics','физика','физику'],
        'math'=>['math','maths','математика','математику'],
        'biology'=>['biology','биология','биологию'],
        'chemistry'=>['chemistry','химия','химию'],
        'french'=>['french','французский','французский язык','французскому'],
        'french2'=>['french2','french 2','french_2','french-2','французский 2'],
        'spanish'=>['spanish','español','испанский','испанский язык','испанскому']
    ];
    return $map[courseCode($code)] ?? [courseCode($code)];
}
function courseId(MysqliConnection $pdo,string $code): string {
    $q=$pdo->prepare('SELECT id FROM course_catalog WHERE code=? AND is_active=1');$q->execute([courseCode($code)]);$id=$q->fetchColumn();
    if(!$id)throw new RuntimeException('Unknown course code: '.$code);
    return (string)$id;
}
function studentId(MysqliConnection $pdo,string $legacyId): ?string {
    if($legacyId==='')return null;$q=$pdo->prepare('SELECT id FROM student_profiles WHERE legacy_id=?');$q->execute([$legacyId]);$id=$q->fetchColumn();return $id?(string)$id:null;
}
function getOrCreateStudent(MysqliConnection $pdo,array $p): ?string {
    $legacy=trim((string)val($p,['userId','user_id','id'],0,''));
    if($legacy===''){statAdd('student_rows_missing_id');return null;}
    $name=trim((string)val($p,['username','name','имя'],1,'Ученик'));
    $coins=(int)val($p,['coins','монеты'],3,0);
    $lessons=val($p,['lessons_remaining','remaining_lessons','paid_lessons','lessons_left','оплаченные уроки','осталось уроков'],2,null);
    $joined=val($p,['joined','joined_at','дата'],4,null);
    $link=val($p,['lesson_link','link','ссылка'],5,null);
    $schedule=val($p,['schedule','расписание'],6,null);
    $avatar=val($p,['аватар','avatar','avatarUrl','avatar_url'],8,null);
    $q=$pdo->prepare('SELECT id FROM student_profiles WHERE legacy_id=?');$q->execute([$legacy]);$id=$q->fetchColumn();
    if($id){
        statAdd('student_profiles_updated');
        $pdo->prepare('UPDATE student_profiles SET display_name=?,coins=?,lessons_remaining=?,legacy_joined_text=?,legacy_lesson_link=?,legacy_schedule_text=?,avatar_url=? WHERE id=?')
            ->execute([$name,$coins,$lessons!==null?(int)$lessons:null,$joined!==null?(string)$joined:null,$link,$schedule,$avatar,$id]);
        return (string)$id;
    }
    statAdd('student_profiles_created');
    $id=uuid();
    $pdo->prepare('INSERT INTO student_profiles(id,legacy_id,display_name,coins,lessons_remaining,legacy_joined_text,legacy_lesson_link,legacy_schedule_text,avatar_url) VALUES(?,?,?,?,?,?,?,?,?)')
        ->execute([$id,$legacy,$name,$coins,$lessons!==null?(int)$lessons:null,$joined!==null?(string)$joined:null,$link,$schedule,$avatar]);
    return $id;
}

function upsertStudentCourse(MysqliConnection $pdo,string $studentId,string $code): void {
    $cid=courseId($pdo,$code);
    $pdo->prepare('INSERT INTO student_courses(id,student_id,course_id,status) VALUES(?,?,?,"active") ON DUPLICATE KEY UPDATE status="active"')
        ->execute([uuid(),$studentId,$cid]);
}
function importMainRow(MysqliConnection $pdo,string $sheet,array $p,int $row): void {
    if($sheet==='Лист1'){
        $sid=getOrCreateStudent($pdo,$p);if(!$sid)return;
        foreach(listValues(val($p,['subject','subjects','course','courses','предмет'],7,'')) as $raw)upsertStudentCourse($pdo,$sid,courseCode($raw));
        return;
    }
    if($sheet==='Прогресс'){
        $sid=studentId($pdo,trim((string)val($p,['userId','user_id','id'],0,'')));if(!$sid){statAdd('progress_rows_unmatched_student');return;}
        $cid=courseId($pdo,courseCode(val($p,['course','subject'],1,'')));
        $progress=max(0,min(100,(float)val($p,['progress'],2,0)));
        $level=(string)val($p,['level'],3,'');$rank=val($p,['schoolRank','school_rank'],4,null);$top=val($p,['schoolTopText','school_top_text'],5,null);
        $pdo->prepare('INSERT INTO course_progress(id,student_id,course_id,progress,level,school_rank,school_top_text) VALUES(?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE progress=VALUES(progress),level=VALUES(level),school_rank=VALUES(school_rank),school_top_text=VALUES(school_top_text)')
            ->execute([uuid(),$sid,$cid,$progress,$level,$rank!==null?(int)$rank:null,$top]);
        return;
    }
    if($sheet==='Поддержка'){
        $sid=studentId($pdo,trim((string)val($p,['userId','user_id','id'],1,'')));if(!$sid){statAdd('support_rows_unmatched_student');return;}
        $legacy='support:'.$row;$date=dateTimeValue(val($p,['date','Дата','created_at'],0,'')) ?: gmdate('Y-m-d H:i:s');
        $question=(string)val($p,['question','вопрос'],2,'');$answer=(string)val($p,['answer','ответ'],3,'');
        $pdo->prepare('INSERT INTO support_messages(id,legacy_id,student_id,question,answer,created_at,answered_at) VALUES(?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE question=VALUES(question),answer=VALUES(answer),answered_at=VALUES(answered_at)')
            ->execute([uuid(),$legacy,$sid,$question,$answer,$date,$answer!==''?$date:null]);
        $q=$pdo->prepare('SELECT id FROM support_messages WHERE legacy_id=?');$q->execute([$legacy]);$messageId=(string)$q->fetchColumn();
        $recipients=$pdo->prepare('SELECT DISTINCT tc.teacher_id FROM teacher_courses tc JOIN student_courses sc ON sc.course_id=tc.course_id WHERE sc.student_id=? AND sc.status="active" AND tc.is_active=1');
        $recipients->execute([$sid]);
        $insertRecipient=$pdo->prepare('INSERT IGNORE INTO support_message_recipients(message_id,teacher_id,status) VALUES(?,?,?)');
        foreach($recipients->fetchAll() as $teacher)$insertRecipient->execute([$messageId,$teacher['teacher_id'],$answer!==''?'answered':'new']);
        return;
    }
    if($sheet==='Уведомления'){
        $legacy=trim((string)val($p,['id'],0,'notification:'.$row));if($legacy==='')$legacy='notification:'.$row;
        $date=dateTimeValue(val($p,['Дата','date','created_at'],1,'')) ?: gmdate('Y-m-d H:i:s');
        $title=(string)val($p,['Заголовок','title'],3,'Уведомление');$body=(string)val($p,['Текст','text','message'],4,'');
        $sound=val($p,['sound'],6,true);$sound=!(in_array(strtolower((string)$sound),['false','0','нет'],true));
        $pdo->prepare('INSERT INTO notifications(id,legacy_id,title,body,sound,created_at) VALUES(?,?,?,?,?,?) ON DUPLICATE KEY UPDATE title=VALUES(title),body=VALUES(body),sound=VALUES(sound),created_at=VALUES(created_at)')
            ->execute([uuid(),$legacy,$title,$body,$sound?1:0,$date]);
        $q=$pdo->prepare('SELECT id FROM notifications WHERE legacy_id=?');$q->execute([$legacy]);$nid=(string)$q->fetchColumn();
        $target=trim((string)val($p,['userId','user_id','Получатели'],2,''));
        $targets=($target===''||in_array(strtolower($target),['all','*'],true))
            ? array_column($pdo->query('SELECT id FROM student_profiles WHERE is_active=1')->fetchAll(),'id')
            : listValues($target);
        $readBy=listValues(val($p,['readBy','read_by'],7,''));$status=strtolower(trim((string)val($p,['Статус','status'],5,'')));
        $readAll=in_array($status,['read','прочитано'],true);
        $insert=$pdo->prepare('INSERT INTO notification_recipients(notification_id,student_id,read_at) VALUES(?,?,?) ON DUPLICATE KEY UPDATE read_at=COALESCE(notification_recipients.read_at,VALUES(read_at))');
        foreach($targets as $targetId){$sid=studentId($pdo,(string)$targetId);if(!$sid){statAdd('notification_targets_unmatched');continue;}$read=($readAll||in_array((string)$targetId,$readBy,true))?$date:null;$insert->execute([$nid,$sid,$read]);}
        return;
    }
}
function importCourseRow(MysqliConnection $pdo,string $sheet,array $p,int $row,string $defaultCourse): void {
    $code=$defaultCourse;
    if($sheet==='ДЗ')$code=courseCode(val($p,['course','subject'],9,$defaultCourse));
    $cid=courseId($pdo,$code);$legacy=(string)$row;
    if($sheet==='Уроки'){
        $num=(string)val($p,['num','lesson_number','урок'],0,$row);$link=val($p,['link','url'],1,'');$hw=val($p,['hwLink','homework_url','hw_link'],2,'');
        $assigned=listValues(val($p,['ssigned_ids','assigned_ids','assignedIds'],3,''));$subject=(string)val($p,['subject','предмет'],4,'');
        $subjectParts=listValues($subject);
        if($subjectParts && !array_intersect(array_map('courseCode',$subjectParts),courseAliases($code)))return;
        $q=$pdo->prepare('INSERT INTO lessons(id,course_id,legacy_id,lesson_number,lesson_url,homework_url,subject_label) VALUES(?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE lesson_number=VALUES(lesson_number),lesson_url=VALUES(lesson_url),homework_url=VALUES(homework_url),subject_label=VALUES(subject_label)');
        $q->execute([uuid(),$cid,$legacy,$num,(string)$link,(string)$hw,$subject]);
        $q=$pdo->prepare('SELECT id FROM lessons WHERE course_id=? AND legacy_id=?');$q->execute([$cid,$legacy]);$lid=(string)$q->fetchColumn();
        foreach($assigned as $legacyStudent){$sid=studentId($pdo,$legacyStudent);if($sid)$pdo->prepare('INSERT IGNORE INTO lesson_assignments(lesson_id,student_id) VALUES(?,?)')->execute([$lid,$sid]);else statAdd('lesson_assignments_unmatched');}
        return;
    }
    if($sheet==='Материалы'){
        $title=(string)val($p,['title','название'],0,'Без названия');$url=(string)val($p,['url','link','ссылка'],1,'');$category=(string)val($p,['category','sort','категория'],2,'');
        $pdo->prepare('INSERT INTO materials(id,course_id,legacy_id,title,url,category) VALUES(?,?,?,?,?,?) ON DUPLICATE KEY UPDATE title=VALUES(title),url=VALUES(url),category=VALUES(category)')
            ->execute([uuid(),$cid,$legacy,$title,$url,$category]);return;
    }
    if($sheet==='Магазин'){
        $image=(string)val($p,['image','картинка'],0,'');$title=(string)val($p,['title','name','название'],1,'Товар');$price=(int)val($p,['price','цена'],2,0);$description=(string)val($p,['description','подробное описание'],3,'');
        $pdo->prepare('INSERT INTO shop_items(id,course_id,legacy_id,image_url,title,description,price) VALUES(?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),title=VALUES(title),description=VALUES(description),price=VALUES(price)')
            ->execute([uuid(),$cid,$legacy,$image,$title,$description,max(0,$price)]);return;
    }
    if($sheet==='Слоты'){
        $legacy=trim((string)val($p,['id'],0,'slot:'.$row));if($legacy==='')$legacy='slot:'.$row;
        $dateText=(string)val($p,['date','Дата'],1,'');$timeText=(string)val($p,['time','Время'],2,'');
        $starts=dateTimeValue($dateText,$timeText);if(!$starts)return;
        $status=strtolower(trim((string)val($p,['status','Статус'],3,'free')));$status=$status==='free'?'available':(in_array($status,['booked','cancelled','completed'],true)?$status:'available');
        $rawBookedBy=trim((string)val($p,['userId','user_id'],4,''));$bookedBy=studentId($pdo,$rawBookedBy);
        if($status==='booked' && !$bookedBy)statAdd($rawBookedBy!==''?'booked_slots_unmatched_student':'booked_slots_without_student');
        $contact=(string)val($p,['contact','контакт'],6,'');$bookedAt=dateTimeValue(val($p,['bookingDate','booking_date'],7,''));
        $pdo->prepare('INSERT INTO individual_slots(id,course_id,legacy_id,starts_at,legacy_date_text,legacy_time_text,status,booked_by_student_id,booked_at,contact) VALUES(?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE starts_at=VALUES(starts_at),legacy_date_text=VALUES(legacy_date_text),legacy_time_text=VALUES(legacy_time_text),status=VALUES(status),booked_by_student_id=VALUES(booked_by_student_id),booked_at=VALUES(booked_at),contact=VALUES(contact)')
            ->execute([uuid(),$cid,$legacy,$starts,$dateText,$timeText,$status,$bookedBy,$bookedAt,$contact]);return;
    }
    if($sheet==='Группы'){
        $legacy=trim((string)val($p,['id'],0,'group:'.$row));if($legacy==='')$legacy='group:'.$row;
        $dateText=(string)val($p,['date','Дата'],1,'');$timeText=(string)val($p,['time','Время'],2,'');
        $starts=dateTimeValue($dateText,$timeText);if(!$starts)return;
        $title=(string)val($p,['title','название'],3,'Групповое занятие');$capacity=max(1,(int)val($p,['capacity'],4,1));$legacyCount=max(0,(int)val($p,['bookedCount','booked_count'],5,0));
        $ids=listValues(val($p,['userIds','user_ids'],6,''));$legacyCount=max($legacyCount,count($ids));$status=$legacyCount>=$capacity?'full':'open';
        $pdo->prepare('INSERT INTO group_slots(id,course_id,legacy_id,starts_at,legacy_date_text,legacy_time_text,title,capacity,legacy_booked_count,status) VALUES(?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE starts_at=VALUES(starts_at),legacy_date_text=VALUES(legacy_date_text),legacy_time_text=VALUES(legacy_time_text),title=VALUES(title),capacity=VALUES(capacity),legacy_booked_count=VALUES(legacy_booked_count),status=VALUES(status)')
            ->execute([uuid(),$cid,$legacy,$starts,$dateText,$timeText,$title,$capacity,$legacyCount,$status]);
        $q=$pdo->prepare('SELECT id FROM group_slots WHERE course_id=? AND legacy_id=?');$q->execute([$cid,$legacy]);$gid=(string)$q->fetchColumn();
        foreach($ids as $legacyStudent){$sid=studentId($pdo,$legacyStudent);if($sid)$pdo->prepare('INSERT IGNORE INTO group_bookings(group_slot_id,student_id) VALUES(?,?)')->execute([$gid,$sid]);else statAdd('group_bookings_unmatched_student');}
        return;
    }
    if($sheet==='ДЗ'||$sheet==='Ответы на форму (1)'){
        $archive=$sheet==='Ответы на форму (1)';
        $user=trim((string)val($p,$archive?['userId','user_id','student_id','ID ученика']:['userId','user_id','student_id'],$archive?2:0,''));
        $sid=studentId($pdo,$user);
        $text=(string)val($p,$archive?['text','comment','Комментарий']:['text','comment','ответ','домашнее задание'],$archive?4:2,'');
        $submitted=dateTimeValue(val($p,$archive?['submittedAt','submitted_at','Дата','timestamp','Отметка времени']:['submittedAt','submitted_at','Дата','timestamp'],$archive?0:3,''));
        $lesson=(string)val($p,$archive?['lessonNum','lesson_number','урок','Номер урока']:['lessonNum','lesson_number','урок'],$archive?3:4,$archive?'Архив':'');
        $status=(string)val($p,['status','Статус'],$archive?99:5,$archive?'Архив':'На проверке');
        $fileName=(string)val($p,['fileName','file_name'],6,'');
        $fileUrl=(string)val($p,$archive?['fileUrl','file_url','url','Файл с ДЗ']:['fileUrl','file_url','url'],$archive?5:7,'');
        $source=$archive?'Ответы на форму (1)':'ДЗ';
        if($archive){
            $studentName=(string)val($p,['username','student_name','Имя ученика'],1,'');
            $archiveLegacy='form:'.$row;
            $pdo->prepare('INSERT INTO legacy_homework_archive(id,legacy_id,raw_student_id,student_name,matched_student_id,course_id,lesson_number,comment,file_url,submitted_at) VALUES(?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE raw_student_id=VALUES(raw_student_id),student_name=VALUES(student_name),matched_student_id=VALUES(matched_student_id),lesson_number=VALUES(lesson_number),comment=VALUES(comment),file_url=VALUES(file_url),submitted_at=VALUES(submitted_at)')
                ->execute([uuid(),$archiveLegacy,$user ?: null,$studentName ?: null,$sid,$cid,$lesson ?: null,$text ?: null,$fileUrl ?: null,$submitted]);
            if(!$sid){statAdd('archive_homework_unmatched_student');return;}
        }elseif(!$sid){statAdd('current_homework_unmatched_student');return;}
        $submitted=$submitted ?: gmdate('Y-m-d H:i:s');
        if($archive){
            $duplicate=$pdo->prepare('SELECT id FROM homework_submissions WHERE student_id=? AND course_id=? AND lesson_number=? AND COALESCE(comment,"")=? AND COALESCE(file_url,"")=? AND submitted_at BETWEEN DATE_SUB(?,INTERVAL 1 DAY) AND DATE_ADD(?,INTERVAL 1 DAY) LIMIT 1');
            $duplicate->execute([$sid,$cid,$lesson,$text,$fileUrl,$submitted,$submitted]);
            if($duplicate->fetchColumn())return;
        }
        $pdo->prepare('INSERT INTO homework_submissions(id,student_id,course_id,legacy_id,legacy_source,lesson_number,comment,file_name,file_url,status,submitted_at) VALUES(?,?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE comment=VALUES(comment),file_name=VALUES(file_name),file_url=VALUES(file_url),status=VALUES(status),submitted_at=VALUES(submitted_at)')
            ->execute([uuid(),$sid,$cid,$legacy,$source,$lesson,$text,$fileName ?: null,$fileUrl ?: null,$status,$submitted]);return;
    }
    if($sheet==='Ачивки'){
        $title=(string)val($p,['title','название'],1,'Достижение');$image=(string)val($p,['image','icon','иконка'],2,'');
        $pdo->prepare('INSERT INTO achievements(id,course_id,legacy_id,title,image_url) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE title=VALUES(title),image_url=VALUES(image_url)')
            ->execute([uuid(),$cid,$legacy,$title,$image]);
        $q=$pdo->prepare('SELECT id FROM achievements WHERE course_id=? AND legacy_id=?');$q->execute([$cid,$legacy]);$aid=(string)$q->fetchColumn();
        foreach(listValues(val($p,['userIds','user_ids','studentIds','ученики'],0,'')) as $legacyStudent){$sid=studentId($pdo,$legacyStudent);if($sid)$pdo->prepare('INSERT IGNORE INTO student_achievements(achievement_id,student_id) VALUES(?,?)')->execute([$aid,$sid]);else statAdd('achievement_recipients_unmatched');}
        return;
    }
    if($sheet==='Заказы'){
        $sid=studentId($pdo,trim((string)val($p,['userId','user_id'],1,'')));if(!$sid){statAdd('orders_unmatched_student');return;}
        $date=dateTimeValue(val($p,['date','Дата','created_at'],0,'')) ?: gmdate('Y-m-d H:i:s');
        $name=(string)val($p,['item','товар','name'],3,'Заказ');$price=(int)val($p,['price','цена'],4,0);$status=(string)val($p,['status','Статус'],5,'Новый');
        $pdo->prepare('INSERT INTO shop_orders(id,student_id,course_id,legacy_id,item_title,price,status,created_at) VALUES(?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE item_title=VALUES(item_title),price=VALUES(price),status=VALUES(status),created_at=VALUES(created_at)')
            ->execute([uuid(),$sid,$cid,$legacy,$name,max(0,$price),$status,$date]);return;
    }
}

$counts=[];$records=[];
$handle=fopen($inputPath,'r');
while(($line=fgets($handle))!==false){
    if(trim($line)==='')continue;
    $record=json_decode($line,true);
    if(!is_array($record)||!isset($record['sheet_name'],$record['payload'],$record['source_row']))throw new RuntimeException('Invalid JSONL record.');
    $sheet=(string)$record['sheet_name'];
    if(in_array($sheet,['Доступ','База данных учеников','Бухгалтерия'],true))throw new RuntimeException('Forbidden source sheet in import file: '.$sheet);
    $counts[$sheet]=($counts[$sheet]??0)+1;$records[]=$record;
}
fclose($handle);
echo "Rows: ".count($records)."\n";
foreach($counts as $sheet=>$count)echo $sheet.": {$count}\n";
if(!$apply){echo "Dry run only. No database connection or writes performed. Use --apply on staging to import.\n";exit(0);}

$pdo=db();$pdo->beginTransaction();
try{
    $stage=$pdo->prepare('INSERT INTO legacy_import_staging(batch_id,source_file,sheet_name,source_row,payload) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE payload=VALUES(payload)');
    foreach($records as $r)$stage->execute([(string)($r['batch_id']??'manual'),(string)($r['source_file']??basename($inputPath)),(string)$r['sheet_name'],(int)$r['source_row'],json_encode($r['payload'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
    foreach($records as $r){
        $sheet=(string)$r['sheet_name'];$payload=(array)$r['payload'];$row=(int)$r['source_row'];
        if(in_array($sheet,['Лист1','Прогресс','Поддержка','Уведомления'],true))importMainRow($pdo,$sheet,$payload,$row);
        else importCourseRow($pdo,$sheet,$payload,$row,$defaultCourse);
    }
    $pdo->commit();
    echo "Import applied to the configured database. Staging and normalized rows committed atomically.\n";
    if($importStats){echo "Data-quality summary (aggregate counts only):\n";foreach($importStats as $key=>$value)echo $key.": ".$value."\n";}
}catch(Throwable $e){$pdo->rollBack();fwrite(STDERR,"Import failed; transaction rolled back: ".$e->getMessage()."\n");exit(1);}
