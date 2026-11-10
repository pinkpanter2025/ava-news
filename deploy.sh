#!/usr/bin/env bash
# به‌روزرسانی سایت روی سرور؛ هر خطا اجرا را متوقف می‌کند
set -euo pipefail
cd "$(dirname "$0")"

echo "==> دریافت کد تازه"
git pull --ff-only

echo "==> نصب وابستگی‌های PHP"
composer install --no-dev --optimize-autoloader --no-interaction

echo "==> ساخت ظاهر سایت و SSR"
npm ci
npm run build:ssr

echo "==> migration (فقط افزودن؛ هرگز پاک‌کننده نیست)"
php artisan migrate --force

echo "==> لینک storage و کش‌ها"
php artisan storage:link || true
php artisan optimize
php artisan filament:optimize

echo "==> راه‌اندازی دوباره‌ی صف و SSR"
php artisan queue:restart
sudo supervisorctl restart ava-ssr

echo "تمام شد."
