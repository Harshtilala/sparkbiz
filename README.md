# MailMind

MailMind is a simple, clean AI-powered Gmail dashboard built with **Laravel 13 (PHP 8.5)** and **MySQL** (or SQLite). Users connect their Gmail account with Google OAuth 2.0, sync emails in controlled batches, read AI-generated 1–2 line summaries with High / Medium / Low priority scores, browse by Gmail category, safely preview HTML emails, and bulk-delete emails to Gmail Trash.

---

## 1. Tech Stack & Why

| Layer | Choice | Why |
|---|---|---|
| Backend | Laravel 13 (PHP 8.5) | Built-in auth sessions, CSRF, encryption casts, HTTP client (`Http::pool`), validation, migrations, and PHPUnit testing. |
| Database | MySQL (XAMPP) / SQLite | Relational schema with foreign keys, composite indexes, and a unique `(user_id, gmail_message_id)` constraint to guarantee no duplicate emails. |
| Gmail Integration | Google OAuth 2.0 + Gmail REST API (via Laravel `Http`) | Avoids heavy SDK dependencies (`google/apiclient`) and keeps OAuth token refresh, scopes, and error handling easy to read and explain. |
| AI Provider | Google Gemini Interactions API (`gemini-3.8-flash`), optional Groq (`llama-3.3-70b-versatile`) | Free-tier friendly JSON output with strict schema validation, single retry on invalid JSON, and safe fallback so AI errors never break sync. |
| Frontend | Blade templates + plain CSS (`public/css/mailmind.css`) + vanilla JS (`public/js/mailmind.js`) | Clean, fast, human-maintained webmail layout with **no Node/Vite build step required** to run locally. |
| HTML Safety | PHP `DOMDocument` allowlist (`HtmlSanitizer`) + `<iframe sandbox="">` | Defense-in-depth against XSS inside untrusted HTML emails. |

---

## 2. Feature Status (Done / Partial / Skipped)

### Must-Have Features — Done
- **A. Login and admin approval:** Email/password registration and login, session regeneration, logout, `Pending approval` page for new users, `.env`-driven `ADMIN_EMAILS` auto-approval, and admin `/admin/users` page to approve/revoke users.
- **B. Gmail connect and sync:** Google OAuth 2.0 (`access_type=offline`, `prompt=consent`, CSRF `state` verification), encrypted access/refresh token storage, date range selector (`1 / 3 / 6 / 12 months`, `all`), max **200 mails per click**, `Load next 200` pagination indicator when more remain, duplicate prevention via `whereIn` + DB unique index, stores sender, subject, text + HTML bodies, thread ID, Gmail category, and date, and shows **Reconnect Gmail** when tokens expire/are revoked.
- **C. AI summary and priority:** Requests JSON `{ "summary": "...", "score": 1-100 }`, maps `High >= 70`, `Medium >= 40`, else `Low`, retries **once** on invalid JSON, falls back safely on error/429 rate limit without breaking sync, and analyzes **only the newest `AI_MAX_EMAILS_PER_SYNC` (default 15) newly synced emails per sync**.
- **D. Mail list and detail:** Tabs for `All`, `Primary`, `Promotions`, `Social`, `Updates`, `Forums`, `Spam`, `Replied` with counts; newest-first default with `Highest priority first` toggle; compact rows showing sender, subject, summary, priority badge, and replied icon; **full email body loads only when opened** via `GET /emails/{id}`; HTML emails sanitized server-side and rendered inside `<iframe sandbox="">` with a Plain Text toggle.
- **E. Delete:** Checkboxes + `Select all` + `Delete` button calling `DELETE /emails/bulk` (max **200 IDs per request**), strictly scoped to the authenticated user, moves each email to Gmail Trash first, removes from DB only after Gmail confirms (or returns `404`), and returns exact `deleted_ids`.
- **F. Security:** Strict per-user scoping on every query (`$request->user()->emails()`), encrypted tokens hidden from JSON serialization, OAuth CSRF `state` check (`hash_equals`), CSRF protection on all mutations, rate limiting on login/register/sync, no secrets committed in Git, and complete `.env.example`.

### Partial Notes
- **Replied tab & icon:** The `Replied` tab, `is_replied` DB column, and replied icon are implemented in Must-Have D. Because the Should-Have *AI reply* feature is intentionally skipped, no replies are sent from inside MailMind yet, so newly synced messages default to `is_replied = false`.

### Should-Have Features — Skipped (per request)
- **AI reply** (draft/generate/send replies in-thread with `In-Reply-To` / `References` headers) — skipped.
- **AI agent chat** (natural-language inbox search/Q&A) — skipped.
- **Suggestion chips** (local zero-token quick insights) — skipped.

---

## 3. Setup Steps

### Prerequisites
- PHP >= 8.3 (tested on PHP 8.5.8) with `curl`, `dom`, `mbstring`, `openssl`, `pdo_mysql` (or `pdo_sqlite`)
- Composer >= 2
- MySQL (e.g., XAMPP) or SQLite

### Step 1: Clone and install dependencies
```bash
git clone <your-repo-url>
cd SparkBiz
composer install
```

### Step 2: Configure `.env`
```bash
cp .env.example .env
php artisan key:generate
```

Open `.env` and fill in your values:
```env
APP_NAME=MailMind
APP_URL=http://localhost:8000

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=SparkBiz
DB_USERNAME=root
DB_PASSWORD=

ADMIN_EMAILS=sparkbiz@gmail.com,harshtilala010@gmail.com
ADMIN_SEED_PASSWORD=

GOOGLE_CLIENT_ID=your-google-client-id
GOOGLE_CLIENT_SECRET=your-google-client-secret
GOOGLE_REDIRECT_URI=http://localhost:8000/gmail/callback

SYNC_MAX_MAILS=200

AI_PROVIDER=gemini
AI_MAX_EMAILS_PER_SYNC=15
AI_MAX_BODY_CHARS=2000
AI_TIMEOUT_SECONDS=20

GEMINI_API_KEY=your-gemini-api-key
GEMINI_MODEL=gemini-3.8-flash

# Optional alternative (set AI_PROVIDER=groq to use Groq)
GROQ_API_KEY=
GROQ_MODEL=llama-3.3-70b-versatile
```

> Make sure the database (`SparkBiz` for MySQL) exists before migrating.

### Step 3: Migrate and seed test/admin accounts
```bash
php artisan migrate
php artisan db:seed
```

Optional: to preview the inbox UI with 8 sample emails (including an XSS test email inside Spam) before connecting Google OAuth:
```bash
php artisan db:seed --class=DemoEmailSeeder
```

### Step 4: Configure Google OAuth 2.0
1. Open [Google Cloud Console](https://console.cloud.google.com/) and create/select a project.
2. Go to **APIs & Services → Library** and enable **Gmail API**.
3. Go to **APIs & Services → OAuth consent screen**:
   - Choose **External** (or Internal for Workspace).
   - Add the scope: `https://www.googleapis.com/auth/gmail.modify`.
   - Under **Test users**, add every Gmail address you will test with (required while app status is *Testing*).
4. Go to **APIs & Services → Credentials → Create Credentials → OAuth client ID**:
   - Application type: **Web application**.
   - Authorized redirect URI: `http://localhost:8000/gmail/callback` (must match `GOOGLE_REDIRECT_URI` exactly).
5. Copy **Client ID** and **Client Secret** into `.env`.

### Step 5: Get a free AI API key
- **Gemini (default):** Create a key in [Google AI Studio](https://aistudio.google.com/apikey) and paste it into `GEMINI_API_KEY`.
- **Groq (optional):** Create a key in [Groq Console](https://console.groq.com/keys), set `AI_PROVIDER=groq`, and paste it into `GROQ_API_KEY`.

### Step 6: Run the app
```bash
php artisan serve
```
Visit `http://localhost:8000`.

---

## 4. Test / Admin Login Accounts

After running `php artisan db:seed`:

| Role | Email | Password | Status |
|---|---|---|---|
| Admin (`.env`) | `sparkbiz@gmail.com` | `Admin@12345` *(or your `ADMIN_SEED_PASSWORD`)* | Auto-approved |
| Admin (`.env`) | `harshtilala010@gmail.com` | `Admin@12345` *(or your `ADMIN_SEED_PASSWORD`)* | Auto-approved |
| Regular user | `pending@example.com` | `User@12345` | Pending approval |

> These passwords are only for local development/evaluation. Set a strong `ADMIN_SEED_PASSWORD` or register your own accounts before deploying anywhere.

---

## 5. Key Engineering Decisions

1. **Token Limits & AI Reliability (`AiSummaryService`)**
   - Sync pulls up to `200` messages per click, but AI only summarizes the **newest `15` newly inserted emails** per sync (`AI_MAX_EMAILS_PER_SYNC`).
   - Each email body is stripped of HTML and truncated to `2000` characters (`AI_MAX_BODY_CHARS`) to keep token usage predictable on free tiers.
   - Requests ask for strict JSON `{ "summary", "score" }`. If parsing fails, the service retries **once** with a stricter reminder. If it fails again, times out, or hits `401/403/429`, it falls back safely to a message preview + score `50` (`Medium`).
   - On `401/403/429`, a batch circuit-breaker stops making further AI calls for that sync so syncing finishes immediately.

2. **Duplicate Prevention (`GmailService` + DB Constraint)**
   - First, `syncEmails()` checks which Gmail message IDs already exist for the current user (`whereIn('gmail_message_id', $messageIds)`) so already-synced messages are skipped before calling `messages.get`.
   - Second, messages are saved with `firstOrCreate()` backed by a database-level `UNIQUE(user_id, gmail_message_id)` index, so even concurrent sync clicks cannot insert duplicate rows.

3. **Safe HTML Email Rendering (`HtmlSanitizer` + Sandboxed Iframe)**
   - **Server-side allowlist:** `HtmlSanitizer` parses HTML with PHP's `DOMDocument`, removes dangerous elements completely (`script`, `style`, `iframe`, `object`, `embed`, `form`, `svg`, `math`, comments, etc.), strips all inline `on*` event handlers and `style` attributes, and allows only `http://`, `https://`, and `mailto:` links (forcing `target="_blank" rel="noopener noreferrer nofollow"`).
   - **Client-side isolation:** Sanitized HTML is wrapped with a strict `<meta http-equiv="Content-Security-Policy" content="default-src 'none'; img-src https: http:; style-src 'unsafe-inline';">` and displayed inside `<iframe sandbox="" srcdoc="...">` (no scripts, no forms, no same-origin access, no popups).

4. **Lazy Loading Email Bodies**
   - The inbox list query (`EmailController@index`) explicitly omits `body_text` and `body_html`.
   - Clicking a row calls `GET /emails/{id}`, which loads and sanitizes the full body only for that opened message.

5. **Safe Token Storage & Minimal OAuth Scope**
   - Only `https://www.googleapis.com/auth/gmail.modify` is requested (allows reading and moving to Trash, not permanent delete).
   - `access_token` and `refresh_token` use Laravel's `encrypted` Eloquent cast (AES-256 via `APP_KEY`) and are listed in `$hidden`.

---

## 6. Running Tests

```bash
php artisan test --compact
```

Tests run against an in-memory SQLite database (`phpunit.xml`) with faked Gmail and AI HTTP responses, covering registration/admin approval, OAuth state & encrypted tokens, sync deduplication, AI JSON retry/fallback/429 handling, tabs/sorting/lazy loading, cross-user isolation, bulk delete ownership/Gmail trash failure handling, and XSS HTML sanitization.

---

## 7. Known Issues & Limitations

- **Single-user-per-Gmail sync:** Each MailMind account connects one Gmail account (`gmail_accounts.user_id` is unique).
- **Synchronous sync request:** Syncing 200 fresh emails runs inside the web request using batched `Http::pool` calls (10 at a time). On slow connections or large batches with AI enabled, a single sync can take several seconds; moving sync to a Laravel Queue job is a natural next improvement.
- **No reply sending yet:** Because *AI reply* (Should-Have) is skipped, the `Replied` tab stays empty unless a message row is marked `is_replied = true` directly.
- **Google Testing Mode:** While an OAuth app is unverified in Google Cloud Console, only listed test users can connect, and refresh tokens expire after 7 days—when that happens, MailMind automatically detects `invalid_grant` and displays the **Reconnect Gmail** button.
- **Plain-text preview pagination:** Bulk delete works on the currently loaded page (up to 200 per API request). Clicking `Delete` removes rows from Gmail Trash and the DB, and refreshing updates tab counters.
