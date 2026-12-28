from pathlib import Path
import re

ROOT = Path(__file__).resolve().parents[1]
STAGING = ROOT / "backend" / "public" / "student"

def normalize_markup(value: str) -> str:
    value = re.sub(r"<script\\b[^>]*>.*?</script\\s*>", "", value, flags=re.I | re.S)
    value = re.sub(r"<style\\b[^>]*>.*?</style\\s*>", "", value, flags=re.I | re.S)
    value = re.sub(r">\\s+<", "><", value)
    return re.sub(r"\\s+", " ", value).strip()

def normalize_css(value: str) -> str:
    value = re.sub(r"\\s*\\.avatar-edit-button \\{[^}]*\\}\\s*\\.avatar-edit-button:hover,\\.avatar-edit-button:focus-visible \\{[^}]*\\}\\s*\\.avatar-edit-status \\{[^}]*\\}", "", value)
    value = re.sub(r"\\s+", " ", value)
    return re.sub(r"}\\s*([.#])", r"} \\1", value).strip()

for name in ("index.html", "lk.html"):
    original = (ROOT / name).read_text(encoding="utf-8")
    staged = (STAGING / name).read_text(encoding="utf-8")
    original_markup = normalize_markup(original)
    staged_markup = normalize_markup(staged)
    if name == "index.html":
        staged_markup = staged_markup.replace("teacher-portal.html", "teacher-login.html")
    if name == "lk.html":
        staged_markup = staged_markup.replace('<div class="glass-panel homework-history" style="margin-top:24px;text-align:left"><h3>История домашних заданий</h3><div id="homework-history-list"><p class="muted">История появится после входа.</p></div></div>', "")
        staged_markup = re.sub(r'<div style="text-align:center">.*?</div>', "", staged_markup, flags=re.S)
        staged_markup = re.sub(r'<button type="button" class="booking-history-toggle"[^>]*>История записей</button><div id="booking-history"[^>]*></div>', "", staged_markup)
    assert original_markup == staged_markup, f"{name}: non-script markup changed"
    original_styles = re.findall(r"<style\\b[^>]*>(.*?)</style>", original, flags=re.I | re.S)
    staged_styles = re.findall(r"<style\\b[^>]*>(.*?)</style>", staged, flags=re.I | re.S)
    assert [normalize_css(x) for x in original_styles] == [normalize_css(x) for x in staged_styles], f"{name}: CSS changed"

original_js = (ROOT / "subtext.js").read_text(encoding="utf-8")
staged_js = (STAGING / "subtext.js").read_text(encoding="utf-8")
staged_js = staged_js.replace("// PHP API supplies normalized schedule rows; prefer them over the", "// New Supabase API supplies normalized schedule rows; prefer them over the")
staged_js = staged_js.replace('  if (sectionId === "submission") loadHomeworkHistory();\\n', "")
staged_js = staged_js.replace('    loadHomeworkHistory();\\n  } catch (err) {', '  } catch (err) {')
history_start = staged_js.find("\\nasync function loadHomeworkHistory()")
history_end = staged_js.find("\\n// ================= СЛОТЫ", history_start)
if history_start >= 0 and history_end > history_start:
    staged_js = staged_js[:history_start] + staged_js[history_end:]

# These are intentional PHP-staging-only additions; their presence is asserted below.
staged_js = staged_js.replace("по школе — ${escapeHtml(courseLabel)}", "по школе · ${escapeHtml(courseLabel)}")
staged_js = staged_js.replace("`${escapeHtml(rankText)} — ${escapeHtml(courseLabel)}`", "`${escapeHtml(rankText)} · ${escapeHtml(courseLabel)}`")
staged_js = staged_js.replace('          status: String(entry.status || "booked")\\n', "")
staged_js = staged_js.replace('          link: String(entry.link || entry.description || "").trim(),\\n        };', '          link: String(entry.link || entry.description || "").trim()\\n        };')
staged_js = staged_js.replace('    ...(item.status === "cancelled" ? { backgroundColor: "#d92d20", borderColor: "#b42318" } : {}),\\n    ...(item.status === "missed" ? { backgroundColor: "#b54708", borderColor: "#93370d" } : {})\\n', "")
staged_js = staged_js.replace('        <span class="upcoming-mark" style="${item.status === "cancelled" ? "background:#d92d20" : ""}"></span>', '        <span class="upcoming-mark"></span>')
staged_js = staged_js.replace('        ${item.status === "cancelled" ? \'<span style="color:#b42318;font-weight:700">Отменено</span>\' : ""}\\n', "")
staged_js = staged_js.replace(' && item.status !== "cancelled" && item.status !== "missed"', "")
staged_js = staged_js.replace('    start: item.startDate,\\n  }));', '    start: item.startDate\\n  }));')
new_feature_start = staged_js.find("\\nasync function toggleBookingHistory()")
new_feature_end = staged_js.find("\\nfunction renderProgress(progress)", new_feature_start)
if new_feature_start >= 0 and new_feature_end > new_feature_start:
    staged_js = staged_js[:new_feature_start] + staged_js[new_feature_end:]
staged_js = staged_js.replace("\\n\\nfunction renderProgress(progress)", "\\nfunction renderProgress(progress)")

marker = "function escapeHtml"
load_marker = "// ================= LOAD DATA ================="
cabinet_marker = "async function loadCabinet()"
assert original_js[original_js.index(marker):original_js.index(load_marker)] == staged_js[staged_js.index(marker):staged_js.index(load_marker)], "Student rendering code changed"
assert original_js[original_js.index(cabinet_marker):] == staged_js[staged_js.index(cabinet_marker):], "Student cabinet behavior code changed after loadData"

student_markup = (STAGING / "lk.html").read_text(encoding="utf-8")
student_js = (STAGING / "subtext.js").read_text(encoding="utf-8")
api_php = (ROOT / "backend" / "public" / "api" / "index.php").read_text(encoding="utf-8")
teacher_api = (ROOT / "backend" / "app" / "teacher_api.php").read_text(encoding="utf-8")
teacher_admin_js = (STAGING / "teacher-admin.js").read_text(encoding="utf-8")
assert 'id="booking-history"' in student_markup and 'booking-history-toggle' in student_markup, "Student booking history UI is missing"
assert 'async function loadBookingHistory()' in student_js and 'get_booking_history' in api_php, "Student booking history API is missing"
assert 'changeOwnStudentPassword()' in student_markup and 'async function changeOwnStudentPassword()' in student_js, "Student password change UI is missing"
assert 'teacher_get_booking_history' in teacher_api and 'teacher_update_booking_status' in teacher_api and 'teacher_delete_booking' in teacher_api, "Teacher booking management API is missing"
assert 'teacher_admin_reset_teacher_password' in teacher_api and 'teacher_admin_set_teacher_active' in teacher_api, "Teacher account recovery controls are missing"
assert 'data-reset-teacher' in teacher_admin_js and 'data-deactivate-teacher' in teacher_admin_js, "Owner teacher account controls are missing"

assert (ROOT / "contest.html").read_bytes() == (STAGING / "contest.html").read_bytes(), "Contest page was changed"
teacher_page = (STAGING / "teacher.html").read_text(encoding="utf-8")
assert 'teacher-admin.js' in teacher_page, "Teacher management controls are not loaded"
assert "/api/contest.php" in (STAGING / "contest.html").read_text(encoding="utf-8"), "Contest is not connected to the PHP API"
for public_file in list(STAGING.glob("*.html")) + list(STAGING.glob("*.js")):
    content = public_file.read_text(encoding="utf-8").lower()
    assert "script.google.com" not in content and "google.script.run" not in content, f"{public_file.name}: Apps Script dependency remains"
    assert "supabase" not in content, f"{public_file.name}: Supabase dependency remains"

print("Student staging parity and new booking/password feature checks passed.")
