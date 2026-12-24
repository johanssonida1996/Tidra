<?php
declare(strict_types=1);

function config(): array
{
    static $config = null;
    if ($config === null) {
        $file = __DIR__ . '/../config.php';
        if (!is_file($file)) {
            throw new ApiError('storage', 'Servern är inte konfigurerad (api/config.php saknas).');
        }
        $config = require $file;
    }
    return $config;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo !== null) return $pdo;
    $c = config();
    try {
        if (($c['driver'] ?? 'mysql') === 'sqlite') {
            $pdo = new PDO('sqlite:' . $c['sqlite_path']);
            $pdo->exec('PRAGMA foreign_keys = ON');
        } else {
            $dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $c['host'], $c['database']);
            $pdo = new PDO($dsn, $c['username'], $c['password']);
        }
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log('Tidla: databasanslutning misslyckades: ' . $e->getMessage());
        throw new ApiError('storage', 'Det gick inte att ansluta till databasen.');
    }
    ensure_schema($pdo, ($c['driver'] ?? 'mysql') === 'sqlite');
    return $pdo;
}

// Skapar tabellerna om de saknas. Samma SQL fungerar i SQLite (lokalt) och MariaDB/MySQL (one.com).
function ensure_schema(PDO $pdo, bool $sqlite): void
{
    $long = $sqlite ? 'TEXT' : 'LONGTEXT';
    $engine = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $pdo->exec("CREATE TABLE IF NOT EXISTS users (
        id VARCHAR(36) NOT NULL PRIMARY KEY,
        email VARCHAR(190) NOT NULL,
        employee_no VARCHAR(20) NOT NULL,
        role VARCHAR(10) NOT NULL,
        status VARCHAR(10) NOT NULL,
        password_hash VARCHAR(255) NOT NULL,
        data $long NOT NULL,
        UNIQUE (email)
    )$engine");
    $pdo->exec("CREATE TABLE IF NOT EXISTS settings (
        k VARCHAR(50) NOT NULL PRIMARY KEY,
        v $long NOT NULL
    )$engine");
    $pdo->exec("CREATE TABLE IF NOT EXISTS sessions (
        token_hash CHAR(64) NOT NULL PRIMARY KEY,
        user_id VARCHAR(36) NOT NULL,
        remember INT NOT NULL,
        expires_at INT NOT NULL
    )$engine");
    $pdo->exec("CREATE TABLE IF NOT EXISTS login_failures (
        ip VARCHAR(45) NOT NULL,
        email VARCHAR(190) NOT NULL,
        at_time INT NOT NULL
    )$engine");
    $pdo->exec("CREATE TABLE IF NOT EXISTS customers (
        id VARCHAR(36) NOT NULL PRIMARY KEY,
        customer_no VARCHAR(20) NOT NULL,
        name VARCHAR(100) NOT NULL,
        org_number VARCHAR(20) NOT NULL,
        archived INT NOT NULL,
        created_at BIGINT NOT NULL,
        updated_at BIGINT NOT NULL
    )$engine");
    $pdo->exec("CREATE TABLE IF NOT EXISTS projects (
        id VARCHAR(36) NOT NULL PRIMARY KEY,
        customer_id VARCHAR(36) NOT NULL,
        project_no VARCHAR(30) NOT NULL,
        name VARCHAR(120) NOT NULL,
        address VARCHAR(200) NOT NULL,
        contact_name VARCHAR(120) NOT NULL,
        contact_phone VARCHAR(30) NOT NULL,
        contact_email VARCHAR(120) NOT NULL,
        description $long NOT NULL,
        status VARCHAR(10) NOT NULL,
        closed_at VARCHAR(10) NULL,
        documents $long NOT NULL,
        archived INT NOT NULL,
        created_at BIGINT NOT NULL,
        updated_at BIGINT NOT NULL
    )$engine");
    $pdo->exec("CREATE TABLE IF NOT EXISTS entries (
        id VARCHAR(36) NOT NULL PRIMARY KEY,
        user_id VARCHAR(36) NOT NULL,
        entry_date VARCHAR(10) NOT NULL,
        hours DOUBLE NOT NULL,
        project_id VARCHAR(36) NULL,
        customer_id VARCHAR(36) NULL,
        time_type_id VARCHAR(36) NOT NULL,
        travel_hours DOUBLE NOT NULL,
        travel_billable INT NOT NULL,
        vehicle_type_id VARCHAR(36) NULL,
        vehicle_basis VARCHAR(10) NULL,
        km INT NOT NULL,
        comment VARCHAR(500) NOT NULL,
        status VARCHAR(10) NOT NULL,
        reject_reason VARCHAR(200) NOT NULL,
        reviewed_by VARCHAR(36) NULL,
        reviewed_at BIGINT NULL,
        created_at BIGINT NOT NULL,
        updated_at BIGINT NOT NULL
    )$engine");
    $pdo->exec("CREATE TABLE IF NOT EXISTS month_locks (
        user_id VARCHAR(36) NOT NULL,
        month VARCHAR(7) NOT NULL,
        locked_by VARCHAR(36) NOT NULL,
        locked_at BIGINT NOT NULL,
        PRIMARY KEY (user_id, month)
    )$engine");
    $pdo->exec("CREATE TABLE IF NOT EXISTS articles (
        id VARCHAR(36) NOT NULL PRIMARY KEY,
        name VARCHAR(80) NOT NULL,
        unit VARCHAR(15) NOT NULL,
        article_no VARCHAR(30) NOT NULL,
        hidden INT NOT NULL,
        created_at BIGINT NOT NULL,
        updated_at BIGINT NOT NULL
    )$engine");
    $pdo->exec("CREATE TABLE IF NOT EXISTS materials (
        id VARCHAR(36) NOT NULL PRIMARY KEY,
        user_id VARCHAR(36) NOT NULL,
        mat_date VARCHAR(10) NOT NULL,
        article_id VARCHAR(36) NULL,
        name VARCHAR(80) NOT NULL,
        unit VARCHAR(15) NOT NULL,
        quantity DOUBLE NOT NULL,
        project_id VARCHAR(36) NULL,
        customer_id VARCHAR(36) NULL,
        message VARCHAR(500) NOT NULL,
        handled INT NOT NULL,
        handled_by VARCHAR(36) NULL,
        handled_at BIGINT NULL,
        created_at BIGINT NOT NULL
    )$engine");
    ensure_entry_columns($pdo, $sqlite);
    ensure_project_columns($pdo, $sqlite);
    // Index gör sökningarna snabba när det finns många rader. Misslyckas de är det ofarligt – bara långsammare.
    foreach (['entries_user_date ON entries (user_id, entry_date)', 'entries_project ON entries (project_id)'] as $index) {
        try {
            $pdo->exec("CREATE INDEX IF NOT EXISTS $index");
        } catch (PDOException $e) {
            /* Äldre MySQL saknar IF NOT EXISTS för index – då finns indexet redan eller så klarar vi oss utan */
        }
    }
}

// Spårning av admins ändringar i andras tid. Äldre databaser får kolumnerna första gången de används.
function ensure_entry_columns(PDO $pdo, bool $sqlite): void
{
    $have = [];
    if ($sqlite) {
        foreach ($pdo->query('PRAGMA table_info(entries)') as $c) $have[] = $c['name'];
    } else {
        foreach ($pdo->query('SHOW COLUMNS FROM entries') as $c) $have[] = $c['Field'];
    }
    $wanted = [
        'changed_by_name' => 'VARCHAR(120) NULL',
        'changed_at' => 'BIGINT NULL',
        'prev_hours' => 'DOUBLE NULL',
        'prev_date' => 'VARCHAR(10) NULL',
    ];
    foreach ($wanted as $name => $type) {
        if (!in_array($name, $have, true)) $pdo->exec("ALTER TABLE entries ADD COLUMN $name $type");
    }
}

// Kryssrutan "Får tidrapporteras" på projekt. Äldre databaser får kolumnen första gången; befintliga projekt förblir valbara.
function ensure_project_columns(PDO $pdo, bool $sqlite): void
{
    $have = [];
    if ($sqlite) {
        foreach ($pdo->query('PRAGMA table_info(projects)') as $c) $have[] = $c['name'];
    } else {
        foreach ($pdo->query('SHOW COLUMNS FROM projects') as $c) $have[] = $c['Field'];
    }
    if (!in_array('reportable', $have, true)) $pdo->exec('ALTER TABLE projects ADD COLUMN reportable INT NOT NULL DEFAULT 1');
    // Budgeterad tid i timmar (NULL = ingen budget)
    if (!in_array('budget_hours', $have, true)) $pdo->exec('ALTER TABLE projects ADD COLUMN budget_hours DOUBLE NULL');
}

function new_id(): string
{
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    $h = bin2hex($b);
    return sprintf('%s-%s-%s-%s-%s', substr($h, 0, 8), substr($h, 8, 4), substr($h, 12, 4), substr($h, 16, 4), substr($h, 20));
}

function now_ms(): int
{
    return (int) round(microtime(true) * 1000);
}
