<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/store.php';

/*
 * Owner intake: the per-owner form pages (for example /yuri/yuri-form.html) send their
 * answers and photos here, so the team can build the guide mock-up from one place.
 * Forms are listed in _guide/intake/forms.json. Each one has the SHA-256 of a random key;
 * the key only travels in the link sent to the owner (after #k=), never in the repo.
 * Layout under guide_data_dir()/intake/<form>/:
 *   answers/<UTC yyyymmddThhmmssZ>.json   every save, newest wins, oldest dropped past INTAKE_MAX_SAVES
 *   photos/<nnn>.<ext>                    uploaded photos, metadata stripped and downscaled by photo_accept()
 *   .lock                                 flock target
 */

const INTAKE_FORM_RE = '/^[a-z0-9]+(-[a-z0-9]+)*$/D';
const INTAKE_MAX_PHOTOS = 60;
const INTAKE_MAX_SAVES = 30;
const INTAKE_MAX_FIELDS = 60;
const INTAKE_KEY_MAX = 80;
const INTAKE_VALUE_MAX = 4000;
const INTAKE_PHOTO_RE = '/^[0-9]{3}\.(jpg|png|webp)$/D';

/** The forms file: ['<form>' => ['label'=>string, 'keyHash'=>hex, 'closes'=>'YYYY-MM-DD'|null]]. */
function intake_forms(): array
{
    $env = getenv('GUIDE_INTAKE_FORMS');
    $file = ($env !== false && $env !== '') ? $env : dirname(__DIR__) . '/intake/forms.json';
    $raw = is_file($file) ? file_get_contents($file) : false;
    $data = $raw === false ? null : json_decode($raw, true);
    $forms = is_array($data) && is_array($data['forms'] ?? null) ? $data['forms'] : [];
    $out = [];
    foreach ($forms as $id => $f) {
        if (is_string($id) && preg_match(INTAKE_FORM_RE, $id) === 1 && strlen($id) <= 40 && is_array($f)
            && is_string($f['keyHash'] ?? null) && preg_match('/^[0-9a-f]{64}$/D', $f['keyHash']) === 1) {
            $out[$id] = [
                'label' => is_string($f['label'] ?? null) ? $f['label'] : $id,
                'keyHash' => $f['keyHash'],
                'closes' => is_string($f['closes'] ?? null) ? $f['closes'] : null,
            ];
        }
    }
    return $out;
}

/** The form, or null when unknown. */
function intake_form(string $id): ?array
{
    return intake_forms()[$id] ?? null;
}

/** True when the form still takes answers today (UTC). A form with no closing date stays open. */
function intake_open(array $form, ?string $today = null): bool
{
    if ($form['closes'] === null) {
        return true;
    }
    return ($today ?? gmdate('Y-m-d')) <= $form['closes'];
}

/** True when $key hashes to the form's keyHash. */
function intake_key_ok(array $form, string $key): bool
{
    $key = trim($key);
    if ($key === '' || strlen($key) > 200) {
        return false;
    }
    return hash_equals($form['keyHash'], hash('sha256', $key));
}

function intake_dir(string $id): string
{
    if (preg_match(INTAKE_FORM_RE, $id) !== 1) {
        throw new InvalidArgumentException('Invalid form');
    }
    return rtrim(guide_data_dir(), '/\\') . '/intake/' . $id;
}

/**
 * What is wrong with the answers, or null. $a must be a map of label => text.
 * Labels and texts are plain text: no control characters other than newlines and tabs.
 */
function intake_answers_problem(mixed $a): ?string
{
    if (!is_array($a) || ($a !== [] && array_is_list($a))) {
        return 'answers debe ser un objeto con las respuestas';
    }
    if (count($a) > INTAKE_MAX_FIELDS) {
        return 'Hay demasiadas respuestas (máximo ' . INTAKE_MAX_FIELDS . ')';
    }
    foreach ($a as $k => $v) {
        $k = (string) $k;
        if (trim($k) === '' || mb_strlen($k, 'UTF-8') > INTAKE_KEY_MAX || !mb_check_encoding($k, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/', $k) === 1) {
            return 'Una de las preguntas no es válida';
        }
        if (!is_string($v) || !mb_check_encoding($v, 'UTF-8') || mb_strlen($v, 'UTF-8') > INTAKE_VALUE_MAX || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $v) === 1) {
            return "La respuesta de \"$k\" no es válida o es demasiado larga";
        }
    }
    return null;
}

/** Saves a new copy of the answers and returns its id. Keeps the newest INTAKE_MAX_SAVES. */
function intake_save_answers(string $id, array $answers): string
{
    $dir = intake_dir($id);
    store_mkdir($dir . '/answers');
    return store_locked($dir, LOCK_EX, function () use ($dir, $answers): string {
        $base = gmdate('Ymd\THis\Z');
        // Same-second saves get -2, -3...: always above any suffix already used for this second.
        $n = 0;
        foreach (intake_answer_files($dir) as $f) {
            if (strncmp($f, $base, 16) === 0) {
                $n = max($n, (int) (explode('-', substr($f, 0, -5))[1] ?? 1));
            }
        }
        $name = $n === 0 ? $base : $base . '-' . ($n + 1);
        $clean = [];
        foreach ($answers as $k => $v) {
            $clean[(string) $k] = trim($v);
        }
        store_write_json("$dir/answers/$name.json", ['savedAt' => gmdate('Y-m-d\TH:i:s\Z'), 'answers' => $clean]);
        $all = intake_answer_files($dir);
        foreach (array_slice($all, 0, max(0, count($all) - INTAKE_MAX_SAVES)) as $old) {
            @unlink("$dir/answers/$old");
        }
        return $name;
    });
}

/** Answer files, oldest first. */
function intake_answer_files(string $dir): array
{
    $files = [];
    foreach (scandir($dir . '/answers') ?: [] as $f) {
        if (preg_match('/^[0-9]{8}T[0-9]{6}Z(-[0-9]{1,4})?\.json$/D', $f) === 1) {
            $files[] = $f;
        }
    }
    usort($files, static function (string $a, string $b): int {
        $ka = [substr($a, 0, 16), (int) (explode('-', substr($a, 0, -5))[1] ?? 1)];
        $kb = [substr($b, 0, 16), (int) (explode('-', substr($b, 0, -5))[1] ?? 1)];
        return $ka <=> $kb;
    });
    return $files;
}

/** Stores an accepted photo (bytes already checked by photo_accept) and returns [file, count]. */
function intake_add_photo(string $id, string $bytes, string $ext): array
{
    $dir = intake_dir($id);
    store_mkdir($dir . '/photos');
    return store_locked($dir, LOCK_EX, function () use ($dir, $bytes, $ext): array {
        $photos = intake_photo_files($dir);
        if (count($photos) >= INTAKE_MAX_PHOTOS) {
            throw new GuideStoreError('Ya recibimos ' . INTAKE_MAX_PHOTOS . ' fotos, que es el máximo. Si necesitas cambiar alguna, escríbenos por WhatsApp.', 409);
        }
        $next = 1;
        foreach ($photos as $p) {
            $next = max($next, (int) substr($p, 0, 3) + 1);
        }
        $file = sprintf('%03d.%s', $next, $ext);
        store_write_atomic("$dir/photos/$file", $bytes);
        return [$file, count($photos) + 1];
    });
}

function intake_photo_files(string $dir): array
{
    $out = [];
    foreach (scandir($dir . '/photos') ?: [] as $f) {
        if (preg_match(INTAKE_PHOTO_RE, $f) === 1) {
            $out[] = $f;
        }
    }
    sort($out);
    return $out;
}

/** ['answers'=>?array, 'savedAt'=>?string, 'saves'=>int, 'photos'=>[file...]] for the team. */
function intake_get(string $id): array
{
    $dir = intake_dir($id);
    if (!is_dir($dir)) {
        return ['answers' => null, 'savedAt' => null, 'saves' => 0, 'photos' => []];
    }
    return store_locked($dir, LOCK_SH, function () use ($dir): array {
        $files = is_dir($dir . '/answers') ? intake_answer_files($dir) : [];
        $latest = $files === [] ? null : store_read_json($dir . '/answers/' . end($files));
        return [
            'answers' => $latest['answers'] ?? null,
            'savedAt' => $latest['savedAt'] ?? null,
            'saves' => count($files),
            'photos' => is_dir($dir . '/photos') ? intake_photo_files($dir) : [],
        ];
    });
}

/** Path of a stored photo, or null. */
function intake_photo_path(string $id, string $file): ?string
{
    if (preg_match(INTAKE_PHOTO_RE, $file) !== 1) {
        return null;
    }
    $p = intake_dir($id) . '/photos/' . $file;
    return is_file($p) ? $p : null;
}
