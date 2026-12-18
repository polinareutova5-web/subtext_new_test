#!/usr/bin/env python3
"""Export only approved Subtext workbook sheets to private JSONL for MySQL import.

This is an offline export step. It never uploads data or reads teacher passwords,
the private CRM notebook, or the accounting workbook.
"""
from __future__ import annotations

import argparse
import json
import math
from datetime import date, datetime, time
from pathlib import Path
from typing import Any

from openpyxl import load_workbook

MAIN_SHEETS = {"Лист1", "Прогресс", "Поддержка", "Уведомления", "Доступ"}
COURSE_SHEETS = {
    "Уроки", "ДЗ", "Материалы", "Магазин", "Слоты", "Группы",
    "Ачивки", "Заказы", "Ответы на форму (1)",
}


def json_value(value: Any) -> Any:
    if value is None:
        return None
    if isinstance(value, (datetime, date, time)):
        return value.isoformat()
    if isinstance(value, float) and math.isnan(value):
        return None
    if isinstance(value, (str, int, float, bool)):
        return value
    return str(value)


def headers_for(values: tuple[Any, ...]) -> list[str]:
    return [
        (str(value).strip() if value is not None and str(value).strip() else f"_column_{i}")
        for i, value in enumerate(values, start=1)
    ]


def export_workbook(path: Path, allowed: set[str], batch_id: str, output) -> int:
    if not path.is_file():
        raise SystemExit(f"Workbook not found: {path}")
    book = load_workbook(path, read_only=False, data_only=True)
    count = 0
    try:
        for name in book.sheetnames:
            if name not in allowed:
                print(f"Excluded sheet: {path.name} / {name}")
                continue
            sheet = book[name]
            iterator = sheet.iter_rows(values_only=True)
            header_row = next(iterator, None)
            if not header_row:
                continue
            headers = headers_for(header_row)
            rows = 0
            for source_row, values in enumerate(iterator, start=2):
                if not any(v is not None and str(v).strip() for v in values):
                    continue
                if name == "Доступ":
                    # The legacy sheet stores plaintext passwords in column B.
                    # Export identity and course permissions only; omit that column entirely.
                    payload = {
                        "legacy_login": json_value(values[0]) if len(values) > 0 else None,
                        "display_name": json_value(values[2]) if len(values) > 2 else None,
                        "courses": json_value(values[3]) if len(values) > 3 else None,
                        "access_level": json_value(values[4]) if len(values) > 4 else "teacher",
                    }
                else:
                    payload = {
                        headers[i]: json_value(values[i]) if i < len(values) else None
                        for i in range(len(headers))
                    }
                    # Keep source column order as well as header names: legacy Apps Script
                    # sometimes reads fixed column positions even when headers are blank/misspelled.
                    payload["_columns"] = [json_value(value) for value in values]
                record = {
                    "batch_id": batch_id,
                    "source_file": path.name,
                    "sheet_name": name,
                    "source_row": source_row,
                    "payload": payload,
                }
                output.write(json.dumps(record, ensure_ascii=False, separators=(",", ":")) + "\n")
                rows += 1
                count += 1
            print(f"Exported {path.name} / {name}: {rows} rows")
    finally:
        book.close()
    return count


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--main", required=True, type=Path)
    parser.add_argument("--course", required=True, type=Path, help="Course workbook, e.g. English")
    parser.add_argument("--batch-id", required=True)
    parser.add_argument("--output", required=True, type=Path, help="Private JSONL path outside the repository")
    args = parser.parse_args()

    if args.output.exists():
        raise SystemExit(f"Refusing to overwrite existing export: {args.output}")
    args.output.parent.mkdir(parents=True, exist_ok=True)
    with args.output.open("x", encoding="utf-8") as output:
        total = export_workbook(args.main, MAIN_SHEETS, args.batch_id, output)
        total += export_workbook(args.course, COURSE_SHEETS, args.batch_id, output)
    args.output.chmod(0o600)
    print(f"Prepared {total} rows in {args.output}. No database was changed.")


if __name__ == "__main__":
    main()
