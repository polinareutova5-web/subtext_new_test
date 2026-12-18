from __future__ import annotations

import tempfile
import unittest
from pathlib import Path

from openpyxl import Workbook

from export_legacy_workbooks_jsonl import MAIN_SHEETS, export_workbook


class ExportLegacyWorkbookTests(unittest.TestCase):
    def test_exports_only_allowlisted_sheets_and_keeps_trailing_cells(self) -> None:
        with tempfile.TemporaryDirectory() as temp:
            path = Path(temp) / "source.xlsx"
            book = Workbook()
            main = book.active
            main.title = "Лист1"
            main.append(["userId", "username", None, None])
            main.append(["s-1", "Student", None, "avatar-link"])
            private = book.create_sheet("Доступ")
            private.append(["login", "password"])
            private.append(["teacher", "secret"])
            book.save(path)
            book.close()

            from io import StringIO
            output = StringIO()
            count = export_workbook(path, {"Лист1"}, "batch-test", output)
            text = output.getvalue()
            self.assertEqual(count, 1)
            self.assertIn('"_column_4":"avatar-link"', text)
            self.assertIn('"_columns":["s-1","Student",null,"avatar-link"]', text)
            self.assertNotIn("secret", text)
            self.assertNotIn('"sheet_name":"Доступ"', text)

    def test_teacher_access_sheet_is_excluded_entirely(self) -> None:
        self.assertNotIn("Доступ", MAIN_SHEETS)
        with tempfile.TemporaryDirectory() as temp:
            path = Path(temp) / "access.xlsx"
            book = Workbook()
            sheet = book.active
            sheet.title = "Доступ"
            sheet.append(["login", "password", "name", "courses", "access"])
            sheet.append(["teacher-a", "do-not-export-this", "Teacher A", "english", "full"])
            book.save(path)
            book.close()

            from io import StringIO
            output = StringIO()
            count = export_workbook(path, MAIN_SHEETS, "batch-test", output)
            self.assertEqual(count, 0)
            self.assertNotIn("teacher-a", output.getvalue())
            self.assertNotIn("do-not-export-this", output.getvalue())

    def test_json_values_are_safe_for_dates_and_nan(self) -> None:
        from datetime import datetime
        import math
        from export_legacy_workbooks_jsonl import json_value
        self.assertEqual(json_value(datetime(2026, 12, 18)), "2026-12-18T00:00:00")
        self.assertIsNone(json_value(float("nan")))


if __name__ == "__main__":
    unittest.main()
