#!/usr/bin/env python3
"""R4: notification mail hardening.

- e-mail addresses must be a single well-formed address (no recipient lists)
- blank e-mail addresses are stored as NULL
- notifications are sent from the server's own address; the commenter is Reply-To (admin mail only)
- non-ASCII names and subjects are RFC 2047 encoded
- the HTML-escaped stored author name is decoded for the text/plain reply mail
- content has a maximal length
"""

import os
from email.header import decode_header, make_header

import pytest
import requests
from mysql.connector import connect


BASE_URL = os.environ.get(
    "COMMENT_SIDECAR_BASE_URL",
    "http://localhost",
).rstrip("/")
COMMENT_URL = f"{BASE_URL}/comment-sidecar.php"

MAILHOG_BASE_URL = os.environ.get(
    "MAILHOG_BASE_URL",
    "http://localhost:8025/api/",
)
MAILHOG_MESSAGES_URL = MAILHOG_BASE_URL + "v2/messages"

MYSQLDB_CONNECTION = {
    "host": "127.0.0.1",
    "port": int(os.environ.get("MYSQL_PORT", "3306")),
    "user": "root",
    "passwd": "root",
    "db": "comment-sidecar",
}

ADMIN_EMAIL = "test@localhost.de"
NOTIFICATION_SENDER = "noreply@localhost"  # default: noreply@<host of BASE_URL in src/config.php>


def execute(sql, params=()):
    db = connect(**MYSQLDB_CONNECTION)
    cur = db.cursor()
    cur.execute(sql, params)
    rows = cur.fetchall() if cur.with_rows else None
    db.commit()
    cur.close()
    db.close()
    return rows


def clear_rate_limit():
    execute("TRUNCATE TABLE ip_addresses")


def clear_mails():
    response = requests.delete(MAILHOG_BASE_URL + "v1/messages", timeout=10)
    assert response.status_code == 200


def mails():
    return requests.get(MAILHOG_MESSAGES_URL, timeout=10).json()["items"]


def header(mail, name):
    values = mail["Content"]["Headers"].get(name)
    return values[0] if values else None


def decoded_header(mail, name):
    return str(make_header(decode_header(header(mail, name))))


def decoded_body(mail):
    value = mail["Content"]["Body"]
    try:
        return value.encode("latin1").decode("utf-8")
    except (UnicodeEncodeError, UnicodeDecodeError):
        return value


@pytest.fixture(autouse=True)
def isolated_state():
    execute("SET FOREIGN_KEY_CHECKS=0")
    execute("TRUNCATE TABLE comments")
    execute("TRUNCATE TABLE ip_addresses")
    execute("SET FOREIGN_KEY_CHECKS=1")
    clear_mails()
    yield


def payload(**overrides):
    post = {
        "author": "Mail Test",
        "email": "",
        "content": "test",
        "site": "https://example.com",
        "path": "/mail-test/",
    }
    post.update(overrides)
    return post


def post(body):
    return requests.post(COMMENT_URL, json=body, timeout=10)


@pytest.mark.parametrize(
    "email",
    [
        "a@example.com,b@example.com",
        "a@example.com b@example.com",
        "Name <a@example.com>",
        "reply@reply.com!",
        "no-at-sign",
    ],
)
def test_post_rejects_malformed_email(email):
    response = post(payload(email=email))

    assert response.status_code == 400
    assert response.json()["message"] == "email must be a valid e-mail address."
    assert execute("SELECT COUNT(*) FROM comments")[0][0] == 0
    assert mails() == []


@pytest.mark.parametrize("email", ["", "   ", None])
def test_blank_email_is_stored_as_null_and_not_subscribed(email):
    response = post(payload(email=email))
    assert response.status_code == 201, response.text

    row = execute("SELECT email, subscribed FROM comments")[0]
    assert row == (None, 0)


def test_email_is_stored_trimmed():
    response = post(payload(email="  trim@example.com "))
    assert response.status_code == 201, response.text

    assert execute("SELECT email FROM comments")[0][0] == "trim@example.com"


def test_admin_mail_uses_own_sender_and_reply_to_commenter():
    response = post(payload(author="Ann", email="ann@example.com"))
    assert response.status_code == 201, response.text

    [mail] = mails()
    assert header(mail, "To") == ADMIN_EMAIL
    assert header(mail, "From") == f'"Ann" <{NOTIFICATION_SENDER}>'
    assert header(mail, "Reply-To") == "ann@example.com"


def test_admin_mail_without_commenter_email_has_no_reply_to():
    response = post(payload(author="Ann"))
    assert response.status_code == 201, response.text

    [mail] = mails()
    assert header(mail, "Reply-To") is None


def test_special_characters_in_author_cannot_change_sender():
    response = post(payload(author='Eve, x" <evil@example.com>'))
    assert response.status_code == 201, response.text

    [mail] = mails()
    assert header(mail, "From") == f'"Eve, x\\" <evil@example.com>" <{NOTIFICATION_SENDER}>'


def test_non_ascii_author_and_subject_are_encoded():
    author = "홍길동"
    response = post(payload(author=author, path="/한글/"))
    assert response.status_code == 201, response.text

    [mail] = mails()
    raw_from = header(mail, "From")
    assert raw_from.startswith("=?UTF-8?B?")
    assert raw_from.endswith(f" <{NOTIFICATION_SENDER}>")
    assert decoded_header(mail, "From") == f"{author} <{NOTIFICATION_SENDER}>"

    assert header(mail, "Subject").startswith("=?UTF-8?B?")
    assert decoded_header(mail, "Subject") == f"Comment by {author} on /한글/"


def test_long_non_ascii_subject_is_split_into_valid_encoded_words():
    author = "가" * 40
    response = post(payload(author=author))
    assert response.status_code == 201, response.text

    [mail] = mails()
    words = header(mail, "Subject").split(" ")
    assert len(words) > 1
    assert all(len(word) <= 75 for word in words)
    assert decoded_header(mail, "Subject") == f"Comment by {author} on /mail-test/"


def test_long_path_is_shortened_in_subject_but_complete_in_body():
    author = "가" * 40
    path = "/" + "한" * 499  # longest accepted path, raw non-ASCII
    response = post(payload(author=author, path=path))
    assert response.status_code == 201, response.text

    [mail] = mails()
    assert len("Subject: " + header(mail, "Subject")) <= 998
    assert decoded_header(mail, "Subject") == f"Comment by {author} on {path[:79]}…"
    assert f"Path: {path}" in decoded_body(mail)


def test_empty_reply_to_is_stored_as_root_comment():
    response = post(payload(replyTo=""))
    assert response.status_code == 201, response.text

    assert execute("SELECT reply_to FROM comments")[0][0] is None
    [mail] = mails()
    assert header(mail, "To") == ADMIN_EMAIL


def create_parent(author, email):
    response = post(payload(author=author, email=email, content="parent"))
    assert response.status_code == 201, response.text
    clear_rate_limit()
    clear_mails()
    return response.json()["id"]


def reply_mails():
    return [mail for mail in mails() if header(mail, "To") != ADMIN_EMAIL]


def test_reply_mail_decodes_stored_author_name_and_hides_reply_author_email():
    parent_id = create_parent("Tom & Jerry", "parent@example.com")

    response = post(payload(
        author="Replier",
        email="replier@example.com",
        content="reply",
        replyTo=parent_id,
    ))
    assert response.status_code == 201, response.text

    [mail] = reply_mails()
    assert header(mail, "To") == "parent@example.com"
    assert header(mail, "From") == f'"Replier" <{NOTIFICATION_SENDER}>'
    assert header(mail, "Reply-To") is None
    body = decoded_body(mail)
    assert "Tom & Jerry" in body
    assert "&amp;" not in body
    assert "replier@example.com" not in body


def test_legacy_recipient_list_is_not_passed_to_mail():
    parent_id = create_parent("Parent", "parent@example.com")
    execute(
        "UPDATE comments SET email = %s WHERE id = %s",
        ("parent@example.com,victim@example.com", parent_id),
    )

    response = post(payload(author="Replier", content="reply", replyTo=parent_id))
    assert response.status_code == 201, response.text

    assert reply_mails() == []
    assert len(mails()) == 1  # admin notification only


def test_content_max_length():
    too_long = post(payload(content="x" * 10001))
    assert too_long.status_code == 400
    assert too_long.json()["message"] == "content value exceeds maximal length of 10000"

    # longest content whose escaped form is the largest possible ('"' -> '&quot;')
    longest = post(payload(content='"' * 10000))
    assert longest.status_code == 201, longest.text
