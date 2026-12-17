<?php
declare(strict_types=1);

if (!defined('OWNER_NO_MAIN')) {
    define('OWNER_NO_MAIN', true);
}
require_once __DIR__ . '/../_guide/owner.php';

// Owner-editable guides (/<slug>/editar/ and /api/owner/<slug>). Unit tests call owner_api()
// directly with a test owners list and data folder; one test goes through the dev server.

const OW_T_KEY = 'owner-test-key-0123456789abcdef';
const OW_T_SLUG = 'suite-1218t1-a8a2de';

/** Runs $fn($dataDir) with a test owners list (key OW_T_KEY) and an empty data folder. */
function ow_with_env(callable $fn): void
{
    $base = sys_get_temp_dir() . '/owner-test-' . bin2hex(random_bytes(6));
    mkdir($base . '/data', 0700, true);
    file_put_contents($base . '/owners.json', json_encode(['owners' => [
        OW_T_SLUG => ['keyHash' => hash('sha256', OW_T_KEY), 'label' => 'Prueba'],
    ]]));
    putenv('GUIDE_OWNERS_FILE=' . $base . '/owners.json');
    putenv('GUIDE_DATA_DIR=' . $base . '/data');
    try {
        $fn($base . '/data');
    } finally {
        putenv('GUIDE_OWNERS_FILE');
        putenv('GUIDE_DATA_DIR');
        exec('rm -rf ' . escapeshellarg($base));
    }
}

/** An upload request body with a real JPEG from the repo. */
function ow_photo_body(): string
{
    $b = (string) file_get_contents(__DIR__ . '/../apartasuite-613t2/photo/breakers-v3.jpg');
    return (string) json_encode(['type' => 'image/jpeg', 'data' => base64_encode($b)]);
}

function ow_body(array $guide): string
{
    return (string) json_encode(['guide' => $guide]);
}

test('owner: the seed guide is valid with no photos', function () {
    $g = owner_seed(OW_T_SLUG);
    ok(is_array($g), 'seed missing');
    eq(owner_validate($g, OW_T_SLUG), []);
    eq($g['photos'], [], 'seed photos stay empty until the owner sends them');
});

test('owner: every listed owner has a seed and the repo stores only key hashes', function () {
    $raw = (string) file_get_contents(__DIR__ . '/../_guide/owners/owners.json');
    $data = json_decode($raw, true);
    ok(is_array($data['owners'] ?? null) && $data['owners'] !== [], 'owners list');
    foreach ($data['owners'] as $slug => $o) {
        ok(is_file(__DIR__ . '/../_guide/owners/' . $slug . '.json'), "seed for $slug");
        eq(array_keys($o), ['keyHash', 'label'], "$slug has only a hash and a label");
        ok(preg_match('/^[0-9a-f]{64}$/D', $o['keyHash']) === 1, "$slug hash");
    }
});

test('owner: a wrong or missing key gets 404 and changes nothing', function () {
    ow_with_env(function ($data) {
        foreach (['', 'wrong-key-0123456789', strtoupper(OW_T_KEY)] as $k) {
            eq(owner_api('GET', OW_T_SLUG, false, '', $k)[0], 404, "GET with '$k'");
            eq(owner_api('PUT', OW_T_SLUG, false, ow_body(['tagline' => ['es' => 'x']]), $k)[0], 404, "PUT with '$k'");
        }
        eq(owner_api('GET', 'otra-guia', false, '', OW_T_KEY)[0], 404, 'unknown slug');
        ok(!is_dir($data . '/owners'), 'nothing written');
    });
});

test('owner: GET returns the editable fields and the theme lists', function () {
    ow_with_env(function () {
        [$s, $d] = owner_api('GET', OW_T_SLUG, false, '', OW_T_KEY);
        eq($s, 200);
        ok(isset($d['guide']['welcome']['es']), 'welcome');
        ok(!array_key_exists('gateCode', $d['guide']) && !array_key_exists('slug', $d['guide']), 'fixed fields left out');
        ok(array_key_exists('photos', $d['guide']), 'gallery photos are editable');
        ok(in_array('tortugas', $d['motions'], true) && in_array('caribe', $d['palettes'], true), 'theme lists');
    });
});

test('owner: preview renders the draft without saving it', function () {
    ow_with_env(function ($data) {
        [$s, $d] = owner_api('POST', OW_T_SLUG, true, ow_body(['welcome' => ['es' => 'Bienvenidos de prueba', 'en' => '']]), OW_T_KEY);
        eq($s, 200);
        ok(strpos($d['html'], 'Bienvenidos de prueba') !== false, 'draft text in preview');
        eq($d['problems'], []);
        ok(!is_file($data . '/owners/' . OW_T_SLUG . '/current.json'), 'preview does not save');
    });
});

test('owner: preview escapes HTML and reports it as a problem', function () {
    ow_with_env(function () {
        [, $d] = owner_api('POST', OW_T_SLUG, true, ow_body(['tagline' => ['es' => '<script>alert(1)</script>']]), OW_T_KEY);
        ok(strpos($d['html'], '<script>alert(1)</script>') === false, 'raw script not rendered');
        ok($d['problems'] !== [], 'problem reported');
    });
});

test('owner: save validates, publishes and keeps versions', function () {
    ow_with_env(function ($data) {
        [$s, $d] = owner_api('PUT', OW_T_SLUG, false, ow_body(['checkin' => '3pm']), OW_T_KEY);
        eq($s, 422, 'bad time refused');
        eq($d['problems'][0]['field'] ?? null, 'checkin');
        ok(!is_file($data . '/owners/' . OW_T_SLUG . '/current.json'), 'nothing saved on a refusal');

        [$s] = owner_api('PUT', OW_T_SLUG, false, ow_body([
            'tagline' => ['es' => 'Frase nueva', 'en' => ''],
            'wifi' => ['ssid' => 'Red1218', 'password' => 'clave12345'],
            'hosts' => ['whatsapp' => '310 623 2711'],
            'theme' => ['palette' => 'coral', 'motion' => 'tortugas'],
            'slug' => 'otra', 'gateCode' => '9999', 'photos' => ['x.jpg'],
        ]), OW_T_KEY);
        eq($s, 200);
        $g = owner_current(OW_T_SLUG);
        eq($g['tagline'], ['es' => 'Frase nueva', 'en' => 'Frase nueva'], 'blank English falls back to Spanish');
        eq($g['wifi'], ['ssid' => 'Red1218', 'password' => 'clave12345']);
        eq($g['hosts']['whatsapp'], '+573106232711', 'Colombian mobile gets +57');
        eq($g['theme'], ['palette' => 'coral', 'motion' => 'tortugas']);
        eq([$g['slug'], $g['gateCode'], $g['photos']], [OW_T_SLUG, '1218', []], 'fixed fields unchanged');
        eq(count(glob($data . '/owners/' . OW_T_SLUG . '/versions/*.json')), 1, 'one version');

        owner_api('PUT', OW_T_SLUG, false, ow_body(['wifi' => ['ssid' => '', 'password' => '']]), OW_T_KEY);
        ok(!array_key_exists('wifi', owner_current(OW_T_SLUG)), 'empty WiFi removes the section');
        eq(count(glob($data . '/owners/' . OW_T_SLUG . '/versions/*.json')), 2, 'two versions');
    });
});

test('owner: list fields drop empty rows and keep their limits', function () {
    $base = owner_seed(OW_T_SLUG);
    $g = owner_apply($base, [
        'rules' => [['icon' => '', 'text' => ['es' => 'Regla uno']], ['icon' => '🚭', 'text' => ['es' => '  ']]],
        'highlights' => array_fill(0, 6, ['es' => 'Algo']),
        'places' => ['own' => [['name' => 'Donde Chucho', 'text' => ['es' => 'Pescado fresco']]]],
    ]);
    eq(count($g['rules']), 1);
    eq($g['rules'][0]['icon'], '•');
    eq(count($g['highlights']), 4);
    eq($g['places']['own'][0]['mapsQuery'], 'Donde Chucho, Santa Marta');
    eq(owner_validate($g, OW_T_SLUG), []);
});

test('owner: wrong method and oversized body are refused', function () {
    ow_with_env(function () {
        eq(owner_api('DELETE', OW_T_SLUG, false, '', OW_T_KEY)[0], 405);
        eq(owner_api('PUT', OW_T_SLUG, false, str_repeat('a', OWNER_MAX_BODY + 1), OW_T_KEY)[0], 413);
        eq(owner_api('PUT', OW_T_SLUG, false, 'not json', OW_T_KEY)[0], 400);
    });
});

test('owner: the dev server routes the guide, the editor and the API', function () {
    $base = sys_get_temp_dir() . '/owner-route-' . bin2hex(random_bytes(6));
    mkdir($base, 0700, true);
    file_put_contents($base . '/owners.json', json_encode(['owners' => [
        OW_T_SLUG => ['keyHash' => hash('sha256', OW_T_KEY), 'label' => 'Prueba'],
    ]]));
    putenv('GUIDE_OWNERS_FILE=' . $base . '/owners.json');
    putenv('GUIDE_BUILDINGS_DIR');
    try {
        at_with_server(function ($ctx) {
            $r = at_http($ctx, 'GET', '/' . OW_T_SLUG . '/editar/');
            eq($r['status'], 200, 'editor');
            ok(strpos($r['raw'], 'editor.js') !== false, 'editor script');
            eq(at_http($ctx, 'GET', '/api/owner/' . OW_T_SLUG, '', ['X-Owner-Key' => 'nope'])['status'], 404, 'bad key');
            $r = at_http($ctx, 'GET', '/api/owner/' . OW_T_SLUG, '', ['X-Owner-Key' => OW_T_KEY]);
            eq($r['status'], 200, 'good key');
            ok(strpos((string) at_http($ctx, 'GET', '/otra-guia/editar/')['raw'], 'editor.js') === false, 'no editor for other slugs');
            $up = at_http($ctx, 'POST', '/api/owner/' . OW_T_SLUG . '/photo', ow_photo_body(), ['X-Owner-Key' => OW_T_KEY, 'Content-Type' => 'application/json']);
            eq($up['status'], 200, 'photo upload');
            $file = (string) (json_decode((string) $up['raw'], true)['file'] ?? '');
            ok(preg_match(OWNER_UPLOAD_RE, $file) === 1, 'random name');
            $img = at_http($ctx, 'GET', '/' . OW_T_SLUG . '/photo/' . $file);
            eq($img['status'], 200, 'uploaded photo is served');
            ok(strncmp((string) $img['raw'], "\xFF\xD8", 2) === 0, 'jpeg bytes');
            eq(at_http($ctx, 'GET', '/' . OW_T_SLUG . '/photo/u-0000000000000000.jpg')['status'], 404, 'unknown upload');
            eq(at_http($ctx, 'POST', '/api/owner/' . OW_T_SLUG . '/photo', ow_photo_body(), ['X-Owner-Key' => 'nope', 'Content-Type' => 'application/json'])['status'], 404, 'upload needs the key');
        });
    } finally {
        putenv('GUIDE_OWNERS_FILE');
        exec('rm -rf ' . escapeshellarg($base));
    }
});

test('htaccess routes owner guides before the photo and guide rules', function () {
    $t = htaccess_text();
    $api = strpos($t, 'RewriteRule ^api/owner/([a-z0-9-]+)(/preview|/photo)?/?$ _guide/owner.php [QSA,L]');
    $page = strpos($t, 'RewriteRule ^([a-z0-9-]+)/(editar/?)?$ _guide/owner.php [QSA,L]');
    ok($api !== false && $page !== false, 'owner rules');
    ok(strpos($t, 'RewriteCond %{DOCUMENT_ROOT}/_guide/owners/$1.json -f') !== false, 'only listed owners');
    ok($page < strpos($t, '_guide/photo.php') && $page < strpos($t, '_guide/render.php'), 'before photo and render');
});

test('owner: 613T2 seed is valid, keeps its code screen and its photo files exist', function () {
    $slug = 'apartasuite-613t2';
    $g = owner_seed($slug);
    ok(is_array($g), 'seed missing');
    eq(owner_validate($g, $slug), []);
    eq($g['ownerGate'] ?? null, true, 'code screen kept');
    eq($g['gateCode'], '613');
    $files = array_merge(array_column($g['photos'], 'file'), [$g['lock']['photo'], $g['hosts']['photo']], $g['ac']['photos']);
    foreach ($files as $f) {
        ok(is_file(__DIR__ . '/../' . $slug . '/photo/' . $f), "photo file $f");
    }
});

test('owner: a guide with ownerGate shows the code screen until the code cookie is set', function () {
    putenv('GUIDE_SECRET=owner-gate-test-secret-0123456789');
    $slug = 'apartasuite-613t2';
    $g = owner_seed($slug);
    $b = guide_building($g['building']);
    $saved = $_COOKIE;
    try {
        $_COOKIE = [];
        ob_start();
        $show = owner_gate($slug, $g, $b, 'GET');
        $out = (string) ob_get_clean();
        eq($show, false, 'no cookie');
        ok(strpos($out, 'gate-card') !== false, 'code screen');
        ok(strpos($out, 'Claro203a') === false, 'no guide content before the code');
        $_COOKIE = [gate_cookie_name($slug) => gate_token('owner-gate-test-secret-0123456789', $slug)];
        eq(owner_gate($slug, $g, $b, 'GET'), true, 'with cookie');
    } finally {
        $_COOKIE = $saved;
        putenv('GUIDE_SECRET');
    }
    ok(!isset(owner_seed(OW_T_SLUG)['ownerGate']), 'Yuri guide has no code screen');
});

test('owner: AC steps and note, coffee and waste are editable; AC photos stay', function () {
    $base = owner_seed('apartasuite-613t2');
    $g = owner_apply($base, [
        'ac' => ['steps' => [['t' => ['es' => 'Paso uno', 'en' => '']], ['t' => ['es' => '', 'en' => '']]], 'note' => ['es' => '', 'en' => '']],
        'coffee' => ['es' => 'Café nuevo', 'en' => 'New coffee'],
        'waste' => ['es' => '', 'en' => ''],
    ]);
    eq($g['ac']['steps'], [['es' => 'Paso uno', 'en' => 'Paso uno']]);
    ok(!isset($g['ac']['note']), 'empty note dropped');
    eq($g['ac']['photos'], $base['ac']['photos'], 'photos kept');
    eq($g['coffee'], ['es' => 'Café nuevo', 'en' => 'New coffee']);
    ok(!isset($g['waste']), 'empty waste hides the section');
    $same = owner_editable($base);
    $same['ac']['steps'] = array_map(fn ($s) => ['t' => $s], $same['ac']['steps']);
    eq(owner_apply($base, $same), $base, 'saving unchanged fields gives the same guide');
});

test('owner: the host WhatsApp may be empty, but a wrong number is still a problem', function () {
    $g = owner_seed(OW_T_SLUG);
    $g['hosts']['whatsapp'] = '';
    eq(owner_validate($g, OW_T_SLUG), []);
    $g['hosts']['whatsapp'] = '+12';
    ok(in_array('hosts.whatsapp', array_column(owner_validate($g, OW_T_SLUG), 'field'), true), 'bad number');
});

test('owner: a photo upload is stored under a random name and needs the key', function () {
    ow_with_env(function ($data) {
        [$s, $d] = owner_api('POST', OW_T_SLUG, 'photo', ow_photo_body(), OW_T_KEY);
        eq($s, 200, 'upload');
        ok(preg_match(OWNER_UPLOAD_RE, $d['file']) === 1, 'name ' . $d['file']);
        ok(is_file($data . '/owners/' . OW_T_SLUG . '/photos/' . $d['file']), 'stored next to the saves');
        eq(owner_upload_path(OW_T_SLUG, $d['file']) !== null, true);
        eq(owner_api('POST', OW_T_SLUG, 'photo', ow_photo_body(), 'wrong')[0], 404, 'wrong key');
        eq(owner_api('GET', OW_T_SLUG, 'photo', '', OW_T_KEY)[0], 405, 'GET');
        eq(owner_api('POST', OW_T_SLUG, 'photo', json_encode(['type' => 'image/jpeg', 'data' => base64_encode('hola')]), OW_T_KEY)[0], 400, 'not a photo');
        eq(owner_api('POST', OW_T_SLUG, 'photo', json_encode(['type' => 'image/gif', 'data' => base64_encode('GIF89a')]), OW_T_KEY)[0], 415, 'gif');
        eq(owner_api('POST', OW_T_SLUG, 'photo', '{}', OW_T_KEY)[0], 400, 'empty');
        eq(owner_api('POST', OW_T_SLUG, 'photo', str_repeat('a', OWNER_PHOTO_MAX_BODY + 1), OW_T_KEY)[0], 413, 'too big');
        eq(owner_upload_path(OW_T_SLUG, '../owners.json'), null, 'no paths');
    });
});

test('owner: saved photos must be uploads or the guide\'s own files', function () {
    ow_with_env(function ($data) {
        $f = owner_api('POST', OW_T_SLUG, 'photo', ow_photo_body(), OW_T_KEY)[1]['file'];
        [$s] = owner_api('PUT', OW_T_SLUG, false, ow_body([
            'photos' => [
                ['file' => $f, 'caption' => ['es' => 'Sala', 'en' => '']],
                ['file' => 'u-ffffffffffffffff.jpg', 'caption' => ['es' => 'No existe', 'en' => '']],
                ['file' => '../secreto.jpg', 'caption' => ['es' => 'Ruta', 'en' => '']],
            ],
            'ac' => ['steps' => [['t' => ['es' => 'Enciende el aire', 'en' => '']]], 'photos' => [$f, 'otra.jpg']],
            'lock' => ['steps' => [['text' => ['es' => 'Ve a recepción', 'en' => '']]], 'photo' => $f],
            'hosts' => ['photo' => $f],
        ]), OW_T_KEY);
        eq($s, 200, 'saved');
        $g = owner_current(OW_T_SLUG);
        eq($g['photos'], [['file' => $f, 'caption' => ['es' => 'Sala', 'en' => 'Sala']]], 'only real photos');
        eq($g['ac']['photos'], [$f]);
        eq($g['lock']['photo'], $f);
        eq($g['hosts']['photo'], $f);
        owner_api('PUT', OW_T_SLUG, false, ow_body(['photos' => [], 'lock' => ['steps' => [['text' => ['es' => 'Ve a recepción']]], 'photo' => ''], 'hosts' => ['photo' => '']]), OW_T_KEY);
        $g = owner_current(OW_T_SLUG);
        eq($g['photos'], [], 'gallery emptied');
        ok(!isset($g['lock']['photo']) && !isset($g['hosts']['photo']), 'photos removed');
        ok(is_file($data . '/owners/' . OW_T_SLUG . '/photos/' . $f), 'the file stays for older versions');
    });
});

test('owner: 613T2 round trip with its photos gives the same guide', function () {
    $base = owner_seed('apartasuite-613t2');
    $same = owner_editable($base);
    $same['ac']['steps'] = array_map(fn ($s) => ['t' => $s], $same['ac']['steps']);
    eq(owner_apply($base, $same, owner_photo_checker('apartasuite-613t2', $base)), $base);
    $moved = $same;
    $moved['ac']['photos'] = array_reverse($same['ac']['photos']);
    eq(owner_apply($base, $moved, owner_photo_checker('apartasuite-613t2', $base))['ac']['photos'], ['energy-guide-v3.jpg', 'breakers-v3.jpg'], 'reorder');
});
