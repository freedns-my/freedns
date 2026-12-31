#!/usr/bin/env python3
"""freedns.my - the invitation bot that runs on GitHub Actions.

It reads the issue form, checks it against the rules below, labels the issue, and - only when every check
passes - asks freedns.my for a single-use code. The code itself is mailed to the requestor by the site, so
it never appears in the issue, in a comment or in this log.

Rules
  * the GitHub handle in the form must equal the account that opened the issue
  * that account must be at least MIN_ACCOUNT_DAYS old
  * that account must have starred this repository
  * an issue whose content is an invitation request but whose title misses the [invite] prefix gets
    the prefix added automatically, followed by a short comment telling the requester
  * the address must be a mainstream mailbox; domains of our own (@freedns.my) are allowed too
  * temp-mail domains are refused outright
  * the purpose must be long enough, free of filler, and mention something concrete
  * both consent boxes are required
Anything that is merely unclear (a very short but real-sounding purpose) becomes "needs-review" instead of
"issue-error", so a human decides rather than the bot rejecting it.
"""

import hashlib
import hmac
import json
import os
import re
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
from datetime import datetime, timezone

API = "https://api.github.com"
REPO = os.environ.get("GITHUB_REPOSITORY", "")
TOKEN = os.environ.get("GITHUB_TOKEN", "")
EVENT = os.environ.get("GITHUB_EVENT_PATH", "")
BOT_SECRET = os.environ.get("FREEDNS_BOT_SECRET", "")
BOT_ENDPOINT = os.environ.get("FREEDNS_BOT_ENDPOINT", "https://freedns.my/api/invite-bot.php")

LABEL_OK = "issue-approved"
LABEL_BAD = "issue-error"
LABEL_HUMAN = "needs-review"

MIN_ACCOUNT_DAYS = 30
MIN_PURPOSE_CHARS = 30
MAX_PURPOSE_CHARS = 1200

# Mainstream mailboxes only. Custom domains are refused on purpose - a domain that does not exist yet is a
# classic way to get a code that cannot be traced back to anybody.
ALLOWED_DOMAINS = {
    # international
    "gmail.com", "googlemail.com", "outlook.com", "hotmail.com", "live.com", "live.cn", "msn.com",
    "icloud.com", "me.com", "mac.com", "yahoo.com", "yahoo.co.jp", "ymail.com",
    "proton.me", "protonmail.com", "pm.me", "gmx.com", "gmx.net", "mail.com", "zoho.com",
    "fastmail.com", "aol.com", "tutanota.com", "tuta.io",
    # China
    "qq.com", "foxmail.com", "163.com", "126.com", "yeah.net", "sina.com", "sina.cn",
    "sohu.com", "139.com", "189.cn", "aliyun.com", "chinaren.com", "vip.163.com", "vip.qq.com",
    # our own service
    "freedns.my",
}

TEMP_DOMAIN_PATTERNS = [
    r"mailinator\.", r"guerrillamail\.", r"10minutemail\.", r"temp-?mail", r"yopmail\.",
    r"trashmail\.", r"sharklasers\.", r"getnada\.", r"dispostable\.", r"throwawaymail\.",
    r"dropmail\.", r"mailnesia\.", r"maildrop\.", r"tempmail", r"fakeinbox", r"mytemp\.email",
    r"spam4\.me", r"tempail\.", r"mohmal\.", r"emailondeck\.", r"burnermail\.", r"tempr\.email",
    r"moakt\.", r"inboxkitten\.", r"1secmail\.", r"www\.?temp", r"linshiyouxiang", r"24mail\.",
]

FILLER = re.compile(r"^(?:a|an|the|test|testing|asdf+|qwer+|123+|abc+|none|n/?a|no|nothing|why|idk|"
                    r"哈哈+|测试+|随便+|无|没有|没什么|随便写写|凑字数)[\s.!。！?？]*$", re.I)

PURPOSE_HINTS = [
    "blog", "site", "website", "homepage", "server", "vps", "nas", "home lab", "homelab", "docker",
    "record", "dns", "subdomain", "domain", "project", "portfolio", "learn", "study",
    "test", "demo", "api", "panel", "monitor", "uptime", "blogging", "docs", "wiki", "nextcloud",
    "博客", "个人网站", "网站", "站点", "服务器", "家庭", "内网", "解析", "记录", "子域", "域名", "项目", "学习", "测试", "演示", "接口", "面板", "监控", "备份", "导航", "图床", "建站",
]

BOT_MARKER_PREFIX = "<!-- freedns-invite-bot sha="
BOT_MARKER = BOT_MARKER_PREFIX + "-->"

# A maintainer can wave a request through by putting this label on it: the checks are skipped, the code is
# still created and mailed. Case and spaces do not matter ("pass tomorrow", "Pass-Tomorrow").
BYPASS_LABELS = {"pass", "passed", "pass tomorrow", "pass-tomorrow", "pass_to_tomorrow"}

INVITE_TITLE_PREFIX = "[invite] "

# What an invitation-request issue looks like when the title prefix is missing. The issue form writes
# these headings; supporting the Chinese headings matters for manually written requests too.
INVITE_FORM_PATTERNS = [
    ("email", r"e-?mail\s+address|e-?mail\s*地址|电子邮箱|邮箱地址|邮箱"),
    ("handle", r"github\s+handle|github\s*用户名|github\s*账号|github\s*帐号|github\s*(?:id|name|名称)"),
    ("purpose", r"what\s+do\s+you\s+want\s+to\s+use|用途|申请理由|申请原因|想用来|想做什么"),
    ("consent", r"privacy\s+and\s+terms|i\s+have\s+read\s+and\s+accept\s+the\s+terms|隐私.{0,8}条款|条款.{0,8}隐私"),
    ("star", r"repository\s+star|i\s+have\s+starred|给.{0,12}仓库.{0,8}star|已.{0,8}star|star.{0,8}仓库"),
    ("confirm", r"confirmation|i\s+understand\s+that\s+the\s+code\s+works\s+once|确认.{0,10}邀请码|邀请码.{0,10}一次性"),
]

INVITE_TERMS = re.compile(
    r"邀请码|邀请申请|申请邀请|求邀请|邀请注册|邀请链接|"
    r"\binvitation\s+(?:code|request|link)s?\b|"
    r"\binvite\s+(?:code|request|link)s?\b|"
    r"\bplease\s+invite\b",
    re.I,
)

INVITE_REQUEST_CUE = re.compile(
    r"申请|求|需要|想要|想用|想申请|领取|获取|给我|发我|麻烦|请给|来个|求个|"
    r"\b(?:please|apply|applying|request|requesting|need|needs|want|wants|get|getting|send|give|"
    r"looking\s+for|asking\s+for)\b",
    re.I,
)

EMAIL_PATTERN = re.compile(r"[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}")

# Questions and "it does not work" reports mention invitation codes without being requests.
INVITE_SUPPORT_QUESTION = re.compile(
    r"\bhow\s+(?:do|can|to)\b|\bwhy\s+(?:can|do|is|does)\b|\bwhere\s+(?:can|do|is)\b|"
    r"怎么|如何|为什么|哪里|能不能|可以吗|收不到|没收到|无法使用|不能用|not\s+working|doesn'?t\s+work",
    re.I,
)

AUTO_TITLE_NOTE = (
    "### Title updated\n\n"
    "This issue was recognised as an invitation request, but its title did not start with `[invite]`. "
    "The prefix was added automatically so the request can be processed.\n\n"
    "这个 Issue 是邀请码申请，但标题没有以 `[invite]` 开头；已自动补上，接下来会按邀请流程处理。\n"
)


def label_names(issue) -> set:
    """Normalised label names; a label's case, hyphen and underscore do not matter."""
    return {
        (label.get("name") or "").strip().lower().replace("_", " ").replace("-", " ")
        for label in (issue.get("labels") or [])
    }


def is_invite_title(title: str) -> bool:
    return str(title or "").lstrip().lower().startswith("[invite]")


def invite_form_body(body: str) -> bool:
    """True when the body carries enough of the invitation issue form to be recognisable."""
    text = str(body or "")
    if not text.strip():
        return False
    hits = {name for name, pattern in INVITE_FORM_PATTERNS if re.search(pattern, text, re.I)}

    # The form always asks for the e-mail address and for the GitHub handle and/or the purpose.
    # Three independent markers also identify a partially filled/customised form.
    return ("email" in hits and bool(hits & {"handle", "purpose"})) or len(hits) >= 3


def looks_like_invite_issue(issue) -> bool:
    """True for invitation requests, with or without the [invite] prefix in the title."""
    title = str(issue.get("title") or "")
    if is_invite_title(title):
        return True

    labels = label_names(issue)
    if "invitation" in labels:
        return True

    body = str(issue.get("body") or "")
    if invite_form_body(body):
        return True

    # Hand-written requests: an invitation phrase plus a request cue (or a bypass label) is enough.
    text = title + "\n" + body
    if not INVITE_TERMS.search(text):
        return False
    bypass_names = {b.replace("-", " ").replace("_", " ") for b in BYPASS_LABELS}
    if labels & bypass_names:
        return True
    if INVITE_SUPPORT_QUESTION.search(text) and not EMAIL_PATTERN.search(text):
        return False

    return bool(INVITE_REQUEST_CUE.search(text))


def api(method: str, path: str, payload=None):
    data = None if payload is None else json.dumps(payload).encode()
    req = urllib.request.Request(API + path, data=data, method=method)
    req.add_header("Accept", "application/vnd.github+json")
    req.add_header("X-GitHub-Api-Version", "2022-11-28")
    req.add_header("User-Agent", "freedns-invite-bot")
    if TOKEN:
        req.add_header("Authorization", "Bearer " + TOKEN)
    try:
        with urllib.request.urlopen(req, timeout=25) as resp:
            body = resp.read().decode("utf-8", "replace")
            return resp.status, (json.loads(body) if body.strip().startswith(("{", "[")) else body)
    except urllib.error.HTTPError as exc:
        body = exc.read().decode("utf-8", "replace")
        print("API %s %s -> %s %s" % (method, path, exc.code, body[:300]))
        return exc.code, body
    except Exception as exc:  # noqa: BLE001
        print("API %s %s failed: %r" % (method, path, exc))
        return 0, ""


def section(body: str, heading_patterns) -> str:
    """Return the text of a form section, given one or more alternative heading patterns."""
    lines = body.splitlines()
    for idx, line in enumerate(lines):
        if any(re.search(p, line, re.I) for p in heading_patterns):
            out = []
            for follow in lines[idx + 1:]:
                if follow.startswith("### ") or follow.startswith("###"):
                    break
                out.append(follow)
            return "\n".join(out).strip()
    return ""


def normalise_email(value: str) -> str:
    value = value.strip().strip("<>").strip()
    match = re.search(r"[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}", value)
    return match.group(0).lower() if match else ""


def email_problem(email: str):
    if not email:
        return "no e-mail address was found in the form"
    domain = email.rsplit("@", 1)[-1]
    if any(re.search(p, domain.strip(), re.I) for p in TEMP_DOMAIN_PATTERNS):
        return "that is a temporary mailbox"
    if domain not in ALLOWED_DOMAINS:
        return "the address must be a mainstream mailbox, or @freedns.my (custom domains are not accepted)"
    return None


def purpose_problem(purpose: str):
    text = re.sub(r"\s+", " ", purpose).strip()
    if len(text) < 8:
        return "error", "the purpose is empty"
    if FILLER.match(text):
        return "error", "the purpose is filler, not a description"
    if len(text) < MIN_PURPOSE_CHARS:
        return "review", "the purpose is too short to judge"
    if len(text) > MAX_PURPOSE_CHARS:
        return "error", "the purpose is unreadably long"
    if not any(h in text.lower() for h in PURPOSE_HINTS):
        return "review", "the purpose does not mention anything the registry can recognise"
    return None, ""


def body_hash(body: str) -> str:
    """A short fingerprint of the form text: an edit changes it, a label does not."""
    return hashlib.sha256((body or "").encode("utf-8")).hexdigest()[:12]


def ensure_invite_title(issue) -> bool:
    """Add the [invite] prefix when the content is an invitation request; tell the requester once.

    Returns True when the title was changed. The comment deliberately does not contain the bot's
    verdict marker, so last_verdict() never mistakes it for a verdict.
    """
    number = int(issue.get("number") or 0)
    title = str(issue.get("title") or "").strip()
    if number <= 0 or is_invite_title(title) or not looks_like_invite_issue(issue):
        return False

    new_title = (INVITE_TITLE_PREFIX + title).strip() if title else INVITE_TITLE_PREFIX.strip()
    status, _ = api("PATCH", "/repos/%s/issues/%s" % (REPO, number), {"title": new_title})
    if status not in (200, 201):
        print("could not add the [invite] prefix to #%s (HTTP %s)" % (number, status))
        return False

    issue["title"] = new_title
    print("title fixed: %s" % new_title)
    cstatus, _ = api("POST", "/repos/%s/issues/%s/comments" % (REPO, number), {"body": AUTO_TITLE_NOTE})
    if cstatus not in (200, 201):
        print("title fixed, but the notice comment failed (HTTP %s)" % cstatus)

    return True


def _user_starred(login: str):
    """True / False / None from the account's public starred-repositories list."""
    wanted = REPO.lower()
    for page in range(1, 11):
        status, rows = api("GET", "/users/%s/starred?per_page=100&page=%d" % (login, page))
        if status != 200 or not isinstance(rows, list):
            print("star check: /users/%s/starred answered %s on page %d" % (login, status, page))
            return None
        for item in rows:
            if str(item.get("full_name") or "").lower() == wanted:
                return True
        if len(rows) < 100:
            return False
    return None


def _repo_stargazers_has(login: str):
    """True / False / None from the repository's stargazer list.

    The repository stargazer REST endpoint is limited to repository admins/collaborators since
    July 2026: the Actions GITHUB_TOKEN gets 403 there.  A separate read token (STAR_READ_TOKEN,
    classic PAT with public_repo) is used when present.  Without it, try GraphQL, which works for
    some installation tokens but not all; when neither is available the caller sends the request to
    human review rather than rejecting a real star.
    """
    wanted = login.lower()
    read_token = (os.environ.get("STAR_READ_TOKEN") or "").strip()
    if read_token and "/" in REPO:
        for page in range(1, 41):
            url = API + "/repos/%s/stargazers?per_page=100&page=%d" % (REPO, page)
            req = urllib.request.Request(url, method="GET")
            req.add_header("Accept", "application/vnd.github+json")
            req.add_header("X-GitHub-Api-Version", "2022-11-28")
            req.add_header("User-Agent", "freedns-invite-bot")
            req.add_header("Authorization", "Bearer " + read_token)
            try:
                with urllib.request.urlopen(req, timeout=25) as resp:
                    rows = json.loads(resp.read().decode("utf-8", "replace"))
            except urllib.error.HTTPError as exc:
                print("star check: REST stargazers answered %s on page %d" % (exc.code, page))
                return None
            except Exception as exc:  # noqa: BLE001
                print("star check: REST stargazers failed: %r" % (exc,))
                return None
            if not isinstance(rows, list):
                return None
            for item in rows:
                if str(item.get("login") or "").lower() == wanted:
                    return True
            if len(rows) < 100:
                return False
        return None

    if "/" not in REPO:
        return None
    owner, name = REPO.split("/", 1)
    query = (
        "query($owner:String!,$name:String!,$cursor:String){"
        "repository(owner:$owner,name:$name){stargazers(first:100,after:$cursor){"
        "pageInfo{hasNextPage endCursor} nodes{login}}}}"
    )
    cursor = None
    for page in range(1, 41):
        payload = json.dumps({"query": query, "variables": {
            "owner": owner, "name": name, "cursor": cursor}}).encode()
        req = urllib.request.Request(API + "/graphql", data=payload, method="POST")
        req.add_header("Accept", "application/vnd.github+json")
        req.add_header("X-GitHub-Api-Version", "2022-11-28")
        req.add_header("User-Agent", "freedns-invite-bot")
        if TOKEN:
            req.add_header("Authorization", "Bearer " + TOKEN)
        try:
            with urllib.request.urlopen(req, timeout=25) as resp:
                data = json.loads(resp.read().decode("utf-8", "replace"))
        except urllib.error.HTTPError as exc:
            print("star check: graphql stargazers answered %s on page %d" % (exc.code, page))
            return None
        except Exception as exc:  # noqa: BLE001
            print("star check: graphql stargazers failed: %r" % (exc,))
            return None
        if not isinstance(data, dict) or data.get("errors"):
            print("star check: graphql stargazers error: %s" % (str(data.get("errors") if isinstance(data, dict) else data)[:300],))
            return None
        conn = (((data.get("data") or {}).get("repository") or {}).get("stargazers") or {})
        nodes = conn.get("nodes") or []
        for item in nodes:
            if str((item or {}).get("login") or "").lower() == wanted:
                return True
        page_info = conn.get("pageInfo") or {}
        if not page_info.get("hasNextPage"):
            return False
        cursor = page_info.get("endCursor")
        if not cursor:
            return None
    return None


def has_starred(login: str):
    """True when the account has starred this repository, False when it has not, None when unknown.

    /repos/{repo}/starred/{login} is NOT a GitHub REST endpoint (it always answered 404, which the
    previous version read as "not starred").  Check the account's public starred list first, then the
    repository's stargazer list as the fallback for accounts whose starred list is not public or is
    longer than 1.000 entries.  A complete negative answer from either list is authoritative; if both
    calls fail, return None so the request goes to human review instead of being rejected.
    """
    from_user = _user_starred(login)
    if from_user is True:
        return True
    from_repo = _repo_stargazers_has(login)
    if from_repo is True:
        return True
    if from_user is False and from_repo is False:
        return False
    if from_user is False and from_repo is None:
        # A complete public star list with no match is a negative answer; if the user's profile hides
        # stars, the stargazer fallback is the only way to be certain, so prefer review over rejection.
        return None
    return None


def last_verdict(number: int):
    """(fingerprint, comment text) of the newest verdict, or ("", "") when there is none yet.

    The comments endpoint returns oldest first by default, so ask for newest first explicitly:
    taking the first match of the default order reads the OLDEST verdict, and a later verdict
    (for example "approved, but the code could not be sent") would never be seen.
    """
    path = "/repos/%s/issues/%s/comments?per_page=100&sort=created&direction=desc" % (REPO, number)
    for comment in api("GET", path)[1] or []:
        text = comment.get("body") or ""
        if "freedns-invite-bot" not in text:
            continue
        match = re.search(r"freedns-invite-bot sha=([0-9a-f]{6,40})", text)
        return (match.group(1) if match else "old"), text
    return "", ""


def last_checked_hash(number: int) -> str:
    """The fingerprint stored in the newest verdict comment, or "" when there is none yet."""
    return last_verdict(number)[0]


def retryable_verdict(text: str) -> bool:
    """True when the newest verdict may be re-checked on a plain comment, text unchanged.

    Two verdicts depend on something outside the form text: the missing star (starring is not
    an issue event, so the requester comments to trigger a re-check) and a failed code delivery
    (the registry call can fail transiently, e.g. an edge 403 that never reaches the site).
    De-duplicating those by text hash would strand an approved request until somebody edits
    the issue or a maintainer waves it through, so both stay retryable by commenting.
    """
    return "has not starred" in text or "the code could not be sent" in text


def load_event_issue():
    """The issue of the event that started the run, or None when this is not an issue event."""
    if not EVENT or not os.path.exists(EVENT):
        return None
    with open(EVENT, encoding="utf-8") as fh:
        event = json.load(fh)

    # issue_comment events include the bot's own verdict comments.  The bot adding a comment would
    # otherwise trigger itself again; ignore every comment from a Bot account.
    comment = event.get("comment") or {}
    if comment:
        actor = comment.get("user") or {}
        login = str(actor.get("login") or "")
        if actor.get("type") == "Bot" or login.endswith("[bot]"):
            print("comment is from a bot (%s); ignoring" % login)
            return None

    issue = event.get("issue") or None
    if issue and issue.get("pull_request"):
        print("event belongs to a pull request; ignoring")
        return None
    if issue and not looks_like_invite_issue(issue):
        print("event is not an invitation issue; ignoring")
        return None

    return issue


def list_bypass_issues():
    """Every open issue that carries a bypass label - used by the manual sweep."""
    out = []
    page = 1
    while page <= 10:
        status, batch = api("GET", "/repos/%s/issues?state=open&per_page=100&page=%d" % (REPO, page))
        if status != 200 or not isinstance(batch, list):
            break
        for item in batch:
            if item.get("pull_request"):
                continue
            names = {(l.get("name") or "").strip().lower().replace("_", " ").replace("-", " ")
                     for l in (item.get("labels") or [])}
            if names & {b.replace("-", " ").replace("_", " ") for b in BYPASS_LABELS}:
                out.append(item)
        if len(batch) < 100:
            break
        page += 1
    return out


def process_issue(issue, force: bool = False) -> int:
    number = int(issue.get("number") or 0)
    body = issue.get("body") or ""
    author = (issue.get("user") or {}).get("login", "")
    if number <= 0 or not author:
        print("not an issue event")
        return 0

    print("issue #%s by %s" % (number, author))
    if not force and not looks_like_invite_issue(issue):
        print("content is not an invitation request; ignoring")
        return 0

    # The event may be the opened/edited/commented issue that still misses the prefix.  Fix the title
    # and tell the requester before the normal checks; processing continues in this same run because
    # changes made with GITHUB_TOKEN do not start another workflow run.
    ensure_invite_title(issue)

    labels = {(l.get("name") or "").strip().lower().replace("_", " ").replace("-", " ")
              for l in (issue.get("labels") or [])}
    bypass = bool(labels & {b.replace("-", " ").replace("_", " ") for b in BYPASS_LABELS})
    print("labels: %s%s" % (", ".join(sorted(labels)) or "(none)", "  <-- PASS TOMORROW" if bypass else ""))

    # "Already checked" now means "checked for this exact text". Editing the form changes the hash, so a
    # corrected request is checked again instead of being ignored; a label change does not, so the bot cannot
    # start a loop with itself by editing its own labels.
    fingerprint = body_hash(body)
    previous, previous_text = last_verdict(number)
    # Starring the repository is not an issue event, and a failed code delivery is not fixed by
    # editing the form either, so both verdicts have to be checked again even though the text did
    # not change: the person was told to comment, and commenting is what triggers this run.
    retryable = retryable_verdict(previous_text)
    print("text hash: %s (last verdict: %s)%s%s" % (
        fingerprint, previous or "none", "  forced" if force else "",
        "  re-check: retryable verdict" if retryable else ""))

    if not force and not bypass and previous == fingerprint and not retryable:
        if LABEL_OK.lower() in labels:
            print("already approved for this text; nothing to do")
        else:
            print("this exact text was already checked; waiting for an edit")
        return 0

    problems = []       # hard errors -> issue-error
    questions = []      # unclear -> needs-review
    facts = []

    # ---- 1. the handle in the form must be the account that opened the issue
    typed = section(body, [r"github\s*handle", r"github\s*用户名"])
    typed_handle = typed.strip().lstrip("@").split()[0] if typed.strip() else ""
    if not typed_handle:
        problems.append("the GitHub handle field is empty")
    elif typed_handle.lower() != author.lower():
        problems.append("the handle in the form (%s) is not the account that opened the issue (%s)"
                        % (typed_handle, author))
    facts.append("handle: %s" % author)

    # ---- 2. the account must not be brand new
    status, user = api("GET", "/users/%s" % author)
    if status == 200 and isinstance(user, dict):
        created = user.get("created_at", "")
        if created:
            try:
                age_days = (datetime.now(timezone.utc) - datetime.strptime(
                    created, "%Y-%m-%dT%H:%M:%SZ").replace(tzinfo=timezone.utc)).days
            except ValueError:
                age_days = None
            if age_days is not None:
                facts.append("account age: %d days" % age_days)
                if age_days < MIN_ACCOUNT_DAYS:
                    problems.append("the GitHub account is only %d days old (minimum %d)"
                                    % (age_days, MIN_ACCOUNT_DAYS))
        if user.get("suspended_at"):
            problems.append("the GitHub account is suspended")

    # ---- 3. the account must have starred the repository - that is a condition of the invitation
    starred = has_starred(author)
    if starred is False:
        problems.append(
            "this account has not starred %s yet. Star the repository first, then add a short comment here "
            "(for example: starred) - the check runs again and continues." % REPO
        )
    elif starred is None:
        facts.append("star: could not be checked")
        questions.append("the repository star could not be verified automatically - a human will confirm it")
    else:
        facts.append("star: yes")

    # ---- 4. the e-mail address
    email = normalise_email(section(body, [r"e-?mail address", r"电子邮箱", r"邮箱"]))
    problem = email_problem(email)
    if problem:
        problems.append(problem)
    facts.append("address: %s" % (email or "(missing)"))

    # ---- 5. the purpose
    purpose = section(body, [r"what do you want", r"用途", r"申请理由"])
    kind, why = purpose_problem(purpose)
    if kind == "error":
        problems.append(why)
    elif kind == "review":
        questions.append(why)

    # ---- 6. the two consent boxes
    lower = body.lower()
    if "i have read and accept the terms" not in lower or "i agree that the e-mail address" not in lower:
        # the rendered body carries "- [X]" markers only for checked boxes
        checked = len(re.findall(r"-\s*\[[xX]\]", body))
        if checked < 2:
            problems.append("the terms / privacy boxes are not both ticked")

    # ---- decide
    if bypass:
        # A maintainer waved it through: keep whatever the checks said in the log, but approve anyway. The
        # address is still required - there is nowhere to send the code without it.
        if problems:
            print("bypass label: ignoring", problems)
        if not email:
            problems = ["the e-mail address is missing, so there is nowhere to send the code"]
            questions = []
        else:
            problems = []
            questions = []

    if problems:
        label, title = LABEL_BAD, "The request needs fixing"
        text = (BOT_MARKER_PREFIX + fingerprint + " -->\n" + "### This request cannot be accepted yet\n\n"
                + "\n".join("- " + p for p in problems)
                + "\n\nPlease fix the points listed - edit the issue above (the pencil icon), or, for the "
                  "star requirement, star the repository and then add a short comment here. The check runs "
                  "again either way.\n")
        print("rejected:", problems)
    elif questions:
        label, title = LABEL_HUMAN, "Waiting for a human"
        text = (BOT_MARKER_PREFIX + fingerprint + " -->\n" + "### A human will look at this one\n\n"
                + "\n".join("- " + q for q in questions)
                + "\n\nThe automated checks passed, but the purpose is too thin to approve automatically. "
                  "No action is needed from you right now.\n")
        print("human review:", questions)
    else:
        label, title = LABEL_OK, "Approved"
        result = call_registry(issue, author, email, purpose)
        if result.get("issued"):
            text = (BOT_MARKER_PREFIX + fingerprint + " -->\n" + "### Approved" + (" (maintainer override)" if bypass else "") + "\n\n"
                    + "A single-use invitation code was mailed to `" + email + "`.\n\n"
                    + "Use it at https://freedns.my/account/register.php - it works once, so do not post it "
                      "anywhere. If the message does not arrive within a few minutes, check the spam folder, "
                      "then reply here.\n")
            print("issued", result.get("masked"))
        elif result.get("ok"):
            text = (BOT_MARKER_PREFIX + fingerprint + " -->\n" + "### Approved\n\n"
                    + "The checks passed, but no new code was created: "
                    + (result.get("reason") or "one was already sent to this address") + ".\n")
            print("approved, no new code:", result.get("reason"))
        else:
            label, title = LABEL_HUMAN, "Approved - code not sent"
            text = (BOT_MARKER_PREFIX + fingerprint + " -->\n" + "### Checks passed, the code could not be sent\n\n"
                    + "`" + str(result.get("error") or "unknown error") + "`\n\n"
                      "This is usually transient: add a short comment here (for example: retry) and the "
                      "bot will try sending the code again. If it keeps failing, a human will mail the "
                      "code by hand.\n")
            print("registry call failed:", result)

    # labels (create them when the repository has none yet)
    api("POST", "/repos/%s/issues/%s/labels" % (REPO, number), {"labels": [label]})
    for other in (LABEL_BAD, LABEL_HUMAN, LABEL_OK):
        if other != label:
            api("DELETE", "/repos/%s/issues/%s/labels/%s" % (REPO, number, urllib.parse.quote(other)))

    api("POST", "/repos/%s/issues/%s/comments" % (REPO, number), {"body": text})
    api("PATCH", "/repos/%s/issues/%s" % (REPO, number), {"title": "[invite] " + title + " - " + author})
    return 0


def call_registry(issue, author, email, purpose):
    if not BOT_SECRET:
        return {"ok": False, "error": "FREEDNS_BOT_SECRET is not set in the repository secrets"}
    payload = json.dumps({
        "issue": int(issue.get("number") or 0),
        "handle": author,
        "email": email,
        "purpose": purpose[:500],
    }).encode()
    signature = "sha256=" + hmac.new(BOT_SECRET.encode(), payload, hashlib.sha256).hexdigest()
    # The endpoint de-duplicates by issue and by address, so retrying can never mint a second
    # code. Retry transient answers (an edge 403/429 that never reaches the site, a 5xx, a
    # dropped connection) a few times before giving up and asking for a comment-triggered retry
    # on a fresh runner.
    last_error = "registry unreachable"
    for attempt in range(3):
        if attempt:
            time.sleep(2 * attempt)
        req = urllib.request.Request(BOT_ENDPOINT, data=payload, method="POST")
        req.add_header("Content-Type", "application/json")
        req.add_header("X-Hub-Signature-256", signature)
        req.add_header("User-Agent", "freedns-invite-bot")
        try:
            with urllib.request.urlopen(req, timeout=30) as resp:
                return json.loads(resp.read().decode("utf-8", "replace") or "{}")
        except urllib.error.HTTPError as exc:
            detail = exc.read().decode("utf-8", "replace")
            print("registry HTTP", exc.code, detail[:300])
            last_error = "registry answered HTTP %s" % exc.code
            if exc.code not in (403, 429) and exc.code < 500:
                break
        except Exception as exc:  # noqa: BLE001
            print("registry call failed: %r" % exc)
            last_error = "registry unreachable"
    return {"ok": False, "error": last_error}


def main() -> int:
    if "--sweep" in sys.argv[1:]:
        issues = list_bypass_issues()
        print("sweep: %d issue(s) with a bypass label" % len(issues))
        for item in issues:
            try:
                process_issue(item, force=True)
            except SystemExit:
                raise
            except Exception as exc:  # noqa: BLE001
                print("issue #%s failed: %r" % (item.get("number"), exc))
        return 0

    issue = load_event_issue()
    if issue is None:
        print("no event payload")
        return 0

    # A label change does not alter the text, so it is only worth acting on when the label is the bypass
    # one - that is the operator asking for a decision either way.
    action = ""
    changed = ""
    if EVENT and os.path.exists(EVENT):
        with open(EVENT, encoding="utf-8") as fh:
            action = str(json.load(fh).get("action") or "")
        changed = str(issue.get("label", {}).get("name") if isinstance(issue.get("label"), dict) else "").strip().lower()
    force = bool(
        (action in ("labeled", "unlabeled")
         and changed.replace("-", " ").replace("_", " ") in
         {b.replace("-", " ").replace("_", " ") for b in BYPASS_LABELS})
    )
    print("event: %s%s" % (action or "?", " on label '" + changed + "'" if changed else ""))
    return process_issue(issue, force=force)


if __name__ == "__main__":
    sys.exit(main())
