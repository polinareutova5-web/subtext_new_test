<?php
declare(strict_types=1);
require_once __DIR__ . '/../app/bootstrap.php';

function expectCount(string $label,string $sql,array $params,int $expected): void {
    $q=db()->prepare($sql);$q->execute($params);$actual=(int)$q->fetchColumn();
    if($actual!==$expected)throw new RuntimeException($label.': expected '.$expected.', got '.$actual);
}
expectCount('student profile','SELECT COUNT(*) FROM student_profiles WHERE legacy_id=?',['student-1'],1);
expectCount('student course','SELECT COUNT(*) FROM student_courses sc JOIN student_profiles s ON s.id=sc.student_id JOIN course_catalog c ON c.id=sc.course_id WHERE s.legacy_id=? AND c.code=?',['student-1','english'],1);
expectCount('teacher profile','SELECT COUNT(*) FROM teacher_profiles WHERE legacy_login=?',['teacher-ci'],1);
expectCount('teacher course permission','SELECT COUNT(*) FROM teacher_courses tc JOIN teacher_profiles t ON t.id=tc.teacher_id JOIN course_catalog c ON c.id=tc.course_id WHERE t.legacy_login=? AND c.code=?',['teacher-ci','english'],1);
expectCount('progress','SELECT COUNT(*) FROM course_progress p JOIN student_profiles s ON s.id=p.student_id WHERE s.legacy_id=?',['student-1'],1);
expectCount('lesson','SELECT COUNT(*) FROM lessons WHERE legacy_id=?',['2'],1);
expectCount('lesson assignment','SELECT COUNT(*) FROM lesson_assignments la JOIN lessons l ON l.id=la.lesson_id JOIN student_profiles s ON s.id=la.student_id WHERE l.legacy_id=? AND s.legacy_id=?',['2','student-1'],1);
expectCount('material','SELECT COUNT(*) FROM materials WHERE legacy_id=?',['2'],1);
expectCount('shop item','SELECT COUNT(*) FROM shop_items WHERE legacy_id=?',['2'],1);
expectCount('individual slot','SELECT COUNT(*) FROM individual_slots WHERE legacy_id=? AND status="available"',['100'],1);
expectCount('group slot','SELECT COUNT(*) FROM group_slots WHERE legacy_id=? AND legacy_booked_count=1',['200'],1);
expectCount('group booking','SELECT COUNT(*) FROM group_bookings gb JOIN group_slots g ON g.id=gb.group_slot_id WHERE g.legacy_id=?',['200'],1);
expectCount('current homework','SELECT COUNT(*) FROM homework_submissions WHERE legacy_id=? AND legacy_source=?',['2','ДЗ'],1);
expectCount('unmatched archive row','SELECT COUNT(*) FROM legacy_homework_archive WHERE legacy_id=? AND matched_student_id IS NULL',['form:2'],1);
expectCount('notification','SELECT COUNT(*) FROM notifications WHERE legacy_id=?',['notice-ci'],1);
expectCount('notification recipient','SELECT COUNT(*) FROM notification_recipients nr JOIN notifications n ON n.id=nr.notification_id WHERE n.legacy_id=?',['notice-ci'],1);
expectCount('support message','SELECT COUNT(*) FROM support_messages WHERE legacy_id=?',['support:2'],1);
expectCount('support teacher recipient','SELECT COUNT(*) FROM support_message_recipients smr JOIN support_messages sm ON sm.id=smr.message_id WHERE sm.legacy_id=?',['support:2'],1);
expectCount('shop order','SELECT COUNT(*) FROM shop_orders WHERE legacy_id=?',['2'],1);
expectCount('raw staging','SELECT COUNT(*) FROM legacy_import_staging WHERE batch_id=?',['ci-smoke'],13);
echo "MySQL import smoke test passed.\n";
