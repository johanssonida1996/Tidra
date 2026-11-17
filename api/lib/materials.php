<?php
declare(strict_types=1);

// Material (tillval): artiklar, uttag ur lagret och gallring av gamla data. Portat från js/store-local.js.
// Företaget slår på funktionen under Inställningar. Medarbetarna registrerar uttag; admin markerar dem som hanterade.

const ARTICLE_TEMPLATE = [
    ['Skruv', 'kg'], ['Spik', 'kg'], ['Reglar', 'st'], ['Gipsskivor', 'st'], ['Fogmassa', 'tub'],
    ['Tejp', 'rulle'], ['Isolering', 'förp'], ['Byggplast', 'rulle'], ['Spackel', 'liter'], ['Sågklingor', 'st'],
];

function materials_enabled(): bool
{
    return !empty(settings_record()['materials']['enabled']);
}

function require_materials(): void
{
    if (!materials_enabled()) {
        throw new ApiError('invalid-state', 'Materialfunktionen är avstängd. Administratören kan slå på den under Inställningar.');
    }
}

/* ---------- Artiklar ---------- */

function article_from_row(array $r): array
{
    return [
        'id' => $r['id'],
        'name' => $r['name'],
        'unit' => $r['unit'],
        'articleNo' => $r['article_no'],
        'hidden' => (int) $r['hidden'] === 1,
        'createdAt' => (int) $r['created_at'],
        'updatedAt' => (int) $r['updated_at'],
    ];
}

function all_articles(): array
{
    return array_map('article_from_row', db()->query('SELECT * FROM articles')->fetchAll());
}

function find_article(string $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM articles WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ? article_from_row($row) : null;
}

// Medarbetare ser bara synliga artiklar
function api_list_articles(bool $includeHidden): array
{
    $me = require_user();
    $showHidden = $includeHidden && $me['role'] === 'admin';
    $list = array_values(array_filter(all_articles(), static fn (array $a): bool => $showHidden || !$a['hidden']));
    usort($list, static fn (array $a, array $b): int => sv_compare($a['name'], $b['name']));
    return $list;
}

function api_save_article(?string $id, array $data): array
{
    require_admin();
    $existing = $id !== null ? find_article($id) : null;
    if ($id !== null && !$existing) throw not_found('Artikeln');
    $errors = [];
    $name = v_text($errors, 'name', $data['name'] ?? '', true, 80, 'Namnet');
    $unit = v_text($errors, 'unit', $data['unit'] ?? '', true, 15, 'Enheten');
    $articleNo = v_text($errors, 'articleNo', $data['articleNo'] ?? '', false, 30, 'Artikelnumret');
    $hidden = (bool) ($data['hidden'] ?? false);
    foreach (all_articles() as $a) {
        if ($a['id'] === $id) continue;
        if ($name !== '' && lower($a['name']) === mb_strtolower($name)) $errors['name'] = 'Artikeln finns redan.';
        if ($articleNo !== '' && lower($a['articleNo']) === mb_strtolower($articleNo)) $errors['articleNo'] = 'Artikelnumret används redan.';
    }
    fail($errors);

    $now = now_ms();
    $pdo = db();
    if ($existing) {
        $pdo->prepare('UPDATE articles SET name = ?, unit = ?, article_no = ?, hidden = ?, updated_at = ? WHERE id = ?')
            ->execute([$name, $unit, $articleNo, $hidden ? 1 : 0, $now, $id]);
        return find_article($id);
    }
    $newId = new_id();
    $pdo->prepare('INSERT INTO articles (id, name, unit, article_no, hidden, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([$newId, $name, $unit, $articleNo, $hidden ? 1 : 0, $now, $now]);
    return find_article($newId);
}

// Lägger till startförslagen (hoppar över namn som redan finns). Returnerar antal nya.
function api_add_article_template(): int
{
    require_admin();
    $names = array_map(static fn (array $a): string => mb_strtolower($a['name']), all_articles());
    $now = now_ms();
    $added = 0;
    $insert = db()->prepare('INSERT INTO articles (id, name, unit, article_no, hidden, created_at, updated_at) VALUES (?, ?, ?, ?, 0, ?, ?)');
    foreach (ARTICLE_TEMPLATE as [$name, $unit]) {
        if (in_array(mb_strtolower($name), $names, true)) continue;
        $insert->execute([new_id(), $name, $unit, '', $now, $now]);
        $added++;
    }
    return $added;
}

/* ---------- Uttag ---------- */

function material_from_row(array $r): array
{
    return [
        'id' => $r['id'],
        'userId' => $r['user_id'],
        'date' => $r['mat_date'],
        'articleId' => $r['article_id'],
        'name' => $r['name'],
        'unit' => $r['unit'],
        'quantity' => num_out((float) $r['quantity']),
        'projectId' => $r['project_id'],
        'customerId' => $r['customer_id'],
        'message' => $r['message'],
        'handled' => (int) $r['handled'] === 1,
        'handledBy' => $r['handled_by'],
        'handledAt' => $r['handled_at'] === null ? null : (int) $r['handled_at'],
        'createdAt' => (int) $r['created_at'],
    ];
}

function find_material(string $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM materials WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ? material_from_row($row) : null;
}

// Filter: from, to, month, date, handled (true/false), projectId, customerId, userId. Medarbetare ser bara egna uttag.
function api_list_materials(array $f): array
{
    $me = require_user();
    $userId = $me['role'] === 'admin' ? ($f['userId'] ?? null) : $me['id'];
    $where = [];
    $args = [];
    if ($userId) { $where[] = 'user_id = ?'; $args[] = (string) $userId; }
    if (!empty($f['date'])) { $where[] = 'mat_date = ?'; $args[] = (string) $f['date']; }
    if (!empty($f['month'])) { $where[] = 'mat_date LIKE ?'; $args[] = str_replace(['%', '_'], ['', ''], (string) $f['month']) . '%'; }
    if (!empty($f['from'])) { $where[] = 'mat_date >= ?'; $args[] = (string) $f['from']; }
    if (!empty($f['to'])) { $where[] = 'mat_date <= ?'; $args[] = (string) $f['to']; }
    if (isset($f['handled']) && $f['handled'] !== '') { $where[] = 'handled = ?'; $args[] = ($f['handled'] === '1' || $f['handled'] === 'true' || $f['handled'] === true) ? 1 : 0; }
    if (!empty($f['projectId'])) { $where[] = 'project_id = ?'; $args[] = (string) $f['projectId']; }
    $stmt = db()->prepare('SELECT * FROM materials' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY mat_date DESC, created_at DESC');
    $stmt->execute($args);
    $rows = array_map('material_from_row', $stmt->fetchAll());

    $customerId = !empty($f['customerId']) ? (string) $f['customerId'] : null;
    if ($customerId === null) return $rows;
    $projectCustomer = [];
    foreach (all_projects() as $p) $projectCustomer[$p['id']] = $p['customerId'];
    return array_values(array_filter($rows, static function (array $m) use ($customerId, $projectCustomer): bool {
        $owner = $m['projectId'] ? ($projectCustomer[$m['projectId']] ?? null) : $m['customerId'];
        return $owner === $customerId;
    }));
}

// Ett uttag: en artikel ur listan (articleId) – eller fritext (name + unit) om admin tillåter det.
// Namn och enhet sparas på uttaget, så att historiken stämmer även om artikeln ändras.
function api_save_material(array $data): array
{
    $me = require_user();
    require_materials();
    $settings = settings_record();
    $matSettings = array_merge(['enabled' => false, 'label' => 'Material', 'allowFreeText' => true], $settings['materials']);
    $errors = [];
    $date = (string) ($data['date'] ?? '');
    if (!is_valid_iso_date($date)) $errors['date'] = 'Välj ett giltigt datum.';

    $name = '';
    $unit = '';
    $articleId = null;
    if (!empty($data['articleId'])) {
        $article = find_article((string) $data['articleId']);
        if (!$article || $article['hidden']) $errors['articleId'] = 'Välj en artikel i listan.';
        else { $articleId = $article['id']; $name = $article['name']; $unit = $article['unit']; }
    } elseif (!empty($matSettings['allowFreeText'])) {
        $name = v_text($errors, 'name', $data['name'] ?? '', true, 80, 'Vad');
        $unit = v_text($errors, 'unit', $data['unit'] ?? '', true, 15, 'Enheten');
    } else {
        $errors['articleId'] = 'Välj en artikel i listan.';
    }

    $quantity = (float) NAN;
    $rawQuantity = str_replace(',', '.', trim((string) ($data['quantity'] ?? '')));
    if ($rawQuantity !== '' && is_numeric($rawQuantity)) $quantity = (float) $rawQuantity;
    if (!is_finite($quantity) || $quantity <= 0 || $quantity > 100000 || !has_two_decimals($quantity)) {
        $errors['quantity'] = 'Ange ett antal större än 0, t.ex. 2 eller 0,5.';
    }
    $message = v_text($errors, 'message', $data['message'] ?? '', false, 500, 'Meddelandet');

    // Uttaget hör till ett projekt – eller direkt till en kund när projekt inte används
    $projectId = null;
    $customerId = null;
    if (($settings['projects']['enabled'] ?? true) !== false) {
        $project = !empty($data['projectId']) ? find_project((string) $data['projectId']) : null;
        if (!$project || !is_selectable_project($project, all_customers())) $errors['projectId'] = 'Välj ett pågående projekt.';
        else $projectId = $project['id'];
    } else {
        $customer = !empty($data['customerId']) ? find_customer((string) $data['customerId']) : null;
        if (!$customer || $customer['archived']) $errors['customerId'] = 'Välj en kund.';
        else $customerId = $customer['id'];
    }
    fail($errors);

    $id = new_id();
    db()->prepare('INSERT INTO materials (id, user_id, mat_date, article_id, name, unit, quantity, project_id, customer_id, message, handled, handled_by, handled_at, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, NULL, NULL, ?)')
        ->execute([$id, $me['id'], $date, $articleId, $name, $unit, $quantity, $projectId, $customerId, $message, now_ms()]);
    return find_material($id);
}

// Egna uttag kan tas bort tills admin har hanterat dem. Admin kan ta bort alla ohanterade.
function api_delete_material(string $id): void
{
    $me = require_user();
    $item = find_material($id);
    if (!$item) throw not_found('Raden');
    if ($me['role'] !== 'admin' && $item['userId'] !== $me['id']) {
        throw new ApiError('forbidden', 'Du kan bara ta bort det du själv har registrerat.');
    }
    if ($item['handled']) throw new ApiError('locked', 'Raden är markerad som klar och kan inte tas bort.');
    db()->prepare('DELETE FROM materials WHERE id = ?')->execute([$id]);
}

function api_set_materials_handled(mixed $ids, bool $handled): int
{
    $me = require_admin();
    $list = is_array($ids) ? array_values(array_unique(array_map('strval', $ids))) : [];
    if (!$list) throw not_found('Raderna');
    $placeholders = implode(',', array_fill(0, count($list), '?'));
    $stmt = db()->prepare("SELECT id FROM materials WHERE id IN ($placeholders)");
    $stmt->execute($list);
    $found = array_column($stmt->fetchAll(), 'id');
    if (!$found) throw not_found('Raderna');
    $update = db()->prepare('UPDATE materials SET handled = ?, handled_by = ?, handled_at = ? WHERE id = ?');
    $now = now_ms();
    foreach ($found as $mid) $update->execute([$handled ? 1 : 0, $handled ? $me['id'] : null, $handled ? $now : null, $mid]);
    return count($found);
}

// Antal nya (ej hanterade) uttag – visas som räknare för admin när funktionen är på
function api_count_new_materials(): int
{
    $me = current_user();
    if (!$me || $me['role'] !== 'admin' || !empty($me['mustChangePassword']) || !materials_enabled()) return 0;
    return (int) db()->query('SELECT COUNT(*) FROM materials WHERE handled = 0')->fetchColumn();
}

/* ---------- Gallring ---------- */

function check_cutoff(string $cutoff): void
{
    if (!is_valid_iso_date($cutoff) || $cutoff > today_iso()) {
        throw new ApiError('validation', 'Ange ett datum som inte ligger i framtiden.');
    }
}

// Hur mycket som ligger före ett datum: tidrader och material från lagret
function api_count_before(string $cutoff): array
{
    require_admin();
    check_cutoff($cutoff);
    $pdo = db();
    $e = $pdo->prepare('SELECT COUNT(*), MIN(entry_date) FROM entries WHERE entry_date < ?');
    $e->execute([$cutoff]);
    [$entries, $oldestEntry] = array_values($e->fetch(PDO::FETCH_NUM));
    $m = $pdo->prepare('SELECT COUNT(*), MIN(mat_date) FROM materials WHERE mat_date < ?');
    $m->execute([$cutoff]);
    [$materials, $oldestMaterial] = array_values($m->fetch(PDO::FETCH_NUM));
    $dates = array_filter([$oldestEntry, $oldestMaterial]);
    return ['entries' => (int) $entries, 'materials' => (int) $materials, 'oldest' => $dates ? min($dates) : null];
}

// Raderar tidrader och material från lagret före datumet, och månadslås för hela månader före datumet
function api_purge_before(string $cutoff): array
{
    require_admin();
    check_cutoff($cutoff);
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $e = $pdo->prepare('DELETE FROM entries WHERE entry_date < ?');
        $e->execute([$cutoff]);
        $m = $pdo->prepare('DELETE FROM materials WHERE mat_date < ?');
        $m->execute([$cutoff]);
        $l = $pdo->prepare('DELETE FROM month_locks WHERE month < ?');
        $l->execute([month_of($cutoff)]);
        $pdo->commit();
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $ex;
    }
    return ['entries' => $e->rowCount(), 'materials' => $m->rowCount(), 'monthLocks' => $l->rowCount()];
}
