"""Track one store's next İdefix renewal without opening a browser or touching its profile."""
import json
import os
import re
import ssl
import subprocess
import sys
import time
import urllib.request
from pathlib import Path

STARTS = {"fiesta": 1798839588, "vizyona": 1798840997, "terzioglu": 1798840990}
STORE = os.environ.get("OMNIGO_RENEWAL_STORE", "fiesta")
BASE = STARTS[STORE]
SESSION = f"omnigo-idefix-session@{STORE}.service"
MONITOR = f"omnigo-idefix-monitor@{STORE}.service"
READER = f"omnigo-idefix@{STORE}.service"
TIMER = f"omnigo-idefix@{STORE}.timer"
CODES = re.compile(r"watching(-pending)?|watch-unavailable|attempt-started|marker-cleared|seller-(login(-route|-form-unavailable|-pending|-unconfirmed|-limited|-rejected)?|401|403|429|5xx|network|timeout|verification-required|autofill-unavailable)|portal(-receipt-timeout)?|panel-(unavailable|route)|wrong-seller|invalid-report|runtime|unverified|session-latch-unavailable|receipt|scope|profile|credential|config|store|identity|connection")


def events():
    args = ["journalctl", "--since", "@" + str(BASE + 1), "--no-pager", "-o", "json",
            "--output-fields=MESSAGE,_SYSTEMD_UNIT,_SYSTEMD_INVOCATION_ID,UNIT"]
    for unit in (SESSION, MONITOR, READER, TIMER):
        args.extend(["-u", unit])
    with subprocess.Popen(args, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL) as journal:
        for line in journal.stdout:
            item = json.loads(line)
            at = int(item["__REALTIME_TIMESTAMP"]) // 1000000
            msg = item.get("MESSAGE")
            unit = item.get("_SYSTEMD_UNIT")
            invocation = item.get("_SYSTEMD_INVOCATION_ID")
            code = None
            # The manual viewer suspends this store's timer. Other shops share its viewer unit.
            if item.get("UNIT") in (SESSION, MONITOR, TIMER):
                code = "viewer" if item["UNIT"] == TIMER else "boundary"
            elif unit in (SESSION, MONITOR, READER) and isinstance(msg, str):
                if CODES.fullmatch(msg) and (unit == MONITOR or msg not in ("attempt-started", "marker-cleared")):
                    code = msg
                elif unit == READER and re.fullmatch(r'\{"status":"updated","count":[1-9][0-9]*\}', msg):
                    code = "updated"
            if code:
                yield at, code, invocation
        if journal.wait(timeout=8):
            raise RuntimeError("journal")


def outcome(rows, now, healthy):
    # Only the first attempt after this store's verified baseline is in scope.
    last = BASE
    attempt = cleared = viewer = 0
    monitor = None
    issue = None
    for at, code, invocation in rows:
        if at <= BASE:
            continue
        if code in ("boundary", "viewer", "watching", "watching-pending"):
            if code == "viewer":
                viewer = at
            if attempt:
                return "interrupted", at
            if code == "watching-pending":
                return "login", at
        elif code == "attempt-started":
            if attempt or not invocation or at - viewer < 180:
                return "interrupted", at
            attempt, monitor, issue = at, invocation, None
        elif code == "marker-cleared":
            if not attempt or monitor != invocation or not 0 <= at - attempt <= 180 or cleared:
                return "interrupted", at
            cleared = at
        elif code == "updated":
            last = at
            if attempt:
                if issue:
                    return issue
                if cleared and attempt <= cleared <= at <= attempt + 180:
                    return "renewed", at
                return "interrupted", at
            issue = None
        elif code in ("watch-unavailable", "session-latch-unavailable"):
            return "observer", at
        elif code == "seller-verification-required":
            return "verification", at
        elif code in ("profile", "wrong-seller", "seller-autofill-unavailable", "credential", "scope"):
            return "profile", at
        elif code.startswith("seller-login") or code in ("seller-401", "seller-403"):
            issue = issue or ("login", at)
        elif code in ("portal", "portal-receipt-timeout", "receipt"):
            issue = ("receipt", at)
        else:
            issue = issue or ("report", at)
    if attempt and now - attempt <= 195:
        return "waiting", now
    if issue and now - issue[1] > 195:
        return issue
    if attempt:
        return ("receipt" if cleared else "login"), attempt
    if now - last > 2100:
        return "stale", now
    if not healthy and now - last > 1200:
        return "observer", now
    return "waiting", now


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def post(code, at):
    secret = (Path(os.environ["CREDENTIALS_DIRECTORY"]) / "idefix-token").read_text(encoding="ascii").strip()
    if not re.fullmatch("[0-9a-f]{64}", secret):
        raise ValueError("credential")
    payload = {"mode": STORE + "-renewal", "outcome": code, "at": at}
    req = urllib.request.Request("https://yonetim.omnigoglobal.com/api/idefix-panel-worker",
                                 data=json.dumps(payload).encode("ascii"),
                                 headers={"Content-Type": "application/json", "Accept": "application/json",
                                          "X-Omnigo-Idefix": secret})
    client = urllib.request.build_opener(urllib.request.ProxyHandler({}), NoRedirect(),
                                        urllib.request.HTTPSHandler(context=ssl.create_default_context()))
    with client.open(req, timeout=20) as response:
        result = json.loads(response.read(1024))
    if result.get("observed") is not True or type(result.get("closed")) is not bool:
        raise ValueError("ack")
    return result["closed"]


def main():
    try:
        # Only long-running services have invocation links. Detect a missed timer by receipt age.
        healthy = all(Path("/run/systemd/units/invocation:" + unit).is_symlink()
                      for unit in (SESSION, MONITOR))
        history = list(events())
        code, at = outcome(history, int(time.time()), healthy)
    except Exception:
        print("observation-failed", file=sys.stderr)
        return 1
    try:
        if post(code, at):
            (Path(os.environ["STATE_DIRECTORY"]) / "finished").touch(mode=0o600)
            print("watch-finished")
        else:
            print("watch-confirmed")
        return 0
    except Exception:
        print("observation-not-delivered", file=sys.stderr)
        return 1


if __name__ == "__main__":
    sys.exit(main())
