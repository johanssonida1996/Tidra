<?php
declare(strict_types=1);

// Tidla API – enda ingången. Anropas som  api/index.php?r=<väg>  (t.ex. ?r=users/123/status)
// och svarar alltid med JSON. Fel returneras som { code, message, fields } med samma koder som StoreError.

date_default_timezone_set('Europe/Stockholm');
mb_internal_encoding('UTF-8');
ini_set('display_errors', '0');

require __DIR__ . '/lib/http.php';
require __DIR__ . '/lib/db.php';
require __DIR__ . '/lib/validate.php';
require __DIR__ . '/lib/auth.php';
require __DIR__ . '/lib/settings.php';
require __DIR__ . '/lib/users.php';
require __DIR__ . '/lib/customers.php';
require __DIR__ . '/lib/entries.php';
require __DIR__ . '/lib/materials.php';
require __DIR__ . '/lib/documents.php';

try {
    require_same_origin_request();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $path = trim((string) ($_GET['r'] ?? ''), '/');
    // Filuppladdning (multipart) läses ur $_FILES i documents.php – kroppen är inte JSON
    $isUpload = str_starts_with(strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? '')), 'multipart/form-data');
    $body = (!$isUpload && in_array($method, ['POST', 'PUT', 'PATCH'], true)) ? request_body() : [];

    // [metod, mönster, funktion]. {id} matchar ett segment.
    $routes = [
        ['GET', 'setup', static fn () => [
            'needsSetup' => api_needs_setup(),
            'requiresCode' => ((string) (config()['setup_code'] ?? '')) !== '',
        ]],
        ['POST', 'setup', static fn () => api_complete_setup($body)],

        ['GET', 'session', static fn () => public_user(current_user())],
        ['POST', 'login', static fn () => api_login($body)],
        ['POST', 'logout', static function () { destroy_session(); return ['ok' => true]; }],
        ['POST', 'password', static fn () => api_change_password($body)],

        // Utan inloggning ges inget ut – varken företagsnamn eller inställningar. Inloggningssidorna behöver inget av det.
        ['GET', 'settings', static fn () => current_user() ? settings_record() : ['companyName' => '']],
        ['PATCH', 'settings', static fn () => save_settings($body)],

        ['POST', 'time-types', static fn () => save_time_type(null, $body)],
        ['PUT', 'time-types/{id}', static fn (string $id) => save_time_type($id, $body)],
        ['POST', 'vehicle-types', static fn () => save_vehicle_type(null, $body)],
        ['PUT', 'vehicle-types/rates', static fn () => save_vehicle_rates($body)],
        ['POST', 'vehicle-types/rates/confirm', static fn () => confirm_vehicle_rates()],
        ['PUT', 'vehicle-types/{id}', static fn (string $id) => save_vehicle_type($id, $body)],

        ['GET', 'users', static fn () => api_list_users(($_GET['includeInactive'] ?? '1') !== '0')],
        ['POST', 'users', static fn () => api_save_user(null, $body)],
        ['GET', 'users/{id}', static fn (string $id) => api_get_user($id)],
        ['PUT', 'users/{id}', static fn (string $id) => api_save_user($id, $body)],
        ['DELETE', 'users/{id}', static function (string $id) { api_delete_user($id); return ['ok' => true]; }],
        ['POST', 'users/{id}/status', static fn (string $id) => api_set_user_status($id, (string) ($body['status'] ?? ''))],
        ['POST', 'users/{id}/reset-password', static fn (string $id) => api_reset_password($id)],
        ['GET', 'customers', static fn () => api_list_customers(($_GET['includeArchived'] ?? '0') === '1')],
        ['POST', 'customers', static fn () => api_save_customer(null, $body)],
        ['PUT', 'customers/{id}', static fn (string $id) => api_save_customer($id, $body)],
        ['POST', 'customers/{id}/archived', static fn (string $id) => api_set_customer_archived($id, (bool) ($body['archived'] ?? false))],
        ['DELETE', 'customers/{id}', static function (string $id) { api_delete_customer($id); return ['ok' => true]; }],

        ['GET', 'projects', static fn () => api_list_projects([
            'customerId' => $_GET['customerId'] ?? null,
            'status' => $_GET['status'] ?? null,
            'includeArchived' => ($_GET['includeArchived'] ?? '0') === '1',
            'selectableOnly' => ($_GET['selectableOnly'] ?? '0') === '1',
            'q' => $_GET['q'] ?? '',
        ])],
        ['POST', 'projects', static fn () => api_save_project(null, $body)],
        ['PUT', 'projects/{id}', static fn (string $id) => api_save_project($id, $body)],
        ['GET', 'projects/{id}/hours', static fn (string $id) => api_project_hours($id)],
        ['POST', 'projects/{id}/status', static fn (string $id) => api_set_project_status($id, (string) ($body['status'] ?? ''))],
        ['POST', 'projects/{id}/archived', static fn (string $id) => api_set_project_archived($id, (bool) ($body['archived'] ?? false))],
        ['DELETE', 'projects/{id}', static function (string $id) { api_delete_project($id); return ['ok' => true]; }],

        ['GET', 'entries', static fn () => api_list_entries($_GET)],
        ['GET', 'entries/last-before', static fn () => api_last_entry_before((string) ($_GET['date'] ?? ''), isset($_GET['userId']) ? (string) $_GET['userId'] : null)],
        ['POST', 'entries', static fn () => api_save_entry(null, $body)],
        ['POST', 'entries/absence', static fn () => api_save_absence_range($body)],
        ['POST', 'entries/approve', static fn () => ['count' => api_approve_entries($body['ids'] ?? [])]],
        ['POST', 'entries/reject', static fn () => ['count' => api_reject_entries($body['ids'] ?? [], $body['reason'] ?? '')]],
        ['PUT', 'entries/{id}', static fn (string $id) => api_save_entry($id, $body)],
        ['DELETE', 'entries/{id}', static function (string $id) { api_delete_entry($id); return ['ok' => true]; }],

        ['GET', 'month-locks', static fn () => api_list_month_locks(
            isset($_GET['month']) ? (string) $_GET['month'] : null,
            isset($_GET['userId']) ? (string) $_GET['userId'] : null
        )],
        ['POST', 'month-locks/{id}/{id}', static fn (string $userId, string $month) => api_lock_month($userId, $month)],
        ['DELETE', 'month-locks/{id}/{id}', static function (string $userId, string $month) { api_unlock_month($userId, $month); return ['ok' => true]; }],

        ['POST', 'projects/{id}/documents', static fn (string $id) => api_add_project_documents($id)],
        ['GET', 'projects/{id}/documents/{id}', static fn (string $id, string $docId) => api_send_project_document($id, $docId)],
        ['DELETE', 'projects/{id}/documents/{id}', static fn (string $id, string $docId) => api_delete_project_document($id, $docId)],

        ['GET', 'articles', static fn () => api_list_articles(($_GET['includeHidden'] ?? '0') === '1')],
        ['POST', 'articles', static fn () => api_save_article(null, $body)],
        ['POST', 'articles/template', static fn () => ['added' => api_add_article_template()]],
        ['PUT', 'articles/{id}', static fn (string $id) => api_save_article($id, $body)],

        ['GET', 'materials', static fn () => api_list_materials($_GET)],
        ['GET', 'materials/count-new', static fn () => ['count' => api_count_new_materials()]],
        ['POST', 'materials', static fn () => api_save_material($body)],
        ['POST', 'materials/handled', static fn () => ['count' => api_set_materials_handled($body['ids'] ?? [], (bool) ($body['handled'] ?? true))]],
        ['DELETE', 'materials/{id}', static function (string $id) { api_delete_material($id); return ['ok' => true]; }],

        ['GET', 'retention/count', static fn () => api_count_before((string) ($_GET['cutoff'] ?? ''))],
        ['POST', 'retention/purge', static fn () => api_purge_before((string) ($body['cutoff'] ?? ''))],

        ['GET', 'users/{id}/schedule', static fn (string $id) => api_schedule($id, isset($_GET['date']) ? (string) $_GET['date'] : null)],
    ];

    $pathMatched = false;
    foreach ($routes as [$routeMethod, $pattern, $handler]) {
        $regex = '#^' . preg_replace('#\{id\}#', '([A-Za-z0-9-]+)', $pattern) . '$#';
        if (!preg_match($regex, $path, $m)) continue;
        $pathMatched = true;
        if ($routeMethod !== $method) continue;
        array_shift($m);
        send_json($handler(...$m));
    }
    if ($pathMatched) throw new ApiError('invalid-state', 'Metoden stöds inte.');
    throw new ApiError('not-found', 'Sidan finns inte.');
} catch (ApiError $e) {
    send_error($e);
} catch (Throwable $e) {
    error_log('Tidla: ' . $e);
    send_error(new ApiError('storage', 'Något gick fel på servern.'));
}
