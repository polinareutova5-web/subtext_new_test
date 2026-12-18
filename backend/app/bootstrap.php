<?php
declare(strict_types=1);

function envValue(string $key, ?string $default = null): ?string {
    $value = getenv($key);
    return ($value === false || $value === '') ? $default : $value;
}

function appConfig(): array {
    static $config;
    if ($config !== null) return $config;
    $config = [
        'env' => envValue('APP_ENV', 'production'),
        'key' => envValue('APP_KEY', ''),
        'timezone' => envValue('APP_TIMEZONE', 'UTC'),
        'db' => [
            'host' => envValue('DB_HOST', 'localhost'),
            'port' => envValue('DB_PORT', '3306'),
            'name' => envValue('DB_NAME', ''),
            'user' => envValue('DB_USER', ''),
            'password' => envValue('DB_PASSWORD', ''),
        ],
        'session_ttl_hours' => max(1, min(720, (int) envValue('SESSION_TTL_HOURS', '720'))),
        'homework_storage_path' => envValue('HOMEWORK_STORAGE_PATH', ''),
    ];
    if (strlen((string)$config['key']) < 32) {
        throw new RuntimeException('Application secret is not configured.');
    }
    if ($config['db']['name'] === '' || $config['db']['user'] === '') {
        throw new RuntimeException('Database connection is not configured.');
    }
    date_default_timezone_set($config['timezone']);
    return $config;
}

function db(): PDO {
    static $pdo;
    if ($pdo instanceof PDO) return $pdo;
    $c = appConfig()['db'];
    $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $c['host'], $c['port'], $c['name']);
    $pdo = new PDO($dsn, $c['user'], $c['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec("SET time_zone = '+00:00'");
    return $pdo;
}

function jsonResponse(array $body, int $status = 200): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, private');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function requestData(): array {
    $raw = file_get_contents('php://input') ?: '';
    if ($raw === '') return [];
    $data = json_decode($raw, true);
    if (!is_array($data)) jsonResponse(['success' => false, 'error' => 'Некорректный запрос.'], 400);
    return $data;
}

function uuid(): string {
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    $h = bin2hex($b);
    return substr($h,0,8).'-'.substr($h,8,4).'-'.substr($h,12,4).'-'.substr($h,16,4).'-'.substr($h,20);
}

function setSessionCookie(string $token, int $expires): void {
    setcookie('subtext_session', $token, [
        'expires' => $expires,
        'path' => '/',
        'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function setCsrfCookie(string $token, int $expires): void {
    setcookie('subtext_csrf', $token, [
        'expires' => $expires,
        'path' => '/',
        'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
        'httponly' => false,
        'samesite' => 'Strict',
    ]);
}

function clearSessionCookie(): void {
    setcookie('subtext_session', '', [
        'expires' => time() - 3600,
        'path' => '/',
        'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function clientIpHash(): string {
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    return hash_hmac('sha256', $ip, appConfig()['key']);
}

function loginHash(string $login): string {
    return hash_hmac('sha256', mb_strtolower(trim($login)), appConfig()['key']);
}

function currentStudent(bool $allowPasswordChange = false): array {
    $token = (string)($_COOKIE['subtext_session'] ?? '');
    if (strlen($token) < 40) jsonResponse(['success' => false, 'error' => 'Требуется войти в аккаунт.'], 401);
    $stmt = db()->prepare(
        'SELECT a.id AS account_id, a.must_change_password, a.account_type, x.csrf_hash, s.id AS student_id,
                s.legacy_id, s.display_name, s.avatar_url, s.coins, s.lessons_remaining,
                s.legacy_lesson_link, s.legacy_schedule_text, s.is_active
         FROM auth_sessions x
         JOIN auth_accounts a ON a.id = x.account_id
         JOIN student_profiles s ON s.id = a.student_id
         WHERE x.token_hash = ? AND x.expires_at > UTC_TIMESTAMP(6)
           AND a.is_active = 1 AND a.account_type = "student" AND s.is_active = 1
         LIMIT 1'
    );
    $stmt->execute([hash('sha256', $token)]);
    $student = $stmt->fetch();
    if (!$student) {
        clearSessionCookie();
        jsonResponse(['success' => false, 'error' => 'Сессия завершилась. Войдите снова.'], 401);
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $headerToken = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        $cookieToken = (string)($_COOKIE['subtext_csrf'] ?? '');
        if ($headerToken === '' || $cookieToken === '' || !hash_equals($cookieToken, $headerToken) || !hash_equals((string)$student['csrf_hash'], hash('sha256', $headerToken))) {
            jsonResponse(['success' => false, 'error' => 'Проверка безопасности не пройдена. Обновите страницу.'], 419);
        }
    }
    if (!$allowPasswordChange && (int)$student['must_change_password'] === 1) {
        jsonResponse(['success' => false, 'error' => 'Сначала установите постоянный пароль.'], 403);
    }
    db()->prepare('UPDATE auth_sessions SET last_seen_at = UTC_TIMESTAMP(6) WHERE token_hash = ?')
        ->execute([hash('sha256', $token)]);
    return $student;
}

function activeEnrollments(string $studentId, ?string $courseCode = null): array {
    $sql = 'SELECT e.id AS enrollment_id, e.teacher_id, e.course_id, c.code AS course_code,
                   c.name AS course_name, t.display_name AS teacher_name
            FROM enrollments e
            JOIN course_catalog c ON c.id=e.course_id
            JOIN teacher_profiles t ON t.id=e.teacher_id
            WHERE e.student_id=? AND e.status="active"';
    $args = [$studentId];
    if ($courseCode !== null && $courseCode !== '') {
        $sql .= ' AND c.code=?';
        $args[] = normalizeCourse($courseCode);
    }
    $sql .= ' ORDER BY c.sort_order, t.display_name';
    $stmt = db()->prepare($sql);
    $stmt->execute($args);
    return $stmt->fetchAll();
}

function normalizeCourse(string $course): string {
    $course = mb_strtolower(trim($course));
    return $course === 'español' ? 'spanish' : $course;
}

function enrollmentPairs(array $enrollments): array {
    $pairs = [];
    foreach ($enrollments as $e) $pairs[$e['teacher_id'].'|'.$e['course_id']] = true;
    return $pairs;
}

function audit(?string $accountId, string $action, string $entityType, ?string $entityId = null, array $metadata = []): void {
    $stmt = db()->prepare('INSERT INTO audit_log(actor_account_id,action,entity_type,entity_id,metadata) VALUES(?,?,?,?,?)');
    $stmt->execute([$accountId, $action, $entityType, $entityId, $metadata ? json_encode($metadata, JSON_UNESCAPED_UNICODE) : null]);
}
