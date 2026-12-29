<?php
declare(strict_types=1);

function envValue(string $key, ?string $default = null): ?string {
    $value = getenv($key);
    return ($value === false || $value === '') ? $default : $value;
}

function appConfig(): array {
    static $config;
    if ($config !== null) return $config;
    $localPath=dirname(__DIR__).'/config.local.php';
    $local=is_file($localPath)?require $localPath:[];
    if(!is_array($local))throw new RuntimeException('Local configuration must return an array.');
    $read=static fn(string $key,?string $default=null): ?string => envValue($key,isset($local[$key])?(string)$local[$key]:$default);
    $config = [
        'env' => $read('APP_ENV', 'production'),
        'key' => $read('APP_KEY', ''),
        'timezone' => $read('APP_TIMEZONE', 'UTC'),
        'db' => [
            'host' => $read('DB_HOST', 'localhost'),
            'port' => $read('DB_PORT', '3306'),
            'name' => $read('DB_NAME', ''),
            'user' => $read('DB_USER', ''),
            'password' => $read('DB_PASSWORD', ''),
        ],
        'session_ttl_hours' => max(1, min(720, (int)$read('SESSION_TTL_HOURS', '720'))),
        'homework_storage_path' => $read('HOMEWORK_STORAGE_PATH', ''),
        'support_email_to' => $read('SUPPORT_EMAIL_TO', 'subtextschool@gmail.com'),
        'support_email_from' => $read('SUPPORT_EMAIL_FROM', ''),
    ];
    if (strlen((string)$config['key']) < 32) throw new RuntimeException('Application secret is not configured.');
    if ($config['db']['name'] === '' || $config['db']['user'] === '') throw new RuntimeException('Database connection is not configured.');
    date_default_timezone_set($config['timezone']);
    return $config;
}

final class MysqliStatement {
    private mysqli_stmt $statement;
    private array $rows = [];
    private int $cursor = 0;
    public function __construct(mysqli_stmt $statement) { $this->statement=$statement; }
    public function execute(array $params=[]): bool {
        if($params){
            $values=array_values($params);$types=str_repeat('s',count($values));$refs=[];
            foreach($values as $i=>&$value)$refs[$i]=&$value;
            $this->statement->bind_param($types,...$refs);
        }
        $this->statement->execute();
        $this->rows=[];$this->cursor=0;
        $metadata=$this->statement->result_metadata();
        if($metadata){
            $fields=$metadata->fetch_fields();$row=[];$bindings=[];
            foreach($fields as $field){$row[$field->name]=null;$bindings[]=&$row[$field->name];}
            $this->statement->bind_result(...$bindings);
            while($this->statement->fetch()){
                $copy=[];foreach($row as $key=>$value)$copy[$key]=$value;
                $this->rows[]=$copy;
            }
            $metadata->free();
            $this->statement->free_result();
        }
        return true;
    }
    public function fetch(): array|false {
        if(!array_key_exists($this->cursor,$this->rows))return false;
        return $this->rows[$this->cursor++];
    }
    public function fetchAll(): array {
        $rows=[];
        while(($row=$this->fetch())!==false)$rows[]=$row;
        return $rows;
    }
    public function fetchColumn(int $column=0): mixed {
        $row=$this->fetch();
        return $row===false?false:(array_values($row)[$column]??false);
    }
    public function rowCount(): int { return $this->statement->affected_rows; }
}

final class MysqliConnection {
    private mysqli $connection;
    private bool $transactionActive=false;
    public function __construct(array $config) {
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $this->connection=new mysqli($config['host'],$config['user'],$config['password'],$config['name'],(int)$config['port']);
        $this->connection->set_charset('utf8mb4');
        $this->connection->query("SET time_zone = '+00:00'");
    }
    public function prepare(string $sql): MysqliStatement {
        return new MysqliStatement($this->connection->prepare($sql));
    }
    public function query(string $sql): MysqliStatement {
        $statement=$this->connection->prepare($sql);
        $wrapped=new MysqliStatement($statement);
        $wrapped->execute();
        return $wrapped;
    }
    public function exec(string $sql): int {
        $this->connection->query($sql);
        return $this->connection->affected_rows;
    }
    public function beginTransaction(): bool { $ok=$this->connection->begin_transaction();$this->transactionActive=$ok;return $ok; }
    public function commit(): bool { $ok=$this->connection->commit();$this->transactionActive=false;return $ok; }
    public function rollBack(): bool { $ok=$this->connection->rollback();$this->transactionActive=false;return $ok; }
    public function inTransaction(): bool { return $this->transactionActive; }
}

function db(): MysqliConnection {
    static $connection;
    if($connection instanceof MysqliConnection)return $connection;
    $c=appConfig()['db'];
    $connection=new MysqliConnection($c);
    return $connection;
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

function sessionCookieNames(string $accountType): array {
    return $accountType === 'teacher' ? ['subtext_teacher_session', 'subtext_teacher_csrf'] : ['subtext_student_session', 'subtext_student_csrf'];
}

function setSessionCookie(string $token, int $expires, string $accountType = 'student'): void {
    [$sessionCookie] = sessionCookieNames($accountType);
    setcookie($sessionCookie, $token, [
        'expires' => $expires,
        'path' => '/',
        'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function setCsrfCookie(string $token, int $expires, string $accountType = 'student'): void {
    [, $csrfCookie] = sessionCookieNames($accountType);
    setcookie($csrfCookie, $token, [
        'expires' => $expires,
        'path' => '/',
        'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
        'httponly' => false,
        'samesite' => 'Strict',
    ]);
}

function refreshActiveSession(string $token, string $accountType = 'student'): void {
    $expires=time()+appConfig()['session_ttl_hours']*3600;
    $tokenHash=hash('sha256',$token);
    db()->prepare('UPDATE auth_sessions SET last_seen_at=UTC_TIMESTAMP(6),expires_at=FROM_UNIXTIME(?) WHERE token_hash=?')
        ->execute([$expires,$tokenHash]);
    setSessionCookie($token,$expires,$accountType);
    [, $csrfCookie] = sessionCookieNames($accountType);
    $csrf=(string)($_COOKIE[$csrfCookie] ?? '');
    if($csrf!=='')setCsrfCookie($csrf,$expires,$accountType);
}

function clearSessionCookie(string $accountType = 'student'): void {
    [$sessionCookie, $csrfCookie] = sessionCookieNames($accountType);
    setcookie($sessionCookie, '', [
        'expires' => time() - 3600,
        'path' => '/',
        'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    setcookie($csrfCookie, '', [
        'expires' => time() - 3600,
        'path' => '/',
        'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
        'httponly' => false,
        'samesite' => 'Strict',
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
    $token = (string)($_COOKIE['subtext_student_session'] ?? '');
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
        clearSessionCookie('student');
        jsonResponse(['success' => false, 'error' => 'Сессия завершилась. Войдите снова.'], 401);
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $headerToken = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        $cookieToken = (string)($_COOKIE['subtext_student_csrf'] ?? '');
        if ($headerToken === '' || $cookieToken === '' || !hash_equals($cookieToken, $headerToken) || !hash_equals((string)$student['csrf_hash'], hash('sha256', $headerToken))) {
            jsonResponse(['success' => false, 'error' => 'Проверка безопасности не пройдена. Обновите страницу.'], 419);
        }
    }
    if (!$allowPasswordChange && (int)$student['must_change_password'] === 1) {
        jsonResponse(['success' => false, 'error' => 'Сначала установите постоянный пароль.'], 403);
    }
    refreshActiveSession($token, 'student');
    return $student;
}

function activeEnrollments(string $studentId, ?string $courseCode = null): array {
    $sql = 'SELECT sc.id AS enrollment_id, sc.student_id, sc.course_id, c.code AS course_code, c.name AS course_name
            FROM student_courses sc
            JOIN course_catalog c ON c.id=sc.course_id
            WHERE sc.student_id=? AND sc.status="active"';
    $args = [$studentId];
    if ($courseCode !== null && $courseCode !== '') {
        $sql .= ' AND c.code=?';
        $args[] = normalizeCourse($courseCode);
    }
    $sql .= ' ORDER BY c.sort_order, c.name';
    $stmt = db()->prepare($sql);
    $stmt->execute($args);
    return $stmt->fetchAll();
}

function normalizeCourse(string $course): string {
    $normalized=mb_strtolower(trim($course));
    if($normalized==='')return '';
    $q=db()->prepare('SELECT c.code FROM course_aliases a JOIN course_catalog c ON c.id=a.course_id WHERE a.alias_normalized=? LIMIT 1');
    $q->execute([$normalized]);
    $canonical=$q->fetchColumn();
    return $canonical?(string)$canonical:$normalized;
}

function audit(?string $accountId, string $action, string $entityType, ?string $entityId = null, array $metadata = []): void {
    $stmt = db()->prepare('INSERT INTO audit_log(actor_account_id,action,entity_type,entity_id,metadata) VALUES(?,?,?,?,?)');
    $stmt->execute([$accountId, $action, $entityType, $entityId, $metadata ? json_encode($metadata, JSON_UNESCAPED_UNICODE) : null]);
}
