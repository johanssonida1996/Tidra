<?php
declare(strict_types=1);

// Valideringshjälpare. Portade från js/store.js så att servern gör samma kontroller som läget utan server.
// Felen samlas i $errors (fältnamn => meddelande) och kastas samlat av fail().

const WEEKDAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];
const DEFAULT_WORK_WEEK = ['mon' => 8, 'tue' => 8, 'wed' => 8, 'thu' => 8, 'fri' => 8, 'sat' => 0, 'sun' => 0];
const MIN_PASSWORD_LENGTH = 8;

function clean(mixed $value): string
{
    if (is_array($value) || is_object($value)) return '';
    return trim((string) ($value ?? ''));
}

function lower(mixed $value): string
{
    return mb_strtolower(clean($value));
}

// Svensk sortering: å, ä, ö kommer efter z. Siffror sorteras som tal.
function sv_compare(string $a, string $b): int
{
    $map = static fn (string $s): string => strtr(mb_strtolower($s), ['å' => '{', 'ä' => '|', 'ö' => '}', 'é' => 'e']);
    return strnatcmp($map($a), $map($b));
}

function has_two_decimals(float $n): bool
{
    return abs(round($n * 100) - $n * 100) < 1e-6;
}

function v_text(array &$errors, string $field, mixed $value, bool $required = false, int $max = 200, string $label = 'Fältet'): string
{
    $result = clean($value);
    if ($required && $result === '') $errors[$field] = "$label måste fyllas i.";
    elseif (mb_strlen($result) > $max) $errors[$field] = "$label får vara högst $max tecken.";
    return $result;
}

function v_email(array &$errors, string $field, mixed $value, bool $required = false): string
{
    $result = lower($value);
    if ($result === '') {
        if ($required) $errors[$field] = 'Ange en e-postadress.';
    } elseif (!preg_match('/^[^\s@]+@[^\s@]+\.[^\s@]+$/', $result) || mb_strlen($result) > 120) {
        $errors[$field] = 'Ange en giltig e-postadress.';
    }
    return $result;
}

function v_org_number(array &$errors, string $field, mixed $value): string
{
    $raw = clean($value);
    if ($raw === '') return '';
    $digits = preg_replace('/[\s-]/', '', $raw);
    if (preg_match('/^\d{10}$/', $digits)) return substr($digits, 0, 6) . '-' . substr($digits, 6);
    if (preg_match('/^\d{12}$/', $digits)) return substr($digits, 0, 8) . '-' . substr($digits, 8);
    $errors[$field] = 'Ange 10 siffror, t.ex. 556677-8899.';
    return $raw;
}

function v_work_week(array &$errors, string $field, mixed $week): array
{
    $result = [];
    foreach (WEEKDAYS as $day) {
        $value = is_array($week) ? ($week[$day] ?? 0) : 0;
        $hours = is_numeric($value) ? (float) $value : NAN;
        if (!is_finite($hours) || $hours < 0 || $hours > 24 || !has_two_decimals($hours)) {
            $errors["$field.$day"] = 'Ange 0–24 timmar.';
        } else {
            $result[$day] = $hours == floor($hours) ? (int) $hours : $hours;
        }
    }
    return $result;
}

function is_valid_iso_date(mixed $value): bool
{
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) return false;
    [$y, $m, $d] = array_map('intval', explode('-', $value));
    return checkdate($m, $d, $y);
}

function today_iso(): string
{
    return (new DateTimeImmutable('now', new DateTimeZone('Europe/Stockholm')))->format('Y-m-d');
}

function weekday_key(string $iso): string
{
    $n = (int) (new DateTimeImmutable($iso . ' 12:00', new DateTimeZone('Europe/Stockholm')))->format('N'); // 1 = måndag
    return WEEKDAYS[$n - 1];
}

function fail(array $errors, string $message = 'Kontrollera de markerade fälten.'): void
{
    if (!$errors) return;
    $duplicate = false;
    foreach ($errors as $m) {
        if (str_contains($m, 'används redan') || str_contains($m, 'finns redan')) $duplicate = true;
    }
    throw new ApiError($duplicate ? 'duplicate' : 'validation', $message, $errors);
}

function not_found(string $what = 'Posten'): ApiError
{
    return new ApiError('not-found', "$what finns inte längre.");
}
