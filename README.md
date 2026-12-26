# MailMind

MailMind is a simple AI-powered Gmail dashboard built with **Laravel 13** and **MySQL**.

You can sign up, get approved by an admin, connect your Gmail account, sync your emails, read short AI summaries with priority badges (**High / Medium / Low**), browse by category, search emails, safely view HTML emails, and delete emails in bulk (moved to Gmail Trash).

---

## 1. Tech Stack (and Why)

- **Laravel 13 (PHP 8.5):** Simple MVC structure with built-in auth, CSRF protection, validation, encryption, and HTTP client.
- **MySQL (or SQLite):** Stores users, encrypted Gmail tokens, and synced emails with a unique constraint to stop duplicates.
- **Google OAuth 2.0 + Gmail REST API:** Uses Laravel's `Http` client directly (no heavy SDK needed).
- **Gemini API (`gemini-3.5-flash-lite`) or Groq:** Free-tier AI used to create 1–2 line summaries and priority scores (`1–100`).
- **Blade + Plain CSS & JavaScript:** Clean UI with no Node/Vite build step needed.

---

## 2. What Is Done, Partial, and Skipped

### Done (All Must-Have Features A–F)
- **A. Login & Admin Approval:** Register, login, logout, `Pending approval` page for new users, auto-approved admin emails from `.env` (`ADMIN_EMAILS`), and an admin page (`/admin/users`) to approve or revoke users.
- **B. Gmail Connect & Sync:** Google OAuth 2.0 with encrypted refresh tokens, sync date range (`1 / 3 / 6 / 12 months / all`), cap of **200 emails per click**, `Load next 200` button when more remain, duplicate prevention, and `Reconnect Gmail` banner if the token expires.
- **C. AI Summary & Priority:** Returns JSON with a 1–2 line summary and score (`High ≥ 70`, `Medium ≥ 40`, `Low < 40`). Retries once on bad JSON, falls back safely on errors/rate limits (sync never breaks), and analyzes only the newest 15 emails per sync.
- **D. Mail List & Detail:** Tabs (`All`, `Primary`, `Promotions`, `Social`, `Updates`, `Forums`, `Spam`, `Replied`), `Newest first` / `Highest priority first` toggle, search bar, pagination (`25 / 50 / 100 / 200`), lazy body loading (full body loads only when opened), safe HTML preview, and a per-email **Analyze email** button inside the reading pane.
- **E. Bulk Delete:** Checkboxes + `Select all` + `Delete` (max 200 per request). Moves only your own emails to **Gmail Trash** first, then removes them from the database, and returns the exact deleted IDs.
- **F. Security:** Every query is scoped to the logged-in user, tokens are encrypted and hidden, OAuth `state` is checked, CSRF & rate limiting are enabled, and no secrets are in the repo.
- **AI Reply (Should-Have):** Reply box inside the reading pane with **Auto-generate reply** / **Improve draft with AI**, sends in the same Gmail thread (`In-Reply-To` / `References` headers + `threadId`), saves sent replies in the `replies` table, shows reply history, and marks the email as replied (`Replied` tab + icon).

### Skipped (Should-Have)
- AI agent chat
- Suggestion chips

---

## 3. Setup Steps

### Requirements
- PHP 8.3+
- Composer
- MySQL (e.g. XAMPP) or SQLite

### Step 1: Install project
```bash
git clone https://github.com/Harshtilala/sparkbiz.git
cd sparkbiz
composer install
```

### Step 2: Create `.env`
```bash
cp .env.example .env
php artisan key:generate
```
Update these values in `.env`:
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

GOOGLE_CLIENT_ID=your-google-client-id
GOOGLE_CLIENT_SECRET=your-google-client-secret
GOOGLE_REDIRECT_URI=http://localhost:8000/gmail/callback

AI_PROVIDER=gemini
GEMINI_API_KEY=your-gemini-api-key
GEMINI_MODEL=gemini-3.5-flash-lite
```

*(Optional: To use Groq instead of Gemini, set `AI_PROVIDER=groq` and add `GROQ_API_KEY`.)*

### Step 3: Database & Seed
Make sure the `SparkBiz` database exists in MySQL, then run:
```bash
php artisan migrate
php artisan db:seed
```

*(Optional preview data without Gmail OAuth:)*
```bash
php artisan db:seed --class=DemoEmailSeeder
```

### Step 4: Set Up Google OAuth 2.0
1. Open [Google Cloud Console](https://console.cloud.google.com/) and create/select a project.
2. Go to **APIs & Services → Library** and enable **Gmail API**.
3. Go to **Google Auth Platform → Branding** and fill in App name and emails.
4. Go to **Google Auth Platform → Data Access** and add this scope:
   `https://www.googleapis.com/auth/gmail.modify`
5. Go to **Google Auth Platform → Audience**:
   - Keep **Testing** mode and add your Gmail address under **Test users**, OR click **PUBLISH APP** to allow any Gmail account.
6. Go to **Google Auth Platform → Clients → Create Client** (Web application):
   - Add this **Authorized redirect URI**: `http://localhost:8000/gmail/callback`
7. Copy the **Client ID** and **Client Secret** into your local `.env`.

### Step 5: Get a Free AI Key
- **Gemini:** https://aistudio.google.com/apikey
- **Groq (optional):** https://console.groq.com/keys

### Step 6: Run the App
```bash
php artisan config:clear
php artisan serve
```
Open: `http://localhost:8000`

---

## 4. Test / Admin Login

After running `php artisan db:seed`:

| Role | Email | Password | Status |
|---|---|---|---|
| Admin | `sparkbiz@gmail.com` | `Admin@12345` | Approved (Admin) |
| Admin | `harshtilala010@gmail.com` | `Admin@12345` | Approved (Admin) |
| Demo User | `pending@example.com` | `User@12345` | Pending approval |

*(Change these passwords before using in production.)*

---

## 5. Key Decisions

- **Token Limits:** Sync analyzes only the newest `15` new emails per click in **one batch API call** (to avoid free-tier 429 rate limits). Long email bodies are trimmed before sending to AI. If AI fails or returns bad JSON twice, it falls back safely so sync never breaks.
- **Duplicate Prevention:** Before fetching email details, MailMind skips `gmail_message_id` values that already exist for the user. The database also has a `UNIQUE(user_id, gmail_message_id)` index with `firstOrCreate()`.
- **HTML Safety:** Email HTML is cleaned on the server using PHP `DOMDocument` (`HtmlSanitizer` removes `<script>`, `<iframe>`, `<form>`, `on*` handlers, `style`, and `javascript:` links), then shown inside a sandboxed `<iframe sandbox="">` with a strict Content-Security-Policy.
- **Token Security:** Only `gmail.modify` scope is requested. Access and refresh tokens are encrypted with `APP_KEY` and hidden from JSON responses.

---

## 6. Known Issues

- **Google Testing Mode:** Refresh tokens expire after 7 days in Testing mode. MailMind detects this automatically and shows a **Reconnect Gmail** button.
- **Gmail Rate Limits on Large Syncs:** Fetching 200 fresh emails at once can occasionally trigger temporary `403` limits from Google; MailMind uses small batches (3 at a time) with automatic retry/backoff to minimize skipped messages.
- **Sync Runs in Request:** Syncing 200 new emails runs synchronously inside the web request; moving it to a background queue is a good future improvement.

---

## 7. Run Tests

```bash
php artisan test --compact
```
All 33 tests run on an in-memory SQLite database with faked Google and AI responses.

For a full beginner walkthrough of the code and diagrams, see `docs/MailMind_Complete_Guide.pdf`.
