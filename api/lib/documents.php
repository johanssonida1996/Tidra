<?php
declare(strict_types=1);

// Projektdokument (ritningar, arbetsordrar …). Filerna ligger i api/data/files/ (stängd för direktåtkomst via .htaccess)
// och hämtas bara via API:et av inloggade användare. Listan över dokumenten ligger på projektet (projects.documents).
// Portat från js/store-local.js (addProjectDocuments, deleteProjectDocument, getProjectDocument).

const MAX_DOCUMENT_SIZE = 20 * 1024 * 1024;
// Bara de här typerna får visas direkt i webbläsaren. Allt annat (t.ex. SVG och HTML, som kan innehålla kod) laddas ner.
const VIEWABLE_TYPES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'application/pdf', 'text/plain'];

function files_dir(): string
{
    $dir = __DIR__ . '/../data/files';
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        throw new ApiError('storage', 'Servern kan inte spara filer (mappen api/data/files kunde inte skapas).');
    }
    // Filerna får bara hämtas via API:et av inloggade användare – aldrig direkt via en webbadress.
    // Spärren finns också i api/data/.htaccess; den här är ett extra skydd om den filen skulle saknas.
    $guard = $dir . '/.htaccess';
    if (!is_file($guard)) {
        @file_put_contents($guard, "Require all denied\n<IfModule !mod_authz_core.c>\n  Deny from all\n</IfModule>\n");
    }
    if (!is_file($dir . '/index.html')) @file_put_contents($dir . '/index.html', '');
    return $dir;
}

function document_path(string $docId): string
{
    return files_dir() . '/' . preg_replace('/[^a-f0-9-]/', '', $docId);
}

// Projektet som användaren får se. Medarbetare ser inte arkiverade projekt (eller projekt hos arkiverade kunder).
function visible_project(string $id): array
{
    $me = require_user();
    $project = find_project($id);
    $customer = $project ? find_customer($project['customerId']) : null;
    if (!$project || ($me['role'] !== 'admin' && ($project['archived'] || ($customer['archived'] ?? false)))) {
        throw not_found('Projektet');
    }
    return $project;
}

function safe_file_name(string $name): string
{
    // Ogiltiga tecken (felaktig kodning) tas bort, så att namnet alltid går att spara och visa
    $name = mb_convert_encoding($name, 'UTF-8', 'UTF-8');
    $name = preg_replace('/[\x00-\x1F\x7F\/\\\\]/u', '', $name) ?? '';
    $name = trim(mb_substr($name, 0, 200));
    return $name !== '' ? $name : 'Namnlös fil';
}

// Typen bestäms av filens innehåll när servern kan se det, annars av webbläsarens uppgift – men bara kända visbara typer behålls
function detect_type(string $tmpPath, string $claimed): string
{
    $type = '';
    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $type = (string) finfo_file($finfo, $tmpPath);
        finfo_close($finfo);
    }
    if ($type === '' || $type === 'application/octet-stream') $type = strtolower(trim(explode(';', $claimed)[0]));
    return in_array($type, VIEWABLE_TYPES, true) ? $type : 'application/octet-stream';
}

function upload_limit_text(): string
{
    return (string) ini_get('upload_max_filesize');
}

// Filerna kommer som multipart (fältet files[]). Alla filer kontrolleras innan någon sparas.
function api_add_project_documents(string $projectId): array
{
    require_admin();
    visible_project($projectId);

    // Överskrids post_max_size tömmer PHP både $_POST och $_FILES utan att säga något
    if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0 && empty($_FILES) && empty($_POST)) {
        throw new ApiError('validation', 'Filerna är för stora för servern (högst ' . ini_get('post_max_size') . ' åt gången).');
    }
    $incoming = [];
    $f = $_FILES['files'] ?? null;
    if ($f && is_array($f['name'])) {
        foreach ($f['name'] as $i => $name) {
            $incoming[] = ['name' => (string) $name, 'tmp' => $f['tmp_name'][$i], 'size' => (int) $f['size'][$i], 'error' => (int) $f['error'][$i], 'type' => (string) $f['type'][$i]];
        }
    } elseif ($f) {
        $incoming[] = ['name' => (string) $f['name'], 'tmp' => $f['tmp_name'], 'size' => (int) $f['size'], 'error' => (int) $f['error'], 'type' => (string) $f['type']];
    }
    $incoming = array_values(array_filter($incoming, static fn (array $x): bool => $x['error'] !== UPLOAD_ERR_NO_FILE));
    if (!$incoming) throw new ApiError('validation', 'Välj minst en fil.');

    foreach ($incoming as $x) {
        $label = safe_file_name($x['name']);
        if ($x['error'] === UPLOAD_ERR_INI_SIZE || $x['error'] === UPLOAD_ERR_FORM_SIZE || $x['size'] > MAX_DOCUMENT_SIZE) {
            $tooBigForServer = $x['error'] === UPLOAD_ERR_INI_SIZE && $x['size'] <= MAX_DOCUMENT_SIZE;
            throw new ApiError('validation', $tooBigForServer
                ? "$label är för stor för servern (gränsen är " . upload_limit_text() . ')'
                : "$label är för stor. En fil får vara högst 20 MB.");
        }
        if ($x['error'] !== UPLOAD_ERR_OK) throw new ApiError('storage', "$label kunde inte laddas upp. Försök igen.");
        if ($x['size'] <= 0) throw new ApiError('validation', "$label är tom.");
        if (!is_uploaded_file($x['tmp'])) throw new ApiError('validation', "$label kunde inte läsas.");
    }

    $now = now_ms();
    $added = [];
    foreach ($incoming as $x) {
        $docId = new_id();
        if (!@move_uploaded_file($x['tmp'], document_path($docId))) {
            foreach ($added as $d) @unlink(document_path($d['id']));
            throw new ApiError('storage', 'Det gick inte att spara filen på servern.');
        }
        $added[] = [
            'id' => $docId,
            'name' => safe_file_name($x['name']),
            'type' => detect_type(document_path($docId), $x['type']),
            'size' => $x['size'],
            'addedAt' => $now,
        ];
    }
    $project = find_project($projectId);
    $documents = [...$project['documents'], ...$added];
    db()->prepare('UPDATE projects SET documents = ?, updated_at = ? WHERE id = ?')
        ->execute([json_encode($documents, JSON_UNESCAPED_UNICODE), $now, $projectId]);
    return find_project($projectId);
}

function api_delete_project_document(string $projectId, string $documentId): array
{
    require_admin();
    $project = find_project($projectId);
    if (!$project) throw not_found('Projektet');
    $remaining = array_values(array_filter($project['documents'], static fn (array $d): bool => $d['id'] !== $documentId));
    if (count($remaining) === count($project['documents'])) throw not_found('Dokumentet');
    db()->prepare('UPDATE projects SET documents = ?, updated_at = ? WHERE id = ?')
        ->execute([json_encode($remaining, JSON_UNESCAPED_UNICODE), now_ms(), $projectId]);
    @unlink(document_path($documentId));
    return find_project($projectId);
}

// Skickar filen. Visbara typer visas i webbläsaren, resten laddas ner.
function api_send_project_document(string $projectId, string $documentId): never
{
    $project = visible_project($projectId);
    $doc = null;
    foreach ($project['documents'] as $d) if ($d['id'] === $documentId) $doc = $d;
    if (!$doc) throw not_found('Dokumentet');
    $path = document_path($documentId);
    if (!is_file($path)) throw new ApiError('not-found', 'Filen finns inte på servern. Be administratören lägga in den igen.');

    $type = in_array($doc['type'], VIEWABLE_TYPES, true) ? $doc['type'] : 'application/octet-stream';
    $encoded = rawurlencode($doc['name']);
    http_response_code(200);
    header('Content-Type: ' . $type);
    header('Content-Length: ' . filesize($path));
    header('X-Document-Name: ' . $encoded);
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: sandbox; default-src 'none'");
    header("Content-Disposition: attachment; filename*=UTF-8''" . $encoded);
    header('Cache-Control: private, no-store');
    readfile($path);
    exit;
}

// Raderar alla filer som hör till ett projekt (när projektet raderas)
function delete_project_files(array $project): void
{
    foreach ($project['documents'] as $d) @unlink(document_path($d['id']));
}
