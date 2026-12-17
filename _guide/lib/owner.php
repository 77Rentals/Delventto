<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/slug.php';
require_once __DIR__ . '/store.php';
require_once __DIR__ . '/building.php';
require_once __DIR__ . '/validate.php';
require_once __DIR__ . '/themes.php';
require_once __DIR__ . '/photos.php';

/*
 * Owner-editable guides. An owner gets a private edit link (/<slug>/editar/#k=<key>);
 * the key never travels in a URL the server sees and only its SHA-256 lives in the repo.
 * Listed in _guide/owners/owners.json: {"owners": {"<slug>": {"keyHash": hex, "label": str}}}.
 * The first version is the seed _guide/owners/<slug>.json; each save goes to
 *   guide_data_dir()/owners/<slug>/current.json   the live guide
 *   guide_data_dir()/owners/<slug>/versions/<UTC yyyymmddThhmmssZ>.json   every save, oldest dropped past OWNER_MAX_VERSIONS
 *   guide_data_dir()/owners/<slug>/photos/u-<16 hex>.<ext>   photos the owner uploaded from the editor
 * The live page /<slug>/ renders current.json (or the seed) with no code gate, like the static owner pages.
 * Uploaded photos are never deleted, so every kept version still shows its own photos. Their names are
 * random, and photo.php serves them without the code gate, like the guide's static photo folder.
 */

const OWNER_MAX_VERSIONS = 50;
const OWNER_MAX_BODY = 200 * 1024;
/** A photo upload is JSON with the picture in base64 (some hosts refuse binary POST bodies). */
const OWNER_PHOTO_MAX_BYTES = 4 * 1024 * 1024;
const OWNER_PHOTO_MAX_BODY = 6 * 1024 * 1024;
const OWNER_MAX_UPLOADS = 300;
const OWNER_UPLOAD_RE = '/^u-[0-9a-f]{16}\\.(jpg|png|webp)$/D';

/** Fields the owner may change; everything else (slug, building, unit, photos...) stays from the stored guide. */
const OWNER_EDITABLE = [
    'name', 'tagline', 'highlights', 'welcome', 'checkin', 'checkout', 'lock', 'wifi', 'features',
    'tapWater', 'rules', 'beforeLeaving', 'quietHours', 'places', 'hosts', 'theme',
    'ac', 'coffee', 'waste', 'photos',
];

function owner_dir_root(): string
{
    return dirname(__DIR__) . '/owners';
}

/** ['<slug>' => ['keyHash'=>hex, 'label'=>string]] */
function owner_entries(): array
{
    $env = getenv('GUIDE_OWNERS_FILE');
    $file = ($env !== false && $env !== '') ? $env : owner_dir_root() . '/owners.json';
    $raw = is_file($file) ? file_get_contents($file) : false;
    $data = $raw === false ? null : json_decode($raw, true);
    $out = [];
    foreach ((is_array($data) && is_array($data['owners'] ?? null)) ? $data['owners'] : [] as $slug => $o) {
        if (is_string($slug) && slug_valid($slug) && is_array($o)
            && is_string($o['keyHash'] ?? null) && preg_match('/^[0-9a-f]{64}$/D', $o['keyHash']) === 1) {
            $out[$slug] = ['keyHash' => $o['keyHash'], 'label' => is_string($o['label'] ?? null) ? $o['label'] : $slug];
        }
    }
    return $out;
}

function owner_entry(string $slug): ?array
{
    return owner_entries()[$slug] ?? null;
}

function owner_key_ok(array $entry, string $key): bool
{
    $key = trim($key);
    if ($key === '' || strlen($key) > 200) {
        return false;
    }
    return hash_equals($entry['keyHash'], hash('sha256', $key));
}

function owner_data_dir(string $slug): string
{
    if (!slug_valid($slug)) {
        throw new InvalidArgumentException('Invalid slug');
    }
    return rtrim(guide_data_dir(), '/\\') . '/owners/' . $slug;
}

function owner_seed(string $slug): ?array
{
    $env = getenv('GUIDE_OWNERS_SEED_DIR');
    $dir = ($env !== false && $env !== '') ? $env : owner_dir_root();
    $file = rtrim($dir, '/') . '/' . $slug . '.json';
    if (!slug_valid($slug) || !is_file($file)) {
        return null;
    }
    $g = json_decode((string) file_get_contents($file), true);
    return is_array($g) ? $g : null;
}

/** The live guide: the last save, or the seed. Null when the slug is not owner-editable. */
function owner_current(string $slug): ?array
{
    if (owner_entry($slug) === null) {
        return null;
    }
    $file = owner_data_dir($slug) . '/current.json';
    if (is_file($file)) {
        $g = json_decode((string) file_get_contents($file), true);
        if (is_array($g)) {
            return $g;
        }
    }
    return owner_seed($slug);
}

/** Trimmed string or ''. */
function owner_s($v, int $max = 4000): string
{
    return is_string($v) ? mb_substr(trim(str_replace("\r\n", "\n", $v)), 0, $max) : '';
}

/** A T from the editor: es required by the caller, en falls back to es. */
function owner_t($v): array
{
    $es = owner_s(is_array($v) ? ($v['es'] ?? null) : $v);
    $en = owner_s(is_array($v) ? ($v['en'] ?? null) : null);
    return ['es' => $es, 'en' => $en !== '' ? $en : $es];
}

function owner_t_empty(array $t): bool
{
    return $t['es'] === '';
}

/** List of {icon, text:T}, skipping rows with no Spanish text. */
function owner_icon_list($v, int $max): array
{
    $out = [];
    foreach (is_array($v) ? $v : [] as $it) {
        if (!is_array($it)) {
            continue;
        }
        $t = owner_t($it['text'] ?? null);
        if (owner_t_empty($t)) {
            continue;
        }
        $icon = owner_s($it['icon'] ?? null, 8);
        $out[] = ['icon' => $icon !== '' ? $icon : '•', 'text' => $t];
        if (count($out) >= $max) {
            break;
        }
    }
    return $out;
}

/**
 * Applies the editor's fields to $base and returns the new guide. Unknown keys are ignored,
 * so the owner can never change the slug, building, unit or gate code. Photos (gallery,
 * lock, hosts, AC) change only when $photoOk is given; it says whether a file name may be used,
 * and any other name is dropped.
 */
function owner_apply(array $base, array $in, ?callable $photoOk = null): array
{
    $g = $base;
    $pick = static function ($v) use ($photoOk): ?string {
        $f = owner_s($v, 200);
        return ($f !== '' && $photoOk !== null && $photoOk($f)) ? $f : null;
    };
    if (array_key_exists('name', $in)) {
        $g['name'] = owner_t($in['name']);
    }
    if (array_key_exists('tagline', $in)) {
        $g['tagline'] = owner_t($in['tagline']);
    }
    if (array_key_exists('welcome', $in)) {
        $g['welcome'] = owner_t($in['welcome']);
    }
    if (array_key_exists('highlights', $in)) {
        $g['highlights'] = [];
        foreach (is_array($in['highlights']) ? $in['highlights'] : [] as $h) {
            $t = owner_t($h);
            if (!owner_t_empty($t) && count($g['highlights']) < 4) {
                $g['highlights'][] = $t;
            }
        }
    }
    foreach (['checkin', 'checkout'] as $k) {
        if (array_key_exists($k, $in)) {
            $g[$k] = owner_s($in[$k], 5);
        }
    }
    if (array_key_exists('lock', $in)) {
        $steps = [];
        foreach (is_array($in['lock']['steps'] ?? null) ? $in['lock']['steps'] : [] as $st) {
            if (!is_array($st)) {
                continue;
            }
            $text = owner_t($st['text'] ?? null);
            if (owner_t_empty($text)) {
                continue;
            }
            $step = ['text' => $text];
            $title = owner_t($st['title'] ?? null);
            if (!owner_t_empty($title)) {
                $step = ['title' => $title] + $step;
            }
            $steps[] = $step;
            if (count($steps) >= 6) {
                break;
            }
        }
        $g['lock'] = ['steps' => $steps] + (is_array($base['lock'] ?? null) ? array_diff_key($base['lock'], ['steps' => 1]) : []);
        if ($photoOk !== null && is_array($in['lock']) && array_key_exists('photo', $in['lock'])) {
            $f = $pick($in['lock']['photo']);
            if ($f !== null) {
                $g['lock']['photo'] = $f;
            } elseif (owner_s($in['lock']['photo'], 200) === '') {
                unset($g['lock']['photo']);
            }
        }
    }
    if (array_key_exists('wifi', $in)) {
        $ssid = owner_s($in['wifi']['ssid'] ?? null, 40);
        $pass = owner_s($in['wifi']['password'] ?? null, 64);
        if ($ssid === '' && $pass === '') {
            unset($g['wifi']);
        } else {
            $g['wifi'] = ['ssid' => $ssid, 'password' => $pass];
        }
    }
    foreach (['features' => 12, 'rules' => 15, 'beforeLeaving' => 10] as $k => $max) {
        if (array_key_exists($k, $in)) {
            $g[$k] = owner_icon_list($in[$k], $max);
        }
    }
    foreach (['tapWater', 'coffee', 'waste'] as $k) {
        if (array_key_exists($k, $in)) {
            $t = owner_t($in[$k]);
            if (owner_t_empty($t)) {
                unset($g[$k]);
            } else {
                $g[$k] = $t;
            }
        }
    }
    if (array_key_exists('ac', $in)) {
        // Steps and note are the owner's; photos stay as they were (not editable here).
        $steps = [];
        foreach (is_array($in['ac']['steps'] ?? null) ? $in['ac']['steps'] : [] as $st) {
            // The editor sends each step as {t: T}; a bare T is taken too.
            $t = owner_t(is_array($st) && array_key_exists('t', $st) ? $st['t'] : $st);
            if (!owner_t_empty($t) && count($steps) < 8) {
                $steps[] = $t;
            }
        }
        $note = owner_t($in['ac']['note'] ?? null);
        $rest = is_array($base['ac'] ?? null) ? array_diff_key($base['ac'], ['steps' => 1, 'note' => 1]) : [];
        if ($photoOk !== null && is_array($in['ac']) && array_key_exists('photos', $in['ac'])) {
            $photos = [];
            foreach (is_array($in['ac']['photos']) ? $in['ac']['photos'] : [] as $f) {
                $f = $pick($f);
                if ($f !== null && count($photos) < 3) {
                    $photos[] = $f;
                }
            }
            unset($rest['photos']);
            if ($photos !== []) {
                $rest['photos'] = $photos;
            }
        }
        if ($steps === [] && owner_t_empty($note) && $rest === []) {
            unset($g['ac']);
        } else {
            $g['ac'] = ['steps' => $steps] + (owner_t_empty($note) ? [] : ['note' => $note]) + $rest;
        }
    }
    if (array_key_exists('quietHours', $in)) {
        $from = owner_s($in['quietHours']['from'] ?? null, 5);
        $to = owner_s($in['quietHours']['to'] ?? null, 5);
        if ($from === '' && $to === '') {
            unset($g['quietHours']);
        } else {
            $g['quietHours'] = ['from' => $from, 'to' => $to];
        }
    }
    if (array_key_exists('places', $in)) {
        $own = [];
        foreach (is_array($in['places']['own'] ?? null) ? $in['places']['own'] : [] as $pl) {
            if (!is_array($pl)) {
                continue;
            }
            $name = owner_s($pl['name'] ?? null, 60);
            $text = owner_t($pl['text'] ?? null);
            if ($name === '' && owner_t_empty($text)) {
                continue;
            }
            $tag = owner_t($pl['tag'] ?? null);
            $dist = owner_t($pl['distance'] ?? null);
            $q = owner_s($pl['mapsQuery'] ?? null, 120);
            $own[] = [
                'name' => $name,
                'tag' => owner_t_empty($tag) ? ['es' => 'Recomendado', 'en' => 'Recommended'] : $tag,
                'distance' => owner_t_empty($dist) ? ['es' => 'Santa Marta', 'en' => 'Santa Marta'] : $dist,
                'text' => $text,
                'mapsQuery' => $q !== '' ? $q : $name . ', Santa Marta',
            ];
            if (count($own) >= 10) {
                break;
            }
        }
        $places = is_array($base['places'] ?? null) ? $base['places'] : [];
        $places['own'] = $own;
        $g['places'] = $places;
    }
    if (array_key_exists('hosts', $in) && is_array($in['hosts'])) {
        $h = is_array($base['hosts'] ?? null) ? $base['hosts'] : [];
        if (array_key_exists('names', $in['hosts'])) {
            $h['names'] = owner_s($in['hosts']['names'], 60);
        }
        if (array_key_exists('whatsapp', $in['hosts'])) {
            $wa = preg_replace('/[\s().-]+/', '', owner_s($in['hosts']['whatsapp'], 30));
            if ($wa !== '' && $wa[0] !== '+' && preg_match('/^3\d{9}$/D', $wa) === 1) {
                $wa = '+57' . $wa; // a Colombian mobile typed without the country code
            }
            $h['whatsapp'] = $wa;
        }
        if (array_key_exists('about', $in['hosts'])) {
            $h['about'] = owner_t($in['hosts']['about']);
        }
        if ($photoOk !== null && array_key_exists('photo', $in['hosts'])) {
            $f = $pick($in['hosts']['photo']);
            if ($f !== null) {
                $h['photo'] = $f;
            } elseif (owner_s($in['hosts']['photo'], 200) === '') {
                unset($h['photo']);
            }
        }
        $g['hosts'] = $h;
    }
    if ($photoOk !== null && array_key_exists('photos', $in)) {
        $photos = [];
        foreach (is_array($in['photos']) ? $in['photos'] : [] as $p) {
            $f = is_array($p) ? $pick($p['file'] ?? null) : null;
            if ($f === null) {
                continue;
            }
            $photos[] = ['file' => $f, 'caption' => owner_t($p['caption'] ?? null)];
            if (count($photos) >= 40) {
                break;
            }
        }
        $g['photos'] = $photos;
    }
    if (array_key_exists('theme', $in) && is_array($in['theme'])) {
        $g['theme'] = [
            'palette' => owner_s($in['theme']['palette'] ?? null, 20),
            'motion' => owner_s($in['theme']['motion'] ?? null, 20),
        ];
    }
    return $g;
}

/** Problems as validate_guide gives them, with photos and the host WhatsApp allowed to be empty. */
function owner_validate(array $g, string $slug): array
{
    $b = guide_building(is_string($g['building'] ?? null) ? $g['building'] : '') ?? [];
    $problems = validate_guide($g, $b, $slug, ['minPhotos' => 0]);
    // An owner may leave the WhatsApp empty (the guide then shows no WhatsApp button), as
    // 613T2's old page had none. A number that is there must still be valid.
    if (($g['hosts']['whatsapp'] ?? '') === '') {
        $problems = array_values(array_filter($problems, fn ($pr) => ($pr['field'] ?? '') !== 'hosts.whatsapp'));
    }
    return $problems;
}

/** The editable part of a guide, for the editor to fill its form. */
function owner_editable(array $g): array
{
    $out = [];
    foreach (OWNER_EDITABLE as $k) {
        if (array_key_exists($k, $g)) {
            $out[$k] = $g[$k];
        }
    }
    return $out;
}

/** Saves $g as the live guide and returns the version id. */
function owner_save(string $slug, array $g): string
{
    $dir = owner_data_dir($slug);
    store_mkdir($dir . '/versions');
    return store_locked($dir, LOCK_EX, function () use ($dir, $g) {
        $id = gmdate('Ymd\THis\Z');
        $file = $dir . '/versions/' . $id . '.json';
        for ($n = 1; is_file($file); $n++) {
            $file = $dir . '/versions/' . $id . '-' . $n . '.json';
        }
        store_write_json($file, $g);
        store_write_json($dir . '/current.json', $g);
        $all = glob($dir . '/versions/*.json') ?: [];
        sort($all);
        while (count($all) > OWNER_MAX_VERSIONS) {
            @unlink(array_shift($all));
        }
        return basename($file, '.json');
    });
}

/** Absolute path of a photo the owner uploaded, or null when the name is malformed or the file is missing. */
function owner_upload_path(string $slug, string $file): ?string
{
    if (!slug_valid($slug) || preg_match(OWNER_UPLOAD_RE, $file) !== 1) {
        return null;
    }
    $path = owner_data_dir($slug) . '/photos/' . $file;
    return is_file($path) ? $path : null;
}

/**
 * Which photo names the owner may put in the guide: any photo the seed or the live guide
 * already uses (the static files in /<slug>/photo/), and any photo they uploaded.
 */
function owner_photo_checker(string $slug, array $current): callable
{
    $known = [];
    foreach ([owner_seed($slug), $current] as $g) {
        if (is_array($g)) {
            foreach (guide_photo_refs($g) as [, $f]) {
                $known[$f] = true;
            }
        }
    }
    return static fn (string $f): bool => isset($known[$f]) || owner_upload_path($slug, $f) !== null;
}

/**
 * Stores an uploaded photo (metadata stripped and downscaled by photo_accept) under a random
 * name and returns [status, data] for the API.
 */
function owner_add_photo(string $slug, string $body): array
{
    $req = json_decode($body, true);
    $type = is_array($req) && is_string($req['type'] ?? null) ? strtolower(trim($req['type'])) : '';
    $raw = is_array($req) && is_string($req['data'] ?? null) ? base64_decode($req['data'], true) : false;
    if ($raw === false || $raw === '') {
        return [400, ['ok' => false, 'error' => 'No pudimos leer la foto. Intenta con otra.']];
    }
    if (strlen($raw) > OWNER_PHOTO_MAX_BYTES) {
        return [413, ['ok' => false, 'error' => 'Esa foto es muy pesada. Intenta con una más liviana.']];
    }
    if (!in_array($type, ['image/jpeg', 'image/png', 'image/webp'], true)) {
        return [415, ['ok' => false, 'error' => 'Sube la foto en JPG, PNG o WebP.']];
    }
    $photo = photo_accept($raw, $type);
    if (!$photo['ok']) {
        return [400, ['ok' => false, 'error' => $photo['message']]];
    }
    $dir = owner_data_dir($slug);
    store_mkdir($dir . '/photos');
    $file = store_locked($dir, LOCK_EX, function () use ($dir, $photo) {
        $n = 0;
        foreach (scandir($dir . '/photos') ?: [] as $f) {
            if (preg_match(OWNER_UPLOAD_RE, $f) === 1) {
                $n++;
            }
        }
        if ($n >= OWNER_MAX_UPLOADS) {
            return null;
        }
        do {
            $file = 'u-' . bin2hex(random_bytes(8)) . '.' . $photo['ext'];
        } while (is_file($dir . '/photos/' . $file));
        store_write_atomic($dir . '/photos/' . $file, $photo['bytes']);
        return $file;
    });
    if ($file === null) {
        return [409, ['ok' => false, 'error' => 'Ya subiste muchas fotos. Escríbenos y te ayudamos.']];
    }
    return [200, ['ok' => true, 'file' => $file, 'url' => '/' . $slug . '/photo/' . $file]];
}
