<?php
declare(strict_types=1);

// Företagets inställningar (en rad i tabellen settings). Portat från js/store.js – håll i synk med VEHICLE_RATES där.

const VEHICLE_RATES_YEAR = 2026;
const VEHICLE_RATES_PER_MIL = ['privat-bil' => 25, 'forman' => 12, 'forman-el' => 9.5];
const HOUR_STEPS = [0.25, 0.5, 1];
const OVERTIME_MODES = ['both', 'pay', 'leave', 'off'];

function time_type(string $id, string $name, string $category, array $extra = []): array
{
    return array_merge(['id' => $id, 'name' => $name, 'category' => $category, 'compensation' => null, 'hidden' => false], $extra);
}

function default_time_types(): array
{
    return [
        time_type('normal', 'Arbete', 'work'),
        time_type('ot-komp', 'Övertid – komptid', 'overtime', ['compensation' => 'leave']),
        time_type('ot-lon', 'Övertid – lön', 'overtime', ['compensation' => 'pay']),
        time_type('semester', 'Semester', 'absence'),
        time_type('sjuk', 'Sjukfrånvaro', 'absence'),
        time_type('vab', 'VAB', 'absence'),
        time_type('foraldraledig', 'Föräldraledig', 'absence'),
        time_type('tio-dagar', '10 föräldradagar', 'absence'),
        time_type('narstaende', 'Vård av närstående', 'absence'),
        time_type('tjanstledighet', 'Tjänstledighet', 'absence'),
        time_type('permission', 'Permission', 'absence'),
        time_type('helgdag', 'Helgdag', 'absence'),
    ];
}

function default_rate(string $id): array
{
    $rate = VEHICLE_RATES_PER_MIL[$id] ?? null;
    return ['ratePerMil' => $rate, 'rateYear' => $rate === null ? null : VEHICLE_RATES_YEAR, 'rateCustom' => false];
}

function default_vehicle_types(): array
{
    $standard = [
        ['id' => 'firmabil', 'name' => 'Firmabil', 'isCompanyCar' => true, 'hidden' => false],
        ['id' => 'privat-bil', 'name' => 'Privat bil', 'isCompanyCar' => false, 'hidden' => false],
        ['id' => 'forman', 'name' => 'Förmånsbil', 'isCompanyCar' => false, 'hidden' => true],
        ['id' => 'forman-el', 'name' => 'Förmånsbil – el', 'isCompanyCar' => false, 'hidden' => true],
        ['id' => 'motorcykel', 'name' => 'Motorcykel', 'isCompanyCar' => false, 'hidden' => true],
    ];
    return array_map(static fn (array $v): array => array_merge($v, default_rate($v['id'])), $standard);
}

function default_settings(): array
{
    return [
        'companyName' => '',
        'orgNumber' => '',
        'workWeek' => DEFAULT_WORK_WEEK,
        'hourStep' => 0.5,
        'retentionMonths' => 36,
        'timeTypes' => default_time_types(),
        'overtime' => ['mode' => 'both', 'factor' => null],
        'travel' => ['enabled' => true, 'billableDefault' => false, 'employeeCanChangeBilling' => true, 'countsTowardSchedule' => false],
        'projects' => ['enabled' => true],
        'materials' => ['enabled' => false, 'label' => 'Material', 'allowFreeText' => true],
        'ratesCheckedAt' => null,
        'companyReviewed' => true,
        'vehicleTypes' => default_vehicle_types(),
    ];
}

function settings_record(): array
{
    $stmt = db()->prepare('SELECT v FROM settings WHERE k = ?');
    $stmt->execute(['settings']);
    $raw = $stmt->fetchColumn();
    $saved = $raw === false ? [] : (json_decode($raw, true) ?: []);
    return array_merge(default_settings(), $saved);
}

function write_settings(array $settings): void
{
    $json = json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    $pdo = db();
    $upd = $pdo->prepare('UPDATE settings SET v = ? WHERE k = ?');
    $upd->execute([$json, 'settings']);
    if ($upd->rowCount() === 0) {
        $exists = $pdo->prepare('SELECT COUNT(*) FROM settings WHERE k = ?');
        $exists->execute(['settings']);
        if ((int) $exists->fetchColumn() === 0) {
            $pdo->prepare('INSERT INTO settings (k, v) VALUES (?, ?)')->execute(['settings', $json]);
        }
    }
}

function number_or_nan(mixed $v): float
{
    return is_numeric($v) ? (float) $v : NAN;
}

function save_settings(array $patch): array
{
    require_admin();
    $settings = settings_record();
    $errors = [];
    $next = $settings;

    if (array_key_exists('companyName', $patch)) {
        $next['companyName'] = v_text($errors, 'companyName', $patch['companyName'], true, 100, 'Företagsnamn');
    }
    if (array_key_exists('orgNumber', $patch)) $next['orgNumber'] = v_org_number($errors, 'orgNumber', $patch['orgNumber']);
    if (array_key_exists('workWeek', $patch)) $next['workWeek'] = v_work_week($errors, 'workWeek', $patch['workWeek']);
    if (array_key_exists('hourStep', $patch)) {
        $step = number_or_nan($patch['hourStep']);
        if (!in_array($step, HOUR_STEPS, true)) $errors['hourStep'] = 'Välj 15, 30 eller 60 minuter.';
        else $next['hourStep'] = $step == floor($step) ? (int) $step : $step;
    }
    if (array_key_exists('ratesCheckedAt', $patch)) {
        $date = (string) ($patch['ratesCheckedAt'] ?? '');
        if (!is_valid_iso_date($date) || $date > today_iso()) $errors['ratesCheckedAt'] = 'Ogiltigt datum.';
        else $next['ratesCheckedAt'] = $date;
    }
    if (array_key_exists('retentionMonths', $patch)) {
        $months = number_or_nan($patch['retentionMonths']);
        if (!is_finite($months) || $months != floor($months) || $months < 1 || $months > 240) {
            $errors['retentionMonths'] = 'Ange 1–240 månader.';
        } else {
            $next['retentionMonths'] = (int) $months;
        }
    }
    if (array_key_exists('overtime', $patch)) {
        $o = is_array($patch['overtime']) ? $patch['overtime'] : [];
        $mode = $o['mode'] ?? null;
        if (!in_array($mode, OVERTIME_MODES, true)) $errors['overtime.mode'] = 'Välj hur övertid ska ersättas.';
        $factor = $o['factor'] ?? null;
        $factor = ($factor === null || $factor === '') ? null : number_or_nan($factor);
        if ($factor !== null && (!is_finite($factor) || $factor < 1 || $factor > 5 || !has_two_decimals($factor))) {
            $errors['overtime.factor'] = 'Ange en faktor mellan 1 och 5, t.ex. 1,5 – eller lämna tomt.';
        }
        $next['overtime'] = ['mode' => $mode, 'factor' => $factor];
    }
    if (array_key_exists('materials', $patch)) {
        $m = is_array($patch['materials']) ? $patch['materials'] : [];
        $next['materials'] = [
            'enabled' => (bool) ($m['enabled'] ?? false),
            'label' => v_text($errors, 'materials.label', $m['label'] ?? '', true, 30, 'Benämningen'),
            'allowFreeText' => (bool) ($m['allowFreeText'] ?? false),
        ];
    }
    if (array_key_exists('projects', $patch)) {
        $p = is_array($patch['projects']) ? $patch['projects'] : [];
        $next['projects'] = ['enabled' => (bool) ($p['enabled'] ?? false)];
    }
    if (array_key_exists('travel', $patch)) {
        $t = is_array($patch['travel']) ? $patch['travel'] : [];
        $next['travel'] = [
            'enabled' => (bool) ($t['enabled'] ?? false),
            'billableDefault' => (bool) ($t['billableDefault'] ?? false),
            'employeeCanChangeBilling' => (bool) ($t['employeeCanChangeBilling'] ?? false),
            'countsTowardSchedule' => (bool) ($t['countsTowardSchedule'] ?? false),
        ];
    }
    fail($errors);
    if (array_key_exists('companyName', $patch) || array_key_exists('workWeek', $patch)) $next['companyReviewed'] = true;
    write_settings($next);
    return $next;
}

function index_of_id(array $list, ?string $id): ?int
{
    if ($id === null) return null;
    foreach ($list as $i => $item) if ($item['id'] === $id) return $i;
    return null;
}

// Byta namn på / dölja en typ av tid, eller lägga till en ny. Typer tas aldrig bort. $id = null skapar en ny.
function save_time_type(?string $id, array $data): array
{
    require_admin();
    $settings = settings_record();
    $errors = [];
    $name = v_text($errors, 'name', $data['name'] ?? '', true, 40, 'Namnet');
    $hidden = (bool) ($data['hidden'] ?? false);
    $category = $data['category'] ?? 'absence';
    $types = $settings['timeTypes'];
    $index = index_of_id($types, $id);
    if ($id !== null && $index === null) throw not_found('Typen');
    foreach ($types as $t) {
        if ($t['id'] !== $id && lower($t['name']) === mb_strtolower($name)) $errors['name'] = 'Namnet används redan.';
    }
    if ($index !== null && $types[$index]['category'] === 'work' && empty($types[$index]['placeless']) && $hidden) {
        $errors['hidden'] = 'Arbete kan inte döljas.';
    }
    fail($errors);

    if ($index !== null) {
        $types[$index]['name'] = $name;
        $types[$index]['hidden'] = $hidden;
    } elseif ($category === 'work') {
        $types[] = time_type(new_id(), $name, 'work', ['placeless' => true, 'hidden' => $hidden]);
    } else {
        $types[] = time_type(new_id(), $name, 'absence', ['hidden' => $hidden]);
    }
    $settings['timeTypes'] = $types;
    write_settings($settings);
    return $types;
}

function rate_per_mil(array &$errors, string $field, mixed $value): ?float
{
    if ($value === null || $value === '') return null;
    $rate = number_or_nan($value);
    if (!is_finite($rate) || $rate < 0 || $rate > 10000 || !has_two_decimals($rate)) {
        $errors[$field] = 'Ange ett belopp i kronor, t.ex. 25 eller 12,50.';
    }
    return $rate;
}

function same_rate(mixed $a, ?float $b): bool
{
    if ($a === null || $b === null) return $a === null && $b === null;
    return (float) $a == $b;
}

// Nytt belopp på ett fordon. Samma som Skatteverkets förval = följer förvalet även i fortsättningen.
function apply_rate(array $vehicle, ?float $rate): array
{
    if (!empty($vehicle['isCompanyCar'])) {
        return array_merge($vehicle, ['ratePerMil' => null, 'rateYear' => null, 'rateCustom' => false]);
    }
    $standard = VEHICLE_RATES_PER_MIL[$vehicle['id']] ?? null;
    if ($standard !== null && $rate !== null && $rate == $standard) {
        $year = max(!empty($vehicle['rateCustom']) ? 0 : ($vehicle['rateYear'] ?? 0), VEHICLE_RATES_YEAR);
        return array_merge($vehicle, ['ratePerMil' => $rate, 'rateYear' => $year, 'rateCustom' => false]);
    }
    if (same_rate($vehicle['ratePerMil'] ?? null, $rate) && !empty($vehicle['rateCustom'])) return $vehicle;
    return array_merge($vehicle, [
        'ratePerMil' => $rate,
        'rateYear' => $rate === null ? null : (int) substr(today_iso(), 0, 4),
        'rateCustom' => true,
    ]);
}

function save_vehicle_type(?string $id, array $data): array
{
    require_admin();
    $settings = settings_record();
    $errors = [];
    $name = v_text($errors, 'name', $data['name'] ?? '', true, 40, 'Namnet');
    $rate = rate_per_mil($errors, 'ratePerMil', $data['ratePerMil'] ?? null);
    $hidden = (bool) ($data['hidden'] ?? false);
    $types = $settings['vehicleTypes'];
    $index = index_of_id($types, $id);
    if ($id !== null && $index === null) throw not_found('Fordonstypen');
    foreach ($types as $t) {
        if ($t['id'] !== $id && empty($t['retired']) && lower($t['name']) === mb_strtolower($name)) {
            $errors['name'] = 'Namnet används redan.';
        }
    }
    fail($errors);

    if ($index !== null) {
        $types[$index]['name'] = $name;
        $types[$index]['hidden'] = $hidden;
        if (!same_rate($types[$index]['ratePerMil'] ?? null, $rate)) $types[$index] = apply_rate($types[$index], $rate);
    } else {
        $types[] = apply_rate(['id' => new_id(), 'name' => $name, 'isCompanyCar' => false, 'ratePerMil' => null, 'hidden' => $hidden], $rate);
    }
    $settings['vehicleTypes'] = $types;
    write_settings($settings);
    return $types;
}

// Belopp för flera fordon på en gång: { fordons-id: belopp eller "" }. Fältfelen heter rate-<id>.
function save_vehicle_rates(array $rates): array
{
    require_admin();
    $settings = settings_record();
    $errors = [];
    $types = $settings['vehicleTypes'];
    $changes = [];
    foreach ($rates as $id => $value) {
        $index = index_of_id($types, (string) $id);
        if ($index === null) throw not_found('Fordonstypen');
        $changes[] = [$index, rate_per_mil($errors, "rate-$id", $value)];
    }
    fail($errors, 'Kontrollera beloppen.');
    foreach ($changes as [$index, $rate]) {
        if (!same_rate($types[$index]['ratePerMil'] ?? null, $rate)) $types[$index] = apply_rate($types[$index], $rate);
    }
    $settings['vehicleTypes'] = $types;
    write_settings($settings);
    return $types;
}

// "Jag har kontrollerat beloppen": beloppen gäller i år också
function confirm_vehicle_rates(): array
{
    require_admin();
    $settings = settings_record();
    $year = (int) substr(today_iso(), 0, 4);
    $settings['vehicleTypes'] = array_map(static function (array $t) use ($year): array {
        if (($t['ratePerMil'] ?? null) === null) return $t;
        $t['rateYear'] = max($t['rateYear'] ?? 0, $year);
        return $t;
    }, $settings['vehicleTypes']);
    $settings['ratesCheckedAt'] = today_iso();
    write_settings($settings);
    return $settings['vehicleTypes'];
}
