# TaxSaathi AI — Backend (Laravel 12, MVP)

AI-powered ITR filing for individuals (ITR-1 / ITR-2 / ITR-3 / ITR-4), in English and Hindi.
This is the full MVP backend. Login uses Sanctum tokens, there are 66 APIs, and the tax engine
follows the formulas in the Income Tax Department's AY 2026-27 Excel utilities (the CA workbooks).

> MVP has no third-party APIs. Document reading uses free tools only. Filing works like this:
> the user downloads the JSON and uploads it on incometax.gov.in. Direct e-filing through ERI
> is locked for Phase 2 (`POST /efile` returns 423).

---

## 1. Local setup (≈ 5 minutes)

Requirements: **PHP 8.2+** (extensions: mbstring, xml, curl, zip, gd, sqlite3 or pdo_mysql), **Composer 2**.

```bash
unzip taxsaathi-backend.zip && cd taxsaathi-backend
composer install
cp .env.example .env
php artisan key:generate

# Option A — SQLite (zero setup, default in .env)
touch database/database.sqlite
# Option B — MySQL: set DB_CONNECTION=mysql, DB_DATABASE=taxsaathi, DB_USERNAME, DB_PASSWORD in .env

php artisan migrate             # creates tables (no demo / sample data is seeded)
php artisan storage:link
php artisan serve               # http://localhost:8000
```

Shortcut: `composer run setup` runs the steps after `composer install`.

Open the app and **register** a new account — there is no demo user or sample data.

Tests: `php artisan test` (unit tests for the tax engine + one feature test that runs the whole flow on an in-memory database).

### Optional free tools for document reading
| Tool | For | Install |
|---|---|---|
| `qpdf` | Opening password-protected 26AS / AIS PDFs | `apt install qpdf` / `brew install qpdf` |
| `tesseract` | OCR for photos and scanned PDFs (English + Hindi) | `apt install tesseract-ocr tesseract-ocr-hin` |
| `pdftoppm` | Converting scanned PDF pages to images for OCR | `apt install poppler-utils` |

Without these tools, text PDFs, JSON (AIS), CSV and XLSX still work. Users can also type the figures manually.

---

## 2. Postman

Import these two files:
- `postman/TaxSaathi.postman_collection.json`
- `postman/TaxSaathi.local.postman_environment.json`

1. Run **0. Public & Auth → Register** (or **Login**). The `token` and `filing_id` are saved automatically.
2. Then go folder by folder: Step 1 → Step 7. Each folder ends with a **Complete step N** request.
3. Each step unlocks only after the previous one is complete (otherwise you get **423**). To test APIs in any order, set `STEP_LOCK=false` in `.env`.
4. For the language, set the collection variable `lang` to `hi`, or send `?lang=hi`. Every text is returned as `{en, hi}`.

Response format:
```json
{ "success": true, "message": { "en": "...", "hi": "..." }, "data": { ... } }
{ "success": false, "message": { "en": "...", "hi": "..." }, "errors": { "field": ["..."] } }   // 422
```

---

## 3. Flow → APIs (prefix `/api/v1`, header `Authorization: Bearer <token>`)

| Step | What happens | Main endpoints |
|---|---|---|
| 0 | Register / login, tax year, dashboard | `POST auth/register`, `POST auth/login`, `GET dashboard`, `POST filings` |
| 1 | Personal details, bank, residential status, 8 questions → ITR form with reasons | `PUT filings/{id}/personal`, `PUT filings/{id}/answers`, `GET filings/{id}/itr-form` |
| 2 | Upload documents (one or many files: `file` or `files[]`) → AI extraction → review/confirm → smart hints. Several Form 16s / salary slips / bank certificates are added up | `POST filings/{id}/documents`, `PUT documents/{doc}/confirm`, `POST filings/{id}/documents/manual`, `GET filings/{id}/documents` |
| 3 | Income auto-filled from documents (⚡ `field_sources`), editable | `GET/PUT filings/{id}/income` |
| 4 | Chapter VI-A deductions, limits, old/new applicability, "save more tax" hints | `GET/PUT filings/{id}/deductions` |
| 5 | Old vs new side by side, slab working, 87A, surcharge, cess, 234A/B/C/F | `GET filings/{id}/tax`, `PUT filings/{id}/regime`, `POST filings/{id}/tax/what-if` |
| 6 | Validation: health score, every check with `fix` (step + field) and `why`; errors block | `GET filings/{id}/validation`, `GET filings/{id}/validation/{check}/explain` |
| 7 | ITR-style preview, JSON download, PDF; e-filing locked | `GET filings/{id}/summary`, `GET filings/{id}/export/json?download=1`, `GET filings/{id}/export/pdf` |
| All | AI CA chat on every step (EN / HI / Hinglish) | `POST filings/{id}/chat`, `GET filings/{id}/chat` |

Complete a step: `POST filings/{id}/steps/{n}/complete`. If something is wrong you get 422 with a `blocking` list.
The full list of endpoints is in `docs/API.md` and the Postman collection.

---

## 4. AI CA and document extraction

**Chat (`AI_DRIVER`)**
- `rules` (default): a built-in rule-based CA. It is free, works offline, uses the user's real numbers, and answers in both languages.
- `openai`: any OpenAI-compatible API. Free options:
  - Google Gemini: `AI_BASE_URL=https://generativelanguage.googleapis.com/v1beta/openai`, `AI_MODEL=gemini-2.0-flash`
  - Groq: `AI_BASE_URL=https://api.groq.com/openai/v1`, `AI_MODEL=llama-3.3-70b-versatile`
  - Ollama (local): `AI_BASE_URL=http://localhost:11434/v1`, `AI_API_KEY=ollama`, `AI_MODEL=llama3.1`

  The LLM gets the live figures and open validation issues. It never sees the full PAN or bank account number. If the LLM fails, the rules CA answers instead.

**Extraction (`EXTRACTION_DRIVER=auto`)**
PDF text (smalot/pdfparser) → qpdf decrypt → OCR (tesseract) → rule parser (Form 16 / 26AS / AIS JSON / bank statement / P&L…).
If `EXTRACTION_USE_LLM=true`, the LLM also structures the fields. The result is always saved as `extracted`.
The user reviews it and **confirms** it (`confirmed`), and only then is it used in the return.
Several files of the same type are allowed for Form 16 (job change), salary slips, rent receipts, home loans, investment proofs, health insurance, bank certificates, donations, capital-gains statements, business bank statements and GST. Their figures are added up. For 26AS, AIS, TIS and books, a new upload replaces the old file.
Salary slips can replace Form 16 when the employer has not issued one. Validation warns if fewer than 12 months were uploaded.

---

## 4a. Every taxpayer type (individual, HUF, company, firm, AOP / BOI / AJP / local authority, trust / political party)

- The account type comes from the PAN's 4th letter at registration (`app/Tax/EntityKinds.php`). Each entity registers with its own PAN and email.

| PAN letter | Type | Flow | Return |
|---|---|---|---|
| P | Individual | personal (unchanged) | ITR-1/2/3/4 |
| H | HUF | personal — individual slabs, no 87A rebate, no salary, no individual-only deductions, karta verifies | ITR-2/3/4 |
| C | Company | corporate | ITR-6 (ITR-7 if registered u/s 11 / 10(23C)) |
| F | Firm / LLP | corporate | ITR-5 |
| A, B | AOP / BOI (society, club…) | corporate — slabs (new 115BAC or old), MMR u/s 167B, members | ITR-5, or ITR-7 when registered u/s 11 / 10(23C), or 13A (political party, AOP) |
| J | Artificial juridical person | corporate — slabs | ITR-5 / ITR-7 |
| L | Local authority | corporate — 30% flat, 12% surcharge above ₹1 Cr | ITR-5 |
| T | Trust | corporate — non-exempt: MMR (sec 164) on ITR-5; registered u/s 12AB / 10(23C): ITR-7 | ITR-5 / ITR-7 |
| G | Government | not supported | — |

- ITR-7 engine: `app/Tax/Exempt/*` (85% application, Form 9A / Form 10 accumulation, 11(3) lapse, 13(1)(c)/(d), 115BBI at 30%, 115BBC anonymous donations, 13A conditions for parties). The ITR-7 steps reuse the 8 corporate step numbers: 3 income & donations, 4 application (or 13A conditions), 5 accumulation, 6 tax.
- Not supported: co-operative societies, government PANs, 10(21) / 10(23A) / other ITR-7 categories, specific / beneficiary trusts.
- 8 steps: profile → documents (audited financials, tax audit report 3CA/3CB-3CD, 26AS, AIS, last year's return, partnership deed) → P&L + balance sheet → business income (tax-audit adjustments, block-wise depreciation, partners' 40(b)) → other income, losses, deductions, MAT → tax (normal vs MAT 115JB / AMT 115JC, 115BAA comparison, 234A/B/C, 234F) → validation → summary and JSON / PDF.
- Engine: `app/Tax/Corporate/*` with rates in `config/corporate_tax_rules.php`; APIs in `CorporateController` (`/filings/{id}/business…`). Tests: `tests/Unit/CorporateCalculatorTest.php`, `tests/Unit/EntityKindsTest.php`, `tests/Unit/HufTest.php`, `tests/Feature/CorporateFlowTest.php`.
- Not in the MVP: Ind AS companies, foreign-company specifics beyond the 35% rate, and the detailed schedules (ESOP, GST, foreign assets, capital-gains detail per asset). The ITR-5 / ITR-6 / ITR-7 JSON follows the utility's key names but has not been checked against the official schema — put the schema in `storage/app/itr-schemas` to validate it, and test-upload on the portal before real use.

## 5. Code map

```
config/tax_rules.php        All rates / limits / due dates per tax year (no year is hard-coded in code)
app/Tax/                    Pure-PHP tax engine (no Laravel) — unit-testable, reusable
  TaxCalculator.php         Salary, HP, OS, CG, BP, set-off, VI-A, slabs, 87A, surcharge + MR, cess, 288A/B rounding
  InterestCalculator.php    234A / 234B / 234C / 234F
  DeductionCalculator.php   80C/CCC/CCD(1)/(1B)/(2), 80D, 80DD, 80U, 80DDB, 80E/EE/EEA/EEB, 80G, 80GG, 80GGC, 80TTA/TTB
  BusinessCalculator.php    44AD / 44ADA / 44AE, books P&L, 44AB audit
  ItrFormSelector.php       ITR-1/2/3/4 with reasons
  ReturnValidator.php       All checks (bilingual, fix + why), health score
  ReturnPreviewBuilder.php  Part A, Schedule S/HP/BP/OS/CG/VI-A, Part B-TI/TTI
  ItrJsonBuilder.php        Offline-upload JSON
  Documents/                Document catalogue + auto-fill
app/Services/               FilingService (orchestration, step lock), Extraction/*, Ai/*, ItrSchemaValidator
app/Http/Controllers/Api/V1 Thin controllers (one per step)
```

---

## 6. Before production (important)

1. **Official JSON schema**: Download the ITR-1/2/3/4 schemas for AY 2026-27 from incometax.gov.in (Downloads → Schema).
   Save them in `storage/app/itr-schemas/` as `ITR-1_2026.json` etc. Every export is then schema-validated (`schema_validation` in the response).
   Without the schema, ITR-1/ITR-4 follow the official key names and ITR-2/ITR-3 contain the main schedules. Validate them before you upload.
2. Have a CA check `config/tax_rules.php` and `docs/TAX_LOGIC.md` every year.
3. Use `QUEUE_CONNECTION=database` with `php artisan queue:work`, so extraction runs in the background.
4. Hindi PDF: dompdf cannot render Devanagari properly. Keep the PDF in English, or print the summary JSON from the front end.
5. Use HTTPS. Personal details, income, deductions, document data and the uploaded files are encrypted with `APP_KEY` —
   **back up `APP_KEY` and never change it** on a server that has data. Add a data-retention policy (DPDP Act 2023).
6. Security settings (`.env`): `APP_ENV=production`, `APP_DEBUG=false`, SMTP mail for OTP codes, `FRONTEND_URLS`,
   `TRUSTED_PROXIES`, optional `VIRUS_SCAN=clamdscan` (ClamAV). Run `php artisan migrate` after pulling.

### Security in place
| Area | What is done |
|---|---|
| Login | Sanctum bearer tokens (stored hashed, expire after `SANCTUM_TOKEN_EXPIRATION`), bcrypt passwords (8+ chars, letters + numbers) |
| Email OTP | New accounts confirm their email with a 6-digit code; forgot-password by code. Codes are hashed, valid 10 min, 5 tries, resend after 60 s |
| Brute force | Per-IP limits (auth 10/min, code emails 3/min + 10/hour per email, uploads 30/min, API 120/min); account lock after 5 wrong passwords for 15 min; same response time for unknown accounts |
| Sessions | Password change logs out other devices; reset / "log out everywhere" logs out all; frontend logs out after 30 min idle |
| Data isolation | Every filing / document endpoint checks ownership (404 for others); the return PAN must be the account PAN; uploaded documents must belong to that PAN and the filing year |
| Encryption at rest | `filings.personal/income/deductions`, `documents.extracted_data/confirmed_data/raw_text` and uploaded files (APP_KEY, AES-256) |
| Uploads | Allowed types + size limit, optional ClamAV virus scan (fail closed), private storage, decrypted temp copies deleted after reading |
| HTTP | Security headers (nosniff, DENY framing, no-referrer, HSTS on HTTPS, no-store on API), strict CORS from `FRONTEND_URLS` |
| Audit | `login_events`: every login, failure, lock, OTP, password change (users see their last 20 in the app) |

---

## 7. Phase 2 hooks

- `POST filings/{id}/efile` is the place for the ERI submit + e-verify call.
- `filings.acknowledgement_no` and `filed_at` are already in the schema.
- `ExtractionService` already uses a driver structure. Add a paid OCR/KYC driver next to it.
# ITR-Backend
