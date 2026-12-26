# Vodafone Cash Verification — Starter MVP

A local-development starter for a centralized Vodafone Cash payment workflow.

## Important scope and limitations

This is a **working prototype**, not a production-ready payment integration:
- Users can register/login and upload receipt images.
- An admin can record a transaction from a trusted source and approve/reject receipts.
- The public dashboard exposes **only verified amount and status**.
- The prototype does **not** read Vodafone Cash SMS automatically. The `admin-create-transaction` endpoint is a controlled placeholder for a future authenticated SMS/provider integration.
- Do not treat screenshots or SMS text alone as definitive proof. For production, use an official/provider-confirmed transaction source or another independently authenticated source.
- Use test data only until the integration, security review, and hosting are complete.

## Requirements

- PHP 8.1+
- MySQL 8+ or MariaDB 10.4+
- Node.js 18+
- XAMPP (Apache/MySQL) or equivalent

## 1. Create the database

1. Start MySQL in XAMPP.
2. Open phpMyAdmin.
3. Import `database/schema.sql`.
4. Edit `backend/config.php` with your database credentials.

The schema creates a database named `vodafone_system`.

## 2. Configure the backend

From the project root, run:

```bash
cd backend
php -S 127.0.0.1:8000 -t public
```

Keep this terminal open.

If you prefer Apache/XAMPP, configure its document root to `backend/public` and make sure PHP sessions and file uploads are enabled. Do not expose the `backend` directory itself publicly.

## 3. Configure and run React

Open a second terminal:

```bash
cd frontend
npm install
npm run dev
```

Open the Vite URL shown in the terminal (usually http://localhost:5173).

The Vite development server proxies `/api` requests to `http://127.0.0.1:8000`.

## 4. Create an admin

Register a normal account through the website. Then run this SQL in phpMyAdmin, replacing the username:

```sql
UPDATE users SET role = 'admin' WHERE username = 'YOUR_USERNAME';
```

Log out and log back in. The Admin link will appear.

## 5. Prototype workflow

1. Register two accounts (one can be the payer).
2. Log in as the payer and upload a receipt image with amount and transaction reference.
3. Log in as admin.
4. Under **Transactions**, enter a transaction that you have independently confirmed using test data.
5. Under **Pending receipts**, approve only the matching receipt.
6. The public dashboard displays the verified amount and status only.

The prototype enforces one transaction per receipt and prevents a transaction from verifying multiple receipts.

## API overview

- `POST /api/register`
- `POST /api/login`
- `POST /api/logout`
- `GET /api/me`
- `POST /api/receipts`
- `GET /api/my-receipts`
- `GET /api/public/transactions`
- `GET /api/admin/receipts`
- `POST /api/admin/transactions`
- `POST /api/admin/receipts/{id}/decision`

All endpoints except registration, login, and the public transaction feed require a session. Admin endpoints require an admin account.

## Before production

- Replace the prototype transaction-entry mechanism with an official provider API/webhook or a properly authenticated integration.
- Add HTTPS, secure cookie settings, CSRF protection, rate limiting, email/phone verification, audit retention, backups, malware scanning, and monitoring.
- Store uploads outside the public web root; enforce file-size limits and inspect actual image MIME types.
- Review applicable Vodafone, provider, Egyptian legal, and privacy requirements.
- Never publish sender phone numbers, transaction references, receipt images, or raw SMS contents.
