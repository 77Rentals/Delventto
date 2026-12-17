<?php
declare(strict_types=1);

// Signed guide API for the WhatsApp bot. Contract: GET /api/guides/{slug},
// PUT .../draft, POST .../photos?name=, DELETE .../photos/{file}, POST .../publish,
// .../rollback, .../unpublish. Also GET /api/buildings/{id} (the building file, for the bot).
// Order per request: size limit, signature (401, nothing touched), slug (400), route.
// Review routes (for the Claude routine and the bot) answer 404 before anything else when no
// review token is configured. GET /api/review/queue and POST /api/review/{slug} check the bearer
// token instead of the signature; GET /api/reviews (the bot) uses the signature only.

// PHP errors go to the server log, never into a response (they would leak paths and break the JSON).
ini_set('display_errors', '0');
ini_set('log_errors', '1');
header_remove('X-Powered-By');
ob_start();

require_once __DIR__ . '/lib/config.php';
require_once __DIR__ . '/lib/slug.php';
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/validate.php';
require_once __DIR__ . '/lib/photos.php';
require_once __DIR__ . '/lib/store.php';
require_once __DIR__ . '/lib/building.php';
require_once __DIR__ . '/lib/intake.php';

const API_PREFIX = '/api/guides/';
const API_BUILDINGS_PREFIX = '/api/buildings/';
const API_REVIEW_PREFIX = '/api/review/';
const API_REVIEWS_PATH = '/api/reviews';
const API_INTAKE_PREFIX = '/api/intake/';
const API_INTAKE_ANSWERS_MAX_BYTES = 256 * 1024;
const API_REVIEW_SUMMARY_MAX = 600;
const API_REVIEW_FINDINGS_MAX = 20;
const API_REVIEW_FINDING_MAX = 400;
const API_MAX_JSON_BYTES = 1024 * 1024;
/** Largest decoded piece per request: the host alters bodies above about 2.6 MB. */
const PHOTO_PART_MAX_BYTES = 1048576;
const API_LOG_MAX_BYTES = 5 * 1024 * 1024;
const API_ROUTES = [
    '' => 'GET',
    'draft' => 'PUT',
    'photos' => 'POST',
    'publish' => 'POST',
    'rollback' => 'POST',
    'unpublish' => 'POST',
];

api_main();

function api_main(): void
{
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $path = explode('?', (string) ($_SERVER['REQUEST_URI'] ?? '/'), 2)[0];
    $extra = [];
    try {
        [$status, $data, $extra] = array_pad(api_handle($method, $path), 3, []);
    } catch (GuideStoreError $e) {
        $status = $e->getCode() >= 400 && $e->getCode() < 500 ? $e->getCode() : 409;
        $data = api_error($e->getMessage());
    } catch (Throwable $e) {
        error_log('guide api: ' . get_class($e) . ': ' . $e->getMessage());
        $status = 500;
        $data = api_error('Error interno del servidor, intenta otra vez en un momento');
    }
    api_send($status, $data, $extra);
    api_log($method, $path, $status);
}

/** Returns [status, data] or [status, data, extraHeaders]. */
function api_handle(string $method, string $path): array
{
    if (strncmp($path, API_INTAKE_PREFIX, strlen(API_INTAKE_PREFIX)) === 0) {
        return api_intake($method, explode('/', substr($path, strlen(API_INTAKE_PREFIX))));
    }
    $isBuilding = strncmp($path, API_BUILDINGS_PREFIX, strlen(API_BUILDINGS_PREFIX)) === 0;
    $isReview = strncmp($path, API_REVIEW_PREFIX, strlen(API_REVIEW_PREFIX)) === 0;
    $isReviews = $path === API_REVIEWS_PATH;
    if (!$isBuilding && !$isReview && !$isReviews && strncmp($path, API_PREFIX, strlen(API_PREFIX)) !== 0) {
        return [404, api_error('No existe')];
    }
    $reviewToken = null;
    if ($isReview || $isReviews) {
        $reviewToken = guide_review_token();
        if ($reviewToken === null) {
            return [404, api_error('No existe')];
        }
    }
    $prefix = $isBuilding ? API_BUILDINGS_PREFIX : ($isReview ? API_REVIEW_PREFIX : API_PREFIX);
    $parts = explode('/', substr($path, strlen($prefix)));
    $slug = $parts[0];
    $action = $parts[1] ?? '';

    // Refuse oversized bodies before reading or verifying anything.
    $limit = API_MAX_JSON_BYTES;
    if ($action === 'photos') {
        $limit = api_content_type(api_headers()) === 'application/json' ? api_photo_json_limit() : PHOTO_MAX_BYTES;
    }
    $declared = (string) ($_SERVER['CONTENT_LENGTH'] ?? '');
    if ($declared !== '' && (!ctype_digit($declared) || (int) $declared > $limit)) {
        return [413, api_error('El contenido es demasiado grande')];
    }
    $body = file_get_contents('php://input', false, null, 0, $limit + 1);
    $body = $body === false ? '' : $body;
    if (strlen($body) > $limit) {
        return [413, api_error('El contenido es demasiado grande')];
    }

    $headers = api_headers();
    if ($isReview) {
        if (!api_bearer_ok($reviewToken, $headers)) {
            return [401, api_error('Token inválido')];
        }
        return api_review($method, $parts, $body);
    }
    if (!verify_request(guide_secret(), $headers, $method, $path, $body, time())) {
        return [401, api_error('Firma inválida o vencida')];
    }
    if ($isReviews) {
        return api_reviews($method);
    }

    if ($isBuilding) {
        return api_building($method, $parts);
    }
    if (!slug_valid($slug) || slug_reserved($slug)) {
        return [400, api_error('Esa dirección de guía no es válida o ya está en uso')];
    }
    // DELETE /api/guides/{slug}/photos/{file}
    if ($action === 'photos' && count($parts) === 3) {
        if ($method !== 'DELETE') {
            return [405, api_error('Método no permitido'), ['Allow' => 'DELETE']];
        }
        store_delete_photo($slug, $parts[2]);
        return [200, ['ok' => true]];
    }
    if (count($parts) > 2 || !array_key_exists($action, API_ROUTES)) {
        return [404, api_error('No existe')];
    }
    if ($method !== API_ROUTES[$action]) {
        return [405, api_error('Método no permitido'), ['Allow' => API_ROUTES[$action]]];
    }

    switch ($action) {
        case '':
            return api_get($slug);
        case 'draft':
            return api_put_draft($slug, $body);
        case 'photos':
            return api_add_photo($slug, $body, $headers);
        case 'publish':
            return api_publish($slug);
        case 'rollback':
            return api_rollback($slug, $body);
        default:
            store_unpublish($slug);
            return [200, ['ok' => true]];
    }
}

/** GET /api/buildings/{id}: the building JSON, or 404 when the id is unknown. */
function api_building(string $method, array $parts): array
{
    $building = count($parts) === 1 ? guide_building($parts[0]) : null;
    if ($building === null) {
        return [404, api_error('No existe ese edificio')];
    }
    if ($method !== 'GET') {
        return [405, api_error('Método no permitido'), ['Allow' => 'GET']];
    }
    return [200, ['ok' => true, 'building' => $building]];
}

/** True when the Authorization header is "Bearer <token>" with the configured review token. */
function api_bearer_ok(string $token, array $headers): bool
{
    $h = $headers['authorization'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (!is_string($h) || preg_match('/\ABearer +(\S+)\z/i', trim($h), $m) !== 1) {
        return false;
    }
    return hash_equals($token, $m[1]);
}

/** GET /api/review/queue and POST /api/review/{slug}, already authorized with the bearer token. */
function api_review(string $method, array $parts, string $body): array
{
    if (count($parts) !== 1) {
        return [404, api_error('No existe')];
    }
    if ($parts[0] === 'queue') {
        if ($method !== 'GET') {
            return [405, api_error('Método no permitido'), ['Allow' => 'GET']];
        }
        $items = [];
        foreach (store_review_queue() as $q) {
            $b = $q['guide']['building'] ?? null;
            $items[] = [
                'slug' => $q['slug'],
                'version' => $q['version'],
                'url' => api_guide_url($q['slug']),
                'guide' => $q['guide'],
                'previous' => $q['previous'],
                'building' => is_string($b) ? guide_building($b) : null,
            ];
        }
        return [200, ['ok' => true, 'items' => $items]];
    }
    $slug = $parts[0];
    if (!slug_valid($slug) || slug_reserved($slug)) {
        return [400, api_error('Esa dirección de guía no es válida o ya está en uso')];
    }
    if ($method !== 'POST') {
        return [405, api_error('Método no permitido'), ['Allow' => 'POST']];
    }
    $req = api_decode_object($body);
    $problem = $req === null ? 'El cuerpo debe ser un JSON con version, summary y findings' : api_review_problem($req);
    if ($problem !== null) {
        return [400, api_error($problem)];
    }
    store_review_put($slug, $req['version'], trim($req['summary']), array_map('trim', $req['findings']));
    return [200, ['ok' => true]];
}

/** What is wrong with a review body, or null when it is fine. */
function api_review_problem(array $req): ?string
{
    if (!is_string($req['version'] ?? null) || preg_match(STORE_VERSION_RE, $req['version']) !== 1) {
        return 'version debe ser el identificador de una versión publicada';
    }
    $summary = $req['summary'] ?? null;
    if (!is_string($summary) || trim($summary) === '' || mb_strlen(trim($summary), 'UTF-8') > API_REVIEW_SUMMARY_MAX) {
        return 'summary debe ser un texto de 1 a ' . API_REVIEW_SUMMARY_MAX . ' caracteres';
    }
    $findings = $req['findings'] ?? null;
    if (!is_array($findings) || !array_is_list($findings) || count($findings) > API_REVIEW_FINDINGS_MAX) {
        return 'findings debe ser una lista de hasta ' . API_REVIEW_FINDINGS_MAX . ' textos';
    }
    $texts = ['summary' => $summary];
    foreach ($findings as $i => $f) {
        if (!is_string($f) || trim($f) === '' || mb_strlen(trim($f), 'UTF-8') > API_REVIEW_FINDING_MAX) {
            return 'Cada hallazgo debe ser un texto de 1 a ' . API_REVIEW_FINDING_MAX . ' caracteres';
        }
        $texts['findings.' . $i] = $f;
    }
    foreach ($texts as $field => $t) {
        if (preg_match('/[<>]/', $t) === 1) {
            return "$field no puede llevar HTML";
        }
        if (preg_match('/[\x{2013}\x{2014}]/u', $t) === 1) {
            return "$field no puede llevar rayas largas, usa comas, dos puntos o paréntesis";
        }
    }
    return null;
}

/** GET /api/reviews?since=<ISO 8601>: reviews written after $since, oldest first, at most 20. */
function api_reviews(string $method): array
{
    if ($method !== 'GET') {
        return [405, api_error('Método no permitido'), ['Allow' => 'GET']];
    }
    $since = null;
    if (array_key_exists('since', $_GET)) {
        $raw = $_GET['since'];
        $since = is_string($raw) && $raw !== '' ? date_create_immutable($raw) : false;
        if ($since === false) {
            return [400, api_error('since debe ser una fecha ISO 8601, por ejemplo 2026-11-14T10:00:00Z')];
        }
    }
    $items = [];
    foreach (store_reviews_since($since) as $r) {
        $items[] = [
            'slug' => $r['slug'],
            'version' => $r['version'],
            'at' => $r['at'],
            'summary' => $r['summary'],
            'findings' => $r['findings'],
            'url' => api_guide_url($r['slug']),
        ];
    }
    return [200, ['ok' => true, 'items' => $items]];
}

function api_get(string $slug): array
{
    $s = store_get($slug);
    return [200, [
        'ok' => true,
        'exists' => $s['draft'] !== null || $s['published'] !== null || $s['versions'] !== [],
        'draft' => $s['draft'],
        'published' => $s['published'],
        'versions' => $s['versions'],
        'current' => $s['current'],
        'url' => api_guide_url($slug),
    ]];
}

function api_put_draft(string $slug, string $body): array
{
    $g = api_decode_object($body);
    if ($g === null) {
        return [400, api_error('La guía no es un JSON válido')];
    }
    if (array_key_exists('slug', $g) && $g['slug'] !== $slug) {
        return [400, api_error('La dirección de la guía no coincide con la de la página')];
    }
    $problems = validate_guide($g, api_building_for($g), $slug);
    store_put_draft($slug, $g);
    return [200, ['ok' => true, 'problems' => $problems]];
}

function api_content_type(array $headers): string
{
    return strtolower(trim(explode(';', (string) ($headers['content-type'] ?? $_SERVER['CONTENT_TYPE'] ?? ''), 2)[0]));
}

function api_add_photo(string $slug, string $body, array $headers): array
{
    $type = api_content_type($headers);
    $name = $_GET['name'] ?? '';
    $name = is_string($name) ? $name : '';
    if ($type === 'application/json') {
        // Base64 mode for hosts that reject binary POST bodies: {"name","type","data","encoding": "base64"|"hex"}.
        $req = api_decode_object($body);
        if ($req === null || !is_string($req['name'] ?? null) || !is_string($req['type'] ?? null) || !is_string($req['data'] ?? null) || !is_string($req['encoding'] ?? '')) {
            return [400, api_error('Manda un JSON con name, type y data (la foto en base64)')];
        }
        $encoding = $req['encoding'] ?? 'base64';
        if ($encoding === 'hex') {
            $d = $req['data'];
            $raw = ($d !== '' && strlen($d) % 2 === 0 && ctype_xdigit($d)) ? hex2bin($d) : false;
            $badMessage = 'La foto en hexadecimal no es válida';
        } elseif ($encoding === 'base64') {
            $raw = base64_decode($req['data'], true);
            $badMessage = 'La foto en base64 no es válida';
        } else {
            return [400, api_error('El campo encoding debe ser base64 o hex')];
        }
        if ($raw === false || $raw === '') {
            return [400, api_error($badMessage)];
        }
        if (strlen($raw) > PHOTO_PART_MAX_BYTES) {
            return [413, api_error('Cada envío puede pesar hasta 1 MB, manda la foto en partes')];
        }
        $name = $req['name'];
        $type = strtolower(trim($req['type']));
        if (array_key_exists('upload', $req) || array_key_exists('part', $req) || array_key_exists('parts', $req)) {
            if (!in_array($type, ['image/jpeg', 'image/png', 'image/webp'], true)) {
                return [415, api_error('Manda la foto como JPG, PNG o WebP')];
            }
            $r = api_photo_part($slug, $req, $name, $type, $raw);
            if (!isset($r['done'])) {
                return $r;
            }
            $raw = $r['bytes'];
        }
    } else {
        $raw = $body;
    }
    if (!in_array($type, ['image/jpeg', 'image/png', 'image/webp'], true)) {
        return [415, api_error('Manda la foto como JPG, PNG o WebP')];
    }
    $photo = photo_accept($raw, $type);
    if (!$photo['ok']) {
        return [400, api_error($photo['message'])];
    }
    $file = store_add_photo($slug, $name, $photo['bytes'], $photo['ext']);
    return [200, ['ok' => true, 'file' => $file]];
}

/** One part of a chunked upload. Returns a response, or ['done'=>true,'bytes'=>..] after the last part. */
function api_photo_part(string $slug, array $req, string $name, string $type, string $chunk): array
{
    $upload = $req['upload'] ?? null;
    $part = $req['part'] ?? null;
    $parts = $req['parts'] ?? null;
    if (!is_string($upload) || preg_match(STORE_UPLOAD_ID_RE, $upload) !== 1) {
        return [400, api_error('El identificador del envío no es válido (8 a 40 letras minúsculas o números)')];
    }
    if (!is_int($parts) || $parts < 1 || $parts > STORE_UPLOAD_MAX_PARTS || !is_int($part) || $part < 1 || $part > $parts) {
        return [400, api_error('part y parts deben ser números, con parts entre 1 y ' . STORE_UPLOAD_MAX_PARTS . ' y part entre 1 y parts')];
    }
    $r = store_upload_part($slug, $upload, $part, $parts, $name, $type, $chunk, PHOTO_MAX_BYTES);
    if (isset($r['outOfOrder'])) {
        return [409, ['ok' => false, 'error' => 'Parte fuera de orden', 'expected' => $r['expected']]];
    }
    if (isset($r['mismatch'])) {
        return [400, api_error('El nombre, el tipo o el número de partes no coincide con la primera parte')];
    }
    if (isset($r['tooBig'])) {
        return [413, api_error('Esa foto pesa más de 8 MB')];
    }
    if (isset($r['done'])) {
        return $r;
    }
    return [200, ['ok' => true, 'received' => $r['received'], 'expected' => $r['expected']]];
}

function api_publish(string $slug): array
{
    $draft = store_get($slug)['draft'];
    if ($draft === null) {
        return [409, ['ok' => false, 'problems' => [['field' => 'draft', 'message' => 'Todavía no hay borrador para publicar']]]];
    }
    $problems = validate_guide($draft, api_building_for($draft), $slug);
    foreach (guide_photo_refs($draft) as [$field, $file]) {
        if (store_photo_path($slug, $file) === null) {
            $problems[] = ['field' => $field, 'message' => "No encuentro la foto $file, envíala otra vez"];
        }
    }
    if ($problems !== []) {
        return [409, ['ok' => false, 'problems' => $problems]];
    }
    $version = store_publish($slug, $draft);
    return [200, ['ok' => true, 'url' => api_guide_url($slug), 'version' => $version]];
}

function api_rollback(string $slug, string $body): array
{
    $version = null;
    if (trim($body) !== '') {
        $req = api_decode_object($body);
        if ($req === null) {
            return [400, api_error('El cuerpo debe ser JSON, por ejemplo {"version": "20261114T101010Z"}')];
        }
        $v = $req['version'] ?? null;
        if ($v !== null && !is_string($v)) {
            return [400, api_error('La versión debe ser un texto')];
        }
        $version = $v;
    }
    $id = store_rollback($slug, $version, true);
    return [200, ['ok' => true, 'url' => api_guide_url($slug), 'version' => $id]];
}

// ---- owner intake (the per-owner form pages) ----

/**
 * Owner intake routes. The form page sends the key from its link in X-Intake-Key:
 *   PUT  /api/intake/{form}/answers   {"answers": {"Pregunta": "respuesta", ...}}
 *   POST /api/intake/{form}/photos    one photo as the raw body (image/jpeg, png or webp, up to 1 MB)
 * The team reads with the review token (Authorization: Bearer):
 *   GET  /api/intake/{form}                 latest answers and the photo list
 *   GET  /api/intake/{form}/photos/{file}   one photo
 * Unknown forms answer 404; a form past its closing date answers 410 to the owner routes.
 */
function api_intake(string $method, array $parts): array
{
    $id = $parts[0] ?? '';
    $form = preg_match(INTAKE_FORM_RE, $id) === 1 ? intake_form($id) : null;
    if ($form === null || count($parts) > 3) {
        return [404, api_error('No existe ese formulario')];
    }
    $action = $parts[1] ?? '';
    $headers = api_headers();

    if ($method === 'GET') {
        $token = guide_review_token();
        if ($token === null) {
            return [404, api_error('No existe')];
        }
        if (!api_bearer_ok($token, $headers)) {
            return [401, api_error('Token inválido')];
        }
        if ($action === '' && count($parts) === 1) {
            $data = intake_get($id);
            return [200, ['ok' => true, 'form' => $id, 'label' => $form['label'], 'closes' => $form['closes']] + $data];
        }
        if ($action === 'photos' && count($parts) === 3) {
            $file = intake_photo_path($id, $parts[2]);
            if ($file === null) {
                return [404, api_error('No existe esa foto')];
            }
            return [200, ['__file' => $file]];
        }
        return [404, api_error('No existe')];
    }

    $routes = ['answers' => 'PUT', 'photos' => 'POST'];
    if (count($parts) !== 2 || !isset($routes[$action])) {
        return [404, api_error('No existe')];
    }
    if ($method !== $routes[$action]) {
        return [405, api_error('Método no permitido'), ['Allow' => $routes[$action]]];
    }
    $key = (string) ($headers['x-intake-key'] ?? '');
    if (!intake_key_ok($form, $key)) {
        return [401, api_error('El enlace del formulario no es válido. Ábrelo otra vez desde el mensaje que te enviamos.')];
    }
    if (!intake_open($form)) {
        return [410, api_error('Este formulario ya cerró. Escríbenos por WhatsApp y te ayudamos.')];
    }

    $limit = $action === 'photos' ? PHOTO_PART_MAX_BYTES : API_INTAKE_ANSWERS_MAX_BYTES;
    $declared = (string) ($_SERVER['CONTENT_LENGTH'] ?? '');
    if ($declared !== '' && (!ctype_digit($declared) || (int) $declared > $limit)) {
        return [413, api_error($action === 'photos' ? 'Esa foto es demasiado grande, intenta con otra' : 'El contenido es demasiado grande')];
    }
    $body = file_get_contents('php://input', false, null, 0, $limit + 1);
    $body = $body === false ? '' : $body;
    if (strlen($body) > $limit) {
        return [413, api_error('El contenido es demasiado grande')];
    }

    if ($action === 'answers') {
        $req = api_decode_object($body);
        $answers = $req['answers'] ?? null;
        $problem = $req === null ? 'Manda un JSON con answers' : intake_answers_problem($answers);
        if ($problem !== null) {
            return [400, api_error($problem)];
        }
        $saved = intake_save_answers($id, $answers);
        return [200, ['ok' => true, 'saved' => $saved]];
    }

    $type = api_content_type($headers);
    if (!in_array($type, ['image/jpeg', 'image/png', 'image/webp'], true)) {
        return [415, api_error('Manda la foto como JPG, PNG o WebP')];
    }
    $photo = photo_accept($body, $type);
    if (!$photo['ok']) {
        return [400, api_error($photo['message'])];
    }
    [$file, $count] = intake_add_photo($id, $photo['bytes'], $photo['ext']);
    return [200, ['ok' => true, 'file' => $file, 'count' => $count, 'max' => INTAKE_MAX_PHOTOS]];
}

// ---- helpers ----

function api_building_for(array $g): array
{
    $id = $g['building'] ?? null;
    return (is_string($id) ? guide_building($id) : null) ?? [];
}

/** Decodes a JSON object (not a list or scalar) into an array, or null. */
function api_decode_object(string $body): ?array
{
    $obj = json_decode($body);
    if (!is_object($obj)) {
        return null;
    }
    $arr = json_decode($body, true);
    return is_array($arr) ? $arr : null;
}

function api_guide_url(string $slug): string
{
    $base = getenv('GUIDE_BASE_URL');
    $base = ($base === false || $base === '') ? 'https://delventto.cloud' : $base;
    return rtrim($base, '/') . '/' . $slug . '/';
}

/** Request headers with lowercased names. */
function api_headers(): array
{
    $out = [];
    foreach ($_SERVER as $k => $v) {
        if (is_string($k) && strncmp($k, 'HTTP_', 5) === 0 && is_string($v)) {
            $out[strtolower(str_replace('_', '-', substr($k, 5)))] = $v;
        }
    }
    if (function_exists('getallheaders')) {
        foreach (getallheaders() ?: [] as $k => $v) {
            $out[strtolower((string) $k)] = (string) $v;
        }
    }
    return $out;
}

function api_error(string $message): array
{
    return ['ok' => false, 'error' => $message];
}

function api_send(int $status, array $data, array $extra = []): void
{
    // Drop anything printed before this point so only the JSON goes out.
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($status);
    if (isset($data['__file']) && is_string($data['__file'])) {
        $ext = strtolower(pathinfo($data['__file'], PATHINFO_EXTENSION));
        header('Content-Type: ' . (['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'][$ext] ?? 'application/octet-stream'));
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex');
        header('X-Content-Type-Options: nosniff');
        readfile($data['__file']);
        return;
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex');
    header('X-Content-Type-Options: nosniff');
    foreach ($extra as $k => $v) {
        header($k . ': ' . $v);
    }
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
}

/** One line per request: ISO time, method, path, status. Never the body, query or headers. */
function api_log(string $method, string $path, int $status): void
{
    $dir = guide_data_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
        return;
    }
    $file = $dir . '/api.log';
    if (@filesize($file) > API_LOG_MAX_BYTES) {
        @rename($file, $file . '.1');
    }
    $clean = static fn (string $s, int $max): string => substr((string) preg_replace('/[^\x21-\x7E]/', '?', $s), 0, $max);
    $line = gmdate('Y-m-d\TH:i:s\Z') . ' ' . $clean($method, 10) . ' ' . $clean($path, 200) . ' ' . $status . "\n";
    @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
}

/** Body cap for the JSON photo mode: hex of one part, PHOTO_PART_MAX_BYTES (2x, base64 fits inside) plus room for the JSON envelope. */
function api_photo_json_limit(): int
{
    return 2 * PHOTO_PART_MAX_BYTES + 8192;
}
