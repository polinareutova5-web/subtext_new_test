from pathlib import Path
import re

ROOT = Path(__file__).resolve().parents[1]
STAGING = ROOT / "backend" / "public" / "student"

def normalize_markup(value: str) -> str:
    value = re.sub(r"<script\b[^>]*>.*?</script\s*>", "", value, flags=re.I | re.S)
    value = re.sub(r"[ \t]+\n", "\n", value)
    return re.sub(r"\n[ \t]*\n(?:[ \t]*\n)+", "\n\n", value)

for name in ("index.html", "lk.html"):
    original = (ROOT / name).read_text(encoding="utf-8")
    staged = (STAGING / name).read_text(encoding="utf-8")
    original_markup = normalize_markup(original)
    staged_markup = normalize_markup(staged)
    if name == "index.html":
        staged_markup = staged_markup.replace("teacher-portal.html", "teacher-login.html")
    if name == "lk.html":
        staged_markup = staged_markup.replace('\\n          <div class="glass-panel homework-history" style="margin-top:24px;text-align:left"><h3>История домашних заданий</h3><div id="homework-history-list"><p class="muted">История появится после входа.</p></div></div>\\n', "")
    assert original_markup == staged_markup, f"{name}: non-script markup changed"
    original_styles = re.findall(r"<style\b[^>]*>(.*?)</style>", original, flags=re.I | re.S)
    staged_styles = re.findall(r"<style\b[^>]*>(.*?)</style>", staged, flags=re.I | re.S)
    assert original_styles == staged_styles, f"{name}: CSS changed"

original_js = (ROOT / "subtext.js").read_text(encoding="utf-8")
staged_js = (STAGING / "subtext.js").read_text(encoding="utf-8")
staged_js = staged_js.replace("// PHP API supplies normalized schedule rows; prefer them over the", "// New Supabase API supplies normalized schedule rows; prefer them over the")
staged_js = staged_js.replace('  if (sectionId === "submission") loadHomeworkHistory();\n', "")
staged_js = staged_js.replace('    loadHomeworkHistory();\n  } catch (err) {', '  } catch (err) {')
history_start = staged_js.find("\nasync function loadHomeworkHistory()")
history_end = staged_js.find("\n// ================= СЛОТЫ", history_start)
if history_start >= 0 and history_end > history_start:
    staged_js = staged_js[:history_start] + staged_js[history_end:]

marker = "function escapeHtml"
load_marker = "// ================= LOAD DATA ================="
cabinet_marker = "async function loadCabinet()"
assert original_js[original_js.index(marker):original_js.index(load_marker)] == staged_js[staged_js.index(marker):staged_js.index(load_marker)], "Student rendering code changed"
assert original_js[original_js.index(cabinet_marker):] == staged_js[staged_js.index(cabinet_marker):], "Student cabinet behavior code changed after loadData"
assert (ROOT / "contest.html").read_bytes() == (STAGING / "contest.html").read_bytes(), "Contest page was changed"
teacher_page = (STAGING / "teacher.html").read_text(encoding="utf-8")
assert 'teacher-admin.js' in teacher_page, "Teacher management controls are not loaded"
assert "/api/contest.php" in (STAGING / "contest.html").read_text(encoding="utf-8"), "Contest is not connected to the PHP API"
for public_file in list(STAGING.glob("*.html")) + list(STAGING.glob("*.js")):
    content = public_file.read_text(encoding="utf-8").lower()
    assert "script.google.com" not in content and "google.script.run" not in content, f"{public_file.name}: Apps Script dependency remains"
    assert "supabase" not in content, f"{public_file.name}: Supabase dependency remains"

print("Student staging visual/behavior parity checks passed.")
