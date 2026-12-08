#!/usr/bin/env python3
"""Trusted inbound relay. Secrets are environment variables; never logged."""
import argparse
import datetime as dt
import email
import email.policy
import email.utils
import fcntl
import hashlib
import json
import os
from pathlib import Path
import re
import sys
import tempfile
import urllib.error
import urllib.parse
import urllib.request

MAX_INPUT = 256 * 1024
MAX_REPLY = 1024 * 1024


class RelayError(Exception):
    pass


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        raise RelayError("Redirect refused")


def request_json(url, payload, headers=None, timeout=40):
    parts = urllib.parse.urlsplit(url)
    if parts.scheme != "https" or not parts.hostname or parts.username or parts.password or parts.fragment:
        raise RelayError("HTTPS endpoint required")
    opener = urllib.request.build_opener(urllib.request.ProxyHandler({}), NoRedirect())
    req = urllib.request.Request(url, data=json.dumps(payload).encode(),
                                 headers={"Content-Type": "application/json", **(headers or {})})
    try:
        with opener.open(req, timeout=timeout) as response:
            if response.status not in (200, 202):
                raise RelayError("Unexpected response status")
            raw = response.read(MAX_REPLY + 1)
            if len(raw) > MAX_REPLY:
                raise RelayError("Response too large")
            return json.loads(raw)
    except urllib.error.HTTPError as error:
        raise RelayError(f"HTTP {error.code}") from None
    except (OSError, ValueError):
        raise RelayError("Request failed") from None


def deliver(envelope, channel):
    url = os.environ.get("ALARMER_RELAY_URL", "")
    token = os.environ.get("ALARMER_SOURCE_TOKEN", "")
    parts = urllib.parse.urlsplit(url)
    if not re.fullmatch(r"/api/v1/inbound/" + channel + r"/[A-Za-z0-9-]+", parts.path) or parts.query or not token:
        raise RelayError("Invalid source URL or missing source token")
    return request_json(url, envelope, {"Authorization": "Bearer " + token})


def timestamp(value):
    if not isinstance(value, dt.datetime) or value.tzinfo is None:
        raise RelayError("Timezone-aware timestamp required")
    return value.astimezone(dt.timezone.utc).isoformat()


def field(value, limit, label):
    if not isinstance(value, str) or not value.strip() or len(value) > limit:
        raise RelayError("Invalid " + label)
    return value


def envelope(message_id, sender, recipient, body, occurred_at, **optional):
    result = {"schema_version": "1.0", "message_id": field(message_id, 160, "message ID"),
              "sender": field(sender, 255, "sender"), "recipient": field(recipient, 255, "recipient"),
              "body": field(body, 8192, "body"), "occurred_at": timestamp(occurred_at)}
    for key, value in optional.items():
        if value:
            result[key] = field(value, 255, key)
    return result


def allowed(sender):
    values = {v.strip() for v in os.environ.get("ALARMER_ALLOWED_SENDERS", "").split(",") if v.strip()}
    if not values:
        raise RelayError("Sender allowlist required")
    return sender in values


def email_envelope(raw, sender, recipient):
    if not allowed(sender):
        raise RelayError("Sender not allowed")
    msg = email.message_from_bytes(raw, policy=email.policy.default)
    try:
        date = email.utils.parsedate_to_datetime(msg["Date"])
    except (TypeError, ValueError):
        raise RelayError("Valid email Date required") from None
    part = msg.get_body(preferencelist=("plain",))
    if part is None or part.get_content_disposition() == "attachment":
        raise RelayError("Plain text message required")
    body = part.get_content()
    # Ignore mutable transit headers when a stable Message-ID exists.
    identity = str(msg["Message-ID"] or "").strip()
    if not identity:
        raise RelayError("Stable email Message-ID required")
    key = hashlib.sha256((sender + "\0" + recipient + "\0" + identity).encode()).hexdigest()
    return envelope(key, sender, recipient, body, date, subject=str(msg["Subject"] or ""))


def sms_envelope(raw):
    try:
        data = json.loads(raw)
        sender = field(data["sender"], 255, "sender")
        if not allowed(sender):
            raise RelayError("Sender not allowed")
        return envelope(data["message_id"], sender, data["recipient"], data["body"],
                        dt.datetime.fromisoformat(data["occurred_at"].replace("Z", "+00:00")))
    except (TypeError, KeyError, ValueError, AttributeError):
        raise RelayError("Invalid SMS gateway envelope") from None


def bale_envelope(update):
    msg = update.get("message") or update.get("channel_post")
    if not isinstance(msg, dict):
        return None
    body = msg.get("text") or msg.get("caption")
    if not isinstance(body, str) or not body.strip():
        return None
    chat = str(msg["chat"]["id"])
    sender = str((msg.get("from") or msg.get("sender_chat") or {})["id"])
    if not allowed(sender):
        return None
    return envelope(str(update["update_id"]), sender, chat, body,
                    dt.datetime.fromtimestamp(msg["date"], dt.timezone.utc), conversation_id=chat)


def poll_batch(offset, fetch, send, checkpoint):
    updates = fetch(offset)
    if not isinstance(updates, list):
        raise RelayError("Invalid Bale result")
    for update in sorted(updates, key=lambda x: x["update_id"]):
        update_id = update["update_id"]
        if not isinstance(update_id, int) or update_id < 0:
            raise RelayError("Invalid update ID")
        if update_id < offset:
            continue
        event = bale_envelope(update)
        if event is not None:
            send(event)
        # A failed delivery raises before the durable checkpoint is advanced.
        offset = update_id + 1
        checkpoint(offset)
    return offset


def bale_once(state):
    token = os.environ.get("BALE_BOT_TOKEN", "")
    if not re.fullmatch(r"[A-Za-z0-9:_-]{16,256}", token):
        raise RelayError("Missing or invalid Bale bot token")
    # Use one private state directory per bot/source pair; flock prevents overlap.
    state.parent.mkdir(mode=0o700, parents=True, exist_ok=True)
    with open(str(state) + ".lock", "a", encoding="utf-8") as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        offset = int(state.read_text()) if state.exists() else 0
        if offset < 0:
            raise RelayError("Invalid stored offset")

        def fetch(current):
            result = request_json("https://tapi.bale.ai/bot" + token + "/getUpdates",
                                  {"offset": current, "limit": 50, "timeout": 25})
            if not isinstance(result, dict) or result.get("ok") is not True:
                raise RelayError("Bale rejected poll")
            return result.get("result")

        def checkpoint(current):
            with tempfile.NamedTemporaryFile(mode="w", dir=state.parent, delete=False) as tmp:
                tmp.write(str(current))
                tmp.flush()
                os.fsync(tmp.fileno())
                name = tmp.name
            os.replace(name, state)
            directory = os.open(state.parent, os.O_RDONLY)
            try:
                os.fsync(directory)
            finally:
                os.close(directory)

        poll_batch(offset, fetch, lambda event: deliver(event, "bale"), checkpoint)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("channel", choices=["email", "sms", "bale"])
    parser.add_argument("--sender")
    parser.add_argument("--recipient")
    parser.add_argument("--state", type=Path)
    args = parser.parse_args()
    os.umask(0o077)
    try:
        if args.channel == "bale":
            if args.state is None:
                raise RelayError("State file required")
            bale_once(args.state)
        else:
            raw = sys.stdin.buffer.read(MAX_INPUT + 1)
            if len(raw) > MAX_INPUT:
                raise RelayError("Input too large")
            event = email_envelope(raw, args.sender, args.recipient) if args.channel == "email" else sms_envelope(raw)
            deliver(event, args.channel)
        return 0
    except Exception:
        # Never log payloads, secrets, URLs or provider response bodies.
        print("Relay failed; inspect configuration and retry safely.", file=sys.stderr)
        return 75


if __name__ == "__main__":
    sys.exit(main())
