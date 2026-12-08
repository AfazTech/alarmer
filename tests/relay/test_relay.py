import os
from pathlib import Path
import sys
import unittest
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "tools/relays"))
import alarmer_relay as relay


class RelayTest(unittest.TestCase):
    def setUp(self):
        env = patch.dict(os.environ, {"ALARMER_ALLOWED_SENDERS": "noc@example.invalid,+12025550123,42"})
        env.start()
        self.addCleanup(env.stop)

    def test_email_stable_and_plain(self):
        raw = b"Message-ID: <event@example.invalid>\r\nDate: Tue, 8 Dec 2026 10:00:00 +0000\r\nSubject: BGP down\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nRouter down\r\n"
        a = relay.email_envelope(raw, "noc@example.invalid", "alerts@example.invalid")
        b = relay.email_envelope(b"Received: by relay\r\n" + raw, "noc@example.invalid", "alerts@example.invalid")
        self.assertEqual(a, b)
        self.assertEqual(a["subject"], "BGP down")
        with self.assertRaises(relay.RelayError):
            relay.email_envelope(raw, "bad@example.invalid", "alerts@example.invalid")

    def test_sms_normalization(self):
        raw = b'{"message_id":"sms-1","sender":"+12025550123","recipient":"+12025550124","body":"Down","occurred_at":"2026-12-08T10:00:00Z"}'
        self.assertEqual(relay.sms_envelope(raw)["schema_version"], "1.0")
        with self.assertRaises(relay.RelayError):
            relay.sms_envelope(raw.replace(b"2026-12-08T10:00:00Z", b"2026-12-08T10:00:00"))

    def test_bale_checkpoint_only_after_success(self):
        update = {"update_id": 5, "message": {"chat": {"id": 9}, "from": {"id": 42}, "date": 1796724000, "text": "BGP down"}}
        seen = []
        checkpoints = []
        def failure(event):
            raise relay.RelayError("Temporary failure")
        with self.assertRaises(relay.RelayError):
            relay.poll_batch(5, lambda offset: [update], failure, checkpoints.append)
        self.assertEqual(checkpoints, [])
        self.assertEqual(relay.poll_batch(5, lambda offset: [update], seen.append, checkpoints.append), 6)
        self.assertEqual(seen[0]["message_id"], "5")
        self.assertEqual(checkpoints, [6])
        self.assertEqual(relay.poll_batch(6, lambda offset: [update], seen.append, checkpoints.append), 6)
        self.assertEqual(len(seen), 1)

    def test_http_scope_and_auth(self):
        with patch.dict(os.environ, {"ALARMER_RELAY_URL": "https://alarmer.example.invalid/api/v1/inbound/sms/123", "ALARMER_SOURCE_TOKEN": "fixture"}), patch.object(relay, "request_json", return_value={}) as req:
            relay.deliver({"message_id": "1"}, "sms")
            self.assertEqual(req.call_args.args[2], {"Authorization": "Bearer fixture"})
            with self.assertRaises(relay.RelayError):
                relay.deliver({}, "email")

    def test_transport_refuses_cleartext(self):
        with self.assertRaises(relay.RelayError):
            relay.request_json("http://example.invalid", {})
