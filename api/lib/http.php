<?php
declare(strict_types=1);

// Fel som skickas till webbläsaren som { code, message, fields } – samma koder som StoreError i js/store.js
class ApiError extends Exception
{
    public const STATUS = [
        'unauthenticated' => 401, 'forbidden' => 403, 'validation' => 422, 'duplicate' => 409,
        'locked' => 409, 'in-use' => 409, 'invalid-state' => 409, 'not-found' => 404,
        'too-many' => 429, 'storage' => 500,
    ];

    public function __construct(public string $errorCode, string $message, public array $fields = [])
    {
        parent::__construct($message);
    }
}

function send_json(mixed $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    exit;
}

function send_error(ApiError $e): never
{
    send_json(
        ['code' => $e->errorCode, 'message' => $e->getMessage(), 'fields' => (object) $e->fields],
        ApiError::STATUS[$e->errorCode] ?? 500
    );
}

function request_body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === '' || $raw === false) return [];
    $data = json_decode($raw, true);
    if (!is_array($data)) throw new ApiError('validation', 'Ogiltig förfrågan.');
    return $data;
}

// Kontroll mot förfalskade anrop från andra sidor: kräver en egen header (som webbläsare inte
// skickar mellan olika sidor utan tillstånd) tillsammans med SameSite-cookien.
function require_same_origin_request(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') return;
    if (($_SERVER['HTTP_X_TIDLA'] ?? '') !== '1') throw new ApiError('forbidden', 'Ogiltig förfrågan.');
}

function is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}
