from pathlib import Path
import sys

ROOT = Path(__file__).resolve().parents[1]

def read(path: str) -> str:
    return (ROOT / path).read_text(encoding="utf-8")

errors = []
for path in ("index.html", "subtext.js", "lk.html"):
    content = read(path)
    if "script.google.com/macros" in content:
        errors.append(f"{path}: student-facing page still contains the legacy Apps Script URL")

for path in ("teacher.html", "teacher-login.html"):
    content = read(path)
    if "script.google.com/macros" not in content:
        errors.append(f"{path}: teacher cabinet legacy API reference unexpectedly removed")

checks = {
    "supabase/functions/student-auth/index.ts": [
        'signInWithPassword',
        'change_password',
        'consume_student_auth_attempt',
        'must_change_password',
    ],
    "supabase/functions/student-api/index.ts": [
        'get_cabinet',
        'get_notifications',
        'mark_notifications_read',
        'get_support',
        'send_support',
        'get_slots',
        'book_slot',
        'get_group_slots',
        'book_group_slot',
        'buy_item',
        'submit_homework',
        'student_book_individual_slot',
        'student_book_group_slot',
        'student_purchase_shop_item',
    ],
    "supabase-client-config.js": [
        'YOUR_PROJECT_REF',
        'YOUR_SUPABASE_PUBLISHABLE_OR_ANON_KEY',
    ],
}
for path, needles in checks.items():
    content = read(path)
    for needle in needles:
        if needle not in content:
            errors.append(f"{path}: expected marker missing: {needle}")

if errors:
    print("\n".join(errors))
    sys.exit(1)

print("Student Supabase cutover static checks passed.")
