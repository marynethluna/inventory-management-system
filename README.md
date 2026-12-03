# School Inventory Management System

A full-stack **School & Computer Laboratory Inventory Management System** built with **Laravel 12**, **React (Vite)**, and **MySQL**, featuring role-based access control, stock movement tracking, equipment borrowing/returns, printable reports, and a complete audit trail.

---

## Features

- **Role-Based Access Control (RBAC):** `Administrator`, `Inventory Staff`, and `Viewer` permissions enforced via Laravel Gates. Each browser tab uses its own Sanctum bearer token, while application data changes synchronize across open tabs without sharing authentication state.
- **Inventory Management:** Full CRUD for equipment and school supplies, sequential item codes (`INV-0001`), low-stock/out-of-stock alerts, archiving, and restoration.
- **Stock Transactions:** Atomic `Stock In`, `Stock Out`, and `Adjustment` tracking with automatic balance calculation (`TXN-00001`). Consumables such as paper, markers, and ink stay in inventory and are issued through `Stock Out`.
- **Borrowing & Returns:** Track borrowable equipment (`BRW-0001`), expected return dates, overdue monitoring, and one-click return processing. Consumables are excluded from borrowing and return options.
- **Dashboard & Reports:** Real-time stock metrics, 7-day stock movement charts, category breakdowns, and CSV/printable reports.
- **Activity Logs & Settings:** Complete audit log of user actions plus customizable units, item conditions, and low-stock thresholds.

### Consumables and Stock Out

Consumables such as bond paper, markers, and printer ink remain in inventory for quantity and low-stock tracking, but are marked **Stock Out only** and cannot be borrowed. Record each issue with a Stock Out transaction and use its reason/remarks for the requester or purpose. Reusable assets such as printers, monitors, and peripherals can be marked borrowable and returned.

### User Roles

- **Administrator:** Manages user accounts, role assignments, all inventory records, borrowing/returns, product categories, storage places, settings, activity logs, and report generation/printing.
- **Inventory Staff:** Adds and updates products, records incoming/outgoing stock, records equipment borrows and returns, views transaction history and inventory reports, monitors available quantities, and receives low-stock notifications. Staff cannot manage user accounts, categories, storage places, or system settings; report export/printing is reserved for administrators.
- **Viewer:** Can view inventory information and inventory reports only. Transaction and borrowing details, report export, and printing are restricted.

---

## Prerequisites

Make sure the following are installed on your machine before setting up the project:

- **PHP 8.2 or higher**
- **Composer**
- **MySQL** (e.g., XAMPP, Laragon, WAMP, or standalone MySQL Server)
- **Node.js** 18+ & **npm** *(optional — only needed if you plan to edit and rebuild the React UI)*

---

## Quick Install & Run

### 1. Start MySQL
Open **XAMPP** (or Laragon/WAMP) and start **MySQL**. Create an empty database named `school_inventory`, or plan to set `DB_DATABASE` in `.env` to an existing empty database. Apache is only needed if you plan to serve the app through Apache instead of `php artisan serve`.

### 2. Clone the Repository
```bash
git clone [https://github.com/ginoyreyes/school-inventory-system-laravel.git](https://github.com/ginoyreyes/school-inventory-system-laravel.git)
cd school-inventory-system-laravel
```

### 3. Install & Setup
This prepares PHP dependencies, creates `.env`, generates the application key, and runs migrations:
```bash
composer setup
```

### 4. Configure the Initial Administrator
Set the following values in `.env` before seeding. Use an installation-specific username, email, and strong password; do not reuse or commit these values:
```dotenv
INITIAL_ADMIN_NAME="Your Administrator Name"
INITIAL_ADMIN_USERNAME=your-admin-username
INITIAL_ADMIN_EMAIL=your-admin@example.com
INITIAL_ADMIN_PASSWORD="Use a unique strong password"
```

Seed the initial Administrator and sample inventory:
```bash
php artisan db:seed --force
```

After seeding, remove `INITIAL_ADMIN_PASSWORD` from `.env` and run `php artisan config:clear` if configuration was cached.

### 5. Start the Server
```bash
php artisan serve
```

Open your browser and go to:
👉 **[http://127.0.0.1:8000](http://127.0.0.1:8000)**

---

## Administrator Login

There are no committed default Administrator credentials. Sign in using the username/email and password configured in `.env` before running the initial database seeder.

New or changed passwords must be at least 8 characters. Uppercase and lowercase letters, numbers, and symbols are optional; the live strength indicator encourages variety without making it mandatory.

If upgrading a database created by an earlier release, change the existing Administrator password immediately. Running the seeder does not replace an Administrator account that already exists.

## Forgot Password

The inventory application adapts this flow for its existing Laravel + React account system. All active Administrator, Inventory Staff, and Viewer accounts share the same sign-in and can reset by email. This is not a customer-only page: the application has no separate admin login or customer role. The flow is email-only because user accounts do not have a mobile-number field. It does not use SMS or a message webhook.

### Customer guide

1. On **Log in**, select **Forgot password?**. If you already entered your email on the sign-in page, it is carried to the reset form.
2. Enter the email address on your account and select **Send reset code**.
3. If an account matches, a 6-digit code and a one-click reset link are sent to that email. The page shows a masked address; the response does not confirm whether the account exists.
4. Enter the code and select **Verify code**. If the email is missing, check your spam folder. **Resend code** becomes available after 60 seconds.
5. Choose and confirm a new password of at least 8 characters. It must differ from your current password. A live indicator shows its strength based on length and optional character variety. A reset link in the email skips directly to this step.
6. After success, sign in with the new password. Existing sessions and API tokens are revoked; you will be signed out on all devices.

Codes and links expire after 15 minutes. A reset link or code can complete a reset only once.

### Developer / instructor flow

```text
Login → ForgotPassword.jsx
  → POST /api/auth/forgot { login }
  → generic response; eligible account gets an email with a code + reset link
      ├─ code → POST /api/auth/reset/verify { login, code }
      │        → POST /api/auth/reset { login, code, password, confirm_password }
      └─ link /reset-password?token=…
               → POST /api/auth/reset/verify { token }
               → POST /api/auth/reset { token, password, confirm_password }
  → update password, revoke sessions/tokens, send change-confirmation email
  → sign in with the new password
```

**API endpoints**

| Method and path | Request body | Result |
| --- | --- | --- |
| `POST /api/auth/forgot` | `{ "login": "person@example.com" }` | Always returns the same generic message, a masked `sent_to`, `expires_in: 900`, and `resend_after: 60`. Invalid email format returns 422. At most 3 reset emails are issued per account per 15 minutes, with a 60-second cooldown; capped requests still get the generic response and no new email. |
| `POST /api/auth/reset/verify` | `{ "login": "...", "code": "123456" }` or `{ "token": "..." }` | 200 when valid; 422 for a wrong code; 410 for an expired, missing, or used request; 429 after five wrong codes. Verification does not consume a valid code or link. |
| `POST /api/auth/reset` | `{ "login": "...", "code": "...", "password": "...", "confirm_password": "..." }` or `{ "token": "...", "password": "...", "confirm_password": "..." }` | 200 with `redirect: "/login"`; 422 for password/confirmation problems; 410 for an expired or used request; 429 for a locked request. |

The matching controller and flow logic are in `app/Http/Controllers/Api/AuthController.php` and `app/Services/PasswordResetService.php`. Reset records are stored in the SQL `password_reset_requests` table with `user_id`, SHA-256 `code_hash` and `token_hash`, email `channel`, masked `sent_to`, `attempts`, `expires_at`, `used_at`, `ip_address`, and timestamps. Expired records are pruned one day after expiry by the daily Laravel scheduler.

**Security controls and why they matter**

- Unknown and deactivated accounts receive the same generic answer, preventing account discovery. The displayed masked destination is derived from the submitted address.
- Only SHA-256 hashes of the code and link token are stored. A new request cancels older unused requests; valid credentials are claimed in a database transaction so concurrent requests cannot both reset the password.
- Each request expires after 15 minutes. Five incorrect code entries lock it; new requests are limited to 3 per account per 15 minutes and one per 60 seconds.
- The 8-character minimum is checked before code consumption, and the new password cannot match the current one. The browser strength indicator is informational; the server enforces the minimum without requiring specific character types.
- On reset, the password is hashed using the configured bcrypt hasher (the repository's example sets `BCRYPT_ROUNDS=12`), the remember token is rotated, database-backed sessions are removed, Sanctum tokens are revoked, and a password-changed email is sent.
- The default session configuration is `SESSION_DRIVER=database`. Keep database-backed sessions enabled for immediate all-device session revocation; Sanctum tokens are revoked regardless.
- The configured Laravel mailer delivers email. With `MAIL_MAILER=log` outside production, the page displays the code in a **Demo code** box so the flow can be exercised without an email provider. The demo code is never returned in production. Configure a real Laravel mailer for delivery to real inboxes; delivery does not use a custom webhook.

**FAQ**

- **I didn't get the code:** Check the spam folder and confirm the email address. Try **Resend code** after the 60-second cooldown. In local demo mode, use the displayed Demo code.
- **The code says expired:** Reset codes and links expire after 15 minutes. Start again and request a new one.
- **Too many wrong codes:** Five incorrect entries lock that request. Start again and request a new code, subject to the resend and account limits.
- **Can I use my mobile number?** No. This application currently supports email addresses only; it has no mobile-number field or SMS delivery.
- **Will I be logged out?** Yes. Database-backed sessions and Sanctum API tokens are revoked, and you must sign in again.

**Demo / defense checklist**

- [ ] Complete the email-code happy path and confirm the new password works at sign-in.
- [ ] Open a reset email link and verify it goes directly to the new-password step.
- [ ] Submit a wrong code five times; confirm the attempts-left messages and lockout.
- [ ] Use an expired link and then reuse a successful code or link; each must be rejected.
- [ ] Try the current password as the new password; confirm the code remains usable.
- [ ] Confirm an 8-character password with no uppercase letters, numbers, or symbols is accepted, while a password shorter than 8 characters is rejected.
- [ ] Request a reset for an unknown email; confirm the generic response and no email/reset record.
- [ ] With non-production `MAIL_MAILER=log`, confirm the Demo code appears. With a configured real mailer, confirm email delivery and that no demo code is returned; verify production never displays it.

---

## Optional: Rebuilding the React Frontend

The compiled frontend is already bundled inside `public/`, so no separate Node server is required. If you modify any React source files inside `client/src/`:

1. Build the production bundle:
   ```bash
   cd client
   npm install
   npm run build
   ```
2. Copy the compiled files from `client/dist/` into `public/`:
   - **Windows (CMD):**
     ```cmd
     xcopy /E /Y /I "dist\*" "..\public\"
     ```
   - **macOS / Linux:**
     ```bash
     cp -r dist/* ../public/
     ```

---

## Useful Commands

- **Reset the database to clean seeded data** *(deletes all existing records; configure `INITIAL_ADMIN_*` in `.env` first):*
  ```bash
  php artisan migrate:fresh --seed --force
  ```
  Remove `INITIAL_ADMIN_PASSWORD` from `.env` afterward and run `php artisan config:clear` if configuration was cached.
- **Clear configuration cache after changing `.env`:**
  ```bash
  php artisan config:clear
  ```
