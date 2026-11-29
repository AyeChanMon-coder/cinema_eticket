# Cinema Ticket Management System

A Laravel 12 and React application for managing cinemas, movies, showtimes, seats, bookings, and payments.

## Requirements

- PHP 8.2 or later, with the required PHP extensions (especially `pdo_sqlite`)
- Composer
- Node.js and npm
- The commands below use PowerShell on Windows. macOS and Linux users also need PHP, Composer, and Node.js/npm.

## First-Time Setup

If you downloaded the project as a ZIP file, extract it first. Open PowerShell and change to the project folder:

```powershell
cd path\to\CinemaTicketManagementSystem
```

For example, if you extracted the folder into `Downloads`:

```powershell
cd $HOME\Downloads\CinemaTicketManagementSystem
```

Install the dependencies:

```powershell
composer install
npm install
```

Create your local environment file and generate the application key:

```powershell
Copy-Item .env.example .env
if (!(Test-Path database\database.sqlite)) { New-Item -ItemType File -Path database\database.sqlite }
php artisan key:generate
```

The project is configured to use SQLite in `.env.example`. Create the database tables and add demo data:

```powershell
php artisan migrate --seed
```

Start the Laravel and Vite development servers:

```powershell
npm run dev
```

Keep the terminal open, then visit [http://127.0.0.1:8000](http://127.0.0.1:8000) in your browser. Press `Ctrl+C` in the terminal to stop the servers.

## Demo Accounts

After running `php artisan migrate --seed`, you can sign in with either account:

| Role | Email | Password |
| --- | --- | --- |
| Super Admin | `superadmin@cinema.com` | `Cinem@super2026` |
| Admin | `admin@cinema.com` | `password123` |

These accounts are for local demos and testing only. Do not use them in production.

> The seeded demo showtimes use fixed dates. If those dates do not match the day you are testing bookings, update the showtime dates in `database/seeders/DatabaseSeeder.php` and rebuild your local demo database.

## Start the Project Again

After dependencies are installed and `.env` is configured, open the project folder and run:

```powershell
npm run dev
```

To rebuild the database from scratch and re-add the demo data (this deletes existing database data):

```powershell
php artisan migrate:fresh --seed
```

## Build Frontend Assets

To create a production frontend build:

```powershell
npm run build
```

`npm run dev` is intended for local development and should not be used as a production server.

## Notes

- Do not upload `.env` to GitHub; it may contain local settings and secrets. Share `.env.example` instead.
- You do not need to upload `node_modules/`, `vendor/`, or `public/build/`. Others can recreate dependencies with `npm install` and `composer install`.
- If you encounter a database error, check that `.env` contains `DB_CONNECTION=sqlite` and that `database\database.sqlite` exists.
