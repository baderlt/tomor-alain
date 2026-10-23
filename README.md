# Maison Atlas — Laravel 13 multilingual e-commerce

A production-oriented, customizable e-commerce application built with Laravel 13, Blade, Vite, MySQL, and a responsive Arabic/English storefront.

## Included features

- Secure admin authentication and admin-only middleware
- Dashboard with order, revenue, inventory, product, and category statistics
- Multilingual product and category CRUD (Arabic and English)
- Product galleries with validated uploads and automatic WebP conversion when GD supports it
- Required product variant workflow with independent SKU, price, promo price, stock, image, and status
- Session cart that retains the selected variant
- Transactional checkout with row locking, live stock validation, immutable order item snapshots, and stock decrement
- Cash on delivery payment plus an adapter structure and encrypted settings for Stripe, PayPal, and a Moroccan gateway
- Scheduled desktop/mobile banners
- Full brand personalization: name, colors, fonts, logo, favicon, contact details, social links, hero copy, footer, and homepage sections
- Editable About, Privacy, and Terms pages
- Product search, category filtering, sorting, and pagination
- Arabic RTL and English LTR layouts
- Canonical URLs, dynamic metadata, Open Graph, Product JSON-LD, breadcrumbs, sitemap, and robots
- Contact form with rate limiting and admin inbox
- Responsive premium storefront and mobile admin navigation
- Seeded demo catalog and automated feature tests

## Requirements

- PHP 8.3 or newer
- PHP extensions: `ctype`, `curl`, `dom`, `fileinfo`, `gd`, `intl`, `mbstring`, `openssl`, `pdo_mysql`, `tokenizer`, `xml`
- Composer 2.7+
- Node.js 20+ and npm
- MySQL 8.0+ or MariaDB 10.6+

Laravel 13 requires PHP 8.3+. Do not deploy this project on PHP 8.2.

## Local installation

```bash
git clone <your-repository-url> store-ecom
cd store-ecom
composer install
cp .env.example .env
php artisan key:generate
npm install
npm run build
```

Create a MySQL database and update `.env`:

```dotenv
APP_NAME="Your Store"
APP_ENV=local
APP_DEBUG=true
APP_URL=http://localhost:8000
APP_LOCALE=ar
APP_FALLBACK_LOCALE=ar

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=store_ecom
DB_USERNAME=root
DB_PASSWORD=

FILESYSTEM_DISK=public
```

Run the database and storage setup:

```bash
php artisan migrate --seed
php artisan storage:link
composer run serve
```

Open `http://127.0.0.1:8000`.

Use `composer run serve` for local development because it starts PHP with the project’s 5 MB per-image upload limit, a 64 MB request limit for multi-image product forms, and a 256 MB image-processing memory limit.

For frontend development, run this in another terminal:

```bash
npm run dev
```

## Admin access

- URL: `/admin/login`
- Email: `admin@example.com`
- Password: `Admin@12345`

Change this password immediately on a real deployment. The seeder is in `database/seeders/DatabaseSeeder.php`.

## Store customization

Log in to the admin panel and open **Settings**.

You can change:

- Store name, currency, logo, favicon
- Primary/secondary colors and font
- Phone, WhatsApp, email, and address
- Facebook, Instagram, and TikTok links
- Hero fallback titles and subtitles in all three languages
- Footer text
- Homepage section visibility
- Default SEO title and description
- Payment method activation and encrypted gateway settings

Use **Pages** to edit About, Privacy Policy, and Terms in Arabic and English.

## Products and variants

Go to **Admin → Products → Create**.

1. Enter product content in all three language panels.
2. Select a category and enter SKU, price, promo price, and stock.
3. Upload up to ten gallery images.
4. Enable **This product has variants** when needed.
5. Optionally define multiple option groups such as `Poids` and `Type`, with their values.
6. Click **Generate combinations** to create combinations such as `500g / Normal` and `500g / Premium`.
7. Give every generated combination a unique SKU, price, optional promo price, stock, image, and active status.
8. Save the product.

English product and variant names are optional. When grouped variants are enabled, customers must choose one value from every group before adding the matching combination to the cart. The cart, order, inventory update, and admin order page retain the exact selected variant.

## Banners

Go to **Admin → Banners → Create**.

Add:

- Desktop image and optional mobile image
- Arabic/English title, subtitle, and button text
- Button link
- Position and sort order
- Active status
- Optional start and end date

The homepage hero automatically rotates multiple active banners whose schedule includes the current time.

## Orders

Orders start with `pending` status. In **Admin → Orders**, open an order to view:

- Customer and delivery details
- Product and selected variant snapshots
- SKU, quantity, unit price, and totals
- Payment method/status

Available order states are pending, confirmed, processing, shipped, delivered, and cancelled.

## Payment architecture

Cash on delivery is implemented in:

```text
app/Contracts/PaymentGateway.php
app/Services/PaymentManager.php
app/Services/Payments/CashOnDeliveryGateway.php
```

To implement Stripe, PayPal, or a Moroccan provider:

1. Create a gateway class implementing `PaymentGateway`.
2. Register it in `PaymentManager::gateway()`.
3. Add provider-specific callback/webhook routes and signature verification.
4. Activate the method in admin settings.

Gateway settings are encrypted through the `PaymentMethod` model. Never commit real secrets to `.env`, seeders, or source files.

## SEO

- `/sitemap.xml` is generated from active products, categories, and pages.
- `/robots.txt` references the sitemap and blocks `/admin`.
- Product pages include Product JSON-LD.
- Products/categories/pages support localized SEO titles and descriptions.
- Canonical and Open Graph tags are rendered by the storefront layout.

Set the correct production `APP_URL` before caching configuration so generated sitemap and canonical URLs use the real HTTPS domain.

## Tests and code quality

```bash
php artisan test
./vendor/bin/pint
npm run build
```

The feature suite covers storefront and SEO rendering, variant enforcement, cart/checkout, stock decrement, order snapshots, admin protection, login, and core admin screens.

## Production optimization

After deployment:

```bash
composer install --no-dev --optimize-autoloader
npm ci
npm run build
php artisan migrate --force
php artisan storage:link
php artisan optimize
```

Recommended production `.env` values:

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://example.com
LOG_LEVEL=warning
CACHE_STORE=database
SESSION_DRIVER=database
QUEUE_CONNECTION=database
```

Configure HTTPS, secure cookies, daily database backups, storage backups, and a cron entry:

```cron
* * * * * cd /path/to/project && php artisan schedule:run >> /dev/null 2>&1
```

## cPanel / `public_html` deployment

Preferred layout:

```text
/home/account/store-ecom/     Laravel project (private)
/home/account/public_html/    Public web root only
```

1. Upload the full project outside `public_html`.
2. Copy the contents of the project’s `public/` directory into `public_html/`.
3. Edit `public_html/index.php` so all three application paths point to the private project:

```php
if (file_exists($maintenance = __DIR__.'/../store-ecom/storage/framework/maintenance.php')) {
    require $maintenance;
}

require __DIR__.'/../store-ecom/vendor/autoload.php';
$app = require_once __DIR__.'/../store-ecom/bootstrap/app.php';
```

4. If your account layout differs, use the correct absolute/relative path.
5. Set PHP to 8.3+ in cPanel.
6. Create the MySQL database/user and grant all database privileges.
7. Configure the production `.env` in the private project directory.
8. Run Composer, migrations, the asset build, and optimization commands through cPanel Terminal or SSH.
9. Create the public storage link. If symlinks are disabled, ask the host to enable them or map/copy `storage/app/public` carefully and keep uploads persistent.
10. Ensure `storage/` and `bootstrap/cache/` are writable by the web server.

Never place `.env`, `vendor` source, storage logs, or the application root directly inside a publicly browsable directory.

## Security notes

- CSRF protection is enabled on all web forms.
- Admin routes require both authentication and the admin flag.
- Checkout/contact/login endpoints are rate limited.
- Uploads are MIME/type/size validated and assigned random names.
- Blade escapes customer/admin text by default; editable page content is escaped before line-break formatting.
- Checkout validates stock again inside a database transaction using row locks.
- Order item snapshots preserve historical product/variant details.
- Database indexes cover slugs, SKUs, active/status filters, category lookups, featured products, schedules, and order reporting.

## Main project structure

```text
app/Http/Controllers/Admin/   Admin workflows
app/Http/Controllers/         Storefront workflows
app/Http/Requests/            Form validation
app/Models/                   Eloquent domain models
app/Services/                 Cart, checkout, uploads, payment manager
database/migrations/          Indexed MySQL-compatible schema
database/seeders/             Admin, settings, pages, catalog demo data
resources/views/admin/        Admin Blade UI
resources/views/store/        Storefront Blade UI
resources/css/app.css         Responsive LTR/RTL design system
resources/js/app.js           Slider, galleries, variants, mobile navigation
```
