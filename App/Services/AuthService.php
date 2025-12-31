<?php

namespace App\Services;

use App\Auth\JWTAuth;
use App\Contracts\AuthServiceInterface;
use App\DTOs\EitaaUserDTO;
use App\Database\Connection;
use App\Requests\Auth\EitaaLoginRequest;
use App\Requests\Auth\LoginRequest;
use App\Resources\AuthTokenResource;
use Exception;
use PDO;
use PDOException;

class AuthService implements AuthServiceInterface
{
    use JWTAuth;

    private PDO $pdo;
    private ?string $botToken;
    private array $tableColumnsCache = [];
    private array $userColumnMap = [];
    private array $userColumnCandidates = [
        'display_name' => ['display_name', 'displayname'],
        'mobile_number' => ['mobile_number', 'tel', 'phone'],
        'profile_image' => ['profile_image', 'avatar'],
        'role' => ['role', 'level'],
        'level' => ['level', 'role'], // اضافه کردن level به candidates
        'status' => ['status', 'aproved'],
    ];

    public function __construct()
    {
        $this->pdo = Connection::getInstance()->getPdo();
        $this->botToken = $_ENV['EITAA_BOT_TOKEN'] ?? null;
        $this->initializeUserColumnMap();
    }

    public function loginWithCredentials(LoginRequest $request): array
    {
        $user = $this->findUserByCredentials($request);
        if (!$user) {
            throw new Exception('نام کاربری یا شماره موبایل یافت نشد');
        }


        $tokens = $this->issueTokens($user, $request->deviceInfo());
        $this->updateLastLogin((int)$user['id']);

        return $tokens;
    }

    public function authenticateWithEitaa(EitaaLoginRequest $request): array
    {
        if ($request->getEitaaData() === '') {
            throw new Exception('اطلاعات ایتا ارسال نشده است');
        }

        if (!$this->botToken) {
            throw new Exception('توکن ربات ایتا تنظیم نشده است');
        }

        [$payloadParams, $userPayload] = $this->decodeEitaaPayload($request->getEitaaData());

        if (!$this->validateEitaaData($payloadParams, $this->botToken)) {
            throw new Exception('داده‌های ایتا معتبر نیست');
        }

        $eitaaUser = $this->parseEitaaData($userPayload);
        if ($eitaaUser->getId() === '') {
            throw new Exception('شناسه کاربر ایتا معتبر نیست');
        }

        $user = $this->findUserByEitaaId($eitaaUser->getId());
        $isNewUser = false;

        if (!$user) {
            $user = $this->registerEitaaUser($eitaaUser);
            $isNewUser = true;
        }

        if (!$this->isActive($user)) {
            throw new Exception('حساب کاربری شما غیرفعال است');
        }

        $tokens = $this->issueTokens($user, $request->deviceInfo());
        $tokens['is_new_user'] = $isNewUser;

        return $tokens;
    }

    public function logout(): bool
    {
        return true;
    }

    public function logoutFromAllDevices(int $userId): bool
    {
        return true;
    }

    public function getUserProfile(int $userId): ?array
    {
        $query = 'SELECT u.*, up.eitaa_id, up.name AS profile_name, up.family AS profile_family '
            . 'FROM users u '
            . 'LEFT JOIN user_profiles up ON up.user_id = u.id '
            . 'WHERE u.id = :id AND u.deleted_at IS NULL '
            . 'LIMIT 1';

        try {
            $stmt = $this->pdo->prepare($query);
            $stmt->execute(['id' => $userId]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException $exception) {
            // اگر جدول پروفایل وجود نداشته باشد، fallback به جدول users
            $stmt = $this->pdo->prepare('SELECT * FROM users WHERE id = :id AND deleted_at IS NULL LIMIT 1');
            $stmt->execute(['id' => $userId]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
        }

        if (!$user) {
            return null;
        }

        return $this->formatUser($user);
    }

    /**
     * Verify JWT token
     * Wrapper method that uses verifyToken from JWTAuth trait
     * 
     * @param string $token
     * @return object|false
     */
    public function verifyToken(string $token)
    {
        // متد verifyToken از trait JWTAuth استفاده می‌شود
        // این wrapper برای رفع مشکل linter اضافه شده است
        try {
            $config = $this->loadJwtConfig();
            return \Firebase\JWT\JWT::decode($token, new \Firebase\JWT\Key($config['secret'], $config['algo']));
        } catch (\Exception $e) {
            return false;
        }
    }

    private function issueTokens(array $user, array $deviceInfo = []): array
    {
        // دریافت role یا level کاربر
        $role = $this->getUserValue($user, 'role');
        $level = $this->getUserValue($user, 'level');
        
        // اگر level وجود داشت، role را بر اساس level تنظیم کن
        // level = 2 → admin, level = 1 → user/guest
        if ($level !== null) {
            if ($level == '2' || $level == 2) {
                $role = 'admin'; // Set role to admin for level 2
            } elseif (!$role) {
                $role = 'guest'; // Default to guest if no role set
            }
        } elseif (!$role) {
            $role = 'guest'; // Default to guest if no role or level
        }

        $claims = [
            'id' => (int)$user['id'],
            'username' => $user['username'] ?? null,
            'mobile_number' => $this->getUserValue($user, 'mobile_number'),
            'role' => $role,
            'level' => $level ?? $role, // Keep level in token for reference
            'status' => $this->getUserValue($user, 'status')
        ];

        $accessToken = $this->createJwt($claims);
        $accessTtlSeconds = ($this->loadJwtConfig()['ttl'] ?? 60) * 60;
        $expiresAt = date('c', time() + $accessTtlSeconds);

        return (new AuthTokenResource(
            accessToken: $accessToken,
            expiresInSeconds: $accessTtlSeconds,
            expiresAtIso: $expiresAt
        ))->toArray();
    }

    private function findUserByCredentials(LoginRequest $request): ?array
    {
        $username = $request->getUsername();
        $password = $request->getPassword();


        $username = trim($username);

        if (empty($username) || empty($password)) {
            error_log("[AuthService] Username or password is empty");
            return null;
        }

        try {
            // جستجو بر اساس username (case-insensitive برای PostgreSQL)
            // بدون بررسی deleted_at
            // ابتدا exact match امتحان کن
            $query = 'SELECT * FROM users WHERE username = :username LIMIT 1';
            $stmt = $this->pdo->prepare($query);
            $stmt->execute(['username' => trim($username)]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
            
            // اگر پیدا نشد، case-insensitive جستجو کن
            if (!$user) {
                $query = 'SELECT * FROM users WHERE LOWER(TRIM(username)) = LOWER(TRIM(:username)) LIMIT 1';
                $stmt = $this->pdo->prepare($query);
                $stmt->execute(['username' => trim($username)]);
                $user = $stmt->fetch(PDO::FETCH_ASSOC);
            }
            
            error_log("[AuthService] Query executed - Username searched: " . trim($username));
            if ($user) {
                error_log("[AuthService] Found user with username: " . ($user['username'] ?? 'N/A'));
            }

            // اگر کاربر پیدا نشد
            if (!$user) {
                error_log("[AuthService] User not found with username: " . $username);
                return null;
            }

            error_log("[AuthService] User found: ID=" . $user['id'] . ", Username=" . ($user['username'] ?? 'N/A'));

            // بررسی password
            if (!isset($user['password']) || empty($user['password'])) {
                error_log("[AuthService] User password is empty for username: " . $username);
                return null;
            }

            // بررسی password
            $passwordHash = $user['password'];
            $isPasswordValid = false;
            
            error_log("[AuthService] Password verification - DB Hash: " . $passwordHash);
            error_log("[AuthService] Password verification - Hash length: " . strlen($passwordHash));
            error_log("[AuthService] Password verification - Is hex: " . (ctype_xdigit($passwordHash) ? 'Yes' : 'No'));
            
            // اگر hash به صورت bcrypt/argon2 باشد (شروع با $2y$ یا $argon2)
            if (strpos($passwordHash, '$2y$') === 0 || strpos($passwordHash, '$argon2') === 0) {
                $isPasswordValid = password_verify($password, $passwordHash);
                error_log("[AuthService] Using bcrypt/argon2 verification");
            } 
            // اگر hash به صورت SHA1 باشد (40 کاراکتر hex)
            elseif (strlen($passwordHash) === 40 && ctype_xdigit($passwordHash)) {
                $calculatedHash = sha1($password);
                $isPasswordValid = hash_equals($passwordHash, $calculatedHash);
                error_log("[AuthService] Using SHA1 verification");
                error_log("[AuthService] Calculated SHA1: " . $calculatedHash);
                error_log("[AuthService] DB Hash: " . $passwordHash);
                error_log("[AuthService] Match: " . ($isPasswordValid ? 'Yes' : 'No'));
            }
            // اگر hash به صورت SHA256 باشد (64 کاراکتر hex)
            elseif (strlen($passwordHash) === 64 && ctype_xdigit($passwordHash)) {
                $calculatedHash = hash('sha256', $password);
                $isPasswordValid = hash_equals($passwordHash, $calculatedHash);
                error_log("[AuthService] Using SHA256 verification");
                error_log("[AuthService] Calculated SHA256: " . $calculatedHash);
            }
            // مقایسه مستقیم (برای plain text - فقط برای تست)
            else {
                $isPasswordValid = hash_equals($passwordHash, $password);
                error_log("[AuthService] Using direct comparison");
            }
            
            error_log("[AuthService] Password verification - Final Result: " . ($isPasswordValid ? 'Valid' : 'Invalid'));
            
            if (!$isPasswordValid) {
                error_log("[AuthService] Password verification failed for username: " . $username);
                return null;
            }

            error_log("[AuthService] Login successful for username: " . $username);
            return $user;
        } catch (PDOException $e) {
            error_log("[AuthService] Database error in findUserByCredentials: " . $e->getMessage());
            return null;
        }
    }

    private function findUserByEitaaId(string $eitaaId): ?array
    {
        try {
            $query = 'SELECT u.*, up.eitaa_id, up.name AS profile_name, up.family AS profile_family '
                . 'FROM users u '
                . 'INNER JOIN user_profiles up ON up.user_id = u.id '
                . 'WHERE up.eitaa_id = :eitaa_id AND u.deleted_at IS NULL '
                . 'LIMIT 1';

            $stmt = $this->pdo->prepare($query);
            $stmt->execute(['eitaa_id' => $eitaaId]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            return $user ?: null;
        } catch (PDOException $exception) {
            // If tables don't exist, return null to allow user registration
            error_log("[AuthService] Error finding user by Eitaa ID: " . $exception->getMessage());
            return null;
        }
    }

    private function registerEitaaUser(EitaaUserDTO $eitaaUser): array
    {
        $username = $eitaaUser->getUsername() ?? ('user_' . $eitaaUser->getId());
        $firstName = $eitaaUser->getFirstName() ?? '';
        $lastName = $eitaaUser->getLastName() ?? '';
        $email = $eitaaUser->getEmail() ?? ($username . '@eitaa.local');
        $displayName = trim($firstName . ' ' . $lastName) ?: $username;
        $now = date('Y-m-d H:i:s');

        $displayColumn = $this->getUserColumn('display_name');
        $mobileColumn = $this->getUserColumn('mobile_number');
        $profileImageColumn = $this->getUserColumn('profile_image');
        $roleColumn = $this->getUserColumn('role');
        $statusColumn = $this->getUserColumn('status');

        try {
            $this->pdo->beginTransaction();

            $columns = ['username'];
            $placeholders = [':username'];
            $params = ['username' => $username];

            if ($displayColumn) {
                $columns[] = $displayColumn;
                $placeholders[] = ':' . $displayColumn;
                $params[$displayColumn] = $displayName;
            }

            if ($mobileColumn) {
                $columns[] = $mobileColumn;
                $placeholders[] = ':' . $mobileColumn;
                $params[$mobileColumn] = null;
            }

            if ($profileImageColumn) {
                $columns[] = $profileImageColumn;
                $placeholders[] = ':' . $profileImageColumn;
                $params[$profileImageColumn] = $eitaaUser->getAvatar();
            }

            if ($roleColumn) {
                $columns[] = $roleColumn;
                $placeholders[] = ':' . $roleColumn;
                $params[$roleColumn] = $roleColumn === 'level' ? 1 : 'guest';
            }

            if ($statusColumn) {
                $columns[] = $statusColumn;
                $placeholders[] = ':' . $statusColumn;
                $params[$statusColumn] = $this->normalizeStatusValue('accept', $statusColumn);
            }

            $columns[] = 'email';
            $placeholders[] = ':email';
            $params['email'] = $email;

            $columns[] = 'password';
            $placeholders[] = ':password';
            $params['password'] = password_hash(bin2hex(random_bytes(16)), PASSWORD_BCRYPT);

            $columns[] = 'created_at';
            $placeholders[] = ':created_at';
            $params['created_at'] = $now;

            $columns[] = 'updated_at';
            $placeholders[] = ':updated_at';
            $params['updated_at'] = $now;

            $sql = 'INSERT INTO users (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $placeholders) . ')';
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);

            $userId = (int)$this->pdo->lastInsertId();

            $stmtProfile = $this->pdo->prepare('INSERT INTO user_profiles (user_id, eitaa_id, name, family, created_at, updated_at) '
                . 'VALUES (:user_id, :eitaa_id, :name, :family, :created_at, :updated_at)');

            $stmtProfile->execute([
                'user_id' => $userId,
                'eitaa_id' => $eitaaUser->getId(),
                'name' => $firstName,
                'family' => $lastName,
                'created_at' => $now,
                'updated_at' => $now
            ]);

            $this->pdo->commit();
        } catch (PDOException $exception) {
            $this->pdo->rollBack();
            // Check if error is about missing table
            if (strpos($exception->getMessage(), 'does not exist') !== false || 
                strpos($exception->getMessage(), 'relation') !== false) {
                throw new Exception('خطای پایگاه داده: جداول مورد نیاز ایجاد نشده‌اند. لطفاً ابتدا جداول پایگاه داده را ایجاد کنید.');
            }
            error_log("[AuthService] Database error in registerEitaaUser: " . $exception->getMessage());
            throw new Exception('خطا در ثبت کاربر: ' . $exception->getMessage());
        } catch (Exception $exception) {
            $this->pdo->rollBack();
            throw $exception;
        }

        $userData = [
            'id' => $userId,
            'username' => $username
        ];

        if ($displayColumn) {
            $userData[$displayColumn] = $displayName;
        }

        if ($mobileColumn) {
            $userData[$mobileColumn] = null;
        }

        if ($profileImageColumn) {
            $userData[$profileImageColumn] = $eitaaUser->getAvatar();
        }

        if ($roleColumn) {
            $userData[$roleColumn] = $roleColumn === 'level' ? 1 : 'guest';
        }

        if ($statusColumn) {
            $userData[$statusColumn] = $this->normalizeStatusValue('accept', $statusColumn);
        }

        return $userData;
    }

    private function validateEitaaData(array $params, string $botToken): bool
    {
        if (!isset($params['hash'])) {
            return false;
        }

        $receivedHash = $params['hash'];
        unset($params['hash']);

        ksort($params);

        $dataCheckArray = [];
        foreach ($params as $key => $value) {
            $dataCheckArray[] = $key . '=' . $value;
        }
        $dataCheckString = implode("\n", $dataCheckArray);

        $secretKey = hash_hmac('sha256', $botToken, 'WebAppData', true);
        $calculatedHash = hash_hmac('sha256', $dataCheckString, $secretKey);

        return hash_equals($calculatedHash, $receivedHash);
    }

    private function parseEitaaData(array $userData): EitaaUserDTO
    {
        return EitaaUserDTO::fromArray($userData ?? []);
    }

    private function decodeEitaaPayload(string $eitaaData): array
    {
        parse_str($eitaaData, $params);
        $userData = json_decode($params['user'] ?? '{}', true);

        return [$params, $userData ?? []];
    }

    private function updateLastLogin(int $userId): void
    {
        // بررسی وجود ستون last_login_at قبل از به‌روزرسانی
        $columns = $this->getTableColumns('users');
        if (!isset($columns['last_login_at'])) {
            // اگر ستون وجود نداشت، هیچ کاری نکن
            return;
        }
        
        try {
            $stmt = $this->pdo->prepare('UPDATE users SET last_login_at = :last_login_at WHERE id = :id');
            $stmt->execute([
                'last_login_at' => date('Y-m-d H:i:s'),
                'id' => $userId
            ]);
        } catch (PDOException $e) {
            // اگر خطایی رخ داد (مثلاً ستون وجود ندارد)، نادیده بگیر
            error_log("[AuthService] Could not update last_login_at: " . $e->getMessage());
        }
    }

    private function formatUser(array $user): array
    {
        return [
            'id' => (int)$user['id'],
            'display_name' => $this->getUserValue($user, 'display_name') ?? ($user['name'] ?? null),
            'username' => $user['username'] ?? null,
            'mobile_number' => $this->getUserValue($user, 'mobile_number') ?? ($user['phone'] ?? null),
            'role' => $this->getUserValue($user, 'role') ?? 'guest',
            'status' => $this->getUserValue($user, 'status'),
            'avatar' => $this->getUserValue($user, 'profile_image'),
            'last_login_at' => $user['last_login_at'] ?? null,
            'profile' => [
                'eitaa_id' => $user['eitaa_id'] ?? null,
                'name' => $user['profile_name'] ?? null,
                'family' => $user['profile_family'] ?? null,
            ]
        ];
    }

    private function initializeUserColumnMap(): void
    {
        $columns = $this->getTableColumns('users');
        foreach ($this->userColumnCandidates as $key => $candidates) {
            $this->userColumnMap[$key] = $this->matchColumn($columns, $candidates);
        }
    }

    private function getTableColumns(string $table): array
    {
        if (isset($this->tableColumnsCache[$table])) {
            return $this->tableColumnsCache[$table];
        }

        $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $columns = [];

        try {
            if ($driver === 'sqlite') {
                $stmt = $this->pdo->query("PRAGMA table_info({$table})");
                $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
                foreach ($rows as $row) {
                    $name = $row['name'];
                    $columns[strtolower($name)] = $name;
                }
            } else {
                $sql = 'SELECT column_name FROM information_schema.columns WHERE table_name = :table';
                if ($driver === 'mysql') {
                    $sql .= ' AND table_schema = DATABASE()';
                } elseif ($driver === 'pgsql') {
                    $sql .= ' AND table_schema = current_schema()';
                }
                $stmt = $this->pdo->prepare($sql);
                $stmt->execute(['table' => $table]);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($rows as $row) {
                    $name = $row['column_name'];
                    $columns[strtolower($name)] = $name;
                }
            }
        } catch (PDOException $exception) {
            $columns = [];
        }

        return $this->tableColumnsCache[$table] = $columns;
    }

    private function matchColumn(array $available, array $candidates): ?string
    {
        foreach ($candidates as $candidate) {
            $lower = strtolower($candidate);
            if (isset($available[$lower])) {
                return $available[$lower];
            }
        }

        return null;
    }

    private function getUserColumn(string $key): ?string
    {
        return $this->userColumnMap[$key] ?? null;
    }

    private function getUserValue(array $user, string $key, $default = null)
    {
        $column = $this->getUserColumn($key);
        if ($column && array_key_exists($column, $user)) {
            return $user[$column];
        }

        foreach ($this->userColumnCandidates[$key] ?? [] as $candidate) {
            if (array_key_exists($candidate, $user)) {
                return $user[$candidate];
            }
        }

        return $default;
    }

    private function normalizeStatusValue(string $status, ?string $column)
    {
        if ($column === 'aproved') {
            return in_array($status, ['accept', 'active', 1, true], true) ? 1 : 0;
        }

        return $status;
    }

    private function isActive(array $user): bool
    {
        return !isset($user['status']) || in_array($user['status'], ['accept', 'active', 1, true], true);
    }
}
