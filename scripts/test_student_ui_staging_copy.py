from pathlib import Path
import re

ROOT = Path(__file__).resolve().parents[1]
STAGING = ROOT / "backend" / "public" / "student"

def normalize_markup(value: str) -> str:
    value = re.sub(r"<script\b[^>]*>.*?</script\s*>", "", value, flags=re.I | re.S)
    value = re.sub(r"<style\b[^>]*>.*?</style\s*>", "", value, flags=re.I | re.S)
    value = re.sub(r">\s+<", "><", value)
    return re.sub(r"\s+", " ", value).strip()

# The PHP staging login page intentionally has its own accessible password controls.
login_markup = (STAGING / "index.html").read_text(encoding="utf-8")
assert 'id="loginForm"' in login_markup and 'type="password"' in login_markup, "Student login form is missing"
assert "Показать" in login_markup or "Скрыть" in login_markup, "Password visibility control is missing"

# The PHP student cabinet intentionally extends the legacy mirror with accessible
# avatar/password controls and persistent booking history.
student_markup = (STAGING / "lk.html").read_text(encoding="utf-8")
student_js = (STAGING / "subtext.js").read_text(encoding="utf-8")
assert 'id="lesson-calendar"' in student_markup, "Student calendar is missing"
assert 'booking-history-toggle' in student_markup and 'id="booking-history"' in student_markup, "Student booking history UI is missing"
assert 'id="avatar-file-input"' in student_markup and 'changeStudentAvatar(this)' in student_markup, "Student avatar editor is missing"
assert 'changeOwnStudentPassword()' in student_markup and 'Изменить пароль' in student_markup, "Student password control is missing"
assert 'async function loadBookingHistory()' in student_js and 'get_booking_history' in student_js, "Student booking history loader is missing"
assert 'async function changeOwnStudentPassword()' in student_js, "Student password change handler is missing"
assert 'item.status === "cancelled"' in student_js, "Cancelled lessons are not styled in the calendar"

api_php = (ROOT / "backend" / "public" / "api" / "index.php").read_text(encoding="utf-8")
teacher_api = (ROOT / "backend" / "app" / "teacher_api.php").read_text(encoding="utf-8")
teacher_admin_js = (STAGING / "teacher-admin.js").read_text(encoding="utf-8")
teacher_page = (STAGING / "teacher.html").read_text(encoding="utf-8")
assert "get_booking_history" in api_php, "Student booking history API is missing"
for action in ("teacher_get_booking_history", "teacher_update_booking_status", "teacher_delete_booking"):
    assert action in teacher_api, f"Teacher booking action is missing: {action}"
for action in ("teacher_admin_reset_teacher_password", "teacher_admin_set_teacher_active"):
    assert action in teacher_api, f"Teacher account action is missing: {action}"
assert "data-reset-teacher" in teacher_admin_js and "data-deactivate-teacher" in teacher_admin_js, "Owner teacher account controls are missing"
assert "changeOwnTeacherPassword" in teacher_page and "teacher_change_password" in teacher_page, "Teacher password change control is missing"
assert "teacher-admin.js" in teacher_page, "Teacher management controls are not loaded"

assert (ROOT / "contest.html").read_bytes() == (STAGING / "contest.html").read_bytes(), "Contest page was changed"
assert "/api/contest.php" in (STAGING / "contest.html").read_text(encoding="utf-8"), "Contest is not connected to the PHP API"
for public_file in list(STAGING.glob("*.html")) + list(STAGING.glob("*.js")):
    content = public_file.read_text(encoding="utf-8").lower()
    assert "script.google.com" not in content and "google.script.run" not in content, f"{public_file.name}: Apps Script dependency remains"
    assert "supabase" not in content, f"{public_file.name}: Supabase dependency remains"

print("Student staging UI and booking/password feature checks passed.")
