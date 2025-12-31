# اسکریپت PowerShell برای import فایل SQL به دیتابیس PostgreSQL در Docker

Write-Host "در حال import فایل SQL..." -ForegroundColor Cyan

# بررسی وجود container
$containerExists = docker ps --filter "name=postgres_db" --format "{{.Names}}"
if (-not $containerExists) {
    Write-Host "❌ Container postgres_db در حال اجرا نیست!" -ForegroundColor Red
    Write-Host "لطفاً ابتدا Docker را با دستور زیر بالا بیاورید:" -ForegroundColor Yellow
    Write-Host "docker-compose up -d" -ForegroundColor Yellow
    exit 1
}

# انتخاب فایل SQL
$sqlFile = ""

if (Test-Path "sql\po_no_drop.sql") {
    $sqlFile = "sql\po_no_drop.sql"
    Write-Host "✅ استفاده از فایل: po_no_drop.sql" -ForegroundColor Green
}
elseif (Test-Path "sql\po.sql") {
    $sqlFile = "sql\po.sql"
    Write-Host "✅ استفاده از فایل: po.sql" -ForegroundColor Green
}
else {
    Write-Host "❌ فایل SQL یافت نشد!" -ForegroundColor Red
    exit 1
}

# Import فایل SQL
Write-Host "در حال import فایل SQL (این ممکن است چند دقیقه طول بکشد)..." -ForegroundColor Yellow
Get-Content $sqlFile | docker exec -i postgres_db psql -U myuser -d mydb

if ($LASTEXITCODE -eq 0) {
    Write-Host "✅ فایل SQL با موفقیت import شد!" -ForegroundColor Green
}
else {
    Write-Host "❌ خطا در import فایل SQL!" -ForegroundColor Red
    exit 1
}



