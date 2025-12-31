<?php

namespace App\Validations;

use App\Traits\ResponseTrait;
use App\Database\QueryBuilder;
use App\Exceptions\ValidationException;
use PDO;

trait ValidateData
{
    use ResponseTrait;

    protected $queryBuilder;

    public function __construct()
    {
        $this->queryBuilder = new QueryBuilder();
    }

    public function validate($fields = [], $request = null){
        if ($request === null) {
            throw new ValidationException("درخواست نامعتبر است", [], HTTP_BadREQUEST);
        }
        if(count($fields)){
            $isError = false;
            $errorsMessages = [];

            foreach ($fields as $field){
                $items = explode("||", $field);
                $itemsCount = count($items);
//                dd($items[1]);
                if($itemsCount == 2){
                    $validations_param_string = $items[1];
                    $validations = explode('|', $validations_param_string);

                    foreach ($validations as $validation){
                        $key = $items[0];
                        
                        // دریافت value از request (پشتیبانی از object و array)
                        $value = null;
                        if (is_object($request)) {
                            $value = property_exists($request, $key) ? $request->$key : null;
                        } elseif (is_array($request)) {
                            $value = isset($request[$key]) ? $request[$key] : null;
                        }
                        
                        // Debug logging
                        error_log("[ValidateData] Validating field: {$key}, exists: " . ($value !== null ? 'Yes' : 'No') . ", value: " . ($value !== null ? (is_string($value) ? $value : gettype($value)) : 'N/A'));

                        // required validation
                        if($validation == "required"){
                            if($value === null || $value === '' || (is_string($value) && trim($value) === '')) {
                                $isError = true;
                                array_push($errorsMessages, "لطفا " . translate_key($key) . " را وارد کنید");
                            }
                        }

                        // check string value
                        if($validation == "string"){
                            if($value !== null && !is_string($value)) {
                                $isError = true;
                                array_push($errorsMessages, "مقدار " . translate_key($key) . " باید یک رشته باشد");
                            }
                        }

                        // check int|number value
                        if($validation == "int" || $validation == "number"){
                            if($value !== null && !is_int($value) && !is_numeric($value)) {
                                $isError = true;
                                array_push($errorsMessages, "مقدار " . translate_key($key) . " باید یک عدد باشد");
                            }
                        }

                        // check int|number value
                        if($validation == "bool" || $validation == "boolean"){
                            if($value !== null && !is_bool($value)) {
                                $isError = true;
                                array_push($errorsMessages, "مقدار " . translate_key($key) . " باید یک عبارت منظقی (true یا false) باشد");
                            }
                        }

                        // min chars validation
                        if(str_contains($validation, "min")){
                            $min_value = (int)explode(':', $validation)[1];
                            if($value !== null && is_string($value) && mb_strlen($value) < $min_value) {
                                $isError = true;
                                array_push($errorsMessages, "مقدار " . translate_key($key) . " باید حداقل ".$min_value." کارکتر باشد");
                            }
                        }

                        // max chars validation
                        if(str_contains($validation, "max")){
                            $max_value = (int)explode(':', $validation)[1];
                            if($value !== null && is_string($value) && mb_strlen($value) > $max_value) {
                                $isError = true;
                                array_push($errorsMessages, "مقدار " . translate_key($key) . " نمیتواند بیشتر از  ".$max_value." کارکتر باشد");
                            }
                        }

                        // check chars length
                        if(str_contains($validation, "length")){
                            $length_value = (int)explode(':', $validation)[1];
                            if($value !== null && is_string($value) && mb_strlen($value) != $length_value) {
                                $isError = true;
                                array_push($errorsMessages, "مقدار " . translate_key($key) . " باید برابر با ".$length_value." کارکتر باشد");
                            }
                        }

                        // check enum values
                        if(str_contains($validation, "enum")){
                            $enums = explode(',' , explode(':', $validation)[1]);
                            if($value !== null && !in_array($value, $enums)) {
                                $isError = true;
                                array_push($errorsMessages, " مقدار " . translate_key($key) . " معتبر نیست!");
                            }
                        }
                    }
                } else if($itemsCount == 1){
                    if(!isset($request->$field) || empty($request->$field)) $isError = true && array_push($errorsMessages, "لطفا " . translate_key($field) . " را وارد کنید");
                } else {
                    throw new ValidationException("ورودی های ولیدیشن شما اشتباه است", [], HTTP_BadREQUEST);
                }
            }

            if($isError){
                throw new ValidationException("خطا در اعتبارسنجی", $errorsMessages, HTTP_BadREQUEST);
            }
        } return true;
    }

    public function checkUnique($table = null, $key = null, $value = null, $array = null){
        // استفاده از QueryBuilder برای دسترسی به PDO (استفاده از reflection برای دسترسی به متد private)
        $pdo = null;
        
        // اول سعی کن از QueryBuilder استفاده کن (اگر در دسترس باشد)
        if (isset($this->queryBuilder) && $this->queryBuilder instanceof \App\Database\QueryBuilder) {
            try {
                // استفاده از reflection برای دسترسی به متد private getConnection
                $reflection = new \ReflectionClass($this->queryBuilder);
                $getConnectionMethod = $reflection->getMethod('getConnection');
                $getConnectionMethod->setAccessible(true);
                $pdo = $getConnectionMethod->invoke($this->queryBuilder);
            } catch (\Exception $e) {
                error_log("[ValidateData] Failed to get PDO from QueryBuilder: " . $e->getMessage());
                // Fallback to direct connection
            }
        }
        
        // اگر از QueryBuilder موفق نشد، مستقیماً از Connection استفاده کن
        if ($pdo === null || !($pdo instanceof \PDO)) {
            try {
                $database = \App\Database\Connection::getInstance();
                $pdo = $database->getPdo();
            } catch (\PDOException $e) {
                error_log("[ValidateData] PDO Exception in getPdo(): " . $e->getMessage());
                throw new ValidationException("خطا در اتصال به پایگاه داده: " . $e->getMessage(), [], HTTP_BadREQUEST);
            } catch (\Exception $e) {
                error_log("[ValidateData] Exception in getPdo(): " . $e->getMessage());
                throw new ValidationException("خطا در بررسی یکتایی: " . $e->getMessage(), [], HTTP_BadREQUEST);
            }
        }
        
        // بررسی نهایی - اگر PDO هنوز null است
        if ($pdo === null || !($pdo instanceof \PDO)) {
            error_log("[ValidateData] PDO is null or not a PDO instance after all attempts");
            throw new ValidationException("اتصال به پایگاه داده برقرار نشد. لطفاً تنظیمات پایگاه داده را بررسی کنید.", [], HTTP_BadREQUEST);
        }
        
        // Mapping برای تبدیل نام فیلدهای API به نام ستون‌های دیتابیس
        $columnMapping = [
            'mobile_number' => 'tel',
            'display_name' => 'displayname',
            'profile_image' => 'avatar'
        ];
        
        if($array !== null && is_array($array) && count($array) > 0){
            foreach ($array as $item){
                $column = $item[0];
                $val = trim($item[1]);
                
                if (empty($val)) {
                    continue; // Skip empty values
                }
                
                // تبدیل نام فیلد به نام ستون دیتابیس
                $dbColumn = $columnMapping[$column] ?? $column;
                
                // برای username و mobile_number (tel)، case-insensitive جستجو کن (بدون بررسی deleted_at)
                if ($column === 'username' || $column === 'mobile_number') {
                    $query = "SELECT COUNT(*) as count FROM {$table} WHERE LOWER(TRIM({$dbColumn})) = LOWER(:value) LIMIT 1";
                } else {
                    $query = "SELECT COUNT(*) as count FROM {$table} WHERE {$dbColumn} = :value LIMIT 1";
                }
                
                // بررسی مجدد PDO قبل از استفاده - استفاده از متغیر محلی برای اطمینان
                $localPdo = $pdo;
                if ($localPdo === null || !($localPdo instanceof \PDO)) {
                    error_log("[ValidateData] PDO is null in foreach loop at column: {$column}");
                    throw new ValidationException("اتصال به پایگاه داده برقرار نشد", [], HTTP_BadREQUEST);
                }
                
                $stmt = $localPdo->prepare($query);
                $stmt->execute(['value' => $val]);
                $result = $stmt->fetch(PDO::FETCH_ASSOC);
                
                if($result && (int)$result['count'] > 0){
                    throw new ValidationException("مقدار " . translate_key($column) . " تکراری است یا از قبل وجود دارد!", [], HTTP_BadREQUEST);
                }
            }
        }
        else {
            $val = trim($value);
            
            if (empty($val)) {
                return; // Skip empty values
            }
            
            // تبدیل نام فیلد به نام ستون دیتابیس
            $dbColumn = $columnMapping[$key] ?? $key;
            
            // برای username و mobile_number (tel)، case-insensitive جستجو کن (بدون بررسی deleted_at)
            if ($key === 'username' || $key === 'mobile_number') {
                $query = "SELECT COUNT(*) as count FROM {$table} WHERE LOWER(TRIM({$dbColumn})) = LOWER(:value) LIMIT 1";
            } else {
                $query = "SELECT COUNT(*) as count FROM {$table} WHERE {$dbColumn} = :value LIMIT 1";
            }
            
            // بررسی مجدد PDO قبل از استفاده - استفاده از متغیر محلی برای اطمینان
            $localPdo = $pdo;
            if ($localPdo === null || !($localPdo instanceof \PDO)) {
                error_log("[ValidateData] PDO is null in else block for key: {$key}");
                throw new ValidationException("اتصال به پایگاه داده برقرار نشد", [], HTTP_BadREQUEST);
            }
            
            $stmt = $localPdo->prepare($query);
            $stmt->execute(['value' => $val]);
            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if($result && (int)$result['count'] > 0){
                throw new ValidationException("مقدار " . translate_key($key) . " تکراری است یا از قبل وجود دارد!", [], HTTP_BadREQUEST);
            }
        }
    }
}