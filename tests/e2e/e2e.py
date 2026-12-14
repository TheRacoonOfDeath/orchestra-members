#!/usr/bin/env python3
"""End-to-end test of orchestra-members against a running WordPress. Started by run.sh.

Members, conductors and organizers use the Orchestra pages (shortcodes); administrators also
wp-admin. Environment: E2E_BASE_URL, E2E_WP_CLI (wrapper script), E2E_WP_PATH.
"""
import base64
import html
import json
import os
import re
import subprocess
import sys
import tempfile
import urllib.parse
from html.parser import HTMLParser

BASE = os.environ["E2E_BASE_URL"]
WPC = os.environ["E2E_WP_CLI"]
WORK = tempfile.mkdtemp(prefix="orchestra-e2e-")
INACTIVE_MESSAGE = "Your account has been marked as inactive"
ADMIN_POST = "/wp-admin/admin-post.php"
failures = []


def check(condition, label):
    print(("PASS " if condition else "FAIL ") + label)
    if not condition:
        failures.append(label)


def wp(*args):
    return subprocess.run([WPC, *args], capture_output=True, text=True).stdout.strip()


def wp_eval(code):
    return wp("eval", code)


def user_id(login):
    return int(wp("user", "get", login, "--field=ID"))


def meta(uid, key):
    return wp_eval(f'echo (string) get_user_meta({uid}, "{key}", true);')


def text(page):
    """The visible text of a page."""
    page = re.sub(r"<(script|style|template)[^>]*>.*?</\1>", " ", page, flags=re.S)
    return html.unescape(re.sub(r"\s+", " ", re.sub(r"<[^>]+>", " ", page)))


class Forms(HTMLParser):
    """All forms of a page with the values a browser would send (without clicking a button)."""

    def __init__(self, page):
        super().__init__(convert_charrefs=True)
        self.forms, self._form, self._select, self._textarea = [], None, None, None
        self.feed(page)

    def handle_starttag(self, tag, attrs):
        a = dict(attrs)
        if tag == "form":
            self._form = {"action": a.get("action", ""), "attrs": a, "fields": [], "buttons": []}
            self.forms.append(self._form)
        elif self._form is None:
            return
        elif tag == "input" and a.get("name"):
            kind = a.get("type", "text")
            if kind in ("checkbox", "radio") and "checked" not in a:
                return
            if kind in ("submit", "button", "file"):
                return
            self._form["fields"].append([a["name"], a.get("value", "on" if kind == "checkbox" else "")])
        elif tag == "button" and a.get("name"):
            self._form["buttons"].append([a["name"], a.get("value", "")])
        elif tag == "select" and a.get("name"):
            self._select = [a["name"], None, "multiple" in a]
        elif tag == "option" and self._select is not None:
            if "selected" in a or (self._select[1] is None and not self._select[2]):
                self._select[1] = a.get("value", "")
        elif tag == "textarea" and a.get("name"):
            self._textarea = [a["name"], ""]

    def handle_data(self, data):
        if self._textarea is not None:
            self._textarea[1] += data

    def handle_endtag(self, tag):
        if tag == "form":
            self._form = None
        elif tag == "select" and self._select is not None:
            if self._select[1] is not None and self._form is not None:
                self._form["fields"].append([self._select[0], self._select[1]])
            self._select = None
        elif tag == "textarea" and self._textarea is not None:
            if self._form is not None:
                self._form["fields"].append(self._textarea)
            self._textarea = None


def find_form(page, **wanted):
    """The first form whose fields contain all `wanted` name=value pairs."""
    for form in Forms(page).forms:
        values = dict(form["fields"])
        if all(values.get(k) == v for k, v in wanted.items()):
            return form
    return None


class Session:
    def __init__(self, user=None, password="pass"):
        self.jar = os.path.join(WORK, f"cookies-{user or 'anon'}-{os.urandom(4).hex()}.txt")
        open(self.jar, "w").close()
        self.login_page = ""
        if user:
            _, body = self.post("/wp-login.php", [
                ("log", user), ("pwd", password), ("wp-submit", "Log In"), ("testcookie", "1"),
            ], cookie="wordpress_test_cookie=WP%20Cookie%20check")
            self.login_page = body

    def request(self, url, data=None, cookie=None, headers=None):
        """Returns (status, final URL, body). `data` is a list of (name, value) pairs."""
        header_file = os.path.join(WORK, "headers.txt")
        cmd = ["curl", "-s", "-L", "-c", self.jar, "-b", self.jar, "-D", header_file, "-o", "-",
               "-w", "\n%{url_effective}"]
        if cookie:
            cmd += ["--cookie", cookie]
        for header in headers or []:
            cmd += ["-H", header]
        for key, value in data or []:
            cmd += ["--data-urlencode", f"{key}={value}"]
        cmd.append(url if url.startswith("http") else BASE + url)
        out = subprocess.run(cmd, capture_output=True).stdout.decode(errors="replace")
        body, _, final = out.rpartition("\n")
        raw = open(header_file, encoding="latin-1", newline="").read()
        blocks = [b for b in raw.split("\r\n\r\n") if b.strip()]
        status = int(re.search(r"HTTP/[\d.]+ (\d+)", blocks[-1]).group(1)) if blocks else 0
        return status, final, body

    def get(self, url):
        status, _, body = self.request(url)
        return status, body

    def post(self, url, data, cookie=None):
        status, _, body = self.request(url, data=data, cookie=cookie)
        return status, body

    def submit(self, form, changes=None, button=None):
        """Sends a parsed form with some fields changed (None removes a field)."""
        changes = changes or {}
        data = [(k, v) for k, v in form["fields"] if k not in changes]
        for key, value in changes.items():
            for v in (value if isinstance(value, list) else [value]):
                if v is not None:
                    data.append((key, v))
        if button:
            data.append(button)
        return self.post(html.unescape(form["action"]), data)

    def logged_in(self):
        _, page = self.get(PAGES["orchestra_portal"])
        return "Hello " in page


admin_id, organizer_id, conductor_id = user_id("admin"), user_id("organizer"), user_id("conductor")
member_id, member2_id, sub_id = user_id("member"), user_id("member2"), user_id("sub")
PAGES = json.loads(wp_eval(
    'echo json_encode(array_combine($t = ["orchestra_portal", "orchestra_login", "orchestra_members", "orchestra_profile",'
    ' "orchestra_email"], array_map(fn ($s) => Orchestra\\Core\\Ui\\Pages::url($s), $t)));'
))
MEMBERS, PROFILE, EMAIL = PAGES["orchestra_members"], PAGES["orchestra_profile"], PAGES["orchestra_email"]


def member_url(uid):
    return f"{MEMBERS}&orchestra_member={uid}"


def rest_me(login, password):
    token = base64.b64encode(f"{login}:{password}".encode()).decode()
    status, _, _ = Session().request("/?rest_route=/wp/v2/users/me", headers=[f"Authorization: Basic {token}"])
    return status


check(all(PAGES.values()), "the Orchestra pages exist")

# --- Capabilities reach the roles -----------------------------------------------------------
caps = json.loads(wp_eval(
    'echo json_encode(array_map(fn($r) => array_keys(array_filter(get_role($r)->capabilities)), '
    '["orchestra_member", "orchestra_conductor", "orchestra_organizer"]));'
))
check("orchestra_members_profile_read_own" in caps[0] and "orchestra_members_status_edit" not in caps[0],
      "member role has the own-profile capabilities only")
check("orchestra_members_profile_read_others" not in caps[1], "conductors cannot read other profiles")
check({"orchestra_members_profile_read_others", "orchestra_members_status_edit"} <= set(caps[2]),
      "organizers can read profiles and change the status")
actions = json.loads(wp_eval('echo json_encode(get_option("e2e_actions", []));'))
check(["orchestra_members_member_activated", member_id] in actions, "creating an account fires the activated action")

# --- Login and the dashboard ----------------------------------------------------------------
member = Session("member")
check(member.logged_in(), "active member can log in")
_, final, page = Session("member").request("/wp-admin/")
check(final.rstrip("/") == PAGES["orchestra_portal"].rstrip("/") and "Hello Mia" in page,
      "members are sent from wp-admin to the Orchestra pages")
_, final, _ = member.request("/wp-admin/profile.php")
check("profile.php" not in final, "members cannot open profile.php")
check('id="wpadminbar"' not in page, "members see no admin toolbar")
_, page = Session("admin", "admin").get(PAGES["orchestra_portal"])
check('id="wpadminbar"' in page, "administrators keep the admin toolbar")
_, final, _ = Session("admin", "admin").request("/wp-admin/")
check("/wp-admin/" in final, "administrators keep wp-admin")
_, page = member.get(PAGES["orchestra_portal"])
check("My profile" in text(page) and "Who plays in the orchestra." not in page
      and "Email" not in text(page).split("Hello", 1)[1],
      "the start page lists the areas the member can use, without the member list")

# --- Profile fields of a new orchestra and of sites updated from 0.22 or earlier ------------
check(wp_eval('var_export(get_option("orchestra_members_profile_fields"));') == "false"
      and "Dietary restrictions" not in member.get(PROFILE)[1],
      "a new orchestra starts without profile fields")
wp("option", "delete", "orchestra_members_earlier_defaults_checked")
member.get(PROFILE)
check([f["id"] for f in json.loads(wp("option", "get", "orchestra_members_profile_fields", "--format=json"))]
      == ["financial_support", "dietary_restrictions"],
      "a site with members keeps the default fields of earlier versions")

_, page = Session().get(PAGES["orchestra_login"])
login_form = find_form(page, orchestra_login_page=PAGES["orchestra_login"]) or (Forms(page).forms or [None])[0]
check(login_form is not None and 'name="log"' in page, "the login page shows a login form")
visitor = Session()
login_page = PAGES["orchestra_login"]
_, page = visitor.get(login_page + ("&" if "?" in login_page else "?") + "redirect_to=" + urllib.parse.quote(PROFILE, safe=""))
form = next((f for f in Forms(page).forms if "log" in dict(f["fields"])), None)
_, final, page = visitor.request(html.unescape(form["action"]), [
    *((k, v) for k, v in form["fields"] if k not in ("log", "pwd")), ("log", "member"), ("pwd", "pass"),
], cookie="wordpress_test_cookie=WP%20Cookie%20check")
check(final.rstrip("/") == PROFILE.rstrip("/") and "Dietary restrictions" in page,
      "logging in on the login page returns to the requested page")
download = wp_eval('echo admin_url("admin-post.php?action=orchestra_library_download&file=1");')
login_link = wp_eval(f'echo wp_login_url("{download}");')
check(login_link.startswith(PAGES["orchestra_login"]) and urllib.parse.quote(download, safe="") in login_link,
      "protected links send visitors to the Orchestra login page and back")
check("wp-login.php" in wp_eval('echo wp_login_url(admin_url("edit.php"));'), "wp-admin keeps the WordPress login")

# --- Members edit their own profile on the profile page ------------------------------------
_, page = member.get(PROFILE)
form = find_form(page, action="orchestra_members_save_profile")
check(form is not None and "Dietary restrictions" in page and "New password" in page,
      "the profile page shows account and orchestra fields")
check('type="date" id="orchestra-profile-birth-date" name="orchestra_members_birth_date"' in page,
      "the profile page has a date picker for the birth date")
_, page = member.submit(form, {"orchestra_members_financial_support": "1",
                               "orchestra_members_dietary_restrictions": "Vegetarian\nno nuts",
                               "orchestra_members_birth_date": "1990-05-08",
                               "display_name": "Mia Muster"})
check("Your profile has been saved." in text(page), "member saves the profile")
check(meta(member_id, "orchestra_members_financial_support") == "1", "member saves financial support")
check(meta(member_id, "orchestra_members_dietary_restrictions") == "Vegetarian\nno nuts", "member saves dietary restrictions")
check(meta(member_id, "orchestra_members_birth_date") == "1990-05-08", "member saves the birth date")
check(wp("user", "get", "member", "--field=display_name") == "Mia Muster", "member changes their name")
_, page = member.get(PROFILE)
form = find_form(page, action="orchestra_members_save_profile")
_, page = member.submit(form, {"orchestra_members_dietary_restrictions": "x" * 1001})
check("must not be longer than 1000 characters" in text(page), "too long dietary restrictions are rejected with a message")
check(meta(member_id, "orchestra_members_dietary_restrictions") == "Vegetarian\nno nuts", "rejected input is not saved")
_, page = member.submit(form, {"orchestra_members_birth_date": "2999-01-01"})
check("Please enter a valid birth date." in text(page) and meta(member_id, "orchestra_members_birth_date") == "1990-05-08",
      "a birth date in the future is rejected")
status, _ = member.submit(form, {"orchestra_members_dietary_restrictions": "forged", "_wpnonce": "invalid"})
check(status == 403 and meta(member_id, "orchestra_members_dietary_restrictions") == "Vegetarian\nno nuts",
      "profile data is not saved without a valid nonce")
_, page = member.submit(form, {"email": "mia@example.org"})
check("current password" in text(page) and wp("user", "get", "member", "--field=user_email") == "member@example.com",
      "changing the email address needs the current password")
_, page = member.submit(form, {"email": "mia@example.org", "current_password": "pass"})
check(wp("user", "get", "member", "--field=user_email") == "mia@example.org", "member changes their email address")
member.submit(form, {"email": "member@example.com", "current_password": "pass"})

member2 = Session("member2")
_, page = member2.get(PROFILE)
form = find_form(page, action="orchestra_members_save_profile")
member2.submit(form, {"orchestra_members_dietary_restrictions": "Gluten-free"})
check(meta(member2_id, "orchestra_members_dietary_restrictions") == "Gluten-free", "second member saves profile")
_, page = member2.get(PROFILE)
form = find_form(page, action="orchestra_members_save_profile")
_, page = member2.submit(form, {"new_password": "a-new-secret", "new_password_repeat": "a-new-secret",
                                "current_password": "pass"})
check(Session("member2", "a-new-secret").logged_in() and not Session("member2", "pass").logged_in(),
      "member changes their password")
member2 = Session("member2", "a-new-secret")
check(member2.logged_in(), "member stays logged in after changing the password")

sub = Session("sub")
_, page = sub.get(PROFILE)
check("Dietary restrictions" not in page, "users without an orchestra role have no orchestra profile")

# --- Member list and profile visibility -----------------------------------------------------
_, page = member.get(MEMBERS)
check("not allowed to see the members" in page and "Olga" not in page,
      "members do not see the member list; they see who takes part on the project pages")
_, page = member.get(PROFILE)
check("Vegetarian" in page, "members can view their own profile")
_, page = member.get(member_url(member2_id))
check("not allowed" in page and "Gluten-free" not in page, "members cannot view other profiles")
conductor = Session("conductor")
_, page = conductor.get(MEMBERS)
check(all(n in page for n in ["Olga", "Carl", "Max", "Mia"]), "conductors see the member list")
check("member2@example.com" not in page and "Gluten-free" not in page, "conductors only see names in the list")
check(re.search(r">\s*(Sam|admin)\s*<", page) is None, "list contains only orchestra users")
_, page = conductor.get(MEMBERS + "&orchestra_members_q=carl")
check("Carl" in page and "Olga" not in page and 'name="orchestra_members_role"' not in page,
      "conductors search the list by name, without status and role filters")
_, page = conductor.get(MEMBERS + "&orchestra_members_q=organizer%40")
check("Olga" not in page, "conductors cannot search email addresses they do not see")
_, page = conductor.get(MEMBERS)
check(f'orchestra_member={member2_id}' in page, "conductors open the contact details from the list")
_, page = conductor.get(member_url(member2_id))
check("member2@example.com" in page and "Only the contact details are shown" in page,
      "conductors see the email address of a member")
check(all(t not in page for t in ["Gluten-free", "Birth date", ">Role<", "Set inactive", "Write an email"]),
      "conductors see nothing else of the profile")
_, page = sub.get(MEMBERS)
check("not allowed to see the members" in page, "users without an orchestra role cannot see the member list")
_, page = Session().get(MEMBERS)
check("Please log in" in page, "visitors are asked to log in")

organizer = Session("organizer")
_, page = organizer.get(MEMBERS)
check("member2@example.com" in page and "Active" in page, "organizers see emails and status")
_, page = organizer.get(member_url(member2_id))
check("Gluten-free" in page, "organizers can view other profiles")
check("Set inactive" in page, "organizers see the status form")
_, page = organizer.get(member_url(member_id))
check("Birth date" in text(page) and "1990" in text(page), "organizers see the birth date")
_, page = organizer.get(member_url(admin_id))
check("Set inactive" not in page, "administrators have no status form")
_, page = organizer.get(member_url(organizer_id))
check("Set inactive" not in page, "organizers cannot change their own status")

admin = Session("admin", "admin")
_, page = admin.get("/wp-admin/admin.php?page=orchestra-members")
check("member2@example.com" in page and "orchestra--admin" in page, "administrators see the members in wp-admin")
_, page = admin.get("/wp-admin/users.php")
check("Orchestra status" in page, "user list shows the orchestra status column")

# --- Status changes are protected -----------------------------------------------------------
_, page = organizer.get(member_url(member2_id))
form = find_form(page, action="orchestra_members_set_status")
status, _ = member.submit(form)
check(status == 403 and meta(member2_id, "orchestra_members_inactive") == "", "members cannot change a status")
organizer.submit(form, {"_wpnonce": "invalid"})
check(meta(member2_id, "orchestra_members_inactive") == "", "status change needs a valid nonce")
admin_form = dict(form, fields=[[k, str(admin_id) if k == "member" else v] for k, v in form["fields"]])
organizer.submit(admin_form)
check(meta(admin_id, "orchestra_members_inactive") == "", "administrators cannot be set inactive")

# --- Deactivation ---------------------------------------------------------------------------
member_app_password = wp("user", "application-password", "create", "member", "e2e", "--porcelain")
check(rest_me("member", member_app_password) == 200, "active member can use an application password")

_, page = organizer.get(member_url(member_id))
_, page = organizer.submit(find_form(page, action="orchestra_members_set_status"))
check("The member is inactive" in text(page), "organizer sets a member inactive on the members page")
check(meta(member_id, "orchestra_members_inactive") == "1", "member is stored as inactive")
check(meta(member_id, "orchestra_members_financial_support") == ""
      and meta(member_id, "orchestra_members_dietary_restrictions") == ""
      and meta(member_id, "orchestra_members_birth_date") == "",
      "sensitive data is deleted on deactivation")
check(not member.logged_in(), "the inactive member's session has ended")
check(rest_me("member", member_app_password) == 401, "inactive member cannot use an application password")
actions = json.loads(wp_eval('echo json_encode(get_option("e2e_actions", []));'))
check(["orchestra_members_member_deactivated", member_id] in actions, "deactivation fires the deactivated action")

attempt = Session("member")
check(INACTIVE_MESSAGE in attempt.login_page and not attempt.logged_in(),
      "inactive member with the correct password is told the account is inactive")
attempt = Session("member", "wrong")
check(INACTIVE_MESSAGE not in attempt.login_page and "incorrect" in attempt.login_page,
      "a wrong password does not reveal the inactive status")
visitor = Session()
_, page = visitor.get(PAGES["orchestra_login"])
form = Forms(page).forms[0]
_, page = visitor.submit(form, {"log": "member", "pwd": "pass"})
check(INACTIVE_MESSAGE in page and "orchestra-login" in page, "the login page shows the inactive message itself")

_, page = organizer.get(MEMBERS)
check("Mia" in page and "Inactive" in page, "organizers see inactive members")
_, page = organizer.get(MEMBERS + "&orchestra_members_status=inactive")
check("Mia" in page and "Olga" not in page and "1 of" in text(page), "organizers filter by status")
_, page = organizer.get(MEMBERS + "&orchestra_members_role=orchestra_conductor&orchestra_members_q=example.com")
check("Carl" in page and "Olga" not in page and "Show all" in page, "organizers filter by role and search emails")
_, page = conductor.get(MEMBERS)
check("Olga" in page and "Mia" not in page, "conductors do not see inactive members")
_, page = conductor.get(member_url(member_id))
check("not allowed to view this profile" in page and "member@example.com" not in page,
      "conductors cannot open the contact details of inactive members")
_, page = admin.get(f"/wp-admin/user-edit.php?user_id={member_id}")
check("is deleted. It can be entered again" in page and "disabled" in page,
      "the profile of an inactive member cannot be filled in")

# --- Email to the global groups (orchestra-core's email service) -----------------------------
LOG = f"{EMAIL}&orchestra_view=log"


def mails():
    return json.loads(wp_eval('echo json_encode(get_option("e2e_mails", []));'))


def form_with_button(page, op):
    return next((f for f in Forms(page).forms if ["op", op] in f["buttons"]), None)


def compose(session, groups, subject, body, op):
    """Writes an email on the email page; op "review" shows the review, "send" also sends it."""
    _, page = session.get(EMAIL)
    # Since orchestra-email 0.9, the fields for writing appear after "Write and send here".
    form = form_with_button(page, "write")
    if form is None:
        return ""
    _, page = session.submit(form, {"groups[]": groups}, button=("op", "write"))
    form = form_with_button(page, "review")
    if form is None:
        return page
    _, page = session.submit(form, {"groups[]": groups, "subject": subject, "body": body}, button=("op", "review"))
    if op == "review":
        return page
    send = find_form(page, action="orchestra_email_send")
    return session.submit(send)[1] if send else page


def log_rows():
    return json.loads(wp_eval(
        'global $wpdb; echo json_encode($wpdb->get_results("SELECT id, subject, body, recipients, sent, failed, status'
        ' FROM {$wpdb->prefix}orchestra_core_email_log ORDER BY id", ARRAY_A));'
    ))


# Only emails sent from here on count; changing the profile above sent notifications.
wp("option", "delete", "e2e_mails")
_, page = member2.get(EMAIL)
check("not allowed to send emails" in page, "members cannot write emails")
_, page = member2.get(PAGES["orchestra_portal"])
check("Email" not in text(page).split("Hello", 1)[1], "members have no email area")

_, page = organizer.get(EMAIL)
check(all(label in page for label in ["Everyone", "All members", "All conductors", "All organizers"]),
      "organizers see the global groups")
_, page = conductor.get(EMAIL)
check("All organizers" in page, "conductors may email the global groups")
_, page = organizer.get(EMAIL + "&groups%5B%5D=orchestra_members_conductors")
check(re.search(r'value="orchestra_members_conductors"\s+checked', page) is not None, "groups can be preselected by link")

page = compose(organizer, ["orchestra_members_everyone"], "", "Hello", "review")
check("Please enter a subject." in page, "the subject is required")
page = compose(organizer, [], "Rehearsal", "Hello", "review")
check("Please select at least one group." in page, "a group is required")
page = compose(organizer, ["orchestra_members_everyone"], "Rehearsal", "Hello all,\nsee you on Monday.", "review")
check("3 people" in page and "Max" in page and "Carl" in page and "Mia" not in page,
      "the review lists the recipients without inactive members")
check(len(mails()) == 0, "reviewing sends nothing")

wp("option", "update", "e2e_batch_size", "2")
page = compose(organizer, ["orchestra_members_everyone"], "Rehearsal", "Hello all,\nsee you on Monday.", "send")
check("is being sent to 3 recipients" in page and "Sent emails" in page, "sending shows the log on the email page")
sent = mails()
check(len(sent) == 2, "the first batch is sent right away")
check("Sending (2 of 3)" in page, "the log shows the progress")
wp("cron", "event", "run", "orchestra_core_email_send")
sent = mails()
rows = log_rows()
check(len(sent) == 3 and rows[-1]["status"] == "sent" and rows[-1]["sent"] == "3", "the rest is sent by WP-Cron")
check(rows[-1]["body"] is None, "the text is deleted after sending")
check(sorted(m["to"] for m in sent) == ["conductor@example.com", "member2@example.com", "organizer@example.com"],
      "one email per recipient, inactive members excluded")
first = sent[0]
own = next(m for m in sent if m["to"] == "organizer@example.com")
others = [m for m in sent if m["to"] != "organizer@example.com"]
# WordPress 7.2's wp_kses() writes <br> instead of <br />.
check(first["subject"] == "Rehearsal"
      and all(re.search(r"Hello all,<br ?/?>\nsee you on Monday\.", m["message"]) for m in sent)
      and "Sent by Olga" in own["message"] and "Orchestra: Everyone" in own["message"],
      "the sender's copy contains the message and who sent it to which group")
check(all("Sent by" not in m["message"] and "Orchestra: Everyone" not in m["message"] for m in others),
      "the other recipients do not see the footer with sender and groups")
check(any(h.startswith("Reply-To:") and "organizer@example.com" in h for h in first["headers"]),
      "replies go to the sender")
_, page = organizer.get(LOG)
check("Rehearsal" in page and "Orchestra: Everyone" in page and ">Sent<" in page, "the log lists the email")
_, page = conductor.get(LOG)
check("Rehearsal" not in page and "You see the emails you sent." in text(page),
      "conductors see only their own emails in the log")
_, page = admin.get("/wp-admin/admin.php?page=orchestra-email-log")
check("Rehearsal" in page, "administrators see the log in wp-admin")

wp_eval(f'wp_update_user(["ID" => {conductor_id}, "user_email" => "fail@example.com"]);')
compose(organizer, ["orchestra_members_conductors", "orchestra_members_organizers"], "Board", "Meeting", "send")
for _ in range(2):
    wp("cron", "event", "run", "orchestra_core_email_send")
rows = log_rows()
check(rows[-1]["status"] == "sent" and rows[-1]["sent"] == "1" and rows[-1]["failed"] == "1",
      "failed deliveries are retried and then counted as failed")
wp_eval(f'wp_update_user(["ID" => {conductor_id}, "user_email" => "conductor@example.com"]);')

status, _ = member2.post(ADMIN_POST, [("action", "orchestra_email_send"), ("groups[]", "orchestra_members_everyone"),
                                      ("subject", "Spam"), ("body", "Spam"), ("_wpnonce", "x")])
check(status == 403 and len(log_rows()) == 2, "members cannot send emails")

# --- Emails to a single member (orchestra-email 0.5) -----------------------------------------
member_group = f"orchestra_members_member_{member2_id}"
_, page = organizer.get(member_url(member2_id))
check("Write an email" in page and f"groups%5B%5D={member_group}" in page.replace("&#038;", "&"),
      "organizers write to a member from the profile")
_, page = organizer.get(EMAIL)
check(member_group not in page, "single members are not listed when writing an email")
_, page = organizer.get(EMAIL + f"&groups%5B%5D={member_group}")
check(re.search(f'value="{member_group}"\\s+checked', page) is not None, "the link preselects the member")
page = compose(organizer, [member_group], "Just you", "Hello Max", "review")
check("Just you" in page and 'class="orchestra-email-preview"' in page and 'sandbox=""' in page,
      "the review shows a preview of the email")
before = len(mails())
compose(organizer, [member_group], "Just you", "Hello Max", "send")
check(sorted(m["to"] for m in mails()[before:]) == ["member2@example.com", "organizer@example.com"],
      "the email goes to the member, with a copy for the sender")
page = compose(conductor, [member_group], "Just you", "Hello", "review")
check("not allowed to email one of the selected groups" in page, "conductors cannot write to single members")
_, page = conductor.get(member_url(member2_id))
check("Write an email" not in page, "conductors have no email button on profiles")

wp_eval('global $wpdb; $wpdb->query("UPDATE {$wpdb->prefix}orchestra_core_email_log SET created_at = \'2020-01-01 00:00:00\''
        ' WHERE subject = \'Board\'");')
wp("cron", "event", "run", "orchestra_core_email_purge")
check([r["subject"] for r in log_rows()] == ["Rehearsal", "Just you"], "log entries are deleted after 12 months")

# --- Reactivation ---------------------------------------------------------------------------
_, page = organizer.get(member_url(member_id))
_, page = organizer.submit(find_form(page, action="orchestra_members_set_status"))
check("active again" in text(page) and meta(member_id, "orchestra_members_inactive") == "",
      "organizer reactivates a member")
check(Session("member").logged_in(), "reactivated member can log in")
check(meta(member_id, "orchestra_members_dietary_restrictions") == "", "deleted data stays deleted after reactivation")
actions = json.loads(wp_eval('echo json_encode(get_option("e2e_actions", []));'))
check(actions.count(["orchestra_members_member_activated", member_id]) == 2, "reactivation fires the activated action")

# --- Privacy tools --------------------------------------------------------------------------
export = json.loads(wp_eval(
    '$e = apply_filters("wp_privacy_personal_data_exporters", [])["orchestra-members"];'
    'echo json_encode(call_user_func($e["callback"], "member2@example.com", 1));'
))
values = {item["name"]: item["value"] for item in export["data"][0]["data"]}
check(values.get("Dietary restrictions") == "Gluten-free", "personal data export contains the profile")
erased = json.loads(wp_eval(
    '$e = apply_filters("wp_privacy_personal_data_erasers", [])["orchestra-members"];'
    'echo json_encode(call_user_func($e["callback"], "member2@example.com", 1));'
))
check(erased["items_removed"] and meta(member2_id, "orchestra_members_dietary_restrictions") == "",
      "personal data eraser deletes the profile data")
_, page = admin.get("/wp-admin/options-privacy.php?tab=policyguide")
check("Orchestra Members" in page and "Inactive members cannot log in" in page and "legitimate interest" in page,
      "suggests a privacy policy text")

# --- Administrators choose the profile fields -----------------------------------------------
FIELDS = MEMBERS + ("&" if "?" in MEMBERS else "?") + "orchestra_members_view=fields"
_, page = admin.get(MEMBERS)
check("orchestra_members_view=fields" in page, "administrators find the profile fields on the members page")
_, page = organizer.get(MEMBERS)
check("orchestra_members_view=fields" not in page, "organizers do not see the profile fields link")
_, page = organizer.get(FIELDS)
check(find_form(page, action="orchestra_members_save_profile_fields") is None,
      "organizers cannot open the profile fields")
_, page = admin.get(FIELDS)
fields_form = find_form(page, action="orchestra_members_save_profile_fields")
check(fields_form is not None and "Financial support" in page, "administrators see the current profile fields")
check(["orchestra_delete_profile_field", "financial_support"] in fields_form["buttons"]
      and "data-orchestra-sortable" in page and 'data-orchestra-move="up"' in page,
      "every field has a delete button and move buttons")
status, _ = organizer.submit(fields_form, button=("orchestra_delete_profile_field", "financial_support"))
check(status == 403 and "Financial support" in admin.get(FIELDS)[1], "organizers cannot change the profile fields")

wp("user", "meta", "update", str(member_id), "orchestra_members_financial_support", "1")
member = Session("member")
_, page = admin.submit(fields_form, {
    "orchestra_profile_fields[dietary_restrictions][label]": "Diet",
    "orchestra_new_profile_fields[0][label]": "Voice",
    "orchestra_new_profile_fields[0][type]": "select",
    "orchestra_new_profile_fields[0][choices]": "Soprano\nAlto",
    # The order of the rows after moving the new field to the top
    "orchestra_profile_field_order[]": ["new:0", "financial_support", "dietary_restrictions"],
}, button=("orchestra_delete_profile_field", "financial_support"))
check("The profile fields have been saved." in text(page), "administrator saves the profile fields")
check(meta(member_id, "orchestra_members_financial_support") == "",
      "deleting a field deletes what the members entered in it")
_, page = member.get(PROFILE)
check("Financial support" not in page and "Diet" in page and "Soprano" in page
      and page.index("Voice") < page.index("Diet"), "members see the chosen fields in the chosen order")
_, page = member.submit(find_form(page, action="orchestra_members_save_profile"), {
    "orchestra_members_voice": "Alto", "orchestra_members_dietary_restrictions": "Vegan"})
check(meta(member_id, "orchestra_members_voice") == "Alto"
      and meta(member_id, "orchestra_members_dietary_restrictions") == "Vegan", "members fill in the new fields")
_, page = member.submit(find_form(member.get(PROFILE)[1], action="orchestra_members_save_profile"),
                        {"orchestra_members_voice": "Tenor"})
check(meta(member_id, "orchestra_members_voice") == "", "only offered choices are saved")
_, page = admin.get("/wp-admin/admin.php?page=orchestra-members-fields")
check(find_form(page, action="orchestra_members_save_profile_fields") is not None and "Voice" in page,
      "the profile fields can also be changed in wp-admin")
_, page = admin.submit(find_form(admin.get(FIELDS)[1], action="orchestra_members_save_profile_fields"),
                       {"orchestra_new_profile_fields[0][label]": "Diet", "orchestra_new_profile_fields[0][type]": "text"})
stored = json.loads(wp("option", "get", "orchestra_members_profile_fields", "--format=json"))
check("used more than once" in text(page) and [f["id"] for f in stored] == ["voice", "dietary_restrictions"],
      "invalid profile fields are rejected with a message and not saved")


def profile_value(uid, field_id):
    return wp_eval(f'echo Orchestra\\Members\\Plugin::instance()->members()->profile({uid})?->value("{field_id}");')


_, page = admin.submit(find_form(admin.get(FIELDS)[1], action="orchestra_members_save_profile_fields"), {
    "orchestra_profile_fields[voice][other]": "1",
    "orchestra_new_profile_fields[0][label]": "Photos",
    "orchestra_new_profile_fields[0][type]": "checkbox",
    "orchestra_new_profile_fields[0][hint]": "Photos of me may be published",
    "orchestra_new_profile_fields[0][checked]": "1",
})
stored = {f["id"]: f for f in json.loads(wp("option", "get", "orchestra_members_profile_fields", "--format=json"))}
check(stored["photos"]["checked"] is True and stored["voice"]["other"] is True,
      "administrators set a checkbox default and offer a free-text answer")
_, page = admin.get(FIELDS)
check('name="orchestra_profile_fields[photos][checked]" value="1" checked' in page
      and 'name="orchestra_profile_fields[voice][other]" value="1" checked' in page,
      "the field editor shows both options")
check(profile_value(member2_id, "photos") == "1" and meta(member2_id, "orchestra_members_photos") == "",
      "a member who has not answered has the default, without anything stored")
_, page = member.get(PROFILE)
check(re.search(r'name="orchestra_members_photos"[^>]*checked', page) is not None
      and 'value="__other__"' in page and 'name="orchestra_members_other[voice]"' in page,
      "the profile shows the default ticked and the free-text answer")
member.submit(find_form(page, action="orchestra_members_save_profile"), {
    "orchestra_members_photos": None, "orchestra_members_voice": "__other__",
    "orchestra_members_other[voice]": "Bass"})
check(meta(member_id, "orchestra_members_photos") == "0" and profile_value(member_id, "photos") == ""
      and meta(member_id, "orchestra_members_voice") == "Bass", "members untick the default and write their own answer")
_, page = member.get(PROFILE)
check(re.search(r'name="orchestra_members_photos"[^>]*checked', page) is None
      and re.search(r'value="__other__"\s+selected', page) is not None and 'value="Bass"' in page,
      "the profile shows the unticked box and the free-text answer")
_, page = organizer.get(member_url(member_id))
check("Bass" in text(page), "organizers see the free-text answer")
member.submit(find_form(member.get(PROFILE)[1], action="orchestra_members_save_profile"), {
    "orchestra_members_voice": "", "orchestra_members_other[voice]": "x" * 101})
check(meta(member_id, "orchestra_members_voice") == "Bass", "free-text answers longer than 100 characters are rejected")

# --- Conductors, organizers and administrators add members ---------------------------------
NEW_MEMBER = MEMBERS + ("&" if "?" in MEMBERS else "?") + "orchestra_members_view=new"
_, page = organizer.get(MEMBERS)
check("orchestra_members_view=new" in page, "the member list links to the form for adding members")
_, page = member.get(NEW_MEMBER)
check("not allowed" in page and 'name="email"' not in page, "members cannot add members")
_, page = conductor.get(NEW_MEMBER)
form = find_form(page, action="orchestra_members_add_member")
check(form is not None and 'name="role"' not in page, "conductors add members without choosing a role")
wp("option", "delete", "e2e_mails")
_, page = conductor.submit(form, {"first_name": "Nora", "last_name": "Neu", "email": "nora@example.com",
                                  "role": "orchestra_organizer"})
nora = json.loads(wp_eval('$u = get_user_by("email", "nora@example.com");'
                          ' echo json_encode($u ? [$u->user_login, $u->roles, $u->display_name] : null);'))
check("Nora Neu has been added" in text(page) and nora == ["nora", ["orchestra_member"], "Nora Neu"],
      f"conductors add members, always with the Member role: {nora}")
sent = json.loads(wp_eval('echo json_encode(get_option("e2e_mails", []));'))
welcome = next((m for m in sent if "nora@example.com" in json.dumps(m)), None)
check(welcome is not None, "the new member receives an email to set a password")
check(welcome is not None and "has added you to the orchestra pages" in welcome.get("message", ""),
      "the welcome email says who added the new member and what is stored")
_, page = organizer.submit(find_form(organizer.get(NEW_MEMBER)[1], action="orchestra_members_add_member"),
                           {"first_name": "Nora", "email": "NORA@example.com"})
check("already used by another account" in text(page), "an email address can only be used once")
_, page = admin.get("/wp-admin/admin.php?page=orchestra-members-new")
form = find_form(page, action="orchestra_members_add_member")
check(form is not None and 'name="role"' in page, "administrators add members in wp-admin and choose the role")
admin.submit(form, {"first_name": "Nora", "last_name": "Zwei", "email": "nora@example.org",
                    "role": "orchestra_conductor"})
check(wp("user", "get", "nora2", "--field=roles") == "orchestra_conductor", "administrators choose the role")
status, _ = member.post("/wp-admin/admin-post.php", [
    ("action", "orchestra_members_add_member"), ("_wpnonce", "x"), ("email", "forged@example.com")])
check(status == 403 and wp_eval('echo email_exists("forged@example.com") ? "yes" : "no";') == "no",
      "members cannot add members by posting the form")

# --- Orchestra role next to the WordPress role ----------------------------------------------
def roles(login):
    return sorted(wp("user", "get", login, "--field=roles").split(", "))


def profile_form(session, url):
    return find_form(session.get(url)[1], action="update")


_, page = admin.get("/wp-admin/profile.php")
check('name="orchestra_members_role"' in page, "administrators choose their own Orchestra role")
admin.submit(profile_form(admin, "/wp-admin/profile.php"), {"orchestra_members_role": "orchestra_member"})
check(roles("admin") == ["administrator", "orchestra_member"], "an administrator also becomes a member")
_, page = organizer.get(MEMBERS)
check(f"orchestra_member={admin_id}" in html.unescape(page), "the administrator appears in the member list")

edit_sub = f"/wp-admin/user-edit.php?user_id={sub_id}"
_, page = admin.get(edit_sub)
role_select = re.search(r'<select name="role" id="role">(.*?)</select>', page, re.S)
check(role_select is not None and "orchestra_" not in role_select.group(1),
      "the WordPress role dropdown leaves out the Orchestra roles")
admin.submit(profile_form(admin, edit_sub), {"orchestra_members_role": "orchestra_organizer"})
check(roles("sub") == ["orchestra_organizer", "subscriber"], "the Orchestra role is added next to the WordPress role")
admin.submit(profile_form(admin, edit_sub))
check(roles("sub") == ["orchestra_organizer", "subscriber"], "saving the profile again keeps both roles")
admin.submit(profile_form(admin, edit_sub), {"role": "editor", "orchestra_members_role": "orchestra_member"})
check(roles("sub") == ["editor", "orchestra_member"], "both roles can be changed at the same time")
wp("user", "meta", "update", "sub", "orchestra_members_dietary_restrictions", "Vegan")
admin.submit(profile_form(admin, edit_sub), {"orchestra_members_role": ""})
check(roles("sub") == ["editor"], "the Orchestra role can be removed")
check(meta(sub_id, "orchestra_members_dietary_restrictions") == "",
      "removing the Orchestra role deletes the profile values")
admin.submit(profile_form(admin, f"/wp-admin/user-edit.php?user_id={member2_id}"))
check(roles("member2") == ["orchestra_member"], "a member without a WordPress role keeps the Orchestra role")
forged = profile_form(admin, edit_sub)
admin.submit(forged, {"orchestra_members_role": "administrator"})
check(roles("sub") == ["editor"], "only Orchestra roles can be chosen in the Orchestra section")

# --- Deleting accounts and deletion requests ------------------------------------------------
def create_user(login, display_name, role="orchestra_member"):
    return int(wp("user", "create", login, f"{login}@example.com", f"--role={role}",
                  f"--display_name={display_name}", "--user_pass=pass", "--porcelain"))


def exists(uid):
    return wp_eval(f"echo get_userdata({uid}) ? 'yes' : 'no';") == "yes"


def deletion_form(session, uid, op):
    return find_form(session.get(member_url(uid))[1], action="orchestra_members_delete", op=op)


typo, lena, carla = create_user("typo", "Typo Tom"), create_user("lena", "Lena"), create_user(
    "carla", "Carla", "orchestra_conductor")
wp("option", "update", "e2e_history", json.dumps([lena]), "--format=json")

_, page = conductor.get(member_url(typo))
check("orchestra_members_delete" not in page, "conductors cannot delete accounts")
form = deletion_form(organizer, typo, "delete")
check(form is not None and deletion_form(organizer, typo, "request") is None,
      "organizers delete members without history directly")
status, _ = member.submit(form)
check(status == 403 and exists(typo), "members cannot delete accounts")
organizer.submit(form, {"_wpnonce": "invalid"})
check(exists(typo), "deleting needs a valid nonce")
status, final, page = organizer.request(html.unescape(form["action"]), data=form["fields"])
check(not exists(typo) and "The account of Typo Tom has been deleted." in text(page)
      and "orchestra_member=" not in final, f"organizers delete an account and return to the list: {final}")

check(deletion_form(organizer, lena, "delete") is None, "members with history cannot be deleted directly")
check(deletion_form(organizer, carla, "delete") is None, "only members can be deleted directly")
_, page = organizer.get(member_url(lena))
check("Has e2e history." in page and "Request deletion" in page, "organizers see why and request the deletion")
check(deletion_form(organizer, admin_id, "request") is None, "the deletion of administrators cannot be requested")
check(deletion_form(organizer, organizer_id, "request") is None, "organizers cannot request their own deletion")

wp("option", "delete", "e2e_mails")
_, page = organizer.submit(deletion_form(organizer, lena, "request"), {"reason": 'Moved away, "asked" for erasure'})
check("The deletion has been requested" in text(page) and exists(lena), "organizers request a deletion")
request = json.loads(meta(lena, "orchestra_members_deletion_request") or "{}")
check(request.get("requested_by") == organizer_id and request.get("reason") == 'Moved away, "asked" for erasure',
      f"the request is stored with the requester and the reason: {request}")
sent = [m for m in mails() if m["to"] == "admin@example.com"]
check(len(sent) == 1 and "Lena" in sent[0]["subject"] and "Olga" in sent[0]["message"]
      and "erasure" in sent[0]["message"] and f"orchestra_member={lena}" in html.unescape(sent[0]["message"]),
      "the administrators receive an email with a link to the member")
check(not any(m["to"] == "organizer@example.com" for m in mails()), "only administrators receive the email")
_, page = organizer.get(member_url(lena))
check("Withdraw request" in page and "Request deletion" not in page and "erasure" in page,
      "organizers see the open request and can withdraw it")
_, page = organizer.get(MEMBERS)
check("Deletion requested" in page, "the member list marks requested deletions")
_, page = organizer.get(MEMBERS + "&orchestra_members_status=deletion_requested")
check("Lena" in page and "Olga" not in page, "organizers filter by requested deletions")
_, page = admin.get("/wp-admin/")
check("1 account is waiting for you" in page, "administrators see a notice in wp-admin")
_, page = organizer.get("/wp-admin/admin.php?page=orchestra-members")
check("is waiting for you" not in page, "organizers do not see the notice")

_, page = admin.get(member_url(lena))
check("Reject request" in page and deletion_form(admin, lena, "delete") is not None,
      "administrators confirm or reject the request")
admin.submit(deletion_form(admin, lena, "cancel"))
check(exists(lena) and meta(lena, "orchestra_members_deletion_request") == "", "administrators reject a request")
organizer.submit(deletion_form(organizer, carla, "request"))
_, page = admin.submit(deletion_form(admin, carla, "delete"))
check(not exists(carla) and "The account of Carla has been deleted." in text(page),
      "administrators confirm the deletion of a conductor")
check(deletion_form(admin, lena, "delete") is not None, "administrators delete accounts without a request")

wp("user", "add-role", "sub", "orchestra_member")
organizer.submit(deletion_form(organizer, sub_id, "request"))
_, page = admin.get(member_url(sub_id))
check("another role on the website" in page and deletion_form(admin, sub_id, "delete") is None,
      "accounts with another role are deleted under Users")
# The request stays open for the uninstall check.

# --- Uninstall ------------------------------------------------------------------------------
_, page = organizer.get(member_url(member2_id))
organizer.submit(find_form(page, action="orchestra_members_set_status"))
wp("plugin", "deactivate", "orchestra-members")
check(Session("member2", "a-new-secret").logged_in(), "deactivating the plugin no longer blocks inactive members")
check(meta(member2_id, "orchestra_members_inactive") == "1", "deactivating the plugin keeps the data")
wp("plugin", "uninstall", "orchestra-members")
remaining = wp_eval('global $wpdb; echo (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_key LIKE \'orchestra_members_%\'");')
check(remaining == "0", "uninstall removes all profile data")
check(wp_eval('echo json_encode([get_option("orchestra_members_profile_fields"),'
              ' get_option("orchestra_members_earlier_defaults_checked")]);') == "[false,false]",
      "uninstall removes the profile fields")

print()
if failures:
    print(f"{len(failures)} check(s) failed")
    sys.exit(1)
print("All checks passed")
