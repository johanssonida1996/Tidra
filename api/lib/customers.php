<?php
declare(strict_types=1);

// Kunder och projekt. Portat från js/store-local.js (saveCustomer, saveProject, …).
// Projektdokument (filer) ligger i documents.php.

/* ---------- Kunder ---------- */

function customer_from_row(array $r): array
{
    return [
        'id' => $r['id'],
        'customerNo' => $r['customer_no'],
        'name' => $r['name'],
        'orgNumber' => $r['org_number'],
        'archived' => (int) $r['archived'] === 1,
        'createdAt' => (int) $r['created_at'],
        'updatedAt' => (int) $r['updated_at'],
    ];
}

function all_customers(): array
{
    return array_map('customer_from_row', db()->query('SELECT * FROM customers')->fetchAll());
}

function find_customer(string $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM customers WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ? customer_from_row($row) : null;
}

// Kunder och projekt med registreringar kan inte raderas – bara arkiveras
function customer_has_records(string $customerId): bool
{
    return rows_exist('entries', 'customer_id', $customerId) || material_records_exist('customer_id', $customerId);
}

function project_has_records(string $projectId): bool
{
    return rows_exist('entries', 'project_id', $projectId) || material_records_exist('project_id', $projectId);
}

function api_list_customers(bool $includeArchived): array
{
    $me = require_user();
    $showArchived = $includeArchived && $me['role'] === 'admin';
    $list = array_values(array_filter(all_customers(), static fn (array $c): bool => $showArchived || !$c['archived']));
    usort($list, static fn (array $a, array $b): int => sv_compare($a['name'], $b['name']));
    return $list;
}

function api_save_customer(?string $id, array $data): array
{
    require_admin();
    $customers = all_customers();
    $existing = $id !== null ? find_customer($id) : null;
    if ($id !== null && !$existing) throw not_found('Kunden');

    $errors = [];
    $customerNo = v_text($errors, 'customerNo', $data['customerNo'] ?? '', true, 20, 'Kundnummer');
    $name = v_text($errors, 'name', $data['name'] ?? '', true, 100, 'Namn');
    $org = v_org_number($errors, 'orgNumber', $data['orgNumber'] ?? '');
    if ($customerNo !== '') {
        foreach ($customers as $c) {
            if ($c['id'] !== $id && lower($c['customerNo']) === mb_strtolower($customerNo)) {
                $errors['customerNo'] = 'Kundnumret används redan.';
            }
        }
    }
    fail($errors);

    $pdo = db();
    $now = now_ms();
    if ($existing) {
        $pdo->prepare('UPDATE customers SET customer_no = ?, name = ?, org_number = ?, updated_at = ? WHERE id = ?')
            ->execute([$customerNo, $name, $org, $now, $id]);
        return find_customer($id);
    }
    $newId = new_id();
    $pdo->prepare('INSERT INTO customers (id, customer_no, name, org_number, archived, created_at, updated_at) VALUES (?, ?, ?, ?, 0, ?, ?)')
        ->execute([$newId, $customerNo, $name, $org, $now, $now]);
    return find_customer($newId);
}

function api_set_customer_archived(string $id, bool $archived): array
{
    require_admin();
    if (!find_customer($id)) throw not_found('Kunden');
    db()->prepare('UPDATE customers SET archived = ?, updated_at = ? WHERE id = ?')->execute([$archived ? 1 : 0, now_ms(), $id]);
    return find_customer($id);
}

// Kunder med projekt eller registreringar kan inte raderas, bara arkiveras
function api_delete_customer(string $id): void
{
    require_admin();
    if (!find_customer($id)) throw not_found('Kunden');
    $stmt = db()->prepare('SELECT COUNT(*) FROM projects WHERE customer_id = ?');
    $stmt->execute([$id]);
    if ((int) $stmt->fetchColumn() > 0) throw new ApiError('in-use', 'Kunden har projekt och kan bara arkiveras.');
    if (customer_has_records($id)) throw new ApiError('in-use', 'Kunden har registreringar och kan bara arkiveras.');
    db()->prepare('DELETE FROM customers WHERE id = ?')->execute([$id]);
}

/* ---------- Projekt ---------- */

function project_from_row(array $r): array
{
    return [
        'id' => $r['id'],
        'customerId' => $r['customer_id'],
        'projectNo' => $r['project_no'],
        'name' => $r['name'],
        'address' => $r['address'],
        'contactName' => $r['contact_name'],
        'contactPhone' => $r['contact_phone'],
        'contactEmail' => $r['contact_email'],
        'description' => $r['description'],
        'budgetHours' => isset($r['budget_hours']) ? (float) $r['budget_hours'] : null,
        'status' => $r['status'],
        'reportable' => !array_key_exists('reportable', $r) || (int) $r['reportable'] === 1,
        'closedAt' => $r['closed_at'],
        'documents' => json_decode($r['documents'] ?: '[]', true) ?: [],
        'archived' => (int) $r['archived'] === 1,
        'createdAt' => (int) $r['created_at'],
        'updatedAt' => (int) $r['updated_at'],
    ];
}

function all_projects(): array
{
    return array_map('project_from_row', db()->query('SELECT * FROM projects')->fetchAll());
}

function find_project(string $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM projects WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ? project_from_row($row) : null;
}

function customer_by_id(array $customers, ?string $id): ?array
{
    foreach ($customers as $c) if ($c['id'] === $id) return $c;
    return null;
}

function is_selectable_project(array $project, array $customers): bool
{
    if ($project['archived'] || $project['status'] === 'closed' || !$project['reportable']) return false;
    $customer = customer_by_id($customers, $project['customerId']);
    return $customer !== null && !$customer['archived'];
}

// Filter: customerId, status ("open"/"closed"), includeArchived (admin), selectableOnly, q (sök)
function api_list_projects(array $filter): array
{
    $me = require_user();
    $showArchived = !empty($filter['includeArchived']) && $me['role'] === 'admin';
    $customers = all_customers();
    $query = lower($filter['q'] ?? '');
    $list = [];
    foreach (all_projects() as $p) {
        $customer = customer_by_id($customers, $p['customerId']);
        if (!$showArchived && ($p['archived'] || ($customer['archived'] ?? false))) continue;
        if (!empty($filter['selectableOnly']) && !is_selectable_project($p, $customers)) continue;
        if (!empty($filter['customerId']) && $p['customerId'] !== $filter['customerId']) continue;
        if (!empty($filter['status']) && $p['status'] !== $filter['status']) continue;
        if ($query !== '') {
            $haystack = mb_strtolower("{$p['projectNo']} {$p['name']} {$p['address']} " . ($customer['customerNo'] ?? '') . ' ' . ($customer['name'] ?? ''));
            if (!str_contains($haystack, $query)) continue;
        }
        $list[] = $p;
    }
    usort($list, static fn (array $a, array $b): int => sv_compare($a['projectNo'], $b['projectNo']));
    return $list;
}

function api_save_project(?string $id, array $data): array
{
    require_admin();
    $existing = $id !== null ? find_project($id) : null;
    if ($id !== null && !$existing) throw not_found('Projektet');
    $projects = all_projects();

    $errors = [];
    $customer = find_customer((string) ($data['customerId'] ?? ''));
    if (!$customer) $errors['customerId'] = 'Välj en kund.';
    elseif ($customer['archived'] && ($existing['customerId'] ?? null) !== $customer['id']) $errors['customerId'] = 'Kunden är arkiverad.';
    $projectNo = v_text($errors, 'projectNo', $data['projectNo'] ?? '', true, 30, 'Projektnummer');
    $name = v_text($errors, 'name', $data['name'] ?? '', true, 120, 'Projektnamn');
    $address = v_text($errors, 'address', $data['address'] ?? '', false, 200, 'Projektadress');
    $contactName = v_text($errors, 'contactName', $data['contactName'] ?? '', false, 120, 'Kontaktperson');
    $contactPhone = v_text($errors, 'contactPhone', $data['contactPhone'] ?? '', false, 30, 'Telefon');
    $contactEmail = v_email($errors, 'contactEmail', $data['contactEmail'] ?? '');
    $description = v_text($errors, 'description', $data['description'] ?? '', false, 4000, 'Beskrivningen');
    $budgetRaw = str_replace(',', '.', clean($data['budgetHours'] ?? ''));
    $budgetHours = null;
    if ($budgetRaw !== '') {
        if (!preg_match('/^\d{1,6}(\.\d{1,2})?$/', $budgetRaw) || (float) $budgetRaw <= 0) $errors['budgetHours'] = 'Ange antal timmar, till exempel 120 eller 37,5.';
        else $budgetHours = (float) $budgetRaw;
    }
    $status = in_array($data['status'] ?? null, ['closed', 'upcoming'], true) ? $data['status'] : 'open';
    // Utan uppgift går projektet att välja, utom när det är Kommande
    $reportable = array_key_exists('reportable', $data)
        ? (in_array($data['reportable'], [true, 1, '1', 'on', 'true'], true) ? 1 : 0)
        : ($status === 'upcoming' ? 0 : 1);
    if ($projectNo !== '') {
        foreach ($projects as $p) {
            if ($p['id'] !== $id && lower($p['projectNo']) === mb_strtolower($projectNo)) {
                $errors['projectNo'] = 'Projektnumret används redan.';
            }
        }
    }
    fail($errors);

    $closedAt = $status === 'closed' ? (($existing['status'] ?? null) === 'closed' ? $existing['closedAt'] : today_iso()) : null;
    $now = now_ms();
    $pdo = db();
    if ($existing) {
        $pdo->prepare('UPDATE projects SET customer_id = ?, project_no = ?, name = ?, address = ?, contact_name = ?, contact_phone = ?,
            contact_email = ?, description = ?, budget_hours = ?, status = ?, reportable = ?, closed_at = ?, updated_at = ? WHERE id = ?')
            ->execute([$customer['id'], $projectNo, $name, $address, $contactName, $contactPhone, $contactEmail, $description, $budgetHours, $status, $reportable, $closedAt, $now, $id]);
        return find_project($id);
    }
    $newId = new_id();
    $pdo->prepare('INSERT INTO projects (id, customer_id, project_no, name, address, contact_name, contact_phone, contact_email,
        description, budget_hours, status, reportable, closed_at, documents, archived, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?)')
        ->execute([$newId, $customer['id'], $projectNo, $name, $address, $contactName, $contactPhone, $contactEmail, $description, $budgetHours, $status, $reportable, $closedAt, '[]', $now, $now]);
    return find_project($newId);
}

// Projektets tid: budget och all registrerad arbetstid (alla anställda, utom avvisad tid och frånvaro).
// Alla inloggade får läsa summan, även om de bara ser sina egna rader.
function api_project_hours(string $id): array
{
    require_user();
    $project = find_project($id);
    if (!$project) throw not_found('Projektet');
    $absence = [];
    foreach (settings_record()['timeTypes'] as $t) if ($t['category'] === 'absence') $absence[] = $t['id'];
    $stmt = db()->prepare("SELECT time_type_id, hours FROM entries WHERE project_id = ? AND status <> 'rejected'");
    $stmt->execute([$id]);
    $sum = 0.0;
    foreach ($stmt->fetchAll() as $r) if (!in_array($r['time_type_id'], $absence, true)) $sum += (float) $r['hours'];
    return ['projectId' => $id, 'budgetHours' => $project['budgetHours'], 'registeredHours' => round($sum, 2)];
}

function api_set_project_status(string $id, string $status): array
{
    require_admin();
    if (!in_array($status, ['open', 'closed', 'upcoming'], true)) throw new ApiError('validation', 'Okänd status.');
    if (!find_project($id)) throw not_found('Projektet');
    db()->prepare('UPDATE projects SET status = ?, closed_at = ?, updated_at = ? WHERE id = ?')
        ->execute([$status, $status === 'closed' ? today_iso() : null, now_ms(), $id]);
    return find_project($id);
}

function api_set_project_archived(string $id, bool $archived): array
{
    require_admin();
    if (!find_project($id)) throw not_found('Projektet');
    db()->prepare('UPDATE projects SET archived = ?, updated_at = ? WHERE id = ?')->execute([$archived ? 1 : 0, now_ms(), $id]);
    return find_project($id);
}

function api_delete_project(string $id): void
{
    require_admin();
    if (!find_project($id)) throw not_found('Projektet');
    if (project_has_records($id)) {
        throw new ApiError('in-use', 'Projektet har registreringar och kan bara avslutas eller arkiveras.');
    }
    $project = find_project($id);
    db()->prepare('DELETE FROM projects WHERE id = ?')->execute([$id]);
    delete_project_files($project);
}
