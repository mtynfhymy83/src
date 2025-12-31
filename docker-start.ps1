# اسکریپت PowerShell برای راه‌اندازی Docker و import SQL

Write-Host "🚀 در حال راه‌اندازی Docker..." -ForegroundColor Cyan

# بررسی وجود Docker
if (-not (Get-Command docker -ErrorAction SilentlyContinue)) {
    Write-Host "❌ Docker نصب نشده است!" -ForegroundColor Red
    exit 1
}

# توقف و حذف containers قبلی (در صورت وجود)
Write-Host "🛑 توقف containers قبلی..." -ForegroundColor Yellow
docker-compose down

# Build و راه‌اندازی containers
Write-Host "🔨 در حال build و راه‌اندازی containers..." -ForegroundColor Cyan
docker-compose up -d --build

# منتظر ماندن تا PostgreSQL آماده شود
Write-Host "⏳ منتظر آماده شدن PostgreSQL..." -ForegroundColor Yellow
Start-Sleep -Seconds 10

# بررسی وضعیت containers
Write-Host "`n📊 وضعیت containers:" -ForegroundColor Cyan
docker-compose ps

# بررسی اتصال به دیتابیس
Write-Host "`n🔍 بررسی اتصال به دیتابیس..." -ForegroundColor Cyan
$maxRetries = 30
$retryCount = 0
$connected = $false

while ($retryCount -lt $maxRetries -and -not $connected) {
    $result = docker exec postgres_db pg_isready -U myuser 2>&1
    if ($LASTEXITCODE -eq 0) {
        $connected = $true
        Write-Host "✅ دیتابیس آماده است!" -ForegroundColor Green
    }
    else {
        $retryCount++
        Write-Host "⏳ منتظر آماده شدن دیتابیس... ($retryCount/$maxRetries)" -ForegroundColor Yellow
        Start-Sleep -Seconds 2
    }
}

if (-not $connected) {
    Write-Host "❌ دیتابیس آماده نشد!" -ForegroundColor Red
    exit 1
}

# Import SQL
Write-Host "`n📥 در حال import فایل SQL..." -ForegroundColor Cyan
& .\import-sql.ps1

Write-Host "`n✅ پروژه با موفقیت راه‌اندازی شد!" -ForegroundColor Green
Write-Host "`n🌐 API در آدرس زیر در دسترس است:" -ForegroundColor Cyan
Write-Host "   http://localhost:9501" -ForegroundColor Yellow
Write-Host "`n📝 برای مشاهده لاگ‌ها:" -ForegroundColor Cyan
Write-Host "   docker-compose logs -f" -ForegroundColor Yellow



