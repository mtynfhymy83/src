<?php

class BookAdminView
{
    private $inc;
    private $default_thumb = '/assets/default.png';
    private $base_url;

    public function __construct($inc, $base_url)
    {
        $this->inc = $inc;
        $this->base_url = $base_url;
    }

    /**
     * رندر کردن جدول مدیریت
     * این متد می‌تواند بدون نیاز به خواندن فایل از دیسک بارها فراخوانی شود
     */
    public function render(array $data)
    {
        // استخراج داده‌ها با مقادیر پیش‌فرض
        $extraData = $data['extraData'] ?? [];
        $type = $data['type'] ?? 'book';
        $options = $data['options'] ?? [];
        $tableName = $data['tableName'] ?? '';
        $searchHtml = $data['searchHtml'] ?? '';
        // نکته: کوئری باید از قبل در کنترلر ساخته و اجرا شده باشد یا به صورت امن پاس داده شود
        $sqlQuery = $data['sqlQuery'] ?? '';

        // تعریف ستون‌ها
        $cols = $this->getColumns($type, $extraData, $options);

        // رندر کردن خروجی
        // استایل‌ها بهتر است به فایل CSS منتقل شوند، اما اینجا برای اختصار نگه داشته شدند
        $output = '<style>.text-success { color:#0d95e0; }</style>';

        $output .= $searchHtml;

        // فرض بر این است که متد createTable خروجی را اکو نمی‌کند بلکه برمی‌گرداند
        // اگر اکو می‌کند، باید از Output Buffering استفاده کنید
        ob_start();
        $this->inc->createTable($cols, $sqlQuery, 'id="table" class="table light2"', $tableName, 60);
        $output .= ob_get_clean();

        return $output;
    }

    private function getColumns($type, $extraData, $options)
    {
        $cols = [];
        $baseUrl = $this->base_url;
        $defaultThumb = $this->default_thumb;

        $cols[''] = [
                'field_name' => 'thumb',
                'td-attr' => 'style="padding:0;width:40px"',
                'function' => function ($col) use ($baseUrl, $defaultThumb) {
                    $src = ($col && file_exists($col)) ? $col : $defaultThumb;
                    // استفاده از htmlspecialchars برای امنیت خروجی
                    return '<img src="' . htmlspecialchars($baseUrl . $src) . '" width="40" height="40">';
                }
        ];

        $cols['شماره'] = [
                'field_name' => 'id',
                'th-attr' => 'style="width:50px"',
                'function' => fn($v, $row) => '<a href="/admin/' . $row['id'] . '">' . (int)$v . '</a>'
        ];

        $cols['عنوان'] = [
                'field_name' => 'title',
                'html' => '<div class="wb" style="font-size:13px" id="book_[ID]">[FLD]</div>'
        ];

        if ($type === 'book') {
            $cols['اولویت'] = [
                    'field_name' => 'special',
                    'function' => fn($v) => ['عادی', 'پیشنهادی', 'ویژه', 'خاص'][(int)$v] ?? 'عادی'
            ];

            $cols['دسته بندی'] = [
                    'field_name' => 'category_name',
                    'function' => fn($v, $row) => $extraData['category_name'][$row['id']] ?? 'نامشخص'
            ];
        }

        $cols['نویسنده'] = [
                'field_name' => 'author'
        ];

        $cols['تاریخ به روزرسانی'] = [
                'field_name' => 'date_modified'
        ];

        $cols[' '] = [
                'field_name' => 'id',
                'type' => 'op',
                'items' => $options,
                'td-attr' => 'align="center" style="padding:0;width:30px"'
        ];

        return $cols;
    }
}
?>