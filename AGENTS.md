# Pahatud repository guide

Laravel marketplace for merchants, vouchers, bookings, flowers, restaurant orders, checkout, and delivery.

## Stack and layout

- PHP 8.2, Laravel 12, MySQL, Spatie Laravel Permission, Sanctum, and Intervention Image.
- Vue 2 components mount in Blade views via Vite entry points `resources/js/{app,dashboard,merchant}.js`. Inertia is installed but unused. Styles use Bootstrap 5, Tailwind, and SCSS.
- Most domain models live in `app/*.php`. Cart, Bookings, Orders, and Rider live in `app/Model/` (singular). Controllers are grouped by domain under `app/Http/Controllers/`.
- Web auth uses Laravel UI's `Auth::routes()` in `routes/web.php` and the legacy `App\User` model. Registration requires `firstname`, `lastname`, and `mobile`. The Breeze scaffold and its tests use `App\Models\User`. Custom middleware groups (`admin`, `merchant`, `logged`, `isRequest`) are registered in `bootstrap/app.php`.

## Commands

```bash
composer install && npm install
php artisan key:generate           # once if APP_KEY is blank
composer run dev                   # server, queue listener, Pail, Vite
php artisan route:list
npm run build
composer test
vendor/bin/pint --test
```

## Database

- Local MySQL uses `pahatud` (see `.env`). The six migrations cover framework and permission tables only. Marketplace tables (e.g. `partners`, `products`, `sector`, `cart`, `order`) live in MySQL and cannot be rebuilt from this repo's migrations. Never run `migrate:fresh` on a database containing marketplace data.
- The local `pahatud` copy was missing `users` as of 2026-07-24. The stock users migration supports fresh test databases. To exercise real login or registration locally, obtain the production schema for `App\User` before creating or changing the table.

## Known verification gaps

- The baseline as of 2026-07-24 was 14 failing and 11 passing tests. Breeze tests assume a `dashboard` route or a `name` field. `ExampleTest` hits the real marketplace homepage, which needs the unmigrated `sector` table.
- Pint reports widespread existing style issues. Keep formatting changes scoped.
- `composer update` force-republishes Laravel vendor assets via `post-update-cmd`, which previously created a duplicate `personal_access_tokens` migration. Check for duplicates after dependency updates.
