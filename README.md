# School Inventory Management System

A full-stack **School & Computer Laboratory Inventory Management System** built with **Laravel 12**, **React (Vite)**, and **MySQL**, featuring role-based access control, stock movement tracking, equipment borrowing/returns, printable reports, and a complete audit trail.

---

## Features

- **Role-Based Access Control (RBAC):** `Administrator`, `Inventory Staff`, and `Viewer` permissions enforced via Laravel Gates. The first-party React SPA uses Sanctum session cookies; bearer tokens remain available to stateless API clients.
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

New or changed passwords must be at least 8 characters and include at least one uppercase letter, one lowercase letter, one number, and one punctuation or symbol character.

If upgrading a database created by an earlier release, change the existing Administrator password immediately. Running the seeder does not replace an Administrator account that already exists.

## Mailtrap SMTP for Local Testing

The password reset form sends reset emails through Laravel's configured mailer. To test delivery with Mailtrap, copy the SMTP host, port, username, and password from your Mailtrap Email Testing inbox into your local `.env` file:

```dotenv
MAIL_MAILER=smtp
MAIL_SCHEME=smtp
MAIL_HOST=your-mailtrap-smtp-host
MAIL_PORT=your-mailtrap-smtp-port
MAIL_USERNAME=your-mailtrap-username
MAIL_PASSWORD=your-mailtrap-password
MAIL_FROM_ADDRESS="no-reply@example.com"
MAIL_FROM_NAME="${APP_NAME}"
```

Replace the example values with the credentials shown in Mailtrap; do not commit them or share your `.env` file. Make sure `APP_URL` matches the address used to open the app, then run `php artisan config:clear` and restart the Laravel server. Mailtrap Email Testing captures messages for inspection and does not deliver them to real recipients; use Mailtrap Email Sending with a verified sender domain for real delivery.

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
