#!/usr/bin/env python3
"""End-to-end checks of the access tokens.

Builds the image from the Dockerfile, starts the indexer on a small made-up
library and talks to it over HTTP, the way a console or a browser would.
Needs Docker and Python 3:

    python3 tests/test_auth.py

The same checks run against the image made for Railway (nginx and php-fpm,
railway/Dockerfile) with:

    AUTHTEST_TARGET=railway python3 tests/test_auth.py
"""
import json
import os
import re
import shutil
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
RAILWAY = os.environ.get("AUTHTEST_TARGET", "") == "railway"
IMAGE = "nspindexer-authtest-railway" if RAILWAY else "nspindexer-authtest"
NAME = IMAGE
# Where the application is inside the container, and the port it listens on.
APP = "/app" if RAILWAY else "/var/www/html"
INSIDE_PORT = 8080 if RAILWAY else 80
PORT = int(os.environ.get("AUTHTEST_PORT", "18090"))
BASE = "http://127.0.0.1:%d" % PORT

failed = 0
count = 0


def check(ok, what):
    global failed, count
    count += 1
    if not ok:
        failed += 1
        print("FAILED:", what)


def sh(*args, **kw):
    return subprocess.run(args, capture_output=True, text=True, **kw)


def request(path, method="GET", session=None, body=None, headers=None):
    """Returns (status, headers, body bytes). Never follows redirects."""
    req = urllib.request.Request(BASE + path, method=method, data=body)
    for k, v in (headers or {}).items():
        req.add_header(k, v)
    if session:
        req.add_header("Authorization", "Bearer " + session)

    class NoRedirect(urllib.request.HTTPRedirectHandler):
        def redirect_request(self, *a, **k):
            return None

    opener = urllib.request.build_opener(NoRedirect)
    try:
        with opener.open(req, timeout=60) as r:
            return r.status, r.headers, r.read()
    except urllib.error.HTTPError as e:
        return e.code, e.headers, e.read()


def sign_in(token):
    status, _, body = request("/index.php?auth", "POST", body=json.dumps({"token": token}).encode(),
                              headers={"Content-Type": "application/json"})
    try:
        data = json.loads(body)
    except ValueError:
        data = {}
    return status, data


def tool(work, *args):
    """Runs the token tool the way an administrator would, inside the container image."""
    # The Railway image carries its own copy of the tool; the other one runs
    # the application from a mounted checkout.
    source = [] if RAILWAY else ["-v", ROOT + ":" + APP + ":ro"]
    p = sh("docker", "run", "--rm", "-u", "%d:%d" % (os.getuid(), os.getgid()), *source,
           "-v", work + "/auth:/etc/nspindexer", "-w", APP, "--entrypoint", "php",
           IMAGE, "tools/token.php", "--file", "/etc/nspindexer/tokens.json", "--iterations", "2000", *args)
    return p.returncode, p.stdout + p.stderr


def start(work, env_name="env"):
    sh("docker", "rm", "-f", NAME)
    if RAILWAY:
        # Every kind of PHP message is logged here, so that one the image's
        # own settings would keep quiet still fails the run.
        source = ["-e", "PORT=%d" % INSIDE_PORT, "-v", work + "/strict.ini:/usr/local/etc/php/conf.d/zz-strict.ini:ro"]
    else:
        source = ["-v", ROOT + ":" + APP + ":ro"]
    p = sh("docker", "run", "-d", "--name", NAME, "-p", "127.0.0.1:%d:%d" % (PORT, INSIDE_PORT), *source,
           "-v", work + "/" + env_name + ":" + APP + "/.env:ro",
           "-v", work + "/games:/srv/games:ro",
           "-v", work + "/auth:/etc/nspindexer:ro",
           IMAGE)
    if p.returncode != 0:
        sys.exit("could not start the container: " + p.stderr)
    for _ in range(50):
        try:
            request("/index.php?health")
            return
        except OSError:
            pass
        time.sleep(0.2)
    sys.exit("the server did not come up")


def main():
    dockerfile = ["-f", ROOT + "/railway/Dockerfile"] if RAILWAY else []
    if sh("docker", "build", "-q", "-t", IMAGE, *dockerfile, ROOT).returncode != 0:
        sys.exit("docker build failed")
    work = tempfile.mkdtemp(prefix="nspindexer-authtest-")
    os.chmod(work, 0o755)
    try:
        run(work)
    finally:
        logs = sh("docker", "logs", NAME)
        noise = [l for l in (logs.stdout + logs.stderr).splitlines()
                 if re.search(r"PHP (Warning|Notice|Deprecated|Fatal)", l)]
        check(not noise, "PHP reported problems: %s" % noise[:3])
        sh("docker", "rm", "-f", NAME)
        shutil.rmtree(work, ignore_errors=True)
    print("%d checks, %d failed" % (count, failed))
    sys.exit(1 if failed else 0)


def run(work):
    os.makedirs(work + "/games/Game One/UPDATES")
    os.makedirs(work + "/auth")
    os.makedirs(work + "/outside")
    base = "Game One/Game One [0100AAAABBBB2000][v0].nsp"
    update = "Game One/UPDATES/Game One [0100AAAABBBB2800][v65536].nsp"
    data = {base: os.urandom(3 * 1024 * 1024 + 123), update: os.urandom(70000)}
    for name, content in data.items():
        with open(work + "/games/" + name, "wb") as f:
            f.write(content)
    with open(work + "/games/notes.txt", "w") as f:
        f.write("not a game")
    with open(work + "/outside/secret.nsp", "w") as f:
        f.write("outside the library")

    env = """GAME_DIR="/srv/games"
TOKENS_FILE="/etc/nspindexer/tokens.json"
ALLOWED_EXTENSIONS="nsp,xci,nsz,xcz"
ENABLE_NET_INSTALL=false
CONSOLE_IP_ADDRESS=""
NET_INSTALL_SRC=false
KEY_FILE_PATH=""
MAX_APP_MEMORY="256M"
REGEX_TITLEID="0100[0-9A-F]{12}"
REGEX_TITLEID_BASE="0100[0-9A-F]{8}[02468ACE]000"
REGEX_TITLEID_UPDATE="0100[0-9A-F]{9}800"
CACHE_DIR="/tmp/cache"
"""
    with open(work + "/env", "w") as f:
        f.write(env)
    with open(work + "/env-inside", "w") as f:
        f.write(env.replace('GAME_DIR="/srv/games"', 'GAME_DIR="%s/img"' % APP))
    with open(work + "/strict.ini", "w") as f:
        f.write("error_reporting = E_ALL\n")

    file_url = "/index.php/files/" + urllib.parse.quote(base)
    data_routes = ["?config", "?titles", "?tinfoil", "?DBI", "?metadata", "?thumb=0100AAAABBBB2000",
                   "?banner=0100AAAABBBB2000", "?rename=x.nsp", "?rominfo=x.nsp", "?link=" + urllib.parse.quote(base),
                   "?thumb=", "?netinstall"]

    # ---- no token exists yet: closed, and it says why
    start(work)
    check(request("/index.php?health")[0] == 200, "health must answer without a token")
    status, headers, body = request("/")
    check(status == 200 and b'id="gate"' in body, "the page with the token prompt must load")
    check(b"0100AAAABBBB2000" not in body and b"Game One" not in body, "the page itself must not contain the library")
    for route in data_routes + ["/files/" + urllib.parse.quote(base)]:
        path = route if route.startswith("?") else "/index.php" + route
        status, _, body = request("/index.php" + route if route.startswith("?") else path)
        check(status == 503 and b"No access token is configured" in body, "without tokens %s must answer 503, got %d" % (route, status))
    check(sign_in("nsp_0000000000000000_" + "A" * 43)[0] == 503, "sign-in without any token configured must answer 503")

    # ---- make tokens with the tool
    code, out = tool(work, "list")
    check(code == 0 and "No tokens" in out, "tool list on an empty file: " + out)
    code, out = tool(work, "mint", "Test", "console")
    found = re.search(r"\bnsp_[0-9a-f]{16}_[A-Za-z0-9_-]{43}\b", out)
    check(code == 0 and found, "tool mint must print a token: " + out)
    token = found.group(0)
    key_id = token.split("_")[1]
    code, out = tool(work, "mint", "Second")
    token2 = re.search(r"\bnsp_[0-9a-f]{16}_[A-Za-z0-9_-]{43}\b", out).group(0)
    stored = open(work + "/auth/tokens.json").read()
    check(token.split("_", 2)[2] not in stored and token2.split("_", 2)[2] not in stored, "the tokens file must not contain a secret")
    code, out = tool(work, "list")
    check(code == 0 and key_id in out and "Test console" in out and "active" in out, "tool list must show the token: " + out)
    check(tool(work, "mint")[0] != 0, "mint without a label must fail")
    check(tool(work, "revoke", "ffffffffffffffff")[0] != 0, "revoking an unknown id must fail")

    # ---- without a session everything about the library is refused
    for route in data_routes:
        status, headers, body = request("/index.php" + route)
        check(status == 401 and headers.get("WWW-Authenticate", "").startswith("Bearer"),
              "%s without a session must answer 401, got %d" % (route, status))
        check(b"Game One" not in body and b"0100AAAABBBB2800" not in body, "%s leaked data in its refusal" % route)
    status, _, body = request(file_url)
    check(status == 401 and len(body) < 500, "a file without a session must answer 401, got %d" % status)
    check(request(file_url, "HEAD")[0] == 401, "HEAD on a file without a session must answer 401")
    status, _, body = request("/netinstall.php", "POST", body=b"dstAddr=127.0.0.1&listFiles[]=x.nsp",
                              headers={"Content-Type": "application/x-www-form-urlencoded"})
    check(status == 401, "netinstall.php without a session must answer 401, got %d" % status)

    # ---- the web server gives out nothing but the page's own parts
    for path, want in [("/css/nspindexer.css", 200), ("/js/nspindexer.js", 200), ("/img/favicon.svg", 200),
                       ("/.env", 403), ("/.env.example", 403), ("/.git/config", 403), ("/lib/Auth.php", 403),
                       ("/tools/token.php", 403), ("/README.md", 403), ("/docker-compose.yml", 403),
                       ("/tests/test_auth.py", 403), ("/config.default.php", 403)]:
        status = request(path)[0]
        check(status == want, "%s must answer %d, got %d" % (path, want, status))

    # ---- signing in
    check(request("/index.php?auth")[0] == 405, "GET ?auth must be refused")
    bad = [token[:-1] + ("A" if token[-1] != "A" else "B"),              # wrong secret
           "nsp_ffffffffffffffff_" + token.split("_", 2)[2],              # unknown key id
           "asb_" + token[4:], "nsp_" + key_id, "", "x" * 3000]           # malformed
    for attempt in bad[:3]:
        status, answer = sign_in(attempt)
        check(status == 401 and answer.get("error") == "Invalid token." and "session" not in answer,
              "a bad token must answer 401 'Invalid token.', got %d %s" % (status, answer))
    status, answer = sign_in(token)
    check(status == 200 and answer.get("session") and answer.get("label") == "Test console", "sign-in failed: %d %s" % (status, answer))
    session = answer.get("session", "")
    check(abs(answer.get("expires", 0) - time.time() - 12 * 3600) < 120, "a session must last 12 hours")
    check(token.split("_", 2)[2] not in session, "the session must not contain the secret")
    status, answer = sign_in("  " + token2 + "\n")
    check(status == 200, "a token pasted with blanks around it must work")
    session2 = answer.get("session", "")

    # the sixth attempt within a minute from one address is refused before any work
    status, answer = sign_in(bad[0])
    check(status == 429, "the sixth attempt in a minute must answer 429, got %d" % status)
    check(sign_in(token)[0] == 429, "while limited even the right token must wait")

    # ---- with a session
    status, _, body = request("/index.php?config", session=session)
    config = json.loads(body) if status == 200 else {}
    check(config.get("contentUrl") == "/index.php/files" and config.get("enableRename") is False, "config: %s" % config)
    status, _, body = request("/index.php?titles", session=session)
    titles = json.loads(body) if status == 200 else {}
    game = titles.get("titles", {}).get("0100AAAABBBB2000", {})
    check(game.get("path") == base and game.get("size_real") == len(data[base]), "titles: %s" % str(titles)[:300])
    check(list(game.get("updates", {}).keys()) == ["65536"], "titles must list the update")
    status, _, body = request("/index.php?tinfoil", session=session)
    listing = json.loads(body) if status == 200 else {}
    check(listing.get("total") == 2, "tinfoil listing: %s" % str(listing)[:200])
    status, _, body = request("/index.php?DBI", session=session)
    check(status == 200 and body.decode().count("/index.php/files/") == 2, "DBI listing")
    status, _, body = request("/index.php?rename=" + urllib.parse.quote(base), session=session)
    check(status == 403 and os.path.exists(work + "/games/" + base), "rename must be refused: tokens only read")
    check(request("/index.php?thumb=", session=session)[0] == 400, "an empty request must answer 400")
    status, _, body = request("/netinstall.php", "POST", session=session, body=b"dstAddr=127.0.0.1&listFiles[]=x.nsp",
                              headers={"Content-Type": "application/x-www-form-urlencoded"})
    check(status == 403 and b"switched off" in body, "net install is off in this setup: %d %s" % (status, body[:80]))

    # ---- files through the session
    content = data[base]
    size = len(content)
    status, headers, body = request(file_url, session=session)
    check(status == 200 and body == content and headers.get("Accept-Ranges") == "bytes", "whole file with a session")
    status, headers, body = request(file_url, "HEAD", session=session)
    check(status == 200 and int(headers.get("Content-Length", -1)) == size and body == b"", "HEAD on a file")
    for spec, first, last in [("0-15", 0, 15), ("1000-1999", 1000, 1999), ("%d-" % (size - 100), size - 100, size - 1),
                              ("-4096", size - 4096, size - 1), ("100-%d" % (size + 50), 100, size - 1), ("0-0", 0, 0)]:
        status, headers, body = request(file_url, session=session, headers={"Range": "bytes=" + spec})
        check(status == 206 and body == content[first:last + 1]
              and headers.get("Content-Range") == "bytes %d-%d/%d" % (first, last, size), "range %s: got %d" % (spec, status))
    for spec in ["%d-" % size, "5-2", "abc", "0-1,5-6", "-0"]:
        status, headers, _ = request(file_url, session=session, headers={"Range": "bytes=" + spec})
        check(status == 416 and headers.get("Content-Range") == "bytes */%d" % size, "range %s must answer 416, got %d" % (spec, status))
    for path in ["/index.php/files/notes.txt", "/index.php/files/missing.nsp",
                 "/index.php/files/..%2Foutside/secret.nsp", "/index.php/files/Game%20One//x.nsp"]:
        status, _, body = request(path, session=session)
        # nginx resolves the ".." itself, which takes the request out of
        # /index.php/files/ and into what it refuses outright.
        want = (403, 404) if RAILWAY and ".." in path else (404,)
        check(status in want and b"root:" not in body and b"outside" not in body, "%s must answer 404, got %d" % (path, status))

    # ---- signed links, for a browser download
    status, _, body = request("/index.php?link=" + urllib.parse.quote(update), session=session)
    link = json.loads(body).get("url", "") if status == 200 else ""
    check(link.startswith("/index.php/files/") and "signature=" in link, "link: %d %s" % (status, link))
    status, _, body = request(link)
    check(status == 200 and body == data[update], "a signed link must work without a session")
    status, _, body = request(link, headers={"Range": "bytes=10-19"})
    check(status == 206 and body == data[update][10:20], "a signed link must serve ranges")
    check(request(link[:-1] + ("A" if link[-1] != "A" else "B"))[0] == 401, "a changed signature must be refused")
    check(request(link.replace(urllib.parse.quote(update), urllib.parse.quote(base)))[0] == 401, "a link must not open another file")
    later = re.sub(r"expires=\d+", "expires=%d" % (time.time() + 10 ** 6), link)
    check(request(later)[0] == 401, "a link's expiry must not be changeable")
    check(request("/index.php?link=notes.txt", session=session)[0] == 404, "no link for a file that is not a game")
    check(request("/index.php?titles" + "&" + link.split("?")[1])[0] == 401, "a file signature must not open other requests")

    # ---- sessions that are not ours
    payload, mac = session.split(".")
    forged = payload[:-2] + ("AA" if payload[-2:] != "AA" else "BB") + "." + mac
    for bad_session in [forged, payload + "." + mac[:-1] + ("A" if mac[-1] != "A" else "B"), "abc", payload, token]:
        check(request("/index.php?titles", session=bad_session)[0] == 401, "a forged session must be refused")
    check(request("/index.php?titles", headers={"Authorization": "Basic " + session})[0] == 401, "only Bearer is accepted")

    # ---- revoking takes effect on the next request
    code, out = tool(work, "revoke", key_id, "lost", "console")
    check(code == 0, "tool revoke: " + out)
    check(request("/index.php?titles", session=session)[0] == 401, "a revoked token's session must stop working at once")
    check(request(file_url, session=session)[0] == 401, "a revoked token's session must not download")
    check(request("/index.php?titles", session=session2)[0] == 200, "another token's session must keep working")
    code, out = tool(work, "list")
    check("revoked" in out and "lost console" in out, "tool list must show the revocation: " + out)

    # ---- restarting the server ends sessions (the signing key is not kept) and the attempt count
    start(work)
    check(request("/index.php?titles", session=session2)[0] == 401, "a restart must end the sessions")
    check(request(link)[0] == 401, "a restart must end signed links")
    status, answer = sign_in(token)
    check(status == 401 and answer.get("error") == "Invalid token.", "a revoked token must be refused like a wrong one: %d %s" % (status, answer))
    status, answer = sign_in(token2)
    check(status == 200, "the other token must still sign in after the restart")
    code, out = tool(work, "remove", token2.split("_")[1])
    check(code == 0 and request("/index.php?titles", session=answer.get("session"))[0] in (401, 503),
          "removing a token must end its session")

    # ---- a library inside the web root is refused outright
    start(work, "env-inside")
    check(request("/index.php?health")[0] == 500, "a server that refuses to serve must not report itself healthy")
    status, _, body = request("/index.php?config")
    check(status == 500 and b"GAME_DIR points inside the web root" in body, "GAME_DIR inside the web root: %d %s" % (status, body[:120]))

    # ---- a damaged tokens file must not open the door
    with open(work + "/auth/tokens.json", "w") as f:
        f.write("{not json")
    start(work)
    status, _, body = request("/index.php?titles")
    check(status == 500 and b"Game One" not in body, "a damaged tokens file must answer 500, got %d" % status)

    # ---- a required setting is missing: the visitor is told only that the
    # application cannot run, and the log says which setting it is
    variants = [("env-nokeys", env + 'STORAGE_NAME="some-bucket"\n', "AWS_ACCESS_KEY_ID, AWS_SECRET_ACCESS_KEY, AWS_REGION"),
                ("env-nolibrary", env.replace('GAME_DIR="/srv/games"\n', ""), "STORAGE_NAME (or GAME_DIR)")]
    if not RAILWAY:
        # The Railway image sets this one itself.
        variants.append(("env-notokens", env.replace('TOKENS_FILE="/etc/nspindexer/tokens.json"\n', ""), "TOKENS_FILE"))
    sentence = "An error occurred trying to run the app. Contact the administrator."
    for name, text, missing in variants:
        with open(work + "/" + name, "w") as f:
            f.write(text)
        start(work, name)
        check(request("/index.php?health")[0] == 200, "%s: the server is up, so health must answer" % name)
        status, headers, body = request("/")
        check(status == 500 and headers.get("Content-Type", "").startswith("text/html"), "%s: the page must answer 500, got %d" % (name, status))
        check(b"An error occurred trying to run the app." in body and b"Contact the administrator." in body
              and b"<svg" in body and b'role="alert"' in body, "%s: the page must show the error" % name)
        check(b'id="gate"' not in body and b"<script" not in body, "%s: the error page must not carry the application" % name)
        for word in [b"AWS_", b"STORAGE_NAME", b"GAME_DIR", b"TOKENS_FILE", b"some-bucket"]:
            check(word not in body, "%s: the error page must not say what is missing (%s)" % (name, word.decode()))
        for path in ["/index.php?titles", "/index.php?config", file_url, "/netinstall.php"]:
            status, headers, body = request(path)
            answer = json.loads(body) if headers.get("Content-Type", "").startswith("application/json") else {}
            check(status == 500 and answer == {"error": sentence}, "%s: %s must answer 500 with the error, got %d %s" % (name, path, status, body[:80]))
        status, answer = sign_in("nsp_0000000000000000_" + "A" * 43)
        check(status == 500 and answer == {"error": sentence}, "%s: sign-in must answer 500, got %d" % (name, status))
        logs = sh("docker", "logs", NAME)
        check("missing required settings: " + missing in logs.stdout + logs.stderr,
              "%s: the log must name the missing settings (%s)" % (name, missing))


if __name__ == "__main__":
    main()
