<?php
declare(strict_types=1);

// Tidrader, frånvaro, godkännande och månadslås. Portat från js/store-local.js (saveEntry, saveAbsenceRange, review, lockMonth …).
// Servern kontrollerar allt själv: vems rad det är, om raden är godkänd eller månaden låst, och att timmar, projekt,
// fordon och restid följer företagets inställningar.

const MAX_ABSENCE_DAYS = 62;

function month_of(string $date): string
{
    return substr($date, 0, 7);
}

function add_days_iso(string $iso, int $days): string
{
    return (new DateTimeImmutable($iso . ' 12:00', new DateTimeZone('Europe/Stockholm')))->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
}

// Tal från webbläsaren: tomt räknas som 0 (som Number("") i JavaScript), annat än tal blir NAN
function to_number(mixed $v): float
{
    if ($v === null || $v === '') return 0.0;
    if (is_bool($v)) return $v ? 1.0 : 0.0;
    return is_numeric($v) ? (float) $v : NAN;
}

function valid_hours(float $v): bool
{
    return is_finite($v) && $v >= 0 && $v <= 24 && has_two_decimals($v);
}

function num_out(float $v): int|float
{
    return $v == floor($v) ? (int) $v : $v;
}

/* ---------- Rader ---------- */

function entry_from_row(array $r): array
{
    return [
        'id' => $r['id'],
        'userId' => $r['user_id'],
        'date' => $r['entry_date'],
        'hours' => num_out((float) $r['hours']),
        'projectId' => $r['project_id'],
        'customerId' => $r['customer_id'],
        'timeTypeId' => $r['time_type_id'],
        'travelHours' => num_out((float) $r['travel_hours']),
        'travelBillable' => (int) $r['travel_billable'] === 1,
        'vehicleTypeId' => $r['vehicle_type_id'],
        'vehicleBasis' => $r['vehicle_basis'],
        'km' => (int) $r['km'],
        'comment' => $r['comment'],
        'status' => $r['status'],
        'rejectReason' => $r['reject_reason'],
        'reviewedBy' => $r['reviewed_by'],
        'reviewedAt' => $r['reviewed_at'] === null ? null : (int) $r['reviewed_at'],
        // Admins ändring i någon annans tid: vem, när och vad som gällde innan
        'changedByName' => $r['changed_by_name'] ?? null,
        'changedAt' => ($r['changed_at'] ?? null) === null ? null : (int) $r['changed_at'],
        'prevHours' => ($r['prev_hours'] ?? null) === null ? null : num_out((float) $r['prev_hours']),
        'prevDate' => $r['prev_date'] ?? null,
        'createdAt' => (int) $r['created_at'],
        'updatedAt' => (int) $r['updated_at'],
    ];
}

function find_entry(string $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM entries WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ? entry_from_row($row) : null;
}

function entries_of_user_on(string $userId, string $date): array
{
    $stmt = db()->prepare('SELECT * FROM entries WHERE user_id = ? AND entry_date = ?');
    $stmt->execute([$userId, $date]);
    return array_map('entry_from_row', $stmt->fetchAll());
}

function is_month_locked(string $userId, string $month): bool
{
    $stmt = db()->prepare('SELECT COUNT(*) FROM month_locks WHERE user_id = ? AND month = ?');
    $stmt->execute([$userId, $month]);
    return (int) $stmt->fetchColumn() > 0;
}

function locked_error(): ApiError
{
    return new ApiError('locked', 'Månaden är markerad som klar och låst. Be administratören låsa upp den.');
}

function csv_list(mixed $v): ?array
{
    if ($v === null || $v === '') return null;
    $items = is_array($v) ? $v : explode(',', (string) $v);
    $items = array_values(array_filter(array_map('trim', array_map('strval', $items)), static fn (string $s): bool => $s !== ''));
    return $items ?: null;
}

// Filter: userId, userIds, date, month, from, to, status (lista), customerId (även via projekt), projectId,
// timeTypeId, category (lista), kind ("project" = allt utom frånvaro | "absence"). Medarbetare får bara sina egna rader.
function api_list_entries(array $f): array
{
    $me = require_user();
    $where = [];
    $args = [];
    if ($me['role'] !== 'admin') {
        $f['userId'] = $me['id'];
        unset($f['userIds']);
    }
    if (!empty($f['userId'])) { $where[] = 'user_id = ?'; $args[] = (string) $f['userId']; }
    if ($ids = csv_list($f['userIds'] ?? null)) {
        $where[] = 'user_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
        array_push($args, ...$ids);
    }
    if (!empty($f['date'])) { $where[] = 'entry_date = ?'; $args[] = (string) $f['date']; }
    if (!empty($f['month'])) { $where[] = 'entry_date LIKE ?'; $args[] = str_replace(['%', '_'], ['', ''], (string) $f['month']) . '%'; }
    if (!empty($f['from'])) { $where[] = 'entry_date >= ?'; $args[] = (string) $f['from']; }
    if (!empty($f['to'])) { $where[] = 'entry_date <= ?'; $args[] = (string) $f['to']; }
    if ($st = csv_list($f['status'] ?? null)) {
        $where[] = 'status IN (' . implode(',', array_fill(0, count($st), '?')) . ')';
        array_push($args, ...$st);
    }
    if (!empty($f['projectId'])) { $where[] = 'project_id = ?'; $args[] = (string) $f['projectId']; }
    if (!empty($f['timeTypeId'])) { $where[] = 'time_type_id = ?'; $args[] = (string) $f['timeTypeId']; }

    $sql = 'SELECT * FROM entries' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY entry_date, created_at';
    $stmt = db()->prepare($sql);
    $stmt->execute($args);
    $rows = array_map('entry_from_row', $stmt->fetchAll());

    $categories = csv_list($f['category'] ?? null);
    $kind = $f['kind'] ?? null;
    $customerId = !empty($f['customerId']) ? (string) $f['customerId'] : null;
    $projectCustomer = [];
    if ($customerId !== null) foreach (all_projects() as $p) $projectCustomer[$p['id']] = $p['customerId'];
    $typeCategory = [];
    foreach (settings_record()['timeTypes'] as $t) $typeCategory[$t['id']] = $t['category'];

    return array_values(array_filter($rows, static function (array $e) use ($categories, $kind, $customerId, $projectCustomer, $typeCategory): bool {
        $category = $typeCategory[$e['timeTypeId']] ?? null;
        if ($customerId !== null) {
            $owner = $e['projectId'] ? ($projectCustomer[$e['projectId']] ?? null) : $e['customerId'];
            if ($owner !== $customerId) return false;
        }
        if ($categories && !in_array($category, $categories, true)) return false;
        if ($kind === 'project' && $category === 'absence') return false;
        if ($kind === 'absence' && $category !== 'absence') return false;
        return true;
    }));
}

// Senaste egna registreringen före ett datum (för "Samma som igår")
function api_last_entry_before(string $date, ?string $userId = null): ?array
{
    $me = require_user();
    $owner = entry_owner($me, $userId);
    $stmt = db()->prepare('SELECT * FROM entries WHERE user_id = ? AND entry_date < ? ORDER BY entry_date DESC, created_at DESC LIMIT 1');
    $stmt->execute([$owner['id'], $date]);
    $row = $stmt->fetch();
    return $row ? entry_from_row($row) : null;
}

// Vems tid det gäller. Bara admin får arbeta med någon annans tid.
function entry_owner(array $me, ?string $userId): array
{
    if ($userId === null || $userId === '' || $userId === $me['id']) return $me;
    if ($me['role'] !== 'admin') throw new ApiError('forbidden', 'Du kan bara arbeta med din egen tid.');
    $owner = find_user($userId);
    if (!$owner) throw not_found('Den anställde');
    return $owner;
}

function default_work_type(array $settings): array
{
    foreach ($settings['timeTypes'] as $t) if ($t['category'] === 'work') return $t;
    return $settings['timeTypes'][0];
}

function overtime_allowed(array $settings, ?array $timeType): bool
{
    if (($timeType['category'] ?? null) !== 'overtime') return true;
    $mode = $settings['overtime']['mode'] ?? 'both';
    if ($mode === 'off') return false;
    if ($mode === 'both') return true;
    return ($timeType['compensation'] ?? null) === $mode;
}

// Skapar ($id = null) eller ändrar en tidrad. Godkända rader och låsta månader går inte att ändra.
// Admin kan lägga in och ändra tid åt andra anställda (data.userId) – de raderna blir godkända direkt.
function api_save_entry(?string $id, array $data): array
{
    $me = require_user();
    $existing = $id !== null ? find_entry($id) : null;
    if ($id !== null && !$existing) throw not_found('Registreringen');
    $owner = entry_owner($me, $existing ? $existing['userId'] : ($data['userId'] ?? null));
    $forOther = $owner['id'] !== $me['id'];
    if ($existing) {
        if ($existing['status'] === 'approved' && !$forOther) throw new ApiError('locked', 'Godkända registreringar är låsta.');
        if (is_month_locked($owner['id'], month_of($existing['date']))) throw locked_error();
    }

    $settings = settings_record();
    $projects = all_projects();
    $customers = all_customers();
    $errors = [];

    $date = (string) ($data['date'] ?? '');
    if (!is_valid_iso_date($date)) $errors['date'] = 'Välj ett giltigt datum.';

    $hours = to_number($data['hours'] ?? 0);
    if (!valid_hours($hours)) $errors['hours'] = 'Ange 0–24 timmar.';

    $projectId = !empty($data['projectId']) ? (string) $data['projectId'] : null;
    $customerId = null;
    // Utan typ blir det vanligt arbete
    $timeTypeId = !empty($data['timeTypeId']) ? (string) $data['timeTypeId'] : default_work_type($settings)['id'];
    $timeType = null;
    foreach ($settings['timeTypes'] as $t) if ($t['id'] === $timeTypeId) $timeType = $t;
    $vehicleTypeId = null;
    $vehicleBasis = null;
    $km = 0;

    $keepsType = ($existing['timeTypeId'] ?? null) === $timeTypeId;
    if (!$timeType || (!empty($timeType['hidden']) && !$keepsType)) {
        $errors['timeTypeId'] = 'Välj typ av tid.';
    } elseif (!overtime_allowed($settings, $timeType) && !$keepsType) {
        $errors['timeTypeId'] = 'Den typen av övertid används inte i företaget.';
    }

    $travel = $settings['travel'];
    $travelHours = 0.0;
    $travelBillable = false;

    if (($timeType['category'] ?? null) === 'absence' || !empty($timeType['placeless'])) {
        // Frånvaro, och arbetstid utan kund (t.ex. utbildning): ingen kund, inget projekt och inget fordon
        $projectId = null;
    } else {
        if (($settings['projects']['enabled'] ?? true) !== false) {
            if (!$projectId) {
                $errors['projectId'] = 'Välj kund och projekt, eller en typ av frånvaro.';
            } else {
                $project = null;
                foreach ($projects as $p) if ($p['id'] === $projectId) $project = $p;
                $keepsOld = $project && ($existing['projectId'] ?? null) === $projectId;
                if (!($project && is_selectable_project($project, $customers)) && !$keepsOld) {
                    $errors['projectId'] = 'Projektet går inte att välja. Det kan vara avslutat eller arkiverat.';
                }
            }
        } else {
            // Utan projekt rapporteras tiden direkt på kunden
            $customerId = !empty($data['customerId']) ? (string) $data['customerId'] : null;
            $customer = $customerId ? customer_by_id($customers, $customerId) : null;
            $existingCustomer = null;
            if ($existing) {
                $existingCustomer = $existing['projectId']
                    ? (($pr = find_project($existing['projectId'])) ? $pr['customerId'] : null)
                    : $existing['customerId'];
            }
            $keepsOld = $customer !== null && $existing !== null && $existingCustomer === $customerId;
            if (!$customerId) $errors['customerId'] = 'Välj en kund, eller en typ av frånvaro.';
            elseif (!($customer && !$customer['archived']) && !$keepsOld) $errors['customerId'] = 'Kunden går inte att välja. Den kan vara arkiverad.';
            // En äldre rad med projekt på samma kund behåller projektet
            $projectId = ($keepsOld && !empty($existing['projectId'])) ? $existing['projectId'] : null;
            if ($projectId) $customerId = null;
        }

        $travelHours = to_number($data['travelHours'] ?? 0);
        if (!valid_hours($travelHours)) $errors['travelHours'] = 'Ange 0–24 timmar restid.';
        elseif ($travelHours > 0 && empty($travel['enabled']) && !(($existing['travelHours'] ?? 0) > 0)) {
            $errors['travelHours'] = 'Restid används inte i företaget.';
        }
        // Får medarbetaren inte ändra debiteringen gäller företagets förval
        $travelBillable = !empty($travel['employeeCanChangeBilling'])
            ? (bool) ($data['travelBillable'] ?? ($travel['billableDefault'] ?? false))
            : (bool) ($travel['billableDefault'] ?? false);
        if (!$travelHours) $travelBillable = false;

        $vehicleTypeId = !empty($data['vehicleTypeId']) ? (string) $data['vehicleTypeId'] : null;
        if ($vehicleTypeId) {
            $vehicle = null;
            foreach ($settings['vehicleTypes'] as $v) if ($v['id'] === $vehicleTypeId) $vehicle = $v;
            if (!$vehicle || (!empty($vehicle['hidden']) && ($existing['vehicleTypeId'] ?? null) !== $vehicleTypeId)) {
                $errors['vehicleTypeId'] = 'Välj ett fordon.';
            } elseif (!empty($vehicle['isCompanyCar'])) {
                $vehicleBasis = $data['vehicleBasis'] ?? null;
                if (!in_array($vehicleBasis, ['day', 'km'], true)) $errors['vehicleBasis'] = 'Välj Bil per dag eller Bil per mil.';
            }
            // Kilometer anges inte för firmabil med "Bil per dag"
            if (!($vehicle && !empty($vehicle['isCompanyCar']) && $vehicleBasis === 'day')) {
                $kmValue = to_number($data['km'] ?? 0);
                if (!is_finite($kmValue) || $kmValue != floor($kmValue) || $kmValue < 0 || $kmValue > 100000) $errors['km'] = 'Ange hela kilometer.';
                else $km = (int) $kmValue;
            }
        }
    }

    $comment = v_text($errors, 'comment', $data['comment'] ?? '', false, 500, 'Kommentaren');

    if (!isset($errors['date']) && is_month_locked($owner['id'], month_of($date))) throw locked_error();

    if (!isset($errors['hours']) && !isset($errors['travelHours']) && $hours + $travelHours <= 0) {
        $errors['hours'] = (!empty($travel['enabled']) && ($timeType['category'] ?? null) !== 'absence')
            ? 'Ange timmar eller restid.'
            : 'Ange mer än 0 timmar.';
    }

    // Arbete och restid tillsammans får vara högst 24 timmar per dag
    if (!isset($errors['date']) && !isset($errors['hours']) && !isset($errors['travelHours'])) {
        $dayTotal = 0.0;
        foreach (entries_of_user_on($owner['id'], $date) as $e) {
            if ($e['id'] !== $id) $dayTotal += $e['hours'] + ($e['travelHours'] ?? 0);
        }
        if ($dayTotal + $hours + $travelHours > 24) {
            $left = max(0, 24 - $dayTotal);
            $errors['hours'] = 'Högst 24 timmar per dag. Du kan lägga till ' . str_replace('.', ',', (string) $left) . ' h till.';
        }
    }
    fail($errors);

    $now = now_ms();
    $pdo = db();
    // En ändrad nekad rad blir ett utkast igen
    // Admins ändringar i någon annans tid räknas som granskade
    $values = [$date, $hours, $projectId, $customerId, $timeTypeId, $travelHours, $travelBillable ? 1 : 0, $vehicleTypeId, $vehicleBasis, $km, $comment,
        $forOther ? 'approved' : 'draft', '', $forOther ? $me['id'] : null, $forOther ? $now : null, $now,
        // Den anställde ska se att och hur admin har ändrat. En egen ändring nollställer markeringen.
        $forOther ? $me['name'] : null, $forOther ? $now : null,
        $forOther && $existing ? $existing['hours'] + $existing['travelHours'] : null,
        $forOther && $existing && $existing['date'] !== $date ? $existing['date'] : null];
    if ($existing) {
        $pdo->prepare('UPDATE entries SET entry_date = ?, hours = ?, project_id = ?, customer_id = ?, time_type_id = ?, travel_hours = ?,
            travel_billable = ?, vehicle_type_id = ?, vehicle_basis = ?, km = ?, comment = ?, status = ?, reject_reason = ?,
            reviewed_by = ?, reviewed_at = ?, updated_at = ?, changed_by_name = ?, changed_at = ?, prev_hours = ?, prev_date = ? WHERE id = ?')->execute([...$values, $id]);
        return find_entry($id);
    }
    $newId = new_id();
    $pdo->prepare('INSERT INTO entries (user_id, entry_date, hours, project_id, customer_id, time_type_id, travel_hours,
        travel_billable, vehicle_type_id, vehicle_basis, km, comment, status, reject_reason, reviewed_by, reviewed_at, updated_at,
        changed_by_name, changed_at, prev_hours, prev_date, created_at, id)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$owner['id'], ...$values, $now, $newId]);
    return find_entry($newId);
}

// Frånvaro för flera dagar på en gång: en rad per arbetsdag enligt schemat, med schemats timmar.
// Dagar som redan har registreringar hoppas över. Allt sparas – eller inget.
function api_save_absence_range(array $data): array
{
    $me = require_user();
    $owner = entry_owner($me, $data['userId'] ?? null);
    $forOther = $owner['id'] !== $me['id'];
    $settings = settings_record();
    $errors = [];
    $from = (string) ($data['from'] ?? '');
    $to = (string) ($data['to'] ?? '');
    $timeTypeId = (string) ($data['timeTypeId'] ?? '');
    if (!is_valid_iso_date($from)) $errors['date'] = 'Välj ett giltigt datum.';
    if (!is_valid_iso_date($to)) $errors['to'] = 'Välj ett giltigt datum.';
    elseif (!isset($errors['date']) && $to < $from) $errors['to'] = 'Till och med kan inte vara före första dagen.';
    $timeType = null;
    foreach ($settings['timeTypes'] as $t) if ($t['id'] === $timeTypeId) $timeType = $t;
    if (!$timeType || $timeType['category'] !== 'absence' || !empty($timeType['hidden'])) $errors['timeTypeId'] = 'Välj en typ av frånvaro.';
    $comment = v_text($errors, 'comment', $data['comment'] ?? '', false, 500, 'Kommentaren');
    fail($errors);

    $dates = [];
    for ($date = $from; $date <= $to; $date = add_days_iso($date, 1)) {
        $dates[] = $date;
        if (count($dates) > MAX_ABSENCE_DAYS) {
            $msg = 'Högst ' . MAX_ABSENCE_DAYS . ' dagar åt gången.';
            throw new ApiError('validation', $msg, ['to' => $msg]);
        }
    }
    $hoursOn = static fn (string $d): float => (float) (week_on($owner, $d, $settings['workWeek'])[weekday_key($d)] ?? 0);
    $workDays = array_values(array_filter($dates, static fn (string $d): bool => $hoursOn($d) > 0));
    if (!$workDays) {
        throw new ApiError('validation', 'Det finns inga arbetsdagar enligt schemat i perioden.', ['to' => 'Inga arbetsdagar enligt schemat.']);
    }
    foreach ($workDays as $d) if (is_month_locked($owner['id'], month_of($d))) throw locked_error();
    $skipped = array_values(array_filter($workDays, static fn (string $d): bool => count(entries_of_user_on($owner['id'], $d)) > 0));
    $toSave = array_values(array_diff($workDays, $skipped));
    if (!$toSave) {
        throw new ApiError('validation', 'Alla arbetsdagar i perioden har redan registreringar.', ['to' => 'Alla dagar har redan tid.']);
    }

    $pdo = db();
    $now = now_ms();
    $ids = [];
    $pdo->beginTransaction();
    try {
        $insert = $pdo->prepare('INSERT INTO entries (id, user_id, entry_date, hours, project_id, customer_id, time_type_id, travel_hours,
            travel_billable, vehicle_type_id, vehicle_basis, km, comment, status, reject_reason, reviewed_by, reviewed_at, created_at, updated_at, changed_by_name, changed_at)
            VALUES (?, ?, ?, ?, NULL, NULL, ?, 0, 0, NULL, NULL, 0, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($toSave as $d) {
            $newId = new_id();
            $ids[] = $newId;
            $insert->execute([$newId, $owner['id'], $d, $hoursOn($d), $timeTypeId, $comment, $forOther ? 'approved' : 'draft', '', $forOther ? $me['id'] : null, $forOther ? $now : null, $now, $now, $forOther ? $me['name'] : null, $forOther ? $now : null]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return ['saved' => array_map('find_entry', $ids), 'skipped' => $skipped];
}

function api_delete_entry(string $id): void
{
    $me = require_user();
    $entry = find_entry($id);
    if (!$entry) throw not_found('Registreringen');
    $forOther = $entry['userId'] !== $me['id'];
    if ($forOther && $me['role'] !== 'admin') throw new ApiError('forbidden', 'Du kan bara ta bort dina egna registreringar.');
    if ($entry['status'] === 'approved' && !$forOther) throw new ApiError('locked', 'Godkända registreringar är låsta.');
    if (is_month_locked($entry['userId'], month_of($entry['date']))) throw locked_error();
    db()->prepare('DELETE FROM entries WHERE id = ?')->execute([$id]);
}

/* ---------- Granskning ---------- */

function review_entries(mixed $ids, string $status, string $reason): int
{
    $me = require_admin();
    $list = is_array($ids) ? array_values(array_unique(array_map('strval', $ids))) : [];
    if (!$list) throw not_found('Registreringarna');
    $placeholders = implode(',', array_fill(0, count($list), '?'));
    $stmt = db()->prepare("SELECT * FROM entries WHERE id IN ($placeholders)");
    $stmt->execute($list);
    $targets = array_map('entry_from_row', $stmt->fetchAll());
    if (!$targets) throw not_found('Registreringarna');
    foreach ($targets as $e) if (is_month_locked($e['userId'], month_of($e['date']))) throw locked_error();
    $now = now_ms();
    $update = db()->prepare('UPDATE entries SET status = ?, reject_reason = ?, reviewed_by = ?, reviewed_at = ?, updated_at = ? WHERE id = ?');
    foreach ($targets as $e) $update->execute([$status, $reason, $me['id'], $now, $now, $e['id']]);
    return count($targets);
}

function api_approve_entries(mixed $ids): int
{
    return review_entries($ids, 'approved', '');
}

function api_reject_entries(mixed $ids, mixed $reason): int
{
    $errors = [];
    $clean = v_text($errors, 'reason', $reason, true, 200, 'Orsaken');
    fail($errors);
    return review_entries($ids, 'rejected', $clean);
}

/* ---------- Månadslås ("Markera månad som klar") ---------- */

function month_lock_from_row(array $r): array
{
    return ['userId' => $r['user_id'], 'month' => $r['month'], 'lockedBy' => $r['locked_by'], 'lockedAt' => (int) $r['locked_at']];
}

function api_list_month_locks(?string $month, ?string $userId): array
{
    $me = require_user();
    $target = $me['role'] === 'admin' ? $userId : $me['id'];
    $where = [];
    $args = [];
    if ($month) { $where[] = 'month = ?'; $args[] = $month; }
    if ($target) { $where[] = 'user_id = ?'; $args[] = $target; }
    $stmt = db()->prepare('SELECT * FROM month_locks' . ($where ? ' WHERE ' . implode(' AND ', $where) : ''));
    $stmt->execute($args);
    return array_map('month_lock_from_row', $stmt->fetchAll());
}

function api_lock_month(string $userId, string $month): array
{
    $me = require_admin();
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) throw new ApiError('validation', 'Ogiltig månad.');
    if (!find_user($userId)) throw not_found('Den anställde');
    $stmt = db()->prepare('SELECT * FROM month_locks WHERE user_id = ? AND month = ?');
    $stmt->execute([$userId, $month]);
    if ($row = $stmt->fetch()) return month_lock_from_row($row);
    db()->prepare('INSERT INTO month_locks (user_id, month, locked_by, locked_at) VALUES (?, ?, ?, ?)')->execute([$userId, $month, $me['id'], now_ms()]);
    $stmt->execute([$userId, $month]);
    return month_lock_from_row($stmt->fetch());
}

function api_unlock_month(string $userId, string $month): void
{
    require_admin();
    $stmt = db()->prepare('DELETE FROM month_locks WHERE user_id = ? AND month = ?');
    $stmt->execute([$userId, $month]);
    if ($stmt->rowCount() === 0) throw new ApiError('invalid-state', 'Månaden är inte låst.');
}
