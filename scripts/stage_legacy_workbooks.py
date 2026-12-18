#!/usr/bin/env python3
"""Stage Subtext workbook rows in Supabase without transforming live records.

Required environment:
  SUPABASE_URL
  SUPABASE_SERVICE_ROLE_KEY

The service-role key is read only from the local environment and must never be
committed, embedded in frontend code, or pasted into a public issue.
"""
from __future__ import annotations

import argparse
import json
import os
import sys
import urllib.error
import urllib.parse
import urllib.request
from datetime import date, datetime, time
from pathlib import Path
from typing import Any

try:
    from openpyxl import load_workbook
except ImportError as exc:
    raise SystemExit("Install dependency first: python -m pip install openpyxl") from exc

MAIN_SHEETS = {"Лист1", "Прогресс", "Поддержка", "Уведомления"}
ENGLISH_SHEETS = {
    "Уроки", "ДЗ", "Материалы", "Магазин", "Слоты", "Группы",
    "Ачивки", "Заказы", "Ответы на форму (1)",
}
BATCH_SIZE = 100


def json_value(value: Any) -> Any:
    if value is None:
        return None
    if isinstance(value, (datetime, date, time)):
        return value.isoformat()
    if isinstance(value, float) and (value != value):  # NaN
        return None
    if isinstance(value, (str, int, float, bool)):
        return value
    return str(value)


def clean_headers(values: tuple[Any, ...]) -> list[str]:
    headers: list[str] = []
    for index, value in enumerate(values, start=1):
        label = str(value).strip() if value is not None else ""
        headers.append(label or f"_column_{index}")
    return headers


def workbook_rows(path: Path, allowed_sheets: set[str], batch_id: str) -> list[dict[str, Any]]:
    if not path.is_file():
        raise SystemExit(f"Workbook not found: {path}")
    # Non-read-only mode preserves the worksheet's full declared column width.
    # Some legacy sheets contain values below blank header cells; read_only mode
    # can truncate those trailing columns and silently lose source data.
    workbook = load_workbook(path, read_only=False, data_only=True)
    result: list[dict[str, Any]] = []
    for sheet_name in workbook.sheetnames:
        if sheet_name not in allowed_sheets:
            print(f"SKIP {path.name} / {sheet_name} (not in import allowlist)")
            continue
        sheet = workbook[sheet_name]
        iterator = sheet.iter_rows(values_only=True)
        header_row = next(iterator, None)
        if not header_row:
            continue
        headers = clean_headers(header_row)
        added = 0
        for source_row, values in enumerate(iterator, start=2):
            if not any(value is not None and str(value).strip() for value in values):
                continue
            payload = {
                headers[index]: json_value(values[index]) if index < len(values) else None
                for index in range(len(headers))
            }
            result.append({
                "batch_id": batch_id,
                "source_file": path.name,
                "sheet_name": sheet_name,
                "source_row": source_row,
                "payload": payload,
            })
            added += 1
        print(f"STAGE {path.name} / {sheet_name}: {added} rows")
    workbook.close()
    return result


def post_batch(base_url: str, service_key: str, rows: list[dict[str, Any]]) -> None:
    query = urllib.parse.urlencode({
        "on_conflict": "batch_id,source_file,sheet_name,source_row"
    })
    url = base_url.rstrip("/") + "/rest/v1/legacy_import_staging?" + query
    body = json.dumps(rows, ensure_ascii=False).encode("utf-8")
    request = urllib.request.Request(
        url,
        data=body,
        method="POST",
        headers={
            "apikey": service_key,
            "Authorization": "Bearer " + service_key,
            "Content-Type": "application/json",
            "Prefer": "resolution=merge-duplicates,return=minimal",
        },
    )
    try:
        with urllib.request.urlopen(request, timeout=60) as response:
            if response.status not in (200, 201, 204):
                raise RuntimeError(f"Supabase returned HTTP {response.status}")
    except urllib.error.HTTPError as exc:
        details = exc.read().decode("utf-8", errors="replace")
        raise RuntimeError(f"Supabase HTTP {exc.code}: {details}") from exc


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--main", required=True, type=Path, help="Main Subtext workbook (.xlsx)")
    parser.add_argument("--english", required=True, type=Path, help="English course workbook (.xlsx)")
    parser.add_argument("--batch-id", required=True, help="Stable import batch label, e.g. 2026-12-18")
    parser.add_argument("--dry-run", action="store_true", help="Read and count rows without uploading")
    args = parser.parse_args()

    main_rows = workbook_rows(args.main, MAIN_SHEETS, args.batch_id)
    english_rows = workbook_rows(args.english, ENGLISH_SHEETS, args.batch_id)
    all_rows = main_rows + english_rows
    print(f"Prepared {len(all_rows)} staging rows.")

    if args.dry_run:
        print("Dry run complete; no data uploaded.")
        return

    base_url = os.environ.get("SUPABASE_URL", "").strip()
    service_key = os.environ.get("SUPABASE_SERVICE_ROLE_KEY", "").strip()
    if not base_url or not service_key:
        raise SystemExit("Set SUPABASE_URL and SUPABASE_SERVICE_ROLE_KEY before uploading.")

    uploaded = 0
    for start in range(0, len(all_rows), BATCH_SIZE):
        batch = all_rows[start:start + BATCH_SIZE]
        post_batch(base_url, service_key, batch)
        uploaded += len(batch)
        print(f"Uploaded {uploaded}/{len(all_rows)} staging rows")
    print("Staging complete. No production tables were modified.")


if __name__ == "__main__":
    main()
