<?php
declare(strict_types=1);

/** Build an app URL for a page, e.g. url('menu', ['week' => 2]). */
function url(string $page = '', array $params = []): string
{
    $base = rtrim(config()['base_url'], '/');
    if ($page !== '') {
        $params = ['p' => $page] + $params;
    }
    $query = $params ? ('?' . http_build_query($params)) : '';
    $entry = defined('GROCERY_ADMIN') && GROCERY_ADMIN ? 'admin.php' : '';
    return ($base === '' ? '/' : $base . '/') . $entry . $query;
}

/** HTML-escape. */
function e(?string $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

/** Redirect to an app page and exit. */
function redirect(string $page, array $params = []): never
{
    header('Location: ' . url($page, $params));
    exit;
}

/** Current CSRF token (created on demand). */
function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/** Hidden input carrying the CSRF token. */
function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

/** Abort on invalid CSRF token for mutating requests. */
function csrf_verify(): void
{
    $sent = $_POST['csrf'] ?? '';
    if (!is_string($sent) || !hash_equals(csrf_token(), $sent)) {
        http_response_code(400);
        exit('Invalid request token. Go back, reload the page and try again.');
    }
}

/** Flash messages: queue one. */
function flash(string $type, string $message): void
{
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

/** Flash messages: fetch and clear. */
function take_flashes(): array
{
    $flashes = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $flashes;
}

/**
 * Parse a free-form quantity like "2 cups" / "500 g" / "3" into
 * [qty(float|null), unit(string|null)]. Unparseable input yields nulls
 * (the raw text is kept separately by callers).
 */
function parse_qty(?string $text): array
{
    $text = trim((string)$text);
    if ($text === '') {
        return [null, null];
    }
    if (preg_match('/^(\d+(?:[.\/]\d+)?)\s*(.*)$/u', $text, $m)) {
        $num = $m[1];
        if (str_contains($num, '/')) {
            [$a, $b] = explode('/', $num, 2);
            $qty = (float)$b != 0.0 ? (float)$a / (float)$b : null;
        } else {
            $qty = (float)$num;
        }
        $unit = trim($m[2]);
        return [$qty, $unit === '' ? null : mb_substr($unit, 0, 30)];
    }
    return [null, null];
}

/** Format a qty/unit/raw-text triple for display. */
function format_qty(?float $qty, ?string $unit, ?string $raw): string
{
    if ($qty !== null) {
        $num = rtrim(rtrim(number_format($qty, 2, '.', ''), '0'), '.');
        return trim($num . ' ' . (string)$unit);
    }
    return (string)$raw;
}

function format_default_qty(?float $qty, ?string $unit): string
{
    if ($qty === null) {
        return trim((string)$unit);
    }
    $num = rtrim(rtrim(number_format($qty, 3, '.', ''), '0'), '.');
    return trim($num . ' ' . (string)$unit);
}
