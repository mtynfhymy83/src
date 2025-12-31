#!/bin/bash

# اسکریپت import فایل SQL به دیتابیس PostgreSQL در Docker

echo "در حال import فایل SQL..."

# بررسی وجود container
if ! docker ps | grep -q postgres_db; then
    echo "❌ Container postgres_db در حال اجرا نیست!"
    echo "لطفاً ابتدا Docker را با دستور زیر بالا بیاورید:"
    echo "docker-compose up -d"
    exit 1
fi

# انتخاب فایل SQL
SQL_FILE=""

if [ -f "sql/po_no_drop.sql" ]; then
    SQL_FILE="sql/po_no_drop.sql"
    echo "✅ استفاده از فایل: po_no_drop.sql"
elif [ -f "sql/po.sql" ]; then
    SQL_FILE="sql/po.sql"
    echo "✅ استفاده از فایل: po.sql"
else
    echo "❌ فایل SQL یافت نشد!"
    exit 1
fi

# Import فایل SQL
echo "در حال import فایل SQL (این ممکن است چند دقیقه طول بکشد)..."
docker exec -i postgres_db psql -U myuser -d mydb < "$SQL_FILE"

if [ $? -eq 0 ]; then
    echo "✅ فایل SQL با موفقیت import شد!"
else
    echo "❌ خطا در import فایل SQL!"
    exit 1
fi



