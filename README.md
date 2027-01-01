# Tangnest Robotics — Class & Payment Manager

A standalone WordPress plugin that manages physical robotics classes at Tangnest: which children are enrolled, how much their family owes each month, whether they paid, and who is behind. Payments go through IremboPay.

It is **not** a WooCommerce extension and **not** a Tutor LMS extension — it runs on a site where neither is installed.

## Status

v0.1.0 — skeleton. Plugin activates, defines its constants, and creates its four core tables (`wp_tr_families`, `wp_tr_students`, `wp_tr_programs`, `wp_tr_enrollments`) via a version-checked bootstrap that runs on both activation and `plugins_loaded` (deployments here are file copies, which don't fire activation hooks).

See the project spec for the full data model, feature set, and build order.

## Requirements

- WordPress 5.8+
- PHP 7.4+

## CLI

`wp tangnest ...` — read-only inspection against this plugin's own
data, plus a genuine dry run for invoice generation and package
consolidation. Registered only when running under WP-CLI; none of it
runs on, or affects, a normal web request. Every command supports
`--format=json` for scripting; `status`, `family`, `invoices` and
`remind` also support `--format=table|csv|yaml`. Three exceptions have
no `--format` option: `test-product-amount`, which writes nothing to
this plugin's tables but does create a real (if trivial) invoice at
IremboPay; `consolidate-packages`, a one-time migration whose output is
a fixed report, not a queryable dataset; and `backfill-cycle`, a
one-time backfill whose output is the same kind of fixed report.

No command prints a secret key, a raw token, or a full access/pay URL —
token and link state are always shown as a status, never as the link
itself.

### `wp tangnest status`

A one-screen overview: families, children, packages, invoices, money,
the next billing date, cron, online payments and the debug-log toggle —
plus anything worth flagging (an active package with no product code
and no site-wide default, a missing cron event, online payments enabled
with no secret key), a dedicated **Cannot be billed** list of every
active family that `TR_Invoice_Generator::is_billable()` would reject
right now — no package, no active children, a zero monthly amount, or
an already-ended programme — with its family ID, parent name, and the
specific reason, and (v0.10.0) **Packages with incomplete pricing**
(an active package missing a price for 1, 2 or 3 children —
`price_additional_child` is optional, v0.10.2, so it's never part of
this check) and **Negotiated rates needing review** (a family's
negotiated amount no longer matches its active child count). A
family that an incomplete price table actually blocks — 4 or more
active children on a package with no additional-child rate — shows
separately under **Families that cannot be priced** (v0.10.2), naming
the family and the package, rather than flagging the package itself
for every family that never needs that rate. The "next billing" figure
above only ever counts families that pass the billable check, so a
family stranded here can never silently pollute it with a date it will
never actually reach. An active family that will never be invoiced is
a silent revenue leak; this makes it visible instead of just excluding
it from the projection.

```
$ wp tangnest status
Tangnest Robotics 0.10.0  (DB 0.10.0)

Families      9 active, 0 inactive
Children      14
Packages      18 active
Invoices      9 pending, 2 paid, 0 overdue
Outstanding   755,000 RWF
Collected     240,000 RWF this month

Next billing  26 Sep 2026 — 9 families due
Cron          tangnest_robotics_daily, next run 11 Sep 10:03
Online pay    enabled, product code set
Debug log     off

No issues found.

Cannot be billed: none.

Packages with incomplete pricing: none.

Negotiated rates needing review: none.

Families that cannot be priced: none.
```

```
$ wp tangnest status
...
2 issue(s):
  - 1 active family cannot be billed — see "Cannot be billed" below
  - ...

Cannot be billed (1)
  #2  Test family  family has no package

Packages with incomplete pricing (1)
  #14  Applied Robotics & Coding  missing 3 children

Negotiated rates needing review (1)
  #14  Test family  This family has a negotiated rate of 130,000 RWF agreed for 3 children. They now have 2. Enter a new agreed amount, or clear the negotiated rate to use the standard price of 120,000 RWF.

Families that cannot be priced (1)
  #9  Test family  4 children on "Applied Robotics & Coding" — no additional-child rate set
```

### `wp tangnest generate --dry-run`

Runs the exact same eligibility logic as the daily cron job and shows
what it would do — creates nothing, sends nothing, calls no external
API. Add `--family=<id>` to check a single family. Drop `--dry-run` to
actually run it (same behavior as the daily cron, or the "Generate
invoices now" button in Settings), printing the same table of what it
actually did.

```
$ wp tangnest generate --dry-run
Would create 9 invoices for 2026-09 (26 Sep – 25 Oct), total 795,000 RWF

[table] family  parent            package                       amount    due
        5       Andre KAZEYEZU    Intro Robotics                120,000   26 Sep
        ...

Skipped 1 family
[table] family  reason
        2       already invoiced for this cycle

No changes made. Run without --dry-run to create these.
```

### `wp tangnest family <id>`

Everything about one family — parent, package, billing day, programme
dates, progress, children, access/message token status, every invoice
on file, and (v0.10.0) its full **History** — every child added or
deactivated, amount change, negotiated-rate decision and programme-date
edit, newest first. Replaces reaching for a hand-written SQL query.

```
$ wp tangnest family 5
Family #5 (active)

Parent        Andre KAZEYEZU <andre@example.com>
Package       Intro Robotics
Amount        120,000 RWF / month
Billing day   26
...

History (2)
  2026-01-26  Kagame Vincent added — Tangnest
  2026-03-14  Negotiated rate set to 140,000 RWF (2 children) — Tangnest
```

### `wp tangnest invoices`

Lists invoices with `--status=`, `--family=` and `--period=` filters.
Defaults to the current billing period; pass `--period=all` to list
every period.

```
$ wp tangnest invoices --status=overdue
```

### `wp tangnest remind <invoice_id> --dry-run`

Previews the reminder that would be sent for one invoice — including
the resolved day-count line ("due in 3 days", "due today", "2 days
overdue") — without sending it, minting a token, or writing to the log.
Drop `--dry-run` to actually send it (equivalent to the "Send reminder"
row action on the Invoices screen).

```
$ wp tangnest remind 9 --dry-run
Invoice #9 — 2026-09 — pending
To            Andre KAZEYEZU <andre@example.com>
Amount        120,000 RWF, due 26 Sep 2026
Message       We kindly remind you that your payment is due today.
Pay link      would be included
Message token Valid until 10 Oct 2026

DRY RUN — no email was sent.
```

### `wp tangnest test-product-amount --code=<code> --amount=<amount>`

Diagnostic only — not part of the billing flow. Creates one real
IremboPay invoice for the given product code and amount, through the
exact same `TR_IremboPay_API` client and payload shape
`TR_Payment::create_new()` uses for a real payment, to find out whether
IremboPay enforces `unitAmount` against the product's registered
amount or accepts any amount against a valid code. Writes nothing to
`wp_tr_invoices`; `--dry-run` prints the payload and makes no API call.
Requires online payments enabled with a secret key configured.

```
$ wp tangnest test-product-amount --code=PC-02f0b15ac4 --amount=50
Warning: This creates a real invoice at IremboPay. Unpaid test invoices expire and can be ignored.

http_code: 200
success:   true
amount returned by IremboPay: 50
...
```

### `wp tangnest consolidate-packages [--execute]`

One-time migration (v0.10.1): 27 legacy packages, one per child-count
tier under the old model, down to 9 real price-table packages. The
mapping — which packages to keep with what new name/price table, which
six families move to which package (two with a negotiated rate), and
which 18 packages get archived — is fixed data in the command itself,
never derived from package names (they're inconsistent, which is the
whole reason this exists).

Dry run is the default — the opposite of `generate`, deliberately,
since forgetting `--execute` here must produce nothing rather than a
migration against live billing data. Every currently active family's
resulting amount is simulated and compared against its current one
before anything is written; any family whose amount would move, by any
amount, aborts the entire run with that family named. A live-data
mismatch against what the mapping expects (wrong package, wrong active
child count, wrong current amount) aborts the same way, reporting
every mismatch found, not just the first. The write phase is
transactional — a failure part-way leaves nothing changed — and
packages are archived, never deleted. Re-running after a successful
consolidation detects that package #14 is already fully priced and no
family remains on #16/#20/#21, and exits without touching anything.

```
$ wp tangnest consolidate-packages
Would update 9 packages
  #14  Applied Robotics & Coding
       → Applied Robotics & Coding — Standard
       prices 65,000 / 120,000 / 155,000 / —
...

Would reassign 6 families
  family 5    Andre KAZEYEZU    2 children  #16 → #14  120,000 RWF  unchanged
  family 14   Saidath Gato      3 children  #20 → #14  130,000 RWF  unchanged (negotiated)
...

Would archive 18 packages
  #2, #5, #6, #7, #10, #11, #12, #13, #16, #17, #18, #19, #20, #21, #23, #24, #26, #27

Totals  14 families, 1,125,050.00 RWF before and after — no change
No changes made. Re-run with --execute to apply.
```

### `wp tangnest backfill-cycle [--execute] [--exclude=<ids>]`

One-time backfill (v0.11.0) for a billing cycle the daily generator
silently skipped. Unlike `generate`, which only ever asks "does
billing_day fall on today", this looks backward: for each active
family it computes the cycle they're currently in — the most recent
occurrence of their billing day on or before today, through the day
before the next one — and offers to create whatever invoice is missing
for it. Reuses the same amount/snapshot logic and the same
re-check-before-insert as `generate`.

Dry run is the default, the same as `consolidate-packages` —
forgetting `--execute` here must produce nothing. Each proposed cycle
is checked against the family's paid invoices; an overlap of more than
7 days is flagged with a warning so a cycle that would double-bill
something already settled can be excluded with `--exclude=<ids>`
before running for real.

```
$ wp tangnest backfill-cycle
Would create 12 invoices, total 1,032,500 RWF

[table] family  parent              period    cycle            amount    overlap
        7       Umurerwa Emerance   2026-12   26 Nov – 25 Dec   120,000   5 days
        24      Njoba Odii          2026-12   5 Nov – 4 Dec     47,500    ⚠ 29 days overlap with paid #52
...

No changes made. Re-run with --execute to apply.
```

### `wp tangnest test-notice <invoice_id> [--amount=<amount>] [--address=<old|own>] [--yes]`

Staging only: posts a made-up, correctly signed PAID notice to the site's own
IremboPay callback address. The invoice really becomes paid there and its
parent is emailed, so use a made-up family. Refuses to run on the live site.

## Holiday camps (v0.12.0)

Camps are a separate product: paid once, no billing day, never touched by the monthly billing engine. A camp family has `wp_tr_families.family_type = 'camp'` and `billing_day` NULL. Every billing and reporting query goes through `TR_Families::billing_type()`; camp lists ask for camps by name.

**Setup**
1. A camp is a label on a family, not a kind of package: it means "this family registered themselves". Price, period and product code all come from an ordinary package.
2. Robotics → Packages → edit any package and tick **Show on registration form**. It appears on the form when it is active, priced for 1–3 children and has an IremboPay product code. The Packages list has an "On registration form" column; a ticked package that is held back shows why.
3. A self-registered family starts today and runs for the package's duration (one month if the package has none), with one invoice for the package price, due today.
4. Create a page containing `[tangnest_camp_registration]`.
5. Robotics → Settings → Camp: choose that page, set the notify email, and turn **Enable camp registration** on (default off). The page never renders blank: it shows "Registration is not open at the moment." when off or when no package qualifies, and a logged-in admin also sees the reason.

**Abuse protection** (no third-party dependency): an off-screen honeypot and a signed 3-second time check (both discard silently and show the normal success page), a WordPress nonce, and a limit of 5 per IP per hour (bot discards and successful registrations count; a parent's validation mistakes do not). Every submission is logged with a truncated IP and its outcome. If this proves insufficient, the next step is the `captcha-code-authentication` plugin; it is deliberately not wired in yet.

**Reporting:** Robotics → Camps shows camp revenue (Invoiced, Collected, Outstanding, Paid rate). The Invoices screen and monthly breakdown are programme-only. `wp tangnest status` has a Camps block and `wp tangnest camps [--format=json]` lists camp families. "Move to programme" converts a camp family into the 8-month programme.

## Online course registration (v0.13.0)

A parent fills one public form and, in one submission, gets a parent account (signed in), **1–4 child accounts**, and one invoice priced from the chosen package. The parent pays through IremboPay as for any package. **Children are enrolled in Tutor LMS only when the invoice is paid** — never at registration.

- **Family type `online`:** `family_type = 'online'`, `billing_day` NULL. It is absent from the invoice generator (the generator lists `billing_type()` families only) and reported separately from programme and camp money: Robotics → **Online**, and an Online block in `wp tangnest status`.
- **Package setup:** Robotics → Packages → edit → **Show on the online course registration form** and the **Tutor course ID** (the number in the course's edit-page address). This is its own flag — `show_on_registration` belongs to the camp form. A package appears on the form only when it is active, priced for 1–3 children **and** the additional-child price (4 children = 3-child price + additional), has a product code and a Tutor course. The Packages list says why a ticked package is held back.
- **Page and settings:** a page containing `[tangnest_course_registration]`; Robotics → Settings → Registration Forms (off by default; page; notify email; editable parental-consent wording). The form has an honeypot, a signed time check, a nonce and 5 submissions per IP per hour, and validates everything again server-side (1–4 children, names, package, consent). The price is computed on the server — there is no amount field.
- **Returning parents (v0.15.0):** a known email gets "This email already has an account. Please sign in to add a child." with a sign-in link, and nothing is created. Such tries count towards the hourly limit. A signed-in parent with a family sees links to "Add a child" and "My dashboard" instead of the form.
- **Child accounts:** role `subscriber`, marked with user meta linking the family and child. Username = first name + number; password = one short word and two digits (v0.15.1, for example `lion42`) from a secure random source; it is never logged, never stored in plain text and never shown in admin. The credentials are emailed **once, to the parent**; the parent sees them on the dashboard (see "Children's passwords") and can get a new password for any child there (nothing emailed). A child email is optional; without one the account gets `child-<id>@students.tangnest.invalid` (the reserved `.invalid` TLD cannot be delivered anywhere). A child login has no family record, so it cannot reach the parent dashboard.
- **No mail to placeholders, two layers:** WordPress's new-user / password-change / email-change notifications are switched off for child accounts, and a `pre_wp_mail` filter drops any message to a `.invalid` address (this also catches Tutor Pro's enrollment email); a mixed recipient list is re-sent to the real recipients only. Each drop logs one line. Note: Tutor Pro also emails the course instructor for each child enrolled.
- **Enrollment:** `TR_Invoices::mark_paid()` fires `tr_invoice_paid` once per real unpaid→paid change, whichever path got there (IremboPay webhook, admin "Record payment"). For an online family's invoice each active child is enrolled with `tutor_utils()->do_enroll( $course_id, 0, $child_user_id )` unless they already have a completed enrollment, so webhook retries never double-enroll. An invoice that was **waived or cancelled** before it was paid is never auto-enrolled. If Tutor is inactive or an enrollment fails it is logged and shown as an admin notice on every plugin screen, with a **Re-run enrollment** action (Online screen) and `wp tangnest online-enroll <invoice_id>`; both refuse anything that is not a paid online invoice. Cancelled or waived **after** enrollment keeps access and shows a warning on the Online screen; revoking is a manual action in Tutor.
- **Atomic:** parent, family, children, child users and invoice are written in one transaction; any failure rolls back all of it, WordPress users included. Emails go out after the commit.

### Free trial (v0.14.0; per child since v0.18.0)

Set **Free trial (days)** on a package (Robotics → Packages → edit; blank or 0 = none, maximum 60). Every child who is enrolled for the first time (registration, the parent's "Add a child", staff) is then enrolled in Tutor **immediately**, whatever the rest of the family has; the child's invoice is due on the **last trial day**. The amount is unchanged — only when it is due moves. A package with no trial behaves exactly as in v0.13.0 (enrolled only after payment).

- **States:** `wp_tr_students.trial_status` is `none` / `active` / `suspended` / `converted`; `trial_days` is copied onto the child, so editing the package later never moves a running trial.
- **One trial per child in their life:** the same record, or the same first name, last name and date of birth with the same parent. The forms do not ask for a date of birth; where one is missing, the names decide. The parent's phone number no longer matters (up to 0.16.0 it did; what was stored is kept and not read).
- **The daily job** (`TR_Online_Trials::run`, called from the existing `tangnest_robotics_daily` event — no new schedule): one reminder `N` days before the end (default 3; skipped when the trial is no longer than `N`), one on the last day, and — once the end date plus the grace period (default 2 days) has passed with the invoice still unpaid — suspension. Every step is a compare-and-set, so running it twice does nothing twice. WP-Cron only fires on traffic: call `wp tangnest online-trials-run [--now=YYYY-MM-DD]` from a real server cron (also the way to test without waiting). A parent gets one email for children whose trial ends on the same day.
- **Suspension** is for that child only: it cancels the child's Tutor enrollment with Tutor's own `cancel_course_enrol( …, 'cancelled' )`; nothing is deleted. **Payment** (any path through `TR_Invoices::mark_paid()`) converts the trial of the children on that invoice and re-approves the *same* enrollment — Tutor's `do_enroll()` only looks for a *completed* enrollment, so calling it on a cancelled one would create a second.
- **Waived or cancelled invoice during a trial:** nothing happens automatically; staff can switch the trial off.
- **Limits:** a course without enough free places means pay-first. `Most trials running at once` (default 20, 0 = no limit) counts families and only stops **new** families: there is no email or SMS check on the form, so this is what limits fake registrations.
- **Staff**, on the family screen, column "Free trial": **Extend** (days; re-arms both reminders; a paused trial starts again from today), **Switch off** (no grace), and **Give a free trial** to a child who never had one and has an unpaid invoice. Each is written in the family history with the name of who did it. The Online screen shows the trial of every child. **`wp tangnest status`** has an "Online trials" line (children).
- **Two children on one invoice** can have different last days; the invoice is due on the later one.
- **The update from 0.14.0 to 0.16.0** copies a family's running, paused or finished trial to its children once. Nobody gets a trial by the update: an unpaid child without one stays unpaid.
- Settings (Robotics → Settings → Registration Forms): grace days, reminder days, trial limit and the wording of the separate trial tickbox (`{days}` and `{date}` are filled in). Have the wording confirmed by your adviser.

### Add a child (v0.15.0)

Every parent dashboard ends its children list with **+ Add another child** (`a.tr-dashboard__add-child`).

- **Online family:** form, then the price and what happens next, then Confirm. The child's account, one new invoice and its line are created together or not at all. The username and password are shown once and emailed to the parent. The child takes the family's course. Up to 4 children per family.
- **Programme or camp family:** a short request that emails the notification address and adds a family event. Nothing is created.
- **Price:** the package price for all children together, minus what is already invoiced for the children who are there (before any staff discount). With 47,500 / 85,000 / 120,000 the 2nd child is 37,500 and the 3rd 35,000. If it cannot be worked out, the parent is asked to contact Tangnest.
- **Each invoice opens the course only for its own children** (`wp_tr_invoice_lines`). A new child has a free trial of their own (see above).
- **Staff:** adding a child to an online family (family or student screen) runs the same code. Staff tick that the parent agreed, never see the password, and get a "Send access link" button.
- **One family per parent and type:** a programme or camp parent can also have an online family.
- **Safety:** the family always comes from the signed-in account, a form works once, one parent can add once a minute, and a child's login can never add a child.
- **Consent:** date, wording and parent are saved with each child's account (`tr_child_consent`).

### The parent dashboard as an app (v0.16.0)

The parent dashboard page is a full screen of its own, for online, programme and camp families: menu on the left (at the bottom on phones), name menu at the top. The theme's header, footer and stylesheets and the site's Additional CSS are not printed there, and the page's own text is not shown. Styles of other plugins stay. The payment page stays in the theme.

- **Screens:** Overview, Children (with a page per child), Payments, Profile and Help. The address is the dashboard page plus `?tr_view=`.
- **Overview:** children enrolled, what is still to pay, active courses, one card per child, login details, parent account. A number that is not known is left out or said in words, never shown as 0.
- **Lessons:** read from Tutor, never written. Only published lessons of the course count. Without Tutor the progress is left out.
- **Set a password:** the parent gets the normal WordPress password email, at most once in 5 minutes.
- **Help:** phone, WhatsApp number and email come from Robotics → Settings → Reminders & Messaging. An empty field shows no line.
- **Log out** links go to the home page (v0.18.1) and carry the class `tn-parent-logout`.
- **Ways out:** the brand in the menu (on phones: under the name) goes to the website. The sign-in card has "Lost your password?", "Enroll your child" and "Back to the website". After a parent asked for the password email, the card says that it was sent. "Enroll your child" opens the registration page from the settings while online registration is on, else the address given by the filter `tangnest_theme_enroll_url`, else the line is hidden.
- **Child pictures:** a coloured circle with the first letter, or the picture that was chosen (see below); the filter `tr_child_avatar_url` can give another one.
- The shortcode on any other page still shows the 0.15.2 view.
- The font is Inter, in `assets/fonts` with its licence.

### One way into a Robotics course (v0.18.0)

A "Robotics course" is every Tutor course that a package points to. For those courses only:

- **Course page and course cards** show the package's price ("47,500 RWF per child") and "Enroll your child", which opens the registration form with that course chosen (`?tr_package=ID`). A signed-in parent of the course sees a link to the parent dashboard. A child who has the course sees Tutor's own "Continue learning". When registration is off, the page says so and has no button.
- **Nobody can enroll themselves.** Every enrollment in Tutor goes through the filter `tutor_allow_course_enrollment`, and the plugin refuses it there. Only the plugin, WP-CLI and staff in the WordPress admin can enroll. Tutor's cart and checkout, WooCommerce's cart and enrolling after sign-in are refused earlier, with a sentence and the link to the form.
- **"Public course"** in Tutor is read as off for these courses. Free lesson previews stay as set in Tutor.
- **Prices:** parents see and pay the package price. When Tutor asks another price, or "Public course" is on, Robotics → Online tells staff.
- It works with WooCommerce on or off, and with free and paid Tutor courses. The code is in `includes/class-tr-course-gate.php`.

### Pictures (v0.18.0)

- **Children:** eight pictures in `assets/img/avatars/`, `avatar-1.png` to `avatar-8.png`. A child for whom nobody chose gets one of them by its number (student id modulo 8), always the same one. The parent chooses on the child's page, staff on the family screen. The choice is kept in the option `tangnest_robotics_child_pictures` (student id => number, 0 for the first letter). Never an upload.
- **Parent (v0.19.0):** `assets/img/parent-portrait.png`, one of the eight pictures, or the first letter. The parent chooses on My Profile; kept in the user meta `tr_parent_picture`.
- **Welcome strip:** `assets/img/welcome-family.webp`, with `welcome-family.png` for old browsers. Without the PNG the robot is shown.

### Two addresses for IremboPay notices (v0.18.0)

- **Our own:** `/wp-json/tangnest-robotics/v1/webhook`. Set it in the IremboPay portal once nothing is sold through WooCommerce any more.
- **The old one:** `/wp-json/irembopay/v1/webhook`, of the WooCommerce IremboPay plugin. It keeps working for our invoices, also with that plugin switched off.
- Both do the same, and the log says which one a notice used. `wp tangnest test-notice ID --address=own` tests ours; without `--address` it tests the old one.

### The parent dashboard of an online family (v0.15.2)

One line at the top says what to do ("You have 2 children. 47,500 RWF is still to pay. [Pay now]"), then **one card per child**: status, course, dates, login box and money line. Nothing is shown twice.

- **Status:** Active, Trial until (date), Waiting for payment, Paused, We are fixing this (opening the course failed; staff see the notice), Not open yet.
- **One payment for several children:** the Pay button is on the first child's card, the others say "Included in Ntare's payment above." or "Paid together with Ntare."
- **Several payments due:** the button at the top says "See what to pay" and goes to the first card with a Pay button.
- Amount, date and method of past payments are for staff only (Robotics → Invoices).
- Programme and camp families keep their own view.

### A child's sign-in link (v0.15.2)

- While a child's course is open, the card has **Send the link to my child** (WhatsApp, no number filled in), **Open the course** and **Copy link**. The link is `/p/c/<22 characters>` (or `?tr_child=`), signs in that child only, keeps the device signed in for 90 days and goes to the course page.
- "Open the course" on the parent's phone signs the parent out: one browser holds one sign-in. A child who opens the dashboard sees "You are signed in as Ntare" and a button to sign in as parent.
- Valid for 90 days from its last use or from the parent's last dashboard visit. It stops at once with "Get a new password", when the child is withdrawn or deleted, when the family is closed, when the key in `wp-config.php` changes, or with **Stop all child links** on the family screen (which also signs the children out).
- The link is calculated from `TR_CHILD_PASSWORD_KEY`, never stored: the database has only a hash (user meta). **Without the key there are no links** and the buttons are hidden. The plugin never puts a link in a log, an email or a staff screen. The web server's own access log does record page addresses.
- A link never signs in a parent or staff, and never replaces a signed-in staff member. Previews by chat apps and browsers loading ahead do nothing.
- **Limits:** 30 wrong child links from one address in 15 minutes get a bare error for an hour. Correct links always work, and parents' access links have their own counter. **Child accounts only:** 5 wrong passwords in a row mean 15 minutes' wait, 20 in a day wait until the next day, on every form that uses WordPress sign-in (WordPress, Tutor, XML-RPC). The link keeps working, and "Get a new password" ends the wait. Parents and staff are not covered: use a login limiter plugin for them.

### Children's passwords (v0.15.1)

The parent dashboard always shows each child's username and password, with copy buttons. For that the plugin keeps an **encrypted** copy in the child's user meta (sodium secretbox, or AES-256-GCM when sodium is missing).

- **The key** is `TR_CHILD_PASSWORD_KEY` in `wp-config.php`: 32 random bytes, base64. Robotics → Settings → Access & Links shows the line to add and makes a key in the browser. The plugin never writes `wp-config.php`. Use another key on staging than on the live site, and keep it: with another key the saved copies cannot be read.
- **Without the key** nothing is stored and a new password is shown once, as before 0.15.1.
- Only accounts this plugin made for a child get a copy, and only the child's signed-in parent sees it: never staff screens, logs or later emails.
- A password changed elsewhere (Tutor profile, WordPress reset) replaces the copy. A copy that no longer opens the account is deleted, never shown.
- Simple passwords are easy to guess by trying. Limit login attempts on the site.

### The parent changes their own details (v0.18.1)

On My Profile (`TR_Profile`, `includes/class-tr-profile.php`), for a parent with a family who signed in **with a password**. Through an access link the three forms are read only, but see "First password".

- **Phone**: saved at once, same format check as the registration form. Phone numbers are kept in one place, the parent's user meta `phone_number`; the staff screens read it there.
- **Password**: current password, new one twice, at least 8 characters. The parent stays signed in on this device and is signed out on every other one. An email says that the password was changed.
- **First password** (v0.19.1): a parent who came through an access link and never set a password gets "Create a password" in place of "Change your password", without the current one. It works once: the user meta `_tr_password_set` is 1 from then on, and through a link everything is read only again. The meta is also set by any other way of choosing a password (`wp_set_password`, a WordPress reset, an account page). It is not guessed for parents from before v0.19.1: it stays empty until their next new password. Staff see "Password: set / not set" under the access link status.
- **Email**: a link goes to the new address and works for 24 hours; the old address gets a notice. The address changes when the link is opened, not before. The user meta `tr_email_change` holds the new address, a hash of the token and the end time. "Cancel", or any new password, ends it.
- 5 tries per 15 minutes, for the password and email forms and "Create a password" together; right ones count too.
- Every change is a line in the history of each of the parent's families. Children's accounts are not touched.

### Staff actions on the Online screen (v0.18.1)

The welcome email and access-link actions of Families, through the same code (`TR_Admin_Menu::family_send_actions()` and `family_link_actions()`); `tr_return=online` brings staff back to Online. For an unpaid invoice there is also "Send payment reminder", by email (the reminder of the Invoices screen) or WhatsApp. The WhatsApp text has the payment link with a sign-in token, so a parent without a password can pay from it. Both are recorded in the family history; for WhatsApp the plugin knows only that it was opened.

## Staff screens (v0.20.0)

All Robotics screens stand in one frame: a row with the search box, the title with its buttons, and on every screen but Settings four tiles with numbers. There is one menu: WordPress's own, with Robotics opened in it. The "?" in the row opens this section.

- **The navy menu** (v0.21.1): everybody who can open Robotics sees the WordPress menu in the Tangnest look, on every wp-admin screen. It is CSS only: no entry is added, removed, renamed or moved, and other plugins' entries stay as they are. Editors and instructors see WordPress unchanged. On our screens the WordPress bar is white and shows the way to the screen (from 1,200 px; below that it stands in the row under the bar). If it ever clashes with another plugin: Settings > General > "Navy admin menu" > Switch off. The screens work the same without it.

- **Tiles on Families** count programme families only; camps and online families have their own screens. The money is that of the invoices whose period is this month, with the rule of the Invoices screen: waived and cancelled invoices do not count.
- **Tiles on Students** count all children. "Avg. Course Progress" is the average part of the lessons done in Tutor, over the active children who have their course now.
- **Tiles on Online** count all online invoices, whatever their month; **tiles on Camps** follow the chosen tab and camp, on all its pages. Waived and cancelled invoices do not count.
- **Online and Camps** show 20 families a page. The search finds parents, emails, children and courses (camps). The tabs on Online: Enrolled = at least one child has the course; Waiting Payment = an unpaid invoice; Active Trials = a child with a running trial; Overdue = an unpaid invoice after its due date. A family can be in several tabs.
- **Packages**: the tiles count active packages and the families on them; "Standard Price" is the price for 1 child of the package with the most families. The form to add a package is closed until you press "Create New Package"; "Pricing" opens a package at its prices. "Public Forms" says for the online form and the camp form: Visible, Hidden, or "Ticked, but not showing" with the reason.
- **Invoices**: programme families only. The first three tiles follow what is chosen below them (month, package, tab, search); "This Month" does not. The numbers on the tabs follow the month and the package. The Monthly Summary has every month there is, newest first, in a box that scrolls; the sum of all of them stays at its foot. "Collection Overview" shows the last four months. Under "Quick Actions", "Create invoice" opens Families, where the invoice is made under "More…" of the family; "Send reminder" opens the Overdue tab and "Record payment" the Pending tab, both with all months. Email and WhatsApp send the reminder; Record Payment and Edit (the amount) stand in the row; Check with IremboPay, Waive, Cancel and Delete are under "More…".
- **Analytics** (v0.21.0): 1, 3, 6 or 12 months up to this one, or a range of your own; three months when nothing is chosen. All three kinds of families are in it; the line under the table gives the part of each, and the programme alone is what the Invoices screen shows.
  - *Which month*: a programme invoice counts in its invoice month, as on Invoices; a camp or online invoice, paid once for a time that can end months later, in the month it was issued. "Collected" is what is paid of the invoices of those months, whenever it was paid. Waived and cancelled invoices are not in the amounts. Invoices of a later month are not in the chosen months, and the screen says so.
  - *The table* has every month there is, in a box that scrolls. The chosen months are marked and have their own sum above the sum of all months; the tiles, the charts and the file follow the chosen months.
  - *Now, whatever months are chosen*: active students, students by category and lesson completion. The plugin keeps no history of them. "Free Trial Conversion" is of all time: children who paid / (children who paid + children whose trial ended unpaid); running trials do not count.
  - The charts are SVG in the page: no library, no request to another site, no JavaScript.
- **Export CSV** on Families, Students, Online, Camps, Invoices (under "Quick Actions") and Analytics (its months): what the list shows now, with its tab, filter and search, on all its pages. Administrators only. No password, username or link is in a file. The files, and the export of the Invoices screen, are in UTF-8; a text that a spreadsheet would run as a formula (it begins with = + - or @) gets an apostrophe in front. Rwandan phones are written 0788-123-456, so that a spreadsheet keeps the 0.
- **Settings** has six tabs: General (navy admin menu, dashboard page, debug logging, "Generate invoices now"), Registration Forms (online registration, trials, consent), IremboPay, Reminders & Messaging (reminder stages, Help for parents), Camp, Access & Links (short link address, the key for children's passwords; nothing to fill in). Each box has its own Save button and saves only itself.
- **Test mode**: the "Sandbox Test Mode" pill in the bar says the whole sentence when you point at it. The red bar stays on the IremboPay tab of Settings and on screens without the pill. On the live site there is no pill: there the red bar is on every Robotics screen while test mode is on.
- **How fresh**: every tile says "updated HH:MM". The numbers are kept for 5 minutes (progress: 15) and counted again at the next look after any change of a family, a child, an invoice or a package, also when a payment notice, the daily job or WP-CLI made it. A lesson done in Tutor shows after 15 minutes at the latest.
- **Rows**: the buttons of every day stand in the row, the others under "More…", which opens without JavaScript and with the keyboard. "Invoices" on a family shows that family's invoices of all periods.
- **The bell** counts payments that need a decision and active families without a package. No bell means nothing waits.
- **"Collapse Menu"** is WordPress's own.
- On a phone every row is a card with the same buttons; the menu opens from the button in the WordPress bar, at the top left.

For developers: `TR_Admin_Shell::open()` and `close()` draw the frame, `TR_Admin_Look` dresses the WordPress menu (`assets/css/admin-menu.css`, everything under `.tr-navy`), `TR_Admin_Stats` holds the numbers, `TR_Admin_Table` is the base of the lists in the new look (`csv_header()` and `csv_row()` make its file), `TR_Csv` writes every file.

## Changelog

### v0.21.1

- Changed: one menu instead of two. Our own menu is gone from the staff screens; the WordPress menu has the Tangnest look for everybody who can open Robotics. Settings > General > "Navy admin menu" switches it off.
- Changed: the Monthly Summary on Invoices and the table on Analytics have every month there is, in a box that scrolls, with the sums always in view. "Show more months" is gone.
- New on Invoices: Collection Overview (the last four months) and Quick Actions, with an Export CSV of what the list shows.
- No change to the database.

### v0.21.0

- New: Analytics, first in our menu: tiles, invoiced and collected by month, students by category, a table of the months, lesson completion, trial conversion and payments by method.
- New: Export CSV on Families, Students, Online, Camps and Analytics.
- Changed: the CSV export of the Invoices screen can no longer carry a formula, and Excel reads its accents (the file now begins with a UTF-8 mark). Its columns are the same.
- Fixed: an invoice saved without a start and end date would have been stored as 0000-00-00 and shown as "30 Nov – 30 Nov". No screen, form or daily job does that; now such an invoice covers its whole month, and an old row without dates shows only its month.
- Fixed: on a phone a very long name without spaces no longer pushes a list off the side.
- No database change.

### v0.20.2

- Changed: Packages, Invoices and Settings have the new look too. Every action is still there, with the same confirmation.
- Changed: Settings has six tabs. The fields are the same; saving a box comes back to its tab. The address for IremboPay notices has a Copy button.
- New: tiles on Packages and Invoices, tabs on Packages, a Cancelled tab on Invoices, the children under the parent, and a short Monthly Summary next to the tiles. The table with twelve months is closed until you open it.
- Changed: the numbers on the tabs of Invoices count the rows of the chosen month and package; before, they counted all months.
- Changed: the red "TEST MODE is on" bar stands on the IremboPay tab only, not on the other tabs of Settings.
- Fixed: adding a package wrote a PHP warning in the log and stored an empty package type; it is now stored as "programme". Nothing reads the type for billing or for the forms.
- No database change.

### v0.20.1

- Changed: Online and Camps have the new look: tiles, pictures, coloured statuses, button-style actions with "More…", cards on a phone, and pages of 20. Every action is still there, with the same confirmation.
- New: a search box on Online and Camps; on Online also tabs, and filters by course and invoice status.
- Changed: our menu has our own screens only. Dashboard, Tutor LMS, Thinking Quest and Users & Tools are in the WordPress menu next to it.
- Changed: the red "TEST MODE is on" bar is gone where the top bar has the "Sandbox Test Mode" pill, which now has the whole sentence as its title. It stays on Settings, and on the live site.
- Fixed: a page number under a list could show an old message again.
- No database change.

### v0.20.0

- Changed: all staff screens stand in one new frame with their own menu, search bar and title.
- Changed: Families and Students have tiles with numbers, pictures, coloured statuses and button-style actions. Every action is still there, with the same confirmation; the less used ones are under "More…". Billing day and status are now in the "Sort" box, and next billing, balance, last payment and progress are small lines in the row.
- New: "Send Reminder" or "Send Overdue Notice", and "Invoices", on a family's row.
- New: on a phone every family and student is a card with all its buttons.
- Fixed: a WordPress notice ("wpdb::prepare was called incorrectly") from the counts above the lists.
- No database change.

### v0.19.1

- New: a parent who never set a password creates one on My Profile through the access link, once, without an email.
- Changed: when the password email cannot be sent, the notice has the Help phone and WhatsApp from the settings.
- New: Families and Online show "Password: set / not set" under the access link status.
- No database change.

### v0.19.0

- Changed: the parent app looks like the approved design. The page uses the whole window, and the whole Overview with up to two children fits on one screen from 1280 x 800. The sizes grow from 1280 px to 1586 px wide: see "The big screen" in `assets/css/app.css`.
- New: every child has a picture without choosing one, and parents choose their own picture on My Profile.
- New: "Security & Password" in the menu opens My Profile at the password form.
- Changed: test mode is a small red pill in the top bar. The whole sentence stays on Payments, on "Add a child", on the payment page and in emails.
- Changed: what "Open learner dashboard" does to the sign-in is behind the "i" on the button; the access-link sentence is a small line at the bottom.
- Changed: on the Overview the amount to pay is in the tile, with a short line about the trial; the whole sentence is on Payments. The coloured box with the amount stays on My Children and on the child's page.
- Changed: tablets from 768 px get a narrow menu at the side; the bottom bar is for phones only.
- No database change.

### v0.18.1

- New: parents change their phone number, password and email address on My Profile (see above).
- New: Robotics > Online has the welcome email and access-link actions of Families, the Access Link and Message Link columns, and "Send payment reminder" by email or WhatsApp.
- Changed: every "Log out" in the parent app, and "Sign in as parent", goes to the website's home page.
- Changed: "Open learner dashboard" opens in a new tab. The parent is still signed out in that browser, and the line below the button says so.
- Changed: the welcome and access-link messages to online families speak of the course, not of INTYOZA LAB fees. Other families get the same words as before.
- No database change.

### v0.18.0

- New: the course page and the course cards send parents to the registration form, with the package's price. Enrolling oneself in a Robotics course is blocked (see above).
- New: our own address for IremboPay notices is shown in the settings; the old one keeps working.
- New: parents and staff can choose a picture for a child; the age is shown when the date of birth is known.
- New: "Recent activity" on the Overview: lessons completed and payments received.
- Changed: the parent dashboard has a new look, with a menu on the left and three tiles that are links. The tile with the amount leads to Payments, and has "Pay now" when there is exactly one payment to make.
- Changed words: "Generate new password", "Reset password", "My Children", "My Profile", "Help & Support".
- Changed: **the free trial is per child.** Every child enrolled for the first time gets the package's trial at once, also a second child and also when staff add them; only the child whose invoice stays unpaid loses access. One trial per child in their life. The rule "one trial per phone number" and its message are gone.
- New: staff can extend, switch off or give a child's trial on the family screen, with a line in the family history. The two trial buttons on the Online screen, for the whole family at once, are gone.
- DB 0.18.0 (via `maybe_upgrade()`): `wp_tr_students.trial_status`, `trial_days`, `trial_ends_at` and two reminder flags, filled once from the family's trial. The trial columns of `wp_tr_families` stay and are no longer used.

### v0.16.0

- New: the parent dashboard is a full app screen with its own menu (see above).
- New: lesson progress from Tutor on each child's card and page.
- New: settings "Help for parents" (phone, WhatsApp number, email).
- New: parents can ask for an email to set a password.
- Programme and camp families: the same information and payment links, in the new screen. No database change (DB stays 0.15.0).

### v0.15.2

- New: the parent dashboard of online families shows one card per child and one line that says what to do (see above). The sections "Your children's learning accounts" and "Course fee", the green course banner and the trial banner are gone.
- New: a sign-in link for each child, to open the course without a password. Needs `TR_CHILD_PASSWORD_KEY`.
- New: a limit on wrong passwords for child accounts.
- New: staff can stop all child links of a family on the family screen.
- Changed: without the key, a new password is shown with "Save this password now." instead of a box.
- Changed: online parents no longer see the one-time "signed in with your private link" box; the line about the access link stays.
- Programme and camp families: no change. No database table change (DB stays 0.15.0); the link uses three user meta fields on the child's account.

### v0.15.1

- New: each child's username and password are always on the parent dashboard, with **Copy** and **Copy both** buttons. Needs `TR_CHILD_PASSWORD_KEY` in `wp-config.php` (see above).
- New: both parent forms, the box staff tick for a parent and the credentials email say that Tangnest keeps the children's login details. The sentence is part of the recorded consent.
- New: a parent who came in through an access link sees a reminder not to forward it, until they sign in with a password.
- Changed: new child passwords are one short word and two digits, for example `lion42`. Existing passwords stay as they are; the parent presses "Get a new password" once to see one on the dashboard.
- No database table change (DB stays 0.15.0).

### v0.15.0

- New: **"Add a child"** for parents and staff, and a clear way back for returning parents (see above).
- New: an online family can have several invoices. The dashboard, the Online screen, the trial job and the reports read all of them.
- Changed: signed-in parents are no longer redirected away from the registration page.
- **Database 0.15.0:** new table `wp_tr_invoice_lines`; one family per parent and type instead of one per parent. The upgrade runs by itself on the first page view and compares the counts and totals before and after. If they differ, "Add a child" stays off and staff see a warning. Old online invoices whose children do not match beyond doubt are listed on Robotics → Online, never guessed. **Make a database backup first.**
- Way back: before "Add a child" has been used, installing 0.14.3 again is enough. After that, restore the backup.
- Programme and camp families: no change except the button.

### v0.14.3

- New: **IremboPay test mode** (Robotics → Settings → IremboPay) with its own sandbox address, optional sandbox proxy address, keys, payment account and product code. On a site whose `WP_ENVIRONMENT_TYPE` is not `production` it is always on and the live keys are never used. A copy of the live site at another address has live payments paused until an administrator confirms. Live keys are refused in sandbox fields. Test payments carry their own reference (`TRT-`), and a number from the other mode is never reused, paid or looked up.
- While test mode is on at the live site, parents see no Pay button. Staff see a red notice on every plugin screen.
- New: **"Check with IremboPay"** on unpaid invoices (Invoices and Online screens). Same amount check, payment, receipt and enrollment as a notice. If the proxy refuses GET, staff see "The proxy does not allow this check yet".
- New: notice signatures are read as IremboPay documents them (`irembopay-signature: t=..., s=...`), with the older form kept for one release. **Observe** (default) logs which header, method and key matched; **Enforce** refuses a wrong, missing or old signature and needs a saved webhook secret. Before, a saved secret refused every documented notice.
- New: a payment whose amount or currency differs from the invoice is held: the invoice stays unpaid and staff see it on every plugin screen.
- Fix: a notice and a staff action at the same moment can no longer count one payment twice.
- Fix: calls to IremboPay stop after 20 seconds. The trial emails and banner no longer show a Pay button that cannot work.
- New: `wp tangnest test-notice <invoice_id>` (refused on the live site).
- Product codes starting with `PI-` are accepted as well as `PC-`. The dashboard uses the theme's font. The online form's introduction follows the chosen course's trial.
- Removed: the "webhook secret mismatch" warning.
- No schema change (DB stays 0.14.0).

### v0.14.2

- **Fix: Tutor LMS 4 compatibility.** Tutor 4 remembers "not enrolled" for the rest of a request and no longer reports cancelled enrollments, so a child who *was* enrolled was reported as failed, restoring a paused child created a second enrollment, and deleting a family left cancelled enrollments behind. The plugin now reads the enrollment rows directly (read only); Tutor's own functions still create, approve and cancel them. Works with Tutor 3.9.5 and 4.2.5.
- **Fix: paying for a short online package marked the family "completed"**, which blocks password-free sign-in links. Online families are now skipped, as camps already were. Programme and camp families are unchanged.
- New: a read-only list on Robotics → Online of paid families already marked "completed". Nothing is repaired automatically.
- No schema change (DB stays 0.14.0).

### v0.14.1

- **Fix: online-course enrollment failed on the live site** (children registered, nobody got access). The plugin passed its own invoice number to Tutor as the "order id". Because Tutor here sells through WooCommerce, Tutor looked that number up as a WooCommerce order, found none, and crashed after creating the child's enrollment as *pending*. The order id is now `0`, and the enrollment is checked afterwards: a *pending* or *cancelled* enrollment is approved in place, and an enrollment only counts once Tutor reports it as completed. This affected both the free-trial path and enrollment-on-payment.
- **One child failing no longer stops the others**; each child's result is logged.
- **No false promises:** if enrollment fails, the Online screen shows "Enrollment failed — access NOT granted", the parent dashboard says access is not open yet (not "N days left"), no "trial started" email goes out, the welcome email does not say the course is open, and the trial dates are unchanged.
- **Re-run enrollment** (Online screen and `wp tangnest online-enroll`) now repairs a running trial whose invoice is still unpaid: pending enrollments are approved, missing ones created, completed ones left alone. Waived, cancelled and suspended families are still refused.
- The Online screen's Enrollment column shows the real state (enrolled / not enrolled / failed / suspended) and its intro no longer says children are enrolled only on payment.
- **Deleting an online family now also removes its children's Tutor enrollments**, whatever their status.
- No schema change (DB stays 0.14.0). The online form stays disabled until enabled in Settings.

### v0.14.0

- New: **free trial for online courses.** Set the trial length per package; children are enrolled at registration, the invoice is due on the last trial day, parents are reminded, and access is paused (never deleted) if it is not paid by the end of the trial plus grace. Paying at any time converts the trial and restores access. The form stays **disabled until enabled in Settings**, and a package with no trial works exactly as before.
- New: a separate, required **trial terms tickbox** on the form (wording editable in Settings; the form says "Free for N days, then X RWF. Access stops if the invoice is not paid by <date>"), a **daily reminder and suspension job**, and `wp tangnest online-trials-run [--now=YYYY-MM-DD]` to run it by hand or from a server cron.
- New: the **Online screen** shows trial status, end date and days left, with **Extend** and **End trial now**; `wp tangnest status` shows trial counts. A repeat phone number, a full trial limit or a full course registers as pay-first, with a message on the dashboard and no trial email.
- DB 0.14.0 (via `maybe_upgrade()`): `wp_tr_programs.trial_days`; `wp_tr_families.trial_status`, `trial_days`, `trial_ends_at`, `trial_phone` and two reminder flags.
- Changed: the release zip no longer contains `tests/`.

### v0.13.0

- New: **online course registration** — a public form (`[tangnest_course_registration]`) where a parent registers up to 4 children for a course in one go: a parent account, a learning account per child, one invoice, and Tutor enrollment **when the invoice is paid**. Adds a Robotics → Online screen with its own revenue report, tools to re-run enrollment (admin and `wp tangnest online-enroll`), and password reset for the children's accounts from the parent dashboard.
- **The form is disabled until you enable it** under Robotics → Settings → Online course registration. Installing or upgrading does not turn it on and does not create a page; the shortcode shows "Registration is not open at the moment." until it is enabled.
- DB 0.13.0 (via `maybe_upgrade()`): `wp_tr_programs.tutor_course_id` and `show_on_online_form`; `wp_tr_students.wp_user_id`.
- New: `tr_invoice_paid` action from `TR_Invoices::mark_paid()`. Nothing else listens; programme and camp behaviour is unchanged.
- New: Robotics → Online screen (revenue cards, record payment / waive, re-run enrollment, delete) and an Online block in `wp tangnest status`; `wp tangnest online-enroll`.
- Changed: a camp or online family's `billing_day` is forced NULL by `insert()` and `update()`.
- `TR_Camp_Registration`, `TR_Webhook`, `TR_Message_Tokens`, `TR_Access_Tokens` and the WhatsApp link building are untouched.

### v0.12.3

- **Fix: the "Enable camp registration" checkbox now saves.** The Settings form sends an explicit `0` before the checkbox, so the field always reaches the server; the handler still reads only `camp_registration_enabled` (`1` = on, `0`/absent = off). The settings log line now also records `field_present`, which shows whether that field arrived at all. The option name, its shape and the other two keys are unchanged.
- **Registration form redesign.** One centred card (max 640px) in the Tangnest navy/teal palette, defined as CSS custom properties on `.tr-camp-reg`. Mobile-first: 48px inputs at 16px (no iOS zoom), name pairs stack on phones, a weighted price panel (24px amount, then "2 children · Package"), child rows as panels with a circular remove button that is hidden when only one row exists, a dashed "+ Add another child" button, and a full-width "Register and see my invoice" button that disables and reads "Registering…" on submit. Invalid fields get `aria-invalid` and a red border. Hand-written CSS, theme font, no framework.
- The stylesheet loads only on the configured registration page or any page whose content contains the shortcode (and as a fallback when the shortcode renders).
- No field `name`, nonce, `tr_camp_ts`, honeypot or validation/submit logic changed. No DB change (`DB_VERSION` stays 0.12.0).

### v0.12.2
- Changed: Camp registration now uses the existing packages — tick "Show on registration form" on any active, priced package with a product code. No separate camp packages, camp dates or camp prices
- Changed: A self-registered family starts today and runs for the package's duration (one month if the package has none)
- New: The Packages list shows which packages are on the registration form, and why a ticked one is held back
- Fix: The registration page no longer renders blank — it always shows the form or a message, and admins see the reason

### v0.12.1
- Fix: A failure while sending the camp registration emails can no longer stop the parent reaching their dashboard
- Changed: Emailed dashboard links now last 45 days instead of 14, so a camp registered well before it starts still works through the camp

### v0.12.0
- New: Holiday camps — one-off packages with their own dates and a single payment, kept out of monthly billing
- New: Parents can register themselves for a camp from a public form, off by default
- New: Robotics → Camps screen with its own revenue figures, reported apart from the programme
- New: Move a camp family into the 8-month programme in one step
- New: Per-package control over which camps appear on the public form

### v0.11.1
- Changed: The Invoices screen now opens on the current month rather than all time
- New: Monthly summary showing invoiced, collected, outstanding and collection rate per period
- Fix: The admin screen and the CLI no longer disagree about which invoices are overdue

### v0.11.0
- Fix: Invoices are now keyed on the billing cycle start date, not the period label — a label collision could silently skip a whole month's billing
- Fix: Cancelled and waived invoices no longer block a cycle from being regenerated
- Changed: The period label is now taken from the month the cycle ends in, so an invoice covering 26 Nov – 25 Dec reads 2026-12
- New: `wp tangnest backfill-cycle` creates invoices for a cycle that was missed
- New: The daily generator logs why each family was skipped
- Changed: An IremboPay webhook callback for an invoice that isn't ours now logs at debug level instead of info

### v0.10.5
- Changed: Phone numbers are now entered in full international format with a country code, not Rwanda-only

### v0.10.4
- Changed: Access links are now 48 characters instead of 125 — short /p/ path and a 22-character token
- Links already sent keep working; both token formats are accepted

### v0.10.3
- New: A "How many children?" selector (1–6) on the family add/edit screen's Add child section — changing it adds or removes blank rows to match, and the live price line updates immediately from the count, before any name is typed. Starts at the family's current active child count; removing a row and the selector stay in sync in both directions.

### v0.10.2
- Fix: `price_additional_child` is optional, not a sign of an incomplete package — `wp tangnest status`'s "Packages with incomplete pricing" no longer flags it; a family it actually blocks (4+ active children, no additional-child rate) now shows under a new "Families that cannot be priced" heading instead
- Fix: `wp tangnest consolidate-packages --execute` reports in past tense ("Updated"/"Reassigned"/"Archived") instead of "Would...", and the success line prints last, after the plan

### v0.10.1
- New: `wp tangnest consolidate-packages` reduces the 27 legacy packages to 9, reassigns families and archives the rest, refusing to run if any family's amount would change
- Fix: `wp tangnest status` grammar for a single incomplete package ("is missing part of its price table" vs "are missing part of their price tables")

### v0.10.0
- Changed: Packages now carry a monthly price for 1, 2, 3 and each additional child
- New: A family's amount is calculated from its active child count and updates as children are added or deactivated
- New: Negotiated per-family rates, recorded against the child count they were agreed for
- New: Programme duration is now set per family; the package duration is only a default and is optional
- New: The family form shows the new monthly amount live as children are added
- New: A pending invoice's amount can be edited with a recorded reason
- New: Change history on each family — children, amounts, rates and dates, with who and when
- Removed: Package-mismatch warnings, superseded by child-count pricing
- Note: IremboPay accepts any amount against a valid product code, so prices are set entirely in WordPress

### v0.9.4
- New: `wp tangnest test-product-amount` diagnostic for checking how IremboPay handles a product amount that differs from the one registered

### v0.9.3
- New: Students can be deactivated and reactivated, from both the Students list and the family screen
- New: Packages record their course and child count, so the right package can be matched automatically
- New: Warning and pre-selection when a family's child count no longer matches its package
- New: Option to update the current month's unpaid invoice when a package changes
- Changed: Inactive children now show greyed out on the parent dashboard

### v0.9.2
- New: `wp tangnest status` lists every active family that
  `TR_Invoice_Generator::is_billable()` rejects under a dedicated
  "Cannot be billed" heading — family ID, parent name, and the specific
  reason (no package, no active children, zero amount, or an
  already-ended programme). An active family that will never be
  invoiced is a silent revenue leak; it's now surfaced, not just
  excluded from the "next billing" projection
- The billability check now runs once per family and is shared by both
  the "next billing" projection and the new list, so the two can never
  disagree about which families are stranded

### v0.9.1
- Fix: `wp tangnest status`'s "Next billing" figure could report a date
  and count that didn't correspond to any family that would actually
  bill — it counted every active family with a billing day set, even
  one with no package (or no active children, or a zero amount, or an
  already-ended programme) that could never generate an invoice. Now
  shares `TR_Invoice_Generator::is_billable()`, the same has-package/
  has-children/positive-amount/programme-not-ended gate generation
  itself uses, so a stranded family's stale billing anchor can't surface
  as a phantom "next billing" date
- Confirmed (with new regression tests): a programme starting exactly
  today is treated as started, and a programme ending exactly today
  still bills — both boundaries were already correct, now locked in by
  an explicit equality test for each

### v0.9.0
- New: `wp tangnest` WP-CLI command set — `status` (system overview with
  flagged issues), `generate --dry-run` (preview invoice generation
  without writing or sending anything), `family <id>`, `invoices`, and
  `remind <invoice_id> --dry-run`
- Changed: `TR_Invoice_Generator` now splits its decision logic
  (`build_plan()`) from execution (`execute_plan()`) — the dry run and
  the real run share the exact same eligibility rules, not two copies
  of them

### v0.8.6
- Fix: families with a `0000-00-00` programme date were permanently
  skipped by invoice generation — a `NULL` date routed through a `%s`
  placeholder was silently written as `0000-00-00` instead of `NULL`,
  and the generator then read that as a real, long-past end date
- Migration converts existing `0000-00-00` programme dates to `NULL`

### v0.8.5
- Changed: the reminder email and reminder WhatsApp message are now a
  single line ("due in 3 days" / "due tomorrow" / "due today" / "1 day
  overdue" / "N days overdue") instead of repeating the welcome email's
  intro, children list and apology paragraph

### v0.8.4
- Fix: automatic emails and the reminder WhatsApp message now reuse the family's current message token while it's still valid instead of minting a new one on every send — every message sent within the 14-day window keeps working, not just the most recent one
- Fix: a welcome email's "Set your password" link now falls back to signing the parent straight into the dashboard if its one-time reset key has already been used (e.g. because the email was resent) — same privileged-capability guard as every other passwordless login path, so an admin or instructor is never auto-signed-in this way

### v0.8.3
- Changed: The INTYOZA LAB access-fees wording now appears in every parent-facing message, not just the welcome email — access-link email and WhatsApp, invoice-issued email, reminder email and WhatsApp, and the receipt email
- The reminder WhatsApp message keeps its amount-and-period line alongside the new wording, rather than losing that data

### v0.8.2
- New: A parent who sets their password via the welcome email's reset link is now signed in automatically and sent to the parent dashboard, instead of having to log in again right after proving control of the account
- The same privileged-capability guard as the passwordless access links applies — an admin or instructor account is never auto-signed-in this way

### v0.8.1
- New: Admin can set the start and end dates each invoice covers, and the due date
- New: Programme start and end dates on the family, respected by automatic billing
- Changed: Welcome email now describes managing and paying INTYOZA LAB access fees
- Changed: Student records are now name-only — date of birth, school and enrolment date removed from the forms

### v0.8.0
- Changed: Families now select a single package that sets their price, product code and duration
- Changed: Programs renamed to Packages, with a notes field for distinguishing price tiers
- Removed: Per-child program fees and the custom family bundle override
- Changed: Course progress is now tracked per family, since siblings finish together
- New: Delete actions for packages and families, blocked where records depend on them

### v0.7.1
- Fix: IremboPay payments were never marked paid — the merchant account's one callback URL is owned by the WooCommerce IremboPay plugin and cannot be changed, so our webhook never arrived
- New: intercepts that shared webhook route, claims only payloads matching one of our own invoices, and leaves everything else completely untouched for the WooCommerce plugin — LMS course payments are unaffected
- New: admin warning when this plugin's webhook secret is set but the WooCommerce plugin's is empty, since IremboPay then sends no signature and every webhook would otherwise be rejected

### v0.7.0
- Fix: Pay now and payment schedule links in emails now sign the parent in automatically
- New: Emails (and the routine WhatsApp payment reminder) carry their own message token, independent of the WhatsApp access link
- New: Message links are valid for 14 days and refresh with every automatic send
- New: Families screen shows the access link and message link statuses separately

### v0.6.2
- New: Delete row action and bulk action on the Invoices screen, restricted to cancelled invoices only — never available on pending, overdue, paid or waived invoices, re-checked server-side regardless of what was rendered
- Every deletion is logged at info level with the invoice ID, family ID, period, amount and the admin who did it

### v0.6.1
- Fix: the "Create new parent" fields on the family edit screen were visible (and appeared editable) even while "Use existing WordPress user" was selected
- New: editable Email, First name and Last name for the linked existing parent, pre-filled from the WordPress user record — updates the WP user and the plugin's parent_name/parent_email meta on save, with a collision check against other users' emails
- Every parent email change is logged at info level with the family ID and both addresses

### v0.6.0
- Changed: Monthly fees are now set on the program, not per family
- New: Family amounts calculate automatically from enrolled children
- New: Bundle override for families with a negotiated total
- New: Add several children to a family in one screen
- New: Warnings when a program has no IremboPay product code
- Fix: Removed the confusing amount field from the student form

### v0.5.1
- Fix: the v0.3.6 diagnostic debug logging fired on every front-end page load site-wide (not just the dashboard), even with no access token present — now only logs when a token is actually in the request
- New: "Debug logging" toggle in Robotics → Settings, off by default — gates only debug-level log lines; info, warning and error lines always write
- New: daily log rotation deletes log files older than 30 days

### v0.5.0
- New: Parents can pay their invoice online with IremboPay, from their dashboard or straight from an email — the invoice marks itself paid automatically, no admin touch required
- New: IremboPay settings under Robotics → Settings (keys, payment account, expiry, webhook secret, master on/off toggle)
- New: Webhook endpoint reconciles payment status with idempotent handling — a retried delivery never double-counts a payment
- New: "Check payment status" row action on the Invoices screen as a manual fallback if a webhook is ever missed
- New: Invoices screen shows the IremboPay invoice number and transaction ID for online payments
- Manual recording (cash, bank, mobile money) is unchanged — this adds a payment route, it does not replace one

### v0.4.1
- Fix: Invoice summary totals now reflect the filtered view correctly
- Fix: Invoice rows were missing their actions
- New: Row actions always visible and restyled for readability
- New: Parents are emailed automatically when an invoice is created
- New: Automatic payment reminders before and after the due date, configurable
- New: Manual email and WhatsApp reminder actions on every invoice
- Fix: WhatsApp actions open in a new tab instead of navigating away from admin

### v0.4.0
- New: Monthly invoices generated automatically on each family's billing day
- New: Invoices admin screen with status filters and collection summary
- New: Record cash, bank and mobile money payments
- New: Parents see their payment schedule and history on their dashboard

### v0.3.6
- Diagnostic: full logging of every access-link rejection path
- Fix: log timestamps now use site (Kigali) time via `current_time( 'mysql' )` instead of UTC, so log lines and DB rows can be compared directly

### v0.3.5
- Fix: WhatsApp access-link messages ran together with no line breaks — `wp_redirect()` sanitizes the Location header and strips every `%0d`/`%0a` as an HTTP response-splitting defense, silently deleting the message's line breaks after they were correctly assembled. The WhatsApp send now issues a raw `Location` header instead, bypassing that sanitizer for this fully self-constructed URL
- Fix: the "this link is no longer active" notice now expires after 60 seconds (was 2 minutes) as a backstop, on top of the existing delete-on-read; confirmed the v0.3.4 WhatsApp-in-app-browser fix is intact in the working tree

### v0.3.4
- Fix: the v0.3.3 link-previewer filter was blocking real parents — WhatsApp's in-app browser sends a User-Agent containing "WhatsApp/", which matched the crawler check and silently dropped genuine taps. The filter now also requires the absence of "Mozilla" (real browsers, including in-app browsers, always send it; bare server-side preview fetchers never do), so it catches actual crawlers without catching real visits
- Every skipped previewer request is now debug-logged with method and User-Agent

### v0.3.3
- Fix: access-link generation verifies a reused cached token against the family's stored hash before handing it out, and mints a fresh token on any mismatch — closes a real failure mode where a stale pre-0.3.2 token cache (7-day TTL) could survive alongside a newer, different token
- Fix: one-time cleanup on upgrade removes any leftover `tr_access_raw_*` transients from before 0.3.2
- Hardening (not the cause of the above): link-preview crawlers (WhatsApp, Facebook, Twitter, Slack, Telegram) and HEAD requests no longer touch or consume access tokens; device-slot increment now only happens after the auth cookie is actually set; every token validation attempt is debug-logged with User-Agent and method

### v0.3.2
- Fix: sending an access link over a second channel no longer invalidates the one just sent — links are reused while still usable, with an explicit "Regenerate link" action to force a fresh one
- Fix: WhatsApp access-link sends are now logged (success and failure), matching the email channel
- Fix: the raw-token cache used for reuse is capped to the grace window (was 7 days) and cleared as soon as a token is consumed

### v0.3.1
- New: Passwordless parent access via a private link, sendable over WhatsApp
- New: Links bind to the devices that open them and stop working afterwards
- New: One-click resend, copy and revoke actions on the Families screen
- New: Link status column showing whether a parent has opened their link

### v0.3.0
- New: Parents receive a welcome email with a secure set-password link when registered
- New: Parent dashboard showing their children and course progress
- New: Robotics → Settings page for choosing the dashboard page
- New: Resend welcome email and WhatsApp row actions on the Families list

### v0.2.0
- New: Programs, Families, Students and Enrollments admin screens
- New: Family billing anchor set from the first child's enrollment date
- New: Admin notice when family composition changes and the monthly amount needs review

### v0.1.1
- New: GitHub Actions workflow builds the plugin zip on every `v*` tag
- New: Self-updater checks GitHub Releases and shows updates in WordPress
- New: "Check for Updates" link on the Plugins screen

### 0.1.0
- Initial skeleton: plugin bootstrap, constants, logger, DB schema for families/students/programs/enrollments.
