#!/usr/bin/env python3
"""Regression tests for the invitation bot's de-duplication and registry retry.

Run: python3 -m unittest .github/scripts/test_invite_bot.py
     (or: cd .github/scripts && python3 -m unittest test_invite_bot)
"""

import io
import json
import os
import sys
import unittest
import urllib.error
from unittest import mock

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import invite_bot  # noqa: E402

STAR_VERDICT = (
    "<!-- freedns-invite-bot sha=98d93a8e405d -->\n"
    "### This request cannot be accepted yet\n\n"
    "- this account has not starred freedns-my/freedns yet.\n"
)
FAILED_VERDICT = (
    "<!-- freedns-invite-bot sha=98d93a8e405d -->\n"
    "### Checks passed, the code could not be sent\n\n"
    "`registry answered HTTP 403`\n"
)
APPROVED_VERDICT = (
    "<!-- freedns-invite-bot sha=98d93a8e405d -->\n"
    "### Approved\n\nA single-use invitation code was mailed to `a@gmail.com`.\n"
)


class LastVerdictTest(unittest.TestCase):
    def test_reads_newest_verdict_first(self):
        # The API is asked for newest first; the first match must be the latest verdict,
        # not the oldest one (issue #2924: star verdict, then a failed-delivery verdict).
        comments = [{"body": FAILED_VERDICT}, {"body": "Starred)"}, {"body": STAR_VERDICT}]
        with mock.patch.object(invite_bot, "api", return_value=(200, comments)) as api:
            fingerprint, text = invite_bot.last_verdict(2924)
        self.assertIn("direction=desc", api.call_args[0][1])
        self.assertEqual(fingerprint, "98d93a8e405d")
        self.assertIn("the code could not be sent", text)

    def test_no_verdict_yet(self):
        with mock.patch.object(invite_bot, "api", return_value=(200, [{"body": "hello"}])):
            self.assertEqual(invite_bot.last_verdict(1), ("", ""))


class RetryableVerdictTest(unittest.TestCase):
    def test_failed_delivery_is_retryable_by_comment(self):
        self.assertTrue(invite_bot.retryable_verdict(FAILED_VERDICT))

    def test_missing_star_is_retryable_by_comment(self):
        self.assertTrue(invite_bot.retryable_verdict(STAR_VERDICT))

    def test_approved_is_not_retryable(self):
        self.assertFalse(invite_bot.retryable_verdict(APPROVED_VERDICT))


class _Response(io.BytesIO):
    def __enter__(self):
        return self

    def __exit__(self, *exc):
        self.close()
        return False


def _http_error(code):
    return urllib.error.HTTPError(
        "https://freedns.my/api/invite-bot.php", code, "err", None,
        io.BytesIO(b"blocked"))


class CallRegistryTest(unittest.TestCase):
    def setUp(self):
        invite_bot.BOT_SECRET = "x" * 40
        self.issue = {"number": 2924}

    def test_retries_edge_403_then_succeeds(self):
        ok = _Response(json.dumps({"ok": True, "issued": True}).encode())
        with mock.patch.object(invite_bot.urllib.request, "urlopen",
                               side_effect=[_http_error(403), ok]) as urlopen, \
                mock.patch.object(invite_bot.time, "sleep"):
            result = invite_bot.call_registry(self.issue, "someone", "a@gmail.com", "blog")
        self.assertTrue(result["issued"])
        self.assertEqual(urlopen.call_count, 2)

    def test_gives_up_after_three_transient_failures(self):
        with mock.patch.object(invite_bot.urllib.request, "urlopen",
                               side_effect=[_http_error(403)] * 3) as urlopen, \
                mock.patch.object(invite_bot.time, "sleep"):
            result = invite_bot.call_registry(self.issue, "someone", "a@gmail.com", "blog")
        self.assertFalse(result["ok"])
        self.assertIn("403", result["error"])
        self.assertEqual(urlopen.call_count, 3)

    def test_does_not_retry_client_errors(self):
        with mock.patch.object(invite_bot.urllib.request, "urlopen",
                               side_effect=[_http_error(401)]) as urlopen, \
                mock.patch.object(invite_bot.time, "sleep"):
            result = invite_bot.call_registry(self.issue, "someone", "a@gmail.com", "blog")
        self.assertFalse(result["ok"])
        self.assertEqual(urlopen.call_count, 1)


if __name__ == "__main__":
    unittest.main()
