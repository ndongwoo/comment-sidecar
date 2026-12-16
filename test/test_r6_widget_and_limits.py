#!/usr/bin/env python3
"""R6: widget delivery and length limits.

- translations and settings are inserted into the widget as JSON literals
- translations are HTML-escaped inside the form template
- a failing widget delivery answers text/plain, not JavaScript
- percent-encoded non-ASCII paths fit (path up to 500 characters)
- migration 005 widens path and email
"""

import json
import os
import re
from pathlib import Path
from urllib.parse import quote

import pytest
import requests
from mysql.connector import connect


ROOT_DIR = Path(__file__).resolve().parents[1]
TRANSLATION_DIR = ROOT_DIR / "src" / "translations"
TEST_TRANSLATION = TRANSLATION_DIR / "xq.php"  # unused language code, removed after each test
MIGRATION_FILE = ROOT_DIR / "sql" / "migrations" / "005_widen_path_and_email.sql"

BASE_URL = os.environ.get(
    "COMMENT_SIDECAR_BASE_URL",
    "http://localhost",
).rstrip("/")
DELIVERY_URL = f"{BASE_URL}/comment-sidecar-js-delivery.php"
COMMENT_URL = f"{BASE_URL}/comment-sidecar.php"

MYSQL_CONNECTION = {
    "host": "127.0.0.1",
    "port": int(os.environ.get("MYSQL_PORT", "3306")),
    "user": "root",
    "passwd": "root",
}
MIGRATION_TEST_DB = "comment_sidecar_r6_migration_test"

KEY_RE = re.compile(r"^\s*'([^']+)'\s*=>", re.MULTILINE)
TRICKY = "it's \"quoted\" `tick` ${x} </script> <b>&"


@pytest.fixture(autouse=True)
def no_test_translation_left_behind():
    yield
    if TEST_TRANSLATION.exists():
        TEST_TRANSLATION.unlink()


def write_test_translation(php_body):
    TEST_TRANSLATION.write_text("<?php\n" + php_body + "\n", encoding="utf-8")


def tricky_translations():
    keys = KEY_RE.findall((TRANSLATION_DIR / "en.php").read_text(encoding="utf-8"))
    return {key: f"{key}: {TRICKY}" for key in keys}


def js_constant(js, name):
    match = re.search(rf"^\s*const {name} = (.*);$", js, re.MULTILINE)
    assert match, f"const {name} not found"
    return json.loads(match.group(1))


def test_widget_constants_are_valid_json_literals():
    response = requests.get(DELIVERY_URL, timeout=10)
    assert response.status_code == 200
    js = response.text

    assert js_constant(js, "BASE_PATH").endswith("/comment-sidecar.php")
    assert js_constant(js, "LANGUAGE") == "en"
    assert js_constant(js, "TEXT")["noCommentsYet"] == "No comments yet. Be the first!"
    assert "<form>" in js_constant(js, "FORM_HTML")
    assert "{{" not in js


def test_translations_with_quotes_backticks_and_markup_cannot_break_the_widget():
    translations = tricky_translations()
    write_test_translation("$translations = " + php_array(translations) + ";")

    response = requests.get(DELIVERY_URL, params={"lang": "xq"}, timeout=10)
    assert response.status_code == 200, response.text
    js = response.text

    assert js_constant(js, "TEXT") == translations
    form_html = js_constant(js, "FORM_HTML")
    # HTML-escaped inside the form markup
    assert "&lt;/script&gt;" in form_html
    assert "&quot;quoted&quot;" in form_html
    assert "</script>" not in form_html


def php_array(values):
    def php_string(value):
        return "'" + value.replace("\\", "\\\\").replace("'", "\\'") + "'"
    return "array(" + ", ".join(f"{php_string(k)} => {php_string(v)}" for k, v in values.items()) + ")"


def test_failing_delivery_is_not_served_as_javascript():
    write_test_translation("$translations = 'not an array';")

    response = requests.get(DELIVERY_URL, params={"lang": "xq"}, timeout=10)

    assert response.status_code == 500
    assert response.headers["Content-Type"].startswith("text/plain")
    assert response.text == "Internal server error."


def test_percent_encoded_korean_path_is_accepted():
    db = connect(**MYSQL_CONNECTION, db="comment-sidecar")
    cur = db.cursor()
    cur.execute("TRUNCATE TABLE ip_addresses")
    db.commit()
    cur.close()
    db.close()

    path = quote("/" + "한국어-슬러그" * 8 + "/")  # what location.pathname reports
    assert 170 < len(path) <= 500

    response = requests.post(
        COMMENT_URL,
        json={
            "author": "Path Test",
            "content": "test",
            "site": "https://example.com",
            "path": path,
        },
        timeout=10,
    )
    assert response.status_code == 201, response.text

    comments = requests.get(
        COMMENT_URL,
        params={"site": "https://example.com", "path": path},
        timeout=10,
    ).json()
    assert [comment["id"] for comment in comments] == [response.json()["id"]]


def test_migration_widens_path_and_email_and_keeps_rows():
    admin = connect(**MYSQL_CONNECTION)
    admin.autocommit = True
    admin_cursor = admin.cursor()
    try:
        admin_cursor.execute(f"DROP DATABASE IF EXISTS `{MIGRATION_TEST_DB}`")
        admin_cursor.execute(
            f"CREATE DATABASE `{MIGRATION_TEST_DB}` "
            "CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
        )
        db = connect(**MYSQL_CONNECTION, db=MIGRATION_TEST_DB)
        cursor = db.cursor()
        try:
            cursor.execute(
                """
                CREATE TABLE comments (
                    `id` int(11) NOT NULL PRIMARY KEY AUTO_INCREMENT,
                    `email` varchar(40) DEFAULT NULL,
                    `site` varchar(255) NOT NULL,
                    `path` varchar(170) NOT NULL,
                    `creation_date` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP()
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                """
            )
            cursor.execute("CREATE INDEX read_index ON comments (`site`, `path`, `creation_date`)")
            cursor.execute(
                "INSERT INTO comments (email, site, path) VALUES ('a@example.com', 'https://example.com', '/old/')"
            )
            db.commit()

            for statement in MIGRATION_FILE.read_text(encoding="utf-8").split(";"):
                statement = "\n".join(
                    line for line in statement.splitlines() if not line.strip().startswith("--")
                ).strip()
                if statement:
                    cursor.execute(statement)
            db.commit()

            cursor.execute("SHOW COLUMNS FROM comments LIKE 'path'")
            assert cursor.fetchone()[1].lower() == "varchar(500)"
            cursor.execute("SHOW COLUMNS FROM comments LIKE 'email'")
            assert cursor.fetchone()[1].lower() == "varchar(254)"
            cursor.execute("SELECT email, site, path FROM comments")
            assert cursor.fetchall() == [("a@example.com", "https://example.com", "/old/")]

            cursor.execute(
                "INSERT INTO comments (email, site, path) VALUES (%s, %s, %s)",
                ("e" * 254, "s" * 255, "p" * 500),
            )
            db.commit()
        finally:
            cursor.close()
            db.close()
    finally:
        admin_cursor.execute(f"DROP DATABASE IF EXISTS `{MIGRATION_TEST_DB}`")
        admin_cursor.close()
        admin.close()
