# Bill Digitisation Tool

A REST API that turns photos of paper bills into structured data. Upload up to three photos of a bill, and Google Gemini reads the merchant, date, line items, quantities, prices, tax and total. The tool checks the maths, flags anything doubtful for review, and saves the bill to MySQL. It also learns from your corrections, so repeated mistakes on the same shop's bills get fixed automatically.

**Stack:** PHP 8 (strict types) · MySQL (PDO) · Google Gemini API (vision) · Apache

<!-- Add a screenshot or short GIF here: docs/demo.gif -->

## Features

- **Bill photo → structured data.** Reads printed and handwritten bills in English, Hindi or a mix, including multi-page bills (up to 3 photos).
- **Totals check.** Adds up the line items and compares the result with the printed total, marking each bill `match`, `tolerance`, `mismatch` or `unknown`.
- **Review flags.** Low-confidence fields and items are marked `needs_review` so a person can check them.
- **Learns from corrections.** When you edit a merchant or item name the AI got wrong, the fix is stored and applied to future bills.
- **Duplicate detection.** Warns when a bill with the same date and total (within tolerance) already exists.
- **Search, summary and export.** Filter bills by text, date range, amount and review status; get weekly and monthly spend by merchant; export to CSV.

## How it works

```
Photo(s) ─▶ POST /extract ─▶ Gemini (vision) ─▶ normalise ─▶ apply learned corrections
                                                         └─▶ totals check + duplicate check
                     ◀── draft for review ──┘
Reviewed draft ─▶ POST /bills ─▶ MySQL (bills, bill_items, bill_images) + record corrections
```

## Security

- Every endpoint except `/health` requires an `X-API-KEY` header, compared in constant time (`hash_equals`).
- All SQL uses PDO with real prepared statements (emulation off).
- Uploads are checked by their actual content type (`finfo`), not the file name, with size and count limits.
- Image paths are validated to block path traversal, and images are served only through the authenticated `/image` endpoint. `.htaccess` blocks direct access to `uploads/`, `Core/`, `migrations/` and config files.
- Server errors are logged; clients get a safe message (details only when `Debug_Mode` is on).
- CORS is limited to one configured frontend origin.

## Setup

Requirements: PHP 8.0+ with `curl`, `fileinfo` and `pdo_mysql`, MySQL 5.7+ or MariaDB, Apache (XAMPP works).

1. Clone into your web root, for example `C:\xampp\htdocs\bill_digitisation_tool`.
2. Create the database:
   ```
   mysql -u root -p < migrations/001_schema.sql
   ```
3. Copy `config.example.php` to `config.php` and fill in:
   - `DB_*`: your MySQL login
   - `GEMINI_API_KEY`: from [Google AI Studio](https://aistudio.google.com/apikey)
   - `BACKEND_API_KEY`: any long random string; your frontend sends it as `X-API-KEY`
   - `FRONTEND_ORIGIN`: the URL of your frontend (also update it in `.htaccess`)
4. Check it's running: `GET http://localhost/bill_digitisation_tool/Endpoints/health.php`

`config.php` is in `.gitignore`, so your keys stay on your machine.

## API

Base path: `/Endpoints/`. All responses are JSON `{ "ok": true, ... }` or `{ "ok": false, "error": "..." }`, except CSV export and images.

| Endpoint | Method | What it does |
|---|---|---|
| `health.php` | GET | Database and Gemini configuration status (no key needed) |
| `extract.php` | POST (multipart) | Upload `images[]` and get a draft extraction with duplicate warnings |
| `bills.php` | GET | List bills (`q`, `from`, `to`, `min_total`, `max_total`, `needs_review`) or one bill (`id`) |
| `bills.php` | POST | Save a reviewed bill |
| `bills.php` | PUT / PATCH | Update a bill and its items |
| `bills.php` | DELETE | Delete a bill and its images (`id`) |
| `summary.php` | GET | This week's and this month's spend, by merchant |
| `export.php` | GET | CSV export (optionally `bill_id`, `from`, `to`) |
| `image.php` | GET | A bill image (`bill_id`, `image_id`) |

Example:

```bash
curl -H "X-API-KEY: your-key" \
     -F "images[]=@bill.jpg" \
     http://localhost/bill_digitisation_tool/Endpoints/extract.php
```

## Database

`bills` (header and totals), `bill_items` (line items), `bill_images` (photo paths) and `corrections` (learned fixes), with foreign keys and cascading deletes. See `migrations/001_schema.sql`.
