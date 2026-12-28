"""Scenario run against a throwaway Panel with a real Wings. Never point it at a Panel you care about."""
import base64, hashlib, json, os, secrets, signal, sys, time, urllib.parse, urllib.request, ssl
from playwright.sync_api import sync_playwright

BASE = "https://panel.example.test"
ctx = ssl.create_default_context(cafile="/home/claude/clean/tls/cert.pem")
opener = urllib.request.build_opener(urllib.request.ProxyHandler({}), urllib.request.HTTPSHandler(context=ctx))
REDIRECT = "http://127.0.0.1:5555/callback"
passed, failed = [], []


def check(name, ok, info=""):
    (passed if ok else failed).append(name)
    print(("PASS " if ok else "FAIL ") + name + ("" if ok else f"  -> {str(info)[:600]}"), flush=True)


def http(url, data=None, headers=None):
    try:
        r = opener.open(urllib.request.Request(url, data=data, headers=headers or {}), timeout=90)
        return r.status, r.read().decode()
    except urllib.error.HTTPError as e:
        return e.code, e.read().decode()


class Web:
    def __init__(self, p):
        self.b = p.chromium.launch(channel="chrome", args=["--no-proxy-server"])
        self.c = self.b.new_context(ignore_https_errors=True, viewport={"width": 1400, "height": 900}, color_scheme="dark")
        self.page = self.c.new_page()
        self.page.goto(BASE + "/login"); self.page.wait_for_load_state("networkidle")
        self.page.locator("input").first.fill("admin")
        self.page.locator("input[type=password]").fill("Test-only-password-1")  # throwaway local test Panel
        self.page.locator("button[type=submit]").click(); self.page.wait_for_timeout(2500)

    def permissions(self):
        self.page.goto(BASE + "/admin/ai-agents"); self.page.wait_for_load_state("networkidle")
        for box in self.page.locator("input[type=checkbox]").all():
            box.check()
        self.page.get_by_role("button", name="Save settings").click(); self.page.wait_for_timeout(2000)

    def decide(self, approval, decision="approve"):
        self.page.goto(BASE + "/mcp-bridge/approvals")
        token = urllib.parse.unquote(next(c["value"] for c in self.c.cookies() if c["name"] == "XSRF-TOKEN"))
        r = self.c.request.post(f"{BASE}/mcp-bridge/approvals/{approval}", form={"decision": decision}, headers={"X-XSRF-TOKEN": token}, max_redirects=0)
        assert r.status == 302, r.status

    def connect(self, name):
        s, body = http(BASE + "/mcp-bridge/register", json.dumps({"client_name": name, "redirect_uris": [REDIRECT]}).encode(), {"Content-Type": "application/json"})
        client = json.loads(body)["client_id"]
        verifier = secrets.token_urlsafe(48)
        challenge = base64.urlsafe_b64encode(hashlib.sha256(verifier.encode()).digest()).rstrip(b"=").decode()
        url = BASE + "/mcp-bridge/authorize?" + urllib.parse.urlencode({"client_id": client, "redirect_uri": REDIRECT, "response_type": "code", "code_challenge": challenge, "code_challenge_method": "S256", "state": "x"})
        self.page.goto(url); self.page.wait_for_load_state("networkidle")
        for box in self.page.locator("input[type=checkbox]").all():
            box.check()
        seen = []
        self.page.on("request", lambda r: seen.append(r.url) if r.url.startswith(REDIRECT) else None)
        try:
            self.page.get_by_role("button", name="Authorize").click(); self.page.wait_for_timeout(2000)
        except Exception:
            pass
        code = urllib.parse.parse_qs(urllib.parse.urlparse(seen[0]).query)["code"][0]
        s, body = http(BASE + "/mcp-bridge/token", urllib.parse.urlencode({"grant_type": "authorization_code", "code": code, "client_id": client, "redirect_uri": REDIRECT, "code_verifier": verifier}).encode())
        return Agent(json.loads(body)["access_token"])


class Agent:
    def __init__(self, token):
        self.token = token
        self.bytes = 0

    def rpc(self, method, params=None):
        s, body = http(BASE + "/mcp-bridge/mcp", json.dumps({"jsonrpc": "2.0", "id": 1, "method": method, "params": params or {}}).encode(),
                       {"Content-Type": "application/json", "Authorization": "Bearer " + self.token, "Accept": "application/json, text/event-stream"})
        return s, json.loads(body)

    def tools(self):
        return self.rpc("tools/list")[1]["result"]["tools"]

    def call(self, _tool, **args):
        s, out = self.rpc("tools/call", {"name": _tool, "arguments": args})
        if "result" not in out:
            return {"_error": json.dumps(out)}
        text = out["result"]["content"][0]["text"]
        if out["result"]["isError"]:
            return {"_error": text}
        return json.loads(text)

    def change(self, web, _tool, **args):
        asked = self.call(_tool, **args)
        if "approval_id" not in asked:
            return asked
        web.decide(asked["approval_id"])
        out = self.call(_tool, approval_id=asked["approval_id"], **args)
        out["_preview"] = asked["preview"]
        return out


def wait(fn, seconds=90):
    end = time.time() + seconds
    while True:
        value = fn()
        if value or time.time() > end:
            return value
        time.sleep(3)
