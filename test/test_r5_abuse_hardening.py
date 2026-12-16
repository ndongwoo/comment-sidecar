#!/usr/bin/env python3
"""R5: abuse and robustness hardening.

- clients without Origin header may only write comments for ALLOWED_ACCESSING_SITES
  (RESTRICT_SITES_TO_ALLOWED_ORIGINS, default on)
- the unsubscribe link only shows a confirmation page; a form POST unsubscribes
- comment responses vary on Origin
"""

import os
import re
from pathlib import Path

import pytest
import requests
from mysql.connector import connect


ROOT_DIR = Path(__file__).resolve().parents[1]
CONFIG_PATH = ROOT_DIR / "src" / "config.php"
OPCACHE_RESET_PATH = ROOT_DIR / "src" / "_r5_opcache_reset.php"

BASE_URL = os.environ.get(
    "COMMENT_SIDECAR_BASE_URL",
    "http://localhost",
).rstrip("/")
COMMENT_URL = f"{BASE_URL}/comment-sidecar.php"
UNSUBSCRIBE_URL = f"{BASE_URL}/unsubscribe.php"
OPCACHE_RESET_URL = f"{BASE_URL}/_r5_opcache_reset.php"

MAILHOG_BASE_URL = os.environ.get(
    "MAILHOG_BASE_URL",
    "http://localhost:8025/api/",
)

MYSQLDB_CONNECTION = {
    "host": "127.0.0.1",
    "port": int(os.environ.get("MYSQL_PORT", "3306")),
    "user": "root",
    "passwd": "root",
    "db": "comment-sidecar",
}

ALLOWED_ORIGIN = "http://testdomain.com"  # listed in ALLOWED_ACCESSING_SITES of src/config.php
RESTRICT_RE = re.compile(r"const RESTRICT_SITES_TO_ALLOWED_ORIGINS = (true|false);")


def execute(sql, params=()):
    db = connect(**MYSQLDB_CONNECTION)
    cur = db.cursor()
    cur.execute(sql, params)
    rows = cur.fetchall() if cur.with_rows else None
    db.commit()
    cur.close()
    db.close()
    return rows


def clean_database():
    execute("SET FOREIGN_KEY_CHECKS=0")
    execute("TRUNCATE TABLE comments")
    execute("TRUNCATE TABLE ip_addresses")
    execute("SET FOREIGN_KEY_CHECKS=1")


def comment_count():
    return execute("SELECT COUNT(*) FROM comments")[0][0]


def mail_count():
    return requests.get(MAILHOG_BASE_URL + "v2/messages", timeout=10).json()["total"]


def reset_opcache():
    response = requests.get(OPCACHE_RESET_URL, timeout=10)
    assert response.status_code == 200, response.text


def set_site_restriction(enabled):
    source = CONFIG_PATH.read_text(encoding="utf-8")
    value = "true" if enabled else "false"
    updated, count = RESTRICT_RE.subn(f"const RESTRICT_SITES_TO_ALLOWED_ORIGINS = {value};", source, count=1)
    assert count == 1
    CONFIG_PATH.write_text(updated, encoding="utf-8")
    reset_opcache()


@pytest.fixture(autouse=True)
def isolated_config_and_database():
    original_config = CONFIG_PATH.read_text(encoding="utf-8")
    OPCACHE_RESET_PATH.write_text(
        """<?php
header("Content-Type: application/json; charset=UTF-8");
$result = function_exists("opcache_reset") ? opcache_reset() : null;
echo json_encode(["opcache_reset" => $result]);
""",
        encoding="utf-8",
    )
    clean_database()
    requests.delete(MAILHOG_BASE_URL + "v1/messages", timeout=10)
    try:
        yield
    finally:
        CONFIG_PATH.write_text(original_config, encoding="utf-8")
        try:
            reset_opcache()
        finally:
            if OPCACHE_RESET_PATH.exists():
                OPCACHE_RESET_PATH.unlink()
        clean_database()


def payload(**overrides):
    post = {
        "author": "Abuse Test",
        "email": "",
        "content": "test",
        "site": ALLOWED_ORIGIN,
        "path": "/abuse-test/",
    }
    post.update(overrides)
    return post


# --- site restriction ---------------------------------------------------------

def test_restricted_request_without_origin_rejects_unlisted_site():
    set_site_restriction(True)

    response = requests.post(COMMENT_URL, json=payload(site="https://direct-client.example"), timeout=10)

    assert response.status_code == 403
    assert response.json()["message"] == "Comments for this site are not accepted."
    assert comment_count() == 0
    assert mail_count() == 0


@pytest.mark.parametrize(
    "site",
    [
        "http://testdomain.com",
        "http://testdomain.com/blog",
        "http://testdomain.com:80/blog",
        "HTTP://TESTDOMAIN.COM",
    ],
)
def test_restricted_request_without_origin_accepts_listed_site(site):
    set_site_restriction(True)

    response = requests.post(COMMENT_URL, json=payload(site=site), timeout=10)

    assert response.status_code == 201, response.text
    assert comment_count() == 1


@pytest.mark.parametrize("site", ["testdomain.com", "ftp://testdomain.com", "http://testdomain.com.evil.example"])
def test_restricted_request_rejects_lookalike_sites(site):
    set_site_restriction(True)

    response = requests.post(COMMENT_URL, json=payload(site=site), timeout=10)

    assert response.status_code == 403
    assert comment_count() == 0


def test_restricted_browser_request_keeps_origin_binding_message():
    set_site_restriction(True)

    response = requests.post(
        COMMENT_URL,
        json=payload(site="https://other.example"),
        headers={"Origin": ALLOWED_ORIGIN},
        timeout=10,
    )

    assert response.status_code == 403
    assert response.json()["message"] == "Origin is not allowed to write to this site."


def test_unrestricted_configuration_keeps_accepting_direct_clients():
    set_site_restriction(False)

    response = requests.post(COMMENT_URL, json=payload(site="https://direct-client.example"), timeout=10)

    assert response.status_code == 201, response.text


# --- Vary: Origin -------------------------------------------------------------

@pytest.mark.parametrize("origin", [None, ALLOWED_ORIGIN, "http://invalid.com"])
def test_comment_responses_vary_on_origin(origin):
    headers = {"Origin": origin} if origin else {}

    response = requests.get(
        COMMENT_URL,
        params={"site": ALLOWED_ORIGIN, "path": "/abuse-test/"},
        headers=headers,
        timeout=10,
    )

    assert response.status_code == 200
    assert "Origin" in [value.strip() for value in response.headers["Vary"].split(",")]


# --- unsubscribe confirmation -------------------------------------------------

def create_subscribed_comment():
    response = requests.post(COMMENT_URL, json=payload(email="sub@example.com"), timeout=10)
    assert response.status_code == 201, response.text
    comment_id = response.json()["id"]
    token = execute("SELECT unsubscribe_token FROM comments WHERE id = %s", (comment_id,))[0][0]
    return comment_id, token


def subscription(comment_id):
    return execute("SELECT subscribed, email FROM comments WHERE id = %s", (comment_id,))[0]


def test_get_only_shows_confirmation_and_changes_nothing():
    comment_id, token = create_subscribed_comment()

    response = requests.get(
        UNSUBSCRIBE_URL,
        params={"commentId": comment_id, "unsubscribeToken": token},
        timeout=10,
    )

    assert response.status_code == 200
    assert response.headers["Content-Type"].startswith("text/html")
    assert '<form method="post" action="unsubscribe.php">' in response.text
    assert f'name="commentId" value="{comment_id}"' in response.text
    assert f'name="unsubscribeToken" value="{token}"' in response.text
    assert subscription(comment_id) == (1, "sub@example.com")


def test_post_unsubscribes():
    comment_id, token = create_subscribed_comment()

    response = requests.post(
        UNSUBSCRIBE_URL,
        data={"commentId": comment_id, "unsubscribeToken": token},
        timeout=10,
    )

    assert response.status_code == 200
    assert "unsubscribed successfully" in response.text
    assert subscription(comment_id) == (0, None)


def test_confirmation_page_escapes_parameters():
    response = requests.get(
        UNSUBSCRIBE_URL,
        params={"commentId": '1"><script>alert(1)</script>', "unsubscribeToken": "x' onfocus='alert(1)"},
        timeout=10,
    )

    assert response.status_code == 200
    assert "<script>" not in response.text
    assert "&quot;&gt;&lt;script&gt;" in response.text
    assert "x&#039; onfocus=&#039;alert(1)" in response.text


@pytest.mark.parametrize(
    "data",
    [
        {},
        {"commentId": "1"},
        {"unsubscribeToken": "abc"},
        {"commentId": " ", "unsubscribeToken": "abc"},
    ],
)
def test_post_requires_both_parameters(data):
    response = requests.post(UNSUBSCRIBE_URL, data=data, timeout=10)

    assert response.status_code == 400
    assert response.json()["message"] == (
        "Please submit both query parameters 'commentId' and 'unsubscribeToken'"
    )


def test_array_parameters_are_rejected():
    response = requests.get(
        f"{UNSUBSCRIBE_URL}?commentId[]=1&unsubscribeToken[]=abc",
        timeout=10,
    )

    assert response.status_code == 400


def test_other_methods_are_not_allowed():
    response = requests.put(UNSUBSCRIBE_URL, timeout=10)

    assert response.status_code == 405
    assert "GET" in response.headers["Allow"] and "POST" in response.headers["Allow"]
