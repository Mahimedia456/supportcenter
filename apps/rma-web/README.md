# Support Center RMA Web

Standalone React + Vite frontend. Existing mobile and backend files are untouched.

## Run locally (Windows PowerShell)

```powershell
cd E:\Projects\Supportcenter
git switch rma-web
git pull origin rma-web
cd apps\rma-web
Copy-Item .env.example .env.local
notepad .env.local
npm ci
npm test
npm run dev
```

Set `SUPPORT_API_BASE_URL` in .env.local to the **current production Laravel API HTTPS base URL**, not the frontend URL. The Android source in this repository refers to an older Vercel origin; do not assume it is the current hosted Laravel endpoint. No username, password, tokens, Zendesk data or key go into Git.

## Vercel

Import `Mahimedia456/supportcenter` into a **separate** Vercel project. Set Root Directory to `apps/rma-web`, Framework Preset to Vite, and configure the server-only Environment Variable `SUPPORT_API_BASE_URL` with your current production HTTPS API. Leave the original API / Android projects alone. Deploy and test with the existing account.

The proxy only permits login, refresh, logout, published period reads and ticket conversation reads. Bearer auth is required for all support data reads. It does not have database access or Zendesk credentials. Browser sessions and conversation data are memory-only and cleared on sign out or reload.

## Workflow

- Sign in with the existing Support Center account; the workspace is determined by the API.
- Select the 30, 60 or 90 day published period. RMA classification follows the existing mobile field/form/tag-based logic. Click a region, device or category to filter.
- Click a ticket to load and read its complete server-returned conversation.
- Load conversations once for the selected period to search full message text and reuse it during the current login session. When all conversations are verified, Download AI-ready JSON exports the selected period as one private, structured knowledge dataset, including ticket IDs, categories, message text and visibility. This is read/search retrieval, not permanent AI model training.
- Select tickets or export all filtered conversations. Export waits for every conversation; if any fail, no incomplete PDF is generated. In the browser print dialog, choose **Save as PDF**. Individual conversation PDF is also available. The exported document contains private customer/support data.
- No new recurring cron is introduced. Refresh rereads the already-published period, managed by the existing server cron.

## API contract (from the repository's native Android client)

- POST /auth/login with email/password
- POST /auth/refresh with refreshToken
- POST /auth/logout with refreshToken and bearer access
- GET /api/zendesk-mobile-period?period=30|60|90 with bearer access
- GET /api/zendesk-ticket-conversation?ticketId=123 with bearer access

The frontend validates workspace, published period/version and conversation count. Production API contract, payload limits and credentials must be verified against the current Laravel server before a live rollout.

## AI knowledge retrieval

The selected period's conversations are retrieved and searchable in the current authorized browser session. The application does **not** train a ChatGPT model, write customer chats to a public repository, or send them to an external AI provider. For persistent automated AI knowledge retrieval, add a private server-side index and an explicitly configured AI provider to the current Laravel backend, with workspace-level authorization, retention and deletion controls. The current production Laravel source is not part of this Git repository and has not been modified.
