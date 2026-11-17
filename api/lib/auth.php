<?php
declare(strict_types=1);

// Inloggning och sessioner på servern.
// - Lösenord lagras med password_hash (bcrypt) – aldrig i klartext och aldrig i webbläsaren.
// - Sessionen är en slumpad token i en HttpOnly-cookie. Bara dess SHA-256-hash sparas i databasen.
// - "Kom ihåg mig" ger 30 dagar, annars gäller sessionen tills webbläsaren stängs (högst 12 timmar utan aktivitet).
// - Efter för många felaktiga inloggningar spärras försök en stund.

const SESSION_COOKIE = 'tidla_session';
const SESSION_REMEMBER_SECONDS = 30 * 86400;
const SESSION_IDLE_SECONDS = 12 * 3600;
const MAX_LOGIN_FAILURES = 8;
const LOGIN_WINDOW_SECONDS = 15 * 60;
const OTP_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789';

function client_ip(): string
{
    return substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
}

function cookie_path(): string
{
    // /tidla/api/index.php -> /tidla/ (cookien skickas då inte till resten av sajten)
    $dir = rtrim(str_replace('\\', '/', dirname(dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/api/index.php')))), '/');
    return $dir . '/';
}

function set_session_cookie(string $token, int $expires): void
{
    setcookie(SESSION_COOKIE, $token, [
        'expires' => $expires,
        'path' => cookie_path(),
        'secure' => is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function create_session(string $userId, bool $remember): void
{
    $token = bin2hex(random_bytes(32));
    $expiresAt = time() + ($remember ? SESSION_REMEMBER_SECONDS : SESSION_IDLE_SECONDS);
    $pdo = db();
    $pdo->prepare('DELETE FROM sessions WHERE expires_at < ?')->execute([time()]);
    $pdo->prepare('INSERT INTO sessions (token_hash, user_id, remember, expires_at) VALUES (?, ?, ?, ?)')
        ->execute([hash('sha256', $token), $userId, $remember ? 1 : 0, $expiresAt]);
    set_session_cookie($token, $remember ? $expiresAt : 0);
}

function destroy_session(): void
{
    $token = $_COOKIE[SESSION_COOKIE] ?? '';
    if ($token !== '') {
        db()->prepare('DELETE FROM sessions WHERE token_hash = ?')->execute([hash('sha256', (string) $token)]);
    }
    set_session_cookie('', time() - 3600);
}

// Loggar ut användaren överallt (utom i den session som anges)
function destroy_user_sessions(string $userId, bool $exceptCurrent = false): void
{
    $sql = 'DELETE FROM sessions WHERE user_id = ?';
    $args = [$userId];
    if ($exceptCurrent && ($_COOKIE[SESSION_COOKIE] ?? '') !== '') {
        $sql .= ' AND token_hash <> ?';
        $args[] = hash('sha256', (string) $_COOKIE[SESSION_COOKIE]);
    }
    db()->prepare($sql)->execute($args);
}

function user_from_row(array $row): array
{
    $data = json_decode($row['data'], true) ?: [];
    return array_merge($data, [
        'id' => $row['id'],
        'employeeNo' => $row['employee_no'],
        'email' => $row['email'],
        'role' => $row['role'],
        'status' => $row['status'],
    ]);
}

// Användaren utan hemligheter, som webbläsaren får se
function public_user(?array $user): ?array
{
    if ($user === null) return null;
    unset($user['passwordHash']);
    return $user;
}

// Inloggad användare (hela posten inklusive lösenordshash) eller null
function current_user(): ?array
{
    static $cache = false;
    if ($cache !== false) return $cache;
    $token = $_COOKIE[SESSION_COOKIE] ?? '';
    if (!is_string($token) || !preg_match('/^[0-9a-f]{64}$/', $token)) return $cache = null;

    $pdo = db();
    $hash = hash('sha256', $token);
    $stmt = $pdo->prepare('SELECT s.remember, s.expires_at, u.* FROM sessions s JOIN users u ON u.id = s.user_id WHERE s.token_hash = ?');
    $stmt->execute([$hash]);
    $row = $stmt->fetch();
    if (!$row || (int) $row['expires_at'] < time() || $row['status'] === 'inactive') {
        if ($row) $pdo->prepare('DELETE FROM sessions WHERE token_hash = ?')->execute([$hash]);
        return $cache = null;
    }
    // Förläng sessionen vid aktivitet, högst en gång per timme
    $remember = (int) $row['remember'] === 1;
    $wanted = time() + ($remember ? SESSION_REMEMBER_SECONDS : SESSION_IDLE_SECONDS);
    if ($wanted - (int) $row['expires_at'] > 3600) {
        $pdo->prepare('UPDATE sessions SET expires_at = ? WHERE token_hash = ?')->execute([$wanted, $hash]);
        if ($remember) set_session_cookie($token, $wanted);
    }
    $user = user_from_row($row);
    $user['passwordHash'] = $row['password_hash'];
    return $cache = $user;
}

function require_user(bool $allowPasswordChange = false): array
{
    $user = current_user();
    if ($user === null) throw new ApiError('unauthenticated', 'Du är inte inloggad.');
    if (!empty($user['mustChangePassword']) && !$allowPasswordChange) {
        throw new ApiError('forbidden', 'Du måste välja ett eget lösenord först.');
    }
    return $user;
}

function require_admin(): array
{
    $user = require_user();
    if ($user['role'] !== 'admin') throw new ApiError('forbidden', 'Det här kräver administratörsbehörighet.');
    return $user;
}

function create_one_time_password(int $length = 10): string
{
    $out = '';
    for ($i = 0; $i < $length; $i++) $out .= OTP_ALPHABET[random_int(0, strlen(OTP_ALPHABET) - 1)];
    return $out;
}

/* ---------- Spärr mot gissning av lösenord ---------- */

function check_login_throttle(string $email): void
{
    $pdo = db();
    $since = time() - LOGIN_WINDOW_SECONDS;
    $pdo->prepare('DELETE FROM login_failures WHERE at_time < ?')->execute([$since]);
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM login_failures WHERE ip = ? AND email = ?');
    $stmt->execute([client_ip(), $email]);
    $perAccount = (int) $stmt->fetchColumn();
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM login_failures WHERE ip = ?');
    $stmt->execute([client_ip()]);
    $perIp = (int) $stmt->fetchColumn();
    if ($perAccount >= MAX_LOGIN_FAILURES || $perIp >= MAX_LOGIN_FAILURES * 4) {
        throw new ApiError('too-many', 'För många inloggningsförsök. Vänta en stund och försök igen.');
    }
}

function record_login_failure(string $email): void
{
    db()->prepare('INSERT INTO login_failures (ip, email, at_time) VALUES (?, ?, ?)')->execute([client_ip(), $email, time()]);
}

function clear_login_failures(string $email): void
{
    db()->prepare('DELETE FROM login_failures WHERE ip = ? AND email = ?')->execute([client_ip(), $email]);
}

/* ---------- Inloggning, utloggning, lösenord ---------- */

function api_login(array $body): array
{
    $email = lower($body['email'] ?? '');
    $password = (string) ($body['password'] ?? '');
    $remember = (bool) ($body['remember'] ?? false);
    $invalid = new ApiError('unauthenticated', 'Fel e-post eller lösenord.');

    check_login_throttle($email);
    $stmt = db()->prepare('SELECT * FROM users WHERE email = ?');
    $stmt->execute([$email]);
    $row = $stmt->fetch();
    // Samma arbete oavsett om kontot finns, så att svarstiden inte avslöjar vilka adresser som finns
    $hash = $row ? $row['password_hash'] : '$2y$10$vQbu4y6G2UbXg.1N4NHXd.uJgiIqpOA/y6In2mVvJ1wLq1fm9OUtu';
    $ok = password_verify($password, $hash);
    if (!$row || $password === '' || !$ok) {
        record_login_failure($email);
        throw $invalid;
    }
    if ($row['status'] === 'inactive') {
        throw new ApiError('forbidden', 'Kontot är inaktiverat. Kontakta din administratör.');
    }
    clear_login_failures($email);
    create_session($row['id'], $remember);
    return public_user(user_from_row($row));
}

function api_change_password(array $body): array
{
    $me = require_user(true);
    $errors = [];
    $current = (string) ($body['currentPassword'] ?? '');
    $new = (string) ($body['newPassword'] ?? '');
    // Efter inloggning med engångslösenord behövs det inte igen – sessionen visar redan att det stämde
    if (empty($me['mustChangePassword'])) {
        if ($current === '' || !password_verify($current, $me['passwordHash'])) {
            $errors['currentPassword'] = 'Lösenordet stämmer inte.';
        }
    }
    if (mb_strlen($new) < MIN_PASSWORD_LENGTH) {
        $errors['newPassword'] = 'Lösenordet måste ha minst ' . MIN_PASSWORD_LENGTH . ' tecken.';
    } elseif (password_verify($new, $me['passwordHash'])) {
        $errors['newPassword'] = 'Välj ett annat lösenord än det nuvarande.';
    }
    fail($errors);

    $data = user_data($me);
    $now = now_ms();
    $data['mustChangePassword'] = false;
    $data['activatedAt'] = $data['activatedAt'] ?? $now;
    $data['updatedAt'] = $now;
    $status = $me['status'] === 'pending' ? 'active' : $me['status'];
    db()->prepare('UPDATE users SET password_hash = ?, status = ?, data = ? WHERE id = ?')
        ->execute([password_hash($new, PASSWORD_DEFAULT), $status, json_encode($data, JSON_UNESCAPED_UNICODE), $me['id']]);
    destroy_user_sessions($me['id'], true);
    $stmt = db()->prepare('SELECT * FROM users WHERE id = ?');
    $stmt->execute([$me['id']]);
    return public_user(user_from_row($stmt->fetch()));
}

// De fält som ligger i kolumnen data (alltså allt utom de egna kolumnerna och lösenordshashen)
function user_data(array $user): array
{
    unset($user['id'], $user['employeeNo'], $user['email'], $user['role'], $user['status'], $user['passwordHash']);
    return $user;
}
