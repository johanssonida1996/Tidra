<?php
declare(strict_types=1);

// Första start, anställda och scheman. Portat från js/store.js (completeSetup, saveUser, …).

function all_users(): array
{
    $rows = db()->query('SELECT * FROM users')->fetchAll();
    return array_map('user_from_row', $rows);
}

function find_user(string $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM users WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ? user_from_row($row) : null;
}

function save_user_row(array $user, string $passwordHash): void
{
    $pdo = db();
    $exists = $pdo->prepare('SELECT COUNT(*) FROM users WHERE id = ?');
    $exists->execute([$user['id']]);
    $params = [$user['email'], $user['employeeNo'], $user['role'], $user['status'], $passwordHash, json_encode(user_data($user), JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION)];
    if ((int) $exists->fetchColumn() > 0) {
        $pdo->prepare('UPDATE users SET email = ?, employee_no = ?, role = ?, status = ?, password_hash = ?, data = ? WHERE id = ?')
            ->execute([...$params, $user['id']]);
    } else {
        $pdo->prepare('INSERT INTO users (email, employee_no, role, status, password_hash, data, id) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([...$params, $user['id']]);
    }
}

function password_hash_of(string $id): string
{
    $stmt = db()->prepare('SELECT password_hash FROM users WHERE id = ?');
    $stmt->execute([$id]);
    return (string) $stmt->fetchColumn();
}

function active_admins(array $users): array
{
    return array_values(array_filter($users, static fn (array $u): bool => $u['role'] === 'admin' && $u['status'] === 'active'));
}

// Anställda med tidrader eller materialuttag kan inte raderas – bara inaktiveras
function user_has_records(string $userId): bool
{
    return rows_exist('entries', 'user_id', $userId) || material_records_exist('user_id', $userId);
}

function rows_exist(string $table, string $column, string $value): bool
{
    $stmt = db()->prepare("SELECT COUNT(*) FROM $table WHERE $column = ?");
    $stmt->execute([$value]);
    return (int) $stmt->fetchColumn() > 0;
}

function material_records_exist(string $column, string $value): bool
{
    return rows_exist('materials', $column, $value);
}

/* ---------- Schema över tid (portat från js/lib/schedule.js) ---------- */

function schedule_periods(array $user): array
{
    if (isset($user['schedulePeriods']) && is_array($user['schedulePeriods'])) return $user['schedulePeriods'];
    return !empty($user['schedule']) ? [['from' => null, 'week' => $user['schedule']]] : [];
}

function week_on(array $user, string $date, ?array $companyWeek): ?array
{
    $current = null;
    foreach (schedule_periods($user) as $period) {
        if (empty($period['from']) || $period['from'] <= $date) $current = $period;
    }
    return $current['week'] ?? $companyWeek;
}

function with_period(array $user, ?string $from, ?array $week): array
{
    $kept = array_values(array_filter(
        schedule_periods($user),
        static fn (array $p): bool => $from !== null && (empty($p['from']) || $p['from'] < $from)
    ));
    $periods = [...$kept, ['from' => $from, 'week' => $week]];
    return (count($periods) === 1 && $week === null && $from === null) ? [] : $periods;
}

/* ---------- Första start ---------- */

function api_needs_setup(): bool
{
    return (int) db()->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0;
}

function api_complete_setup(array $body): array
{
    if (!api_needs_setup()) throw new ApiError('invalid-state', 'Tidla är redan konfigurerat.');
    $required = (string) (config()['setup_code'] ?? '');
    if ($required !== '' && !hash_equals($required, (string) ($body['setupCode'] ?? ''))) {
        throw new ApiError('validation', 'Fel installationskod.', ['setupCode' => 'Fel installationskod.']);
    }
    $admin = is_array($body['admin'] ?? null) ? $body['admin'] : [];
    $errors = [];
    $company = v_text($errors, 'companyName', $body['companyName'] ?? '', true, 100, 'Företagsnamn');
    $org = v_org_number($errors, 'orgNumber', $body['orgNumber'] ?? '');
    $week = v_work_week($errors, 'workWeek', $body['workWeek'] ?? DEFAULT_WORK_WEEK);
    $name = v_text($errors, 'name', $admin['name'] ?? '', true, 100, 'Namn');
    $mail = v_email($errors, 'email', $admin['email'] ?? '', true);
    if (mb_strlen((string) ($admin['password'] ?? '')) < MIN_PASSWORD_LENGTH) {
        $errors['password'] = 'Lösenordet måste ha minst ' . MIN_PASSWORD_LENGTH . ' tecken.';
    }
    fail($errors);

    $now = now_ms();
    $user = [
        'id' => new_id(), 'employeeNo' => '1', 'name' => $name, 'email' => $mail, 'phone' => '', 'title' => '',
        'role' => 'admin', 'status' => 'active', 'schedule' => null,
        'mustChangePassword' => false, 'createdAt' => $now, 'updatedAt' => $now, 'activatedAt' => $now,
    ];
    $pdo = db();
    $pdo->beginTransaction();
    try {
        // Kontrollera igen inne i transaktionen
        if (!api_needs_setup()) throw new ApiError('invalid-state', 'Tidla är redan konfigurerat.');
        write_settings(array_merge(default_settings(), [
            'companyName' => $company, 'orgNumber' => $org, 'workWeek' => $week, 'companyReviewed' => false,
        ]));
        save_user_row($user, password_hash((string) $admin['password'], PASSWORD_DEFAULT));
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    create_session($user['id'], false);
    return public_user($user);
}

/* ---------- Anställda ---------- */

function api_list_users(bool $includeInactive): array
{
    $me = require_user();
    if ($me['role'] !== 'admin') return [public_user($me)];
    $users = array_filter(all_users(), static fn (array $u): bool => $includeInactive || $u['status'] !== 'inactive');
    usort($users, static fn (array $a, array $b): int => sv_compare($a['name'] ?? '', $b['name'] ?? ''));
    return array_map('public_user', array_values($users));
}

function api_get_user(string $id): array
{
    $me = require_user();
    if ($id === 'me') $id = $me['id'];
    if ($me['role'] !== 'admin' && $id !== $me['id']) throw new ApiError('forbidden', 'Du kan bara se ditt eget konto.');
    $user = find_user($id);
    if (!$user) throw not_found('Den anställde');
    return public_user($user);
}

// Skapar ($id = null) eller ändrar en anställd. Nya anställda får ett engångslösenord som visas en gång.
function api_save_user(?string $id, array $data): array
{
    $me = require_admin();
    $users = all_users();
    $existing = null;
    foreach ($users as $u) if ($id !== null && $u['id'] === $id) $existing = $u;
    if ($id !== null && !$existing) throw not_found('Den anställde');

    $errors = [];
    $name = v_text($errors, 'name', $data['name'] ?? '', true, 100, 'Namn');
    $employeeNo = v_text($errors, 'employeeNo', $data['employeeNo'] ?? '', true, 20, 'Anställningsnummer');
    $mail = v_email($errors, 'email', $data['email'] ?? '', true);
    $phone = v_text($errors, 'phone', $data['phone'] ?? '', false, 30, 'Telefon');
    $title = v_text($errors, 'title', $data['title'] ?? '', false, 60, 'Befattning');
    $role = ($data['role'] ?? null) === 'admin' ? 'admin' : (($data['role'] ?? null) === 'employee' ? 'employee' : null);
    if ($role === null) $errors['role'] = 'Välj en roll.';
    $schedule = !empty($data['schedule']) ? v_work_week($errors, 'schedule', $data['schedule']) : null;
    // Ett ändrat schema gäller från ett valt datum (förval idag) – äldre veckor behåller schemat som gällde då
    $scheduleFrom = !empty($data['scheduleFrom']) ? (string) $data['scheduleFrom'] : today_iso();
    if (!is_valid_iso_date($scheduleFrom)) $errors['scheduleFrom'] = 'Välj ett giltigt datum.';

    foreach ($users as $u) {
        if ($u['id'] === $id) continue;
        if ($employeeNo !== '' && lower($u['employeeNo']) === mb_strtolower($employeeNo)) {
            $errors['employeeNo'] = 'Anställningsnumret används redan.';
        }
        if ($mail !== '' && $u['email'] === $mail) $errors['email'] = 'E-postadressen används redan.';
    }
    if ($existing && $existing['role'] === 'admin' && $role === 'employee' && $existing['status'] === 'active') {
        if (count(active_admins($users)) <= 1) $errors['role'] = 'Det måste finnas minst en aktiv administratör.';
        elseif ($existing['id'] === $me['id']) $errors['role'] = 'Du kan inte ta bort din egen administratörsroll.';
    }
    fail($errors);

    $now = now_ms();
    if ($existing) {
        $changed = json_encode(week_on($existing, $scheduleFrom, null)) !== json_encode($schedule);
        if ($changed) {
            // Utan registreringar finns ingen historik att skydda – då gäller schemat från början
            $existing['schedulePeriods'] = with_period($existing, user_has_records($existing['id']) ? $scheduleFrom : null, $schedule);
            $existing['schedule'] = $schedule;
        } else {
            $existing['schedulePeriods'] = schedule_periods($existing);
        }
        $existing = array_merge($existing, [
            'name' => $name, 'employeeNo' => $employeeNo, 'email' => $mail, 'phone' => $phone,
            'title' => $title, 'role' => $role, 'updatedAt' => $now,
        ]);
        save_user_row($existing, password_hash_of($existing['id']));
        return ['user' => public_user($existing), 'oneTimePassword' => null];
    }

    $oneTime = create_one_time_password();
    $user = [
        'id' => new_id(), 'employeeNo' => $employeeNo, 'name' => $name, 'email' => $mail, 'phone' => $phone,
        'title' => $title, 'role' => $role, 'status' => 'pending', 'schedule' => $schedule,
        'schedulePeriods' => $schedule ? [['from' => null, 'week' => $schedule]] : [],
        'mustChangePassword' => true, 'createdAt' => $now, 'updatedAt' => $now, 'activatedAt' => null,
    ];
    save_user_row($user, password_hash($oneTime, PASSWORD_DEFAULT));
    return ['user' => public_user($user), 'oneTimePassword' => $oneTime];
}

// status: "inactive" (inaktivera) eller "active" (återaktivera)
function api_set_user_status(string $id, string $status): array
{
    $me = require_admin();
    $users = all_users();
    $user = find_user($id);
    if (!$user) throw not_found('Den anställde');

    if ($status === 'inactive') {
        if ($user['id'] === $me['id']) throw new ApiError('invalid-state', 'Du kan inte inaktivera dig själv.');
        if ($user['role'] === 'admin' && $user['status'] === 'active' && count(active_admins($users)) <= 1) {
            throw new ApiError('invalid-state', 'Det måste finnas minst en aktiv administratör.');
        }
        $user['status'] = 'inactive';
    } elseif ($status === 'active') {
        // Den som aldrig har valt ett eget lösenord hamnar i "Väntar på aktivering" igen
        $user['status'] = (!empty($user['activatedAt']) && empty($user['mustChangePassword'])) ? 'active' : 'pending';
    } else {
        throw new ApiError('validation', 'Okänd status.');
    }
    $user['updatedAt'] = now_ms();
    save_user_row($user, password_hash_of($id));
    if ($status === 'inactive') destroy_user_sessions($id);
    return public_user($user);
}

// Skapar ett nytt engångslösenord. Användaren måste välja ett eget vid nästa inloggning.
function api_reset_password(string $id): array
{
    $me = require_admin();
    if ($id === $me['id']) throw new ApiError('invalid-state', 'Byt ditt eget lösenord under Profil.');
    $user = find_user($id);
    if (!$user) throw not_found('Den anställde');
    $oneTime = create_one_time_password();
    $user['mustChangePassword'] = true;
    $user['updatedAt'] = now_ms();
    save_user_row($user, password_hash($oneTime, PASSWORD_DEFAULT));
    destroy_user_sessions($id);
    return ['user' => public_user($user), 'oneTimePassword' => $oneTime];
}

// Bara anställda utan registreringar kan raderas – övriga inaktiveras
function api_delete_user(string $id): void
{
    $me = require_admin();
    $users = all_users();
    $user = find_user($id);
    if (!$user) throw not_found('Den anställde');
    if ($user['id'] === $me['id']) throw new ApiError('invalid-state', 'Du kan inte ta bort dig själv.');
    if (user_has_records($id)) throw new ApiError('in-use', 'Den anställde har registreringar och kan bara inaktiveras.');
    if ($user['role'] === 'admin' && $user['status'] === 'active' && count(active_admins($users)) <= 1) {
        throw new ApiError('invalid-state', 'Det måste finnas minst en aktiv administratör.');
    }
    destroy_user_sessions($id);
    db()->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
}

// Veckoschemat som gäller ett datum, och timmar den dagen. $id "me" = den inloggade.
function api_schedule(string $id, ?string $date): array
{
    $me = require_user();
    if ($id === 'me') $id = $me['id'];
    if ($me['role'] !== 'admin' && $id !== $me['id']) throw new ApiError('forbidden', 'Du kan bara se ditt eget schema.');
    $user = find_user($id);
    if (!$user) throw not_found('Den anställde');
    $companyWeek = settings_record()['workWeek'];
    $on = $date ?? today_iso();
    if (!is_valid_iso_date($on)) throw new ApiError('validation', 'Ogiltigt datum.');
    $week = week_on($user, $on, $companyWeek);
    return ['week' => $week, 'hours' => $week[weekday_key($on)] ?? 0];
}
