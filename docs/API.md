# API reference (v1)

Base URL: `http://localhost:8000` · Auth: `Authorization: Bearer <token>` (all except *Public*) · Language: `?lang=hi` or `X-Lang: hi`.

Every response: `{ success, message?: {en,hi}, data }`. Errors: 401 (login), 404 (not yours / not found), 422 (validation or blocking checks), 423 (step locked / e-filing Phase 2).


## 0. Public & Auth

| Method | Path | Purpose |
|---|---|---|
| GET | `/api/v1/meta` | Meta (questions, documents, years) |
| GET | `/api/v1/tax-years` | Tax years |
| POST | `/api/v1/quick-estimate` | Quick estimate (no login) |
| POST | `/api/v1/auth/register` | Register — creates the user and a filing, and emails a 6-digit code. Returns `needs_verification: true` (no token yet). |
| POST | `/api/v1/auth/verify-email` | `{email, otp}` → confirms the email and returns the token + filing_id. |
| POST | `/api/v1/auth/resend-code` | `{email, purpose: verify\|reset}` → sends a new code (once a minute; same answer for unknown emails). |
| POST | `/api/v1/auth/login` | Login — login = email, mobile or PAN. 403 `code: email_unverified` (a code is emailed) · 429 `code: locked` after 5 wrong passwords (15 min). |
| POST | `/api/v1/auth/forgot-password` | `{email}` → emails a reset code. |
| POST | `/api/v1/auth/reset-password` | `{email, otp, password, password_confirmation}` → new password; every device is logged out. |
| GET | `/api/v1/auth/logins` | Last 20 sign-in events of the account (IP, device, time). |
| GET | `/api/v1/auth/me` | Me |
| PUT | `/api/v1/auth/me` | Update profile |
| PUT | `/api/v1/auth/password` | Change password (all other devices are logged out) |
| POST | `/api/v1/auth/logout` | Logout |

**Quick estimate (no login)** body:
```json
{
  "salary": 1500000,
  "deductions_80c": 150000,
  "deductions_80d": 25000,
  "age": 32
}
```

**Register** body:
```json
{
  "name": "Asha Verma",
  "email": "asha@example.com",
  "mobile": "9812345678",
  "pan": "ABCPV1234K",
  "dob": "1992-03-15",
  "password": "secret123",
  "password_confirmation": "secret123",
  "preferred_language": "hi"
}
```

**Login** body:
```json
{
  "login": "asha@example.com",
  "password": "secret123"
}
```

**Update profile** body:
```json
{
  "preferred_language": "hi"
}
```

**Change password** body:
```json
{
  "current_password": "secret123",
  "password": "newsecret123",
  "password_confirmation": "newsecret123"
}
```

## Step 0. Dashboard & filings

| Method | Path | Purpose |
|---|---|---|
| GET | `/api/v1/dashboard` | Dashboard (default year) |
| GET | `/api/v1/filings` | List filings |
| POST | `/api/v1/filings` | Start / open filing for a year — tax_year = FY start year (2025 = FY 2025-26 / AY 2026-27). |
| GET | `/api/v1/filings/{{filing_id}}` | Show filing |
| GET | `/api/v1/filings/{{filing_id}}/dashboard` | Filing dashboard |
| GET | `/api/v1/filings/{{filing_id}}/activity` | Activity log |

**Start / open filing for a year** body:
```json
{
  "tax_year": 2025
}
```

## Step 1. Personal & ITR form

| Method | Path | Purpose |
|---|---|---|
| GET | `/api/v1/filings/{{filing_id}}/personal` | Get personal + questions |
| PUT | `/api/v1/filings/{{filing_id}}/personal` | Update personal + bank |
| PUT | `/api/v1/filings/{{filing_id}}/answers` | Answer the 8 questions — business: none | presumptive (ITR-4) | regular (ITR-3) |
| GET | `/api/v1/filings/{{filing_id}}/itr-form` | Recommended ITR form |
| POST | `/api/v1/filings/{{filing_id}}/steps/1/complete` | Complete step 1 |

**Update personal + bank** body:
```json
{
  "fatherName": "Ram Verma",
  "gender": "F",
  "flatNo": "5",
  "address": "Park Street",
  "locality": "Park Circus",
  "city": "Kolkata",
  "state": "West Bengal",
  "pincode": "700016",
  "residency": "resident",
  "employer_category": "private",
  "bank": {
    "bankName": "State Bank of India",
    "accountNo": "123456789012",
    "ifsc": "SBIN0001234",
    "accountType": "SB"
  }
}
```

**Answer the 8 questions** body:
```json
{
  "salary": true,
  "houseProperty": "one",
  "capitalGains": true,
  "business": "none",
  "foreignAssets": false,
  "director": false,
  "agri": false,
  "highIncome": false
}
```

## Step 2. Documents

| Method | Path | Purpose |
|---|---|---|
| GET | `/api/v1/filings/{{filing_id}}/documents` | Checklist + uploaded documents |
| POST | `/api/v1/filings/{{filing_id}}/documents` | Upload document (PDF/JSON/image) — types: form16, salaryslip, form26as, ais, tis, rent, homeloan, inv80c, health, bank, donation, cg, bizbank, books, gst |
| POST | `/api/v1/filings/{{filing_id}}/documents` | Upload several files at once (e.g. 12 salary slips / 2 Form 16) — Multi-file types: form16, salaryslip, rent, homeloan, inv80c, health, bank, donation, cg, bizbank, gst. Figures of all files are added up. |
| POST | `/api/v1/filings/{{filing_id}}/documents/manual` | Manual entry (no file) |
| POST | `/api/v1/filings/{{filing_id}}/documents/tis/not-applicable` | Mark not applicable |
| GET | `/api/v1/documents/{{document_id}}` | Show document |
| POST | `/api/v1/documents/{{document_id}}/extract` | Re-run extraction (with password) |
| PUT | `/api/v1/documents/{{document_id}}/confirm` | Confirm / edit extracted data |
| GET | `/api/v1/documents/{{document_id}}/download` | Download original file |
| DELETE | `/api/v1/documents/{{document_id}}` | Delete document |
| POST | `/api/v1/filings/{{filing_id}}/autofill` | Auto-fill income & deductions |
| POST | `/api/v1/filings/{{filing_id}}/steps/2/complete` | Complete step 2 — Also auto-fills income and deductions from documents. |

**Manual entry (no file)** body:
```json
{
  "type": "bank",
  "data": {
    "savings": 12400,
    "fd": 42000,
    "tds": 4200
  }
}
```

**Mark not applicable** body:
```json
{
  "reason": "Not needed"
}
```

**Re-run extraction (with password)** body:
```json
{
  "password": "15031992"
}
```

**Confirm / edit extracted data** body:
```json
{
  "data": {
    "tdsSalary": 112000,
    "tdsBank": 4200,
    "advanceTax": 0
  }
}
```

**Auto-fill income & deductions** body:
```json
{
  "overwrite": false
}
```

## Step 3. Income

| Method | Path | Purpose |
|---|---|---|
| GET | `/api/v1/filings/{{filing_id}}/income` | Get income (+ computed heads) |
| PUT | `/api/v1/filings/{{filing_id}}/income` | Update salary |
| PUT | `/api/v1/filings/{{filing_id}}/income` | Update house property (list) |
| PUT | `/api/v1/filings/{{filing_id}}/income` | Update other sources + capital gains |
| PUT | `/api/v1/filings/{{filing_id}}/income` | Update business – presumptive (ITR-4) |
| PUT | `/api/v1/filings/{{filing_id}}/income` | Update business – books (ITR-3) |
| PUT | `/api/v1/filings/{{filing_id}}/income` | Update taxes paid (with challans) |
| POST | `/api/v1/filings/{{filing_id}}/income/custom` | Add custom income head |
| DELETE | `/api/v1/filings/{{filing_id}}/income/custom/0` | Remove custom income head |
| POST | `/api/v1/filings/{{filing_id}}/steps/3/complete` | Complete step 3 |

**Update salary** body:
```json
{
  "salary": {
    "employer": "Acme Technologies Pvt Ltd",
    "employerTan": "BLRA12345E",
    "gross": 1450000,
    "basic": 600000,
    "hraReceived": 240000,
    "rentPaid": 240000,
    "city": "Bengaluru",
    "profTax": 2500
  }
}
```

**Update house property (list)** body:
```json
{
  "houseProperties": [
    {
      "type": "self",
      "interest": 185000
    }
  ]
}
```

**Update other sources + capital gains** body:
```json
{
  "otherSources": {
    "savings": 12400,
    "fd": 42000,
    "dividend": 8500
  },
  "capitalGains": {
    "ltcg112A": 75000,
    "stcg111A": 0
  }
}
```

**Update business – presumptive (ITR-4)** body:
```json
{
  "business": {
    "tradeName": "Asha Designs",
    "nature": "Graphic design (freelance)",
    "adaReceipts": 1860000,
    "adaCash": 60000,
    "adaDeclared": 0,
    "debtors": 120000,
    "creditors": 20000,
    "stock": 0,
    "cashInHand": 15000,
    "bankBalance": 238000
  }
}
```

**Update business – books (ITR-3)** body:
```json
{
  "business": {
    "bookType": "business",
    "tradeName": "Sharma Interiors",
    "turnover": 4200000,
    "turnoverCash": 150000,
    "otherIncome": 25000,
    "expenses": 3350000,
    "depreciation": 120000
  }
}
```

**Update taxes paid (with challans)** body:
```json
{
  "taxesPaid": {
    "tdsSalary": 112000,
    "tdsOther": 4200,
    "advanceTaxPayments": [
      {
        "date": "2025-09-12",
        "amount": 20000,
        "bsrCode": "0510308",
        "challanNo": "12345"
      }
    ],
    "selfAssessmentPayments": []
  }
}
```

**Add custom income head** body:
```json
{
  "head": "Freelance writing",
  "amount": 25000
}
```

## Step 4. Deductions

| Method | Path | Purpose |
|---|---|---|
| GET | `/api/v1/filings/{{filing_id}}/deductions` | Get deductions (limits, regimes, hints) |
| PUT | `/api/v1/filings/{{filing_id}}/deductions` | Update deductions |
| POST | `/api/v1/filings/{{filing_id}}/steps/4/complete` | Complete step 4 |

**Update deductions** body:
```json
{
  "ppf": 50000,
  "elss": 40000,
  "lic": 24000,
  "ccd1b": 50000,
  "d80Self": 22000,
  "d80Parents": 30000,
  "parentsSenior": true,
  "e80": 0,
  "donations80G": [
    {
      "amount": 10000,
      "category": "50_no_limit",
      "mode": "other",
      "name": "Seva Trust",
      "pan": "AAATK4321Q"
    }
  ]
}
```

## Step 5. Tax calculation

| Method | Path | Purpose |
|---|---|---|
| GET | `/api/v1/filings/{{filing_id}}/tax` | Old vs new regime (full working) |
| PUT | `/api/v1/filings/{{filing_id}}/regime` | Choose regime (new / old / auto) |
| POST | `/api/v1/filings/{{filing_id}}/tax/what-if` | What-if (not saved) |
| POST | `/api/v1/filings/{{filing_id}}/steps/5/complete` | Complete step 5 |

**Choose regime (new / old / auto)** body:
```json
{
  "regime": "auto"
}
```

**What-if (not saved)** body:
```json
{
  "deductions": {
    "ccd1b": 50000
  }
}
```

## Step 6. Validation

| Method | Path | Purpose |
|---|---|---|
| GET | `/api/v1/filings/{{filing_id}}/validation` | Validation (health score) |
| GET | `/api/v1/filings/{{filing_id}}/validation?status=error` | Only errors |
| GET | `/api/v1/filings/{{filing_id}}/validation/tds/explain` | Why? (explain a check) |
| POST | `/api/v1/filings/{{filing_id}}/steps/6/complete` | Complete step 6 — Fails with 422 + blocking checks while any error remains. |

## Step 7. Summary & export

| Method | Path | Purpose |
|---|---|---|
| GET | `/api/v1/filings/{{filing_id}}/summary` | Return preview |
| GET | `/api/v1/filings/{{filing_id}}/export/json` | ITR JSON (view) |
| GET | `/api/v1/filings/{{filing_id}}/export/json?download=1` | ITR JSON (download file) |
| GET | `/api/v1/filings/{{filing_id}}/export/pdf` | PDF preview |
| POST | `/api/v1/filings/{{filing_id}}/efile` | E-file (Phase 2 – locked) |

## Corporate filing (ITR-5 / ITR-6 / ITR-7)

The PAN's 4th letter decides the account type at registration: **P** individual and **H** HUF (personal flow; HUF adds `kartaName`, `kartaPan` (4th letter P), `kartaFatherName` to `PUT /personal`), **C** company → ITR-6, **F** firm / LLP, **A** AOP, **B** BOI, **J** AJP, **L** local authority, **T** trust → ITR-5. **G** (government) is rejected, and so are Ind AS companies. For an entity, `dob` is the date of incorporation/formation and `registration_no` is optional (company: CIN, firm: LLPIN, others: registration no.).

A trust, AOP, BOI, AJP or company that sets `profile.exemption` to `sec11` / `sec10_23C` (with `profile.registration` {section, number, validFrom, validTo}) moves to **ITR-7**; an AOP that sets `sec13A` is a political party on ITR-7. `GET /filings/{id}` then returns `itr_form: "ITR-7"`.

A corporate filing has 8 steps: 1 profile · 2 documents · 3 financials (P&L + balance sheet) · 4 business income (adjustments, depreciation, partners) · 5 other income, losses, deductions, MAT · 6 tax · 7 validation · 8 summary. The individual endpoints (`/personal`, `/income`, `/deductions`, `/tax`) answer **409** for these filings; `/documents`, `/steps`, `/validation`, `/summary`, `/export/*` and `/chat` are shared.

| Method | Path | Purpose |
|---|---|---|
| POST | `/api/v1/auth/register` | Register company (PAN 4th letter C → ITR-6) |
| POST | `/api/v1/auth/register` | Register firm / LLP (PAN 4th letter F → ITR-5) |
| GET | `/api/v1/filings/{{filing_id}}/business` | Business data (all sections + result) |
| GET | `/api/v1/filings/{{filing_id}}/business/tax` | Tax computation (normal vs MAT/AMT, 115BAA compare) |
| PUT | `/api/v1/filings/{{filing_id}}/business/profile` | Step 1 — profile |
| PUT | `/api/v1/filings/{{filing_id}}/business/directors` | Step 1 — directors |
| PUT | `/api/v1/filings/{{filing_id}}/business/shareholders` | Step 1 — shareholders |
| POST | `/api/v1/filings/{{filing_id}}/documents/manual` | Step 2 — audited financials (manual entry) |
| PUT | `/api/v1/filings/{{filing_id}}/business/pl` | Step 3 — P&L |
| PUT | `/api/v1/filings/{{filing_id}}/business/bs` | Step 3 — balance sheet |
| PUT | `/api/v1/filings/{{filing_id}}/business/adjustments` | Step 4 — tax-audit adjustments |
| PUT | `/api/v1/filings/{{filing_id}}/business/depreciation` | Step 4 — depreciation blocks |
| PUT | `/api/v1/filings/{{filing_id}}/business/partners` | Step 4 — partners (firm only, 40(b)) |
| PUT | `/api/v1/filings/{{filing_id}}/business/other` | Step 5 — other income |
| PUT | `/api/v1/filings/{{filing_id}}/business/losses` | Step 5 — losses & credits |
| PUT | `/api/v1/filings/{{filing_id}}/business/deductions` | Step 5 — deductions |
| PUT | `/api/v1/filings/{{filing_id}}/business/mat` | Step 5 — MAT book-profit adjustments (company) |
| PUT | `/api/v1/filings/{{filing_id}}/business/taxes` | Step 6 — taxes paid |
| PUT | `/api/v1/filings/{{filing_id}}/business/members` | Step 1 — AOP / BOI members, `sharesDeterminate`, `allMembersCompanies` (167B) |
| PUT | `/api/v1/filings/{{filing_id}}/business/receipts` | ITR-7 step 3 — donations (voluntary, corpus, anonymous…) and other income |
| PUT | `/api/v1/filings/{{filing_id}}/business/application` | ITR-7 step 4 — application of income |
| PUT | `/api/v1/filings/{{filing_id}}/business/accumulation` | ITR-7 step 5 — Form 10 accumulation, Form 9A, earlier accumulations, 13(1) violations |
| PUT | `/api/v1/filings/{{filing_id}}/business/party` | ITR-7 (13A) — books, audit, 29C report, cash donations above ₹2,000 |

`PUT /business/{section}` sections: `profile`, `shareholders`, `directors`, `members`, `pl`, `bs`, `adjustments`, `depreciation`, `partners`, `other`, `losses`, `deductions`, `mat`, `taxes`, and for ITR-7 `receipts`, `application`, `accumulation`, `party`. An AOP / BOI / AJP / trust picks `profile.regime` `new` (115BAC, default) or `old`; a local authority and a firm are always `normal`. List sections (`partners`, `shareholders`, `directors`) take `{"items": [...]}` and replace the list. The PAN is always the account PAN; a firm's regime is always `normal`.

## AI CA chat

| Method | Path | Purpose |
|---|---|---|
| POST | `/api/v1/filings/{{filing_id}}/chat` | Ask (English) |
| POST | `/api/v1/filings/{{filing_id}}/chat` | Ask (Hindi) |
| POST | `/api/v1/filings/{{filing_id}}/chat` | Ask (Hinglish) |
| GET | `/api/v1/filings/{{filing_id}}/chat` | Chat history |
| DELETE | `/api/v1/filings/{{filing_id}}/chat` | Clear chat |
| POST | `/api/v1/chat` | General chat (no filing) |
| GET | `/api/v1/chat/suggestions?step=documents` | Suggestions for a step |

**Ask (English)** body:
```json
{
  "message": "Which regime is better for me?",
  "step": "tax"
}
```

**Ask (Hindi)** body:
```json
{
  "message": "मेरा रिफंड कितना आएगा?",
  "step": "summary",
  "lang": "hi"
}
```

**Ask (Hinglish)** body:
```json
{
  "message": "abhi kya baki hai?",
  "step": "validation"
}
```

**General chat (no filing)** body:
```json
{
  "message": "What is 44ADA?"
}
```
