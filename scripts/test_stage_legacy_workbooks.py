from __future__ import annotations

import tempfile
import unittest
from pathlib import Path

from openpyxl import Workbook, load_workbook

from stage_legacy_workbooks import workbook_rows, json_value


class LegacyWorkbookImporterTests(unittest.TestCase):
    def test_preserves_values_under_blank_trailing_headers(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / "legacy.xlsx"
            workbook = Workbook()
            sheet = workbook.active
            sheet.title = "Прогресс"
            sheet.append(["userId", "course", None, None])
            sheet.append(["student-1", "english", None, "school note"])
            workbook.save(path)
            workbook.close()

            rows = workbook_rows(path, {"Прогресс"}, "test-batch")
            self.assertEqual(len(rows), 1)
            self.assertEqual(rows[0]["payload"]["userId"], "student-1")
            self.assertEqual(rows[0]["payload"]["_column_4"], "school note")

    def test_excludes_sheets_not_in_allowlist(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / "legacy.xlsx"
            workbook = Workbook()
            allowed = workbook.active
            allowed.title = "Лист1"
            allowed.append(["userId", "username"])
            allowed.append(["student-1", "Student"])
            forbidden = workbook.create_sheet("Доступ")
            forbidden.append(["user", "password"])
            forbidden.append(["teacher", "plaintext-secret"])
            workbook.save(path)
            workbook.close()

            rows = workbook_rows(path, {"Лист1"}, "test-batch")
            self.assertEqual(len(rows), 1)
            self.assertEqual({row["sheet_name"] for row in rows}, {"Лист1"})
            self.assertNotIn("plaintext-secret", str(rows))

    def test_converts_excel_dates_and_nan(self) -> None:
        from datetime import datetime
        self.assertEqual(json_value(datetime(2026, 12, 18)), "2026-12-18T00:00:00")
        self.assertIsNone(json_value(float("nan")))


if __name__ == "__main__":
    unittest.main()
