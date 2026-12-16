# The Reading Room — Library Management System

A full-stack digital Library Management System built with **PHP**, **PDO**, and **PostgreSQL** (Neon). It combines genre-curated catalog discovery, transactional book circulation, role-based staff workbenches, protected byte-range PDF streaming with an in-browser PDF.js reader, Google OAuth 2.0 sign-in, and membership billing with pure-PHP PDF receipt generation.

---

## Table of Contents

- [Features](#features)
- [Tech Stack](#tech-stack)
- [Project Structure](#project-structure)
- [Database Schema](#database-schema)
- [User Roles & Permissions](#user-roles--permissions)
- [Book Index Genre Prefixes](#book-index-genre-prefixes)
- [Getting Started](#getting-started)
  - [Prerequisites](#prerequisites)
  - [Installation](#installation)
  - [Environment Configuration](#environment-configuration)
  - [Google OAuth Setup](#google-oauth-setup)
- [Key Workflows](#key-workflows)

---

## Features

### Member Experience
- **Curated Landing & Full Inventory Catalog (`index.php`, `catalog.php`)**:
  - Browse genre-grouped horizontal shelves on the home page or explore the complete two-column inventory with aisle filtering, live multi-word search (title, author, ISBN, genre, publisher, publication year, and book index), and availability/wishlist filters.
  - Book covers are dynamically fetched via the [Open Library Covers API](https://openlibrary.org/dev/docs/api/covers).
- **Atomic Book Borrowing & Returns (`borrow_action.php`, `return_action.php`)**:
  - Uses PostgreSQL transactions and `SELECT ... FOR UPDATE` row locking to prevent race conditions on available stock.
  - Enforces active membership status, per-member borrowing limits (default `5` concurrent loans), duplicate-loan prevention, and a `14 days` loan period (`LOAN_DURATION_INTERVAL`).
  - Automatic return synchronization (`syncExpiredLoansAutoReturn` in `config/db.php`) closes expired `Issued` loans and restores `available_copies`.
- **Protected In-Browser Digital Reader (`read_book.php`, `stream_pdf.php`)**:
  - Verifies active session and either an active non-expired loan (for members) or staff privileges before serving a PDF.
  - Streams local files from `uploads/pdfs/` using HTTP `206 Partial Content` byte-range requests (and redirects safely for external `http(s)://` PDF URLs).
  - Renders pages on an HTML5 `<canvas>` via **PDF.js (`3.11.174`)** with page-jump input, zoom controls (`75%`–`250%`), keyboard arrow navigation, disabled right-click context menu, and blocked save/print/source shortcuts (`Ctrl/Cmd + S/P/U`).
- **Wishlist, Profile & Reading Themes (`wishlist_action.php`, `profile.php`)**:
  - Save/remove books to a personal wishlist and borrow directly when available.
  - Edit member details, upload custom profile avatars (`JPG`, `PNG`, `WEBP` up to 2 MB stored in `uploads/avatars/`), or choose preset DiceBear/initial avatars.
  - Switch between four persistent UI themes stored in `localStorage` (`rr_theme`): **Ice Blue** (default), **Pure White**, **Parchment**, and **Dark Mode**.
- **Membership Plans & PDF Receipts (`payment_gateway.php`, `membership.php`)**:
  - Supports simulated registration and renewal checkout across four plans:
    - **1 Month Plan**: INR 50.00
    - **Quarterly Plan (3 Months)**: INR 150.00
    - **Half-Yearly Plan (6 Months)**: INR 300.00
    - **Full Year Plan (12 Months)**: INR 500.00
  - Generates downloadable, standards-compliant **PDF 1.4** payment receipts in pure PHP (no third-party PDF library required) and displays member billing history in `membership.php`.

### Staff & Administration
- **Cataloger / System Manager Workbench (`admin_dashboard.php`, `services/CatalogueService.php`)**:
  - Add books with automatic sequential genre-prefixed `book_index` generation (e.g., `CS-01`, `SF-02`) and one-click **Open Library API** metadata auto-fill by ISBN.
  - Upload, replace, preview, or unlink digital PDF editions (`application/pdf` MIME-verified via `finfo`).
  - Soft-delete/restore books from the public catalog, or permanently delete soft-deleted records (cascading loan/wishlist cleanup and removing local PDFs).
- **Librarian Circulation Dashboard (`librarian_dashboard.php`)**:
  - Real-time KPI summary cards (total borrowing records, active loans, returned books).
  - Searchable and filterable circulation ledger (`All`, `Issued`, `Pending`, `Returned`) with member-level and book-level aggregated summaries and direct PDF preview links.

### Authentication & Recovery
- **Standard Auth & Password Recovery (`login.php`, `register.php`, `forgot_password.php`, `reset_password.php`)**:
  - Secure password hashing via PHP `password_hash()` / `password_verify()` and enforced password strength (minimum 8 characters, uppercase, lowercase, digit, and special character).
  - Staff sign-up (`Librarian`, `Cataloger`) gated by configurable referral codes in `register.php` to bypass membership checkout.
- **Google OAuth 2.0 (`google_oauth.php`)**:
  - CSRF-protected (`state` token) OAuth 2.0 Authorization Code flow that authenticates existing users or provisions new `Member` accounts with their Google profile picture.

---

## Tech Stack

| Layer | Technology |
| --- | --- |
| **Backend** | PHP (8.x recommended) with `PDO` (`pdo_pgsql`), `curl`, `fileinfo`, `iconv` |
| **Database** | PostgreSQL (configured for Neon serverless PostgreSQL with SSL) |
| **Frontend** | HTML5, CSS3 (CSS custom properties & 4 themes in `assets/style.css`), Vanilla JS |
| **PDF Rendering** | [PDF.js v3.11.174](https://mozilla.github.io/pdf.js/) (CDN) |
| **External APIs** | Google OAuth 2.0, Open Library Books & Covers API, DiceBear Avatars API, Google Fonts (`Inter`, `Libre Baskerville`) |

---

## Project Structure

```text
Library_Management_System/
├── assets/
│   ├── bgs.png                   # Background asset
│   ├── logo.png                  # Brand logo
│   └── style.css                 # Unified design system & theme tokens
├── config/
│   ├── db.php                    # .env loader, PostgreSQL PDO connection & auto-return sync
│   └── google.json               # OAuth credentials file (gitignored)
├── services/
│   ├── AccountService.php        # Registration, login, and password recovery helpers
│   ├── AdminService.php          # Member status updates, renewals, overdue & transaction queries
│   ├── CatalogueService.php      # Search, auto book indexing, PDF upload/removal, soft/hard delete
│   ├── CirculationService.php    # Transactional borrowing, history, and fine calculation helpers
│   └── LibrarianService.php      # Pending approvals & circulation desk helpers
├── uploads/
│   ├── avatars/                  # Uploaded member profile pictures
│   └── pdfs/                     # Stored digital book PDFs
├── admin_dashboard.php           # Staff Workbench (Cataloger & System Manager)
├── borrow_action.php             # Transactional book checkout endpoint
├── catalog.php                   # Full inventory search & genre aisle explorer
├── forgot_password.php           # Step 1 of password recovery (email verification)
├── google_oauth.php              # Google OAuth 2.0 handler
├── index.php                     # Curated genre shelves landing page & FAQs
├── librarian_dashboard.php       # Librarian circulation ledger & analytics
├── login.php                     # Member & staff sign-in page
├── membership.php                # Membership status, billing history & PDF receipts
├── my_loans.php                  # Member active loans & borrowing history
├── payment_gateway.php           # Membership plan checkout & PDF 1.4 receipt generator
├── profile.php                   # Profile settings, avatar picker, theme switcher & bookshelf
├── read_book.php                 # PDF.js read-only canvas viewer
├── register.php                  # Member & referral-gated staff registration
├── reset_password.php            # Step 2 of password recovery (new password)
├── return_action.php             # Transactional book return endpoint
├── stream_pdf.php                # Authorized byte-range PDF streaming endpoint
├── wishlist_action.php           # Toggle wishlist items
├── .env                          # Environment variables (gitignored)
├── .gitignore                    # Ignores .env and config/google.json
└── README.md
```

---

## Database Schema

The application expects a PostgreSQL database containing the following five core tables:

| Table | Purpose | Key Columns |
| --- | --- | --- |
| `members` | User accounts, roles, membership validity & avatars | `member_id`, `full_name`, `email`, `phone_number`, `address`, `password_hash`, `role`, `account_status`, `expiry_date`, `max_borrowing_limit`, `profile_pic`, `created_at` |
| `books` | Catalog inventory, stock counts & digital PDF paths | `book_id`, `isbn`, `title`, `author`, `publisher`, `genre_category`, `publication_year`, `book_index`, `rack_location`, `total_copies`, `available_copies`, `is_deleted`, `pdf_path` |
| `borrowings` | Loan lifecycle (`Pending`, `Issued`, `Returned`) | `borrowing_id`, `member_id`, `book_id`, `issue_date`, `due_date`, `return_date`, `loan_status`, `fine_amount` |
| `wishlist` | Member saved books | `wishlist_id`, `member_id`, `book_id`, `added_at` |
| `transactions` | Membership registration & renewal payment records | `transaction_id`, `member_id`, `payment_type`, `amount`, `payment_method`, `gateway_ref_id`, `status`, `created_at` |

> **Note:** Foreign keys from `borrowings` and `wishlist` to `books` are expected to use `ON DELETE CASCADE` for permanent book deletion in `CatalogueService::permanentlyDeleteBook()`.

---

## User Roles & Permissions

| Role | Borrow & Wishlist | Read PDFs | Staff Workbench (`admin_dashboard.php`) | Librarian Dashboard (`librarian_dashboard.php`) |
| --- | --- | --- | --- | --- |
| **Member** | Yes (up to 5 active loans) | Active loans only | No | No |
| **Librarian** | No (view-only catalog) | Preview any book | Authorization supported | Yes |
| **Cataloger** | No (view-only catalog) | Preview any book | Yes | No |
| **System Manager** | No (view-only catalog) | Preview any book | Yes | Yes |

---

## Book Index Genre Prefixes

`CatalogueService` automatically generates sequential, immutable `book_index` identifiers (e.g., `CS-01`, `SF-02`) based on the selected genre:

| Genre | Prefix | Genre | Prefix |
| --- | --- | --- | --- |
| Computer Science | `CS` | Kids Story-books | `KS` |
| Science Fiction | `SF` | Science & Nature | `SN` |
| Fantasy | `FN` | Economics | `EC` |
| Philosophy | `PH` | Mythology | `MT` |
| Literature | `LT` | Poetry & Drama | `PD` |
| Biography | `BG` | Sports | `SP` |
| Psychology | `PS` | Romance | `RM` |
| Mystery & Thriller | `MY` | *Other / Fallback* | `GN` |

---

## Getting Started

### Prerequisites
- **PHP 8.0+** (e.g., via [XAMPP](https://www.apachefriends.org/)) with the following extensions enabled in `php.ini`:
  - `pdo_pgsql` and `pgsql`
  - `curl`
  - `fileinfo`
  - `iconv`
  - `mbstring`
- **PostgreSQL** database (local PostgreSQL or [Neon](https://neon.tech/) serverless PostgreSQL)
- **Apache** or PHP built-in development server

### Installation

1. **Clone the repository** into your web server root (e.g., `htdocs` for XAMPP):
   ```bash
   git clone https://github.com/aritrachakraborty2909-hub/Library_Management_System.git
   cd Library_Management_System
   ```

2. **Ensure upload directories are writable** by the web server:
   - `uploads/pdfs/`
   - `uploads/avatars/`

3. **Configure environment variables** (see [Environment Configuration](#environment-configuration)).

4. **Start Apache** (via XAMPP Control Panel) and open:
   ```text
   http://localhost/Library_Management_System/index.php
   ```

### Environment Configuration

Create a `.env` file in the project root (excluded from Git via `.gitignore`):

```env
# PostgreSQL / Neon Database Connection
DB_HOST=your-neon-or-postgres-host
DB_PORT=5432
DB_NAME=neondb
DB_USER=neondb_owner
DB_PASS=your_database_password
DB_SSLMODE=require

# Google OAuth 2.0 (Optional — required for "Continue with Google")
GOOGLE_CLIENT_ID=your_google_client_id
GOOGLE_CLIENT_SECRET=your_google_client_secret
GOOGLE_REDIRECT_URI=https://your-domain.com/google_oauth.php
```

> **Neon & XAMPP Note:** `config/db.php` automatically extracts the Neon endpoint ID from `DB_HOST` and passes `options=endpoint=<endpointId>` in the PDO DSN so XAMPP's `libpq` connects cleanly to Neon.

### Google OAuth Setup

1. Create OAuth 2.0 credentials in the [Google Cloud Console](https://console.cloud.google.com/).
2. Add your authorized redirect URI(s):
   - Local XAMPP: `http://localhost/Library_Management_System/google_oauth.php`
   - Production: matches `GOOGLE_REDIRECT_URI` in `.env`.
3. Add `GOOGLE_CLIENT_ID` and `GOOGLE_CLIENT_SECRET` to `.env`.

---

## Key Workflows

1. **New Member Onboarding**: `register.php` validates fields -> stores pending details in session -> redirects to `payment_gateway.php?purpose=registration` -> creates `members` row + `transactions` row atomically -> offers PDF receipt download.
2. **Staff Onboarding**: `register.php` accepts `Librarian` or `Cataloger` roles with a matching referral code (`$staffReferralCodes` in `register.php`), bypassing the payment gateway and activating the account immediately.
3. **Borrow & Read Flow**: Member borrows from `index.php` or `catalog.php` -> `borrow_action.php` creates a 14-day `Issued` loan -> member opens `my_loans.php` -> clicks **Read** -> `read_book.php` loads `stream_pdf.php?book_id=...` into PDF.js after verifying loan validity.
4. **Catalog Management**: Catalogers or System Managers open `admin_dashboard.php` -> optionally auto-fill book metadata via ISBN from Open Library -> upload a PDF -> manage soft-deletes or permanent deletions.
