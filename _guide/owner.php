<?php
declare(strict_types=1);

// Owner-editable guides (see lib/owner.php):
//   GET  /<slug>/                    the live guide; no code gate unless the guide has "ownerGate": true
//                                    (613T2 kept its code screen), then POST /<slug>/ checks the code
//   GET  /<slug>/editar/             the editor page (the key is in the link after #k=, read by JS)
//   GET  /api/owner/<slug>           the editable fields          } header X-Owner-Key
//   POST /api/owner/<slug>/preview   {html, problems} for a draft  }
//   PUT  /api/owner/<slug>           validate and publish          }
//   POST /api/owner/<slug>/photo     {type, data: base64} -> {file} }  (stored, not yet in the guide)

ini_set('display_errors', '0');
ini_set('log_errors', '1');
header_remove('X-Powered-By');

require_once __DIR__ . '/lib/owner.php';
require_once __DIR__ . '/lib/view.php';
require_once __DIR__ . '/lib/auth.php';

if (!defined('OWNER_NO_MAIN')) {
    owner_main();
}

function owner_main(): void
{
    header('X-Robots-Tag: noindex');
    header('Cache-Control: private, no-store');
    header('Referrer-Policy: no-referrer');
    header('X-Content-Type-Options: nosniff');

    $path = explode('?', (string) ($_SERVER['REQUEST_URI'] ?? '/'), 2)[0];
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    try {
        if (preg_match('#^/api/owner/([a-z0-9-]+)(?:/(preview|photo))?/?$#D', $path, $m) === 1) {
            $action = $m[2] ?? '';
            $limit = $action === 'photo' ? OWNER_PHOTO_MAX_BODY : OWNER_MAX_BODY;
            $body = $method === 'GET' ? '' : (string) file_get_contents('php://input', false, null, 0, $limit + 1);
            [$status, $data] = owner_api($method, $m[1], $action, $body, owner_header_key());
            owner_json($status, $data);
            return;
        }
        if (preg_match('#^/([a-z0-9-]+)/editar/?$#D', $path, $m) === 1 && owner_entry($m[1]) !== null) {
            if ($method !== 'GET' && $method !== 'HEAD') {
                owner_html(405, owner_status_page('Método no permitido'));
                return;
            }
            // No CSP here: the preview is an iframe srcdoc, which would inherit it and block the guide's own scripts and map.
            header('X-Frame-Options: DENY');
            owner_html(200, owner_editor_page($m[1]));
            return;
        }
        if (preg_match('#^/([a-z0-9-]+)/?$#D', $path, $m) === 1 && ($g = owner_current($m[1])) !== null) {
            $b = guide_building(is_string($g['building'] ?? null) ? $g['building'] : '');
            if ($b === null) {
                throw new RuntimeException('Unknown building for owner guide ' . $m[1]);
            }
            if (($g['ownerGate'] ?? false) === true && !owner_gate($m[1], $g, $b, $method)) {
                return;
            }
            owner_html(200, render_guide($g, $b, 'published'));
            return;
        }
        owner_html(404, owner_status_page('No encontramos esta página.'));
    } catch (Throwable $e) {
        error_log('owner guide: ' . get_class($e) . ': ' . $e->getMessage());
        if (strncmp($path, '/api/', 5) === 0) {
            owner_json(500, ['ok' => false, 'error' => 'No se pudo guardar en este momento. Intenta otra vez en un rato.']);
        } else {
            owner_html(500, owner_status_page('La guía no está disponible en este momento. Intenta otra vez en un rato.'));
        }
    }
}

/**
 * The code screen for owner guides that had one (seed key "ownerGate": true, not editable).
 * Same cookie and form as render.php. Returns true when the guide may be shown; otherwise
 * it has already answered (the form, or a redirect after a right code). If the server
 * secret is missing it logs and shows the guide, as the old static page could be read anyway.
 */
function owner_gate(string $slug, array $g, array $b, string $method): bool
{
    try {
        $secret = guide_secret();
    } catch (Throwable $e) {
        error_log('owner gate: ' . $e->getMessage());
        return true;
    }
    if ($method === 'POST') {
        $code = is_string($_POST['code'] ?? null) ? $_POST['code'] : '';
        $name = is_string($_POST['name'] ?? null) ? trim($_POST['name']) : '';
        $want = $g['gateCode'] ?? null;
        $norm = static fn (string $s): string => strtolower(trim($s));
        if (is_string($want) && $want !== '' && hash_equals($norm($want), $norm($code))) {
            $https = strtolower((string) ($_SERVER['HTTPS'] ?? ''));
            $secure = ($https !== '' && $https !== 'off') || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443'
                || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
            header('Set-Cookie: ' . gate_cookie_name($slug) . '=' . gate_token($secret, $slug)
                . '; Max-Age=2592000; Path=/' . $slug . '/; HttpOnly; SameSite=Lax' . ($secure ? '; Secure' : ''));
            header('Location: /' . $slug . '/', true, 303);
            return false;
        }
        owner_html(200, render_gate($g, $b, true, $name));
        return false;
    }
    if (!gate_passed($secret, $slug, $_COOKIE)) {
        owner_html(200, render_gate($g, $b, false, ''));
        return false;
    }
    return true;
}

/**
 * The owner API, without HTTP, so tests can call it.
 * Returns [status, data]. A wrong or missing key gets 404, the same as an unknown slug.
 */
function owner_api(string $method, string $slug, bool|string $action, string $body, string $key): array
{
    // $action: '' (or false), 'preview' (or true), 'photo'.
    $action = $action === true ? 'preview' : ($action === false ? '' : $action);
    $preview = $action === 'preview';
    $entry = slug_valid($slug) ? owner_entry($slug) : null;
    if ($entry === null || !owner_key_ok($entry, $key)) {
        return [404, ['ok' => false, 'error' => 'Este enlace no es válido.']];
    }
    $current = owner_current($slug);
    if ($current === null) {
        return [404, ['ok' => false, 'error' => 'Este enlace no es válido.']];
    }
    $b = guide_building(is_string($current['building'] ?? null) ? $current['building'] : '');
    if ($b === null) {
        throw new RuntimeException('Unknown building for owner guide ' . $slug);
    }

    if ($action === 'photo') {
        if ($method !== 'POST') {
            return [405, ['ok' => false, 'error' => 'Método no permitido']];
        }
        if (strlen($body) > OWNER_PHOTO_MAX_BODY) {
            return [413, ['ok' => false, 'error' => 'Esa foto es muy pesada. Intenta con una más liviana.']];
        }
        return owner_add_photo($slug, $body);
    }
    if ($action !== '' && !$preview) {
        return [404, ['ok' => false, 'error' => 'Este enlace no es válido.']];
    }
    if ($method === 'GET' && !$preview) {
        return [200, [
            'ok' => true,
            'guide' => owner_editable($current),
            'palettes' => GUIDE_PALETTES,
            'motions' => GUIDE_MOTIONS,
            'url' => '/' . $slug . '/',
        ]];
    }
    if (!(($method === 'POST' && $preview) || ($method === 'PUT' && !$preview))) {
        return [405, ['ok' => false, 'error' => 'Método no permitido']];
    }
    if (strlen($body) > OWNER_MAX_BODY) {
        return [413, ['ok' => false, 'error' => 'Hay demasiado texto. Acorta un poco la guía.']];
    }
    $in = json_decode($body, true);
    if (!is_array($in) || !is_array($in['guide'] ?? null)) {
        return [400, ['ok' => false, 'error' => 'No entendimos los cambios. Recarga la página e intenta otra vez.']];
    }
    $g = owner_apply($current, $in['guide'], owner_photo_checker($slug, $current));
    $problems = owner_validate($g, $slug);

    if ($preview) {
        return [200, ['ok' => true, 'html' => render_guide($g, $b, 'published'), 'problems' => $problems]];
    }
    if ($problems !== []) {
        return [422, ['ok' => false, 'error' => 'Hay cosas por corregir antes de guardar.', 'problems' => $problems]];
    }
    $version = owner_save($slug, $g);
    return [200, ['ok' => true, 'version' => $version, 'url' => '/' . $slug . '/']];
}

function owner_header_key(): string
{
    $k = $_SERVER['HTTP_X_OWNER_KEY'] ?? '';
    if ($k === '' && function_exists('getallheaders')) {
        foreach (getallheaders() ?: [] as $name => $v) {
            if (strtolower((string) $name) === 'x-owner-key') {
                $k = (string) $v;
            }
        }
    }
    return is_string($k) ? $k : '';
}

function owner_json(int $status, array $data): void
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
}

function owner_html(int $status, string $html): void
{
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    echo $html;
}

function owner_status_page(string $message): string
{
    return '<!DOCTYPE html><html lang="es"><head><meta charset="UTF-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1.0">'
        . '<meta name="robots" content="noindex, nofollow"><title>Delventto</title>'
        . '<style>body{font-family:system-ui,sans-serif;background:#FDFAF5;color:#1C1C1C;display:flex;'
        . 'align-items:center;justify-content:center;min-height:100vh;margin:0;padding:24px;text-align:center}</style>'
        . '</head><body><p>' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p></body></html>';
}

function owner_editor_page(string $slug): string
{
    $css = guide_asset('editor.css');
    $js = guide_asset('editor.js');
    $s = htmlspecialchars($slug, ENT_QUOTES, 'UTF-8');
    return <<<HTML
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<title>Editar tu guía</title>
<link rel="stylesheet" href="{$css}">
</head>
<body data-slug="{$s}">
<header class="ed-top">
  <div class="ed-brand">Editar tu guía</div>
  <div class="ed-actions">
    <span class="ed-state" id="ed-state" aria-live="polite">Cargando…</span>
    <a class="ed-btn ed-ghost" id="ed-open" href="/{$s}/" target="_blank" rel="noopener">Ver guía publicada</a>
    <button class="ed-btn" id="ed-save" type="button" disabled>Guardar y publicar</button>
  </div>
  <nav class="ed-tabs" aria-label="Vista">
    <button type="button" class="ed-tab is-on" data-view="form">Editar</button>
    <button type="button" class="ed-tab" data-view="preview">Vista previa</button>
  </nav>
</header>
<main class="ed-main">
  <section class="ed-form" id="ed-form" aria-label="Datos de la guía"><p class="ed-note">Cargando tu guía…</p></section>
  <section class="ed-preview" aria-label="Vista previa">
    <div class="ed-device"><iframe id="ed-frame" title="Vista previa de tu guía" sandbox="allow-scripts allow-same-origin allow-popups"></iframe></div>
  </section>
</main>
<script src="{$js}"></script>
</body>
</html>
HTML;
}
