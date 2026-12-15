<?php
declare(strict_types=1);

require_once __DIR__ . '/../_guide/lib/intake.php';

// Owner intake routes (/api/intake/...). Uses the dev server helpers from api_test.php.

const IN_T_KEY = 'intake-test-key-0123456789';
const IN_T_TOKEN = 'intake-review-token-0123456789-abcdefghij';

/** Runs $fn(ctx) against a dev server with one test form; $closes is that form's closing date. */
function in_with_server(callable $fn, ?string $closes = '2999-12-31'): void
{
    $forms = sys_get_temp_dir() . '/intake-forms-' . bin2hex(random_bytes(6)) . '.json';
    file_put_contents($forms, json_encode(['forms' => [
        'prueba-101' => ['label' => 'Prueba', 'keyHash' => hash('sha256', IN_T_KEY), 'closes' => $closes],
    ]]));
    putenv('GUIDE_INTAKE_FORMS=' . $forms);
    putenv('GUIDE_REVIEW_TOKEN=' . IN_T_TOKEN);
    try {
        at_with_server($fn);
    } finally {
        putenv('GUIDE_INTAKE_FORMS');
        putenv('GUIDE_REVIEW_TOKEN');
        @unlink($forms);
    }
}

function in_put_answers(array $ctx, array $answers, string $key = IN_T_KEY, string $form = 'prueba-101'): array
{
    return at_http($ctx, 'PUT', "/api/intake/$form/answers", json_encode(['answers' => $answers]), [
        'Content-Type' => 'application/json', 'X-Intake-Key' => $key,
    ]);
}

function in_photo(array $ctx, ?string $bytes = null, string $key = IN_T_KEY, string $type = 'image/jpeg'): array
{
    return at_http($ctx, 'POST', '/api/intake/prueba-101/photos', $bytes ?? at_jpeg(), [
        'Content-Type' => $type, 'X-Intake-Key' => $key,
    ]);
}

function in_get(array $ctx, string $target, string $token = IN_T_TOKEN): array
{
    return at_http($ctx, 'GET', $target, '', ['Authorization' => 'Bearer ' . $token]);
}

test('intake: answers and photos are stored and the team can read them', function () {
    in_with_server(function ($ctx) {
        $r = in_put_answers($ctx, ['Nombre del anfitrión' => 'Yuri', 'Otros detalles' => "línea 1\nlínea 2"]);
        eq($r['status'], 200, 'answers ' . $r['raw']);
        $r = in_photo($ctx);
        eq($r['status'], 200, 'photo ' . $r['raw']);
        eq($r['json']['file'], '001.jpg');
        eq($r['json']['count'], 1);
        eq(in_photo($ctx)['json']['file'], '002.jpg');
        $r = in_put_answers($ctx, ['Nombre del anfitrión' => 'Yuri V']);
        eq($r['status'], 200);

        $r = in_get($ctx, '/api/intake/prueba-101');
        eq($r['status'], 200, 'get ' . $r['raw']);
        eq($r['json']['answers'], ['Nombre del anfitrión' => 'Yuri V']);
        eq($r['json']['saves'], 2);
        eq($r['json']['photos'], ['001.jpg', '002.jpg']);

        $r = in_get($ctx, '/api/intake/prueba-101/photos/002.jpg');
        eq($r['status'], 200);
        eq($r['headers']['content-type'] ?? '', 'image/jpeg');
        ok(strncmp($r['raw'], "\xFF\xD8", 2) === 0, 'jpeg bytes');
        eq(in_get($ctx, '/api/intake/prueba-101/photos/009.jpg')['status'], 404);
        eq(in_get($ctx, '/api/intake/prueba-101/photos/..%2fx')['status'], 404);
    });
});

test('intake: the owner routes need the key from the link', function () {
    in_with_server(function ($ctx) {
        eq(in_put_answers($ctx, ['a' => 'b'], 'wrong-key')['status'], 401);
        eq(in_put_answers($ctx, ['a' => 'b'], '')['status'], 401);
        eq(in_photo($ctx, null, 'wrong-key')['status'], 401);
        ok(!is_dir($ctx['data'] . '/intake/prueba-101'), 'nothing stored');
    });
});

test('intake: the team routes need the review token', function () {
    in_with_server(function ($ctx) {
        eq(in_get($ctx, '/api/intake/prueba-101', 'wrong-token-wrong-token-wrong-token-00')['status'], 401);
        eq(at_http($ctx, 'GET', '/api/intake/prueba-101')['status'], 401);
    });
});

test('intake: unknown forms are 404 and closed forms are 410', function () {
    in_with_server(function ($ctx) {
        eq(in_put_answers($ctx, ['a' => 'b'], IN_T_KEY, 'otra-202')['status'], 404);
        eq(at_http($ctx, 'GET', '/api/intake/Bad_Form')['status'], 404);
        eq(at_http($ctx, 'POST', '/api/intake/prueba-101/other', '', ['X-Intake-Key' => IN_T_KEY])['status'], 404);
        eq(at_http($ctx, 'GET', '/api/intake/prueba-101/answers', '', ['Authorization' => 'Bearer ' . IN_T_TOKEN])['status'], 404);
    });
    in_with_server(function ($ctx) {
        eq(in_put_answers($ctx, ['a' => 'b'])['status'], 410);
        eq(in_photo($ctx)['status'], 410);
        eq(in_get($ctx, '/api/intake/prueba-101')['status'], 200, 'team can still read a closed form');
    }, '2000-01-01');
});

test('intake: bad answers and bad photos are refused', function () {
    in_with_server(function ($ctx) {
        eq(at_http($ctx, 'PUT', '/api/intake/prueba-101/answers', 'nope', ['X-Intake-Key' => IN_T_KEY])['status'], 400);
        eq(in_put_answers($ctx, ['a', 'b'])['status'], 400, 'list instead of map');
        eq(in_put_answers($ctx, ['a' => str_repeat('x', INTAKE_VALUE_MAX + 1)])['status'], 400);
        eq(in_put_answers($ctx, ['a' => "x\x01"])['status'], 400);
        $many = [];
        for ($i = 0; $i <= INTAKE_MAX_FIELDS; $i++) {
            $many["k$i"] = 'v';
        }
        eq(in_put_answers($ctx, $many)['status'], 400);
        eq(in_photo($ctx, 'not a photo')['status'], 400);
        eq(in_photo($ctx, at_jpeg(), IN_T_KEY, 'image/gif')['status'], 415);
        eq(in_photo($ctx, str_repeat('x', PHOTO_PART_MAX_BYTES_T + 1))['status'], 413);
        eq(at_http($ctx, 'PUT', '/api/intake/prueba-101/photos', at_jpeg(), ['X-Intake-Key' => IN_T_KEY, 'Content-Type' => 'image/jpeg'])['status'], 405);
    });
});

const PHOTO_PART_MAX_BYTES_T = 1048576;

test('intake: answer saves are capped and the newest wins', function () {
    $dir = sys_get_temp_dir() . '/intake-unit-' . bin2hex(random_bytes(6));
    putenv('GUIDE_DATA_DIR=' . $dir);
    try {
        for ($i = 0; $i < INTAKE_MAX_SAVES + 3; $i++) {
            intake_save_answers('unidad-1', ['n' => (string) $i]);
        }
        $g = intake_get('unidad-1');
        eq($g['saves'], INTAKE_MAX_SAVES);
        eq($g['answers'], ['n' => (string) (INTAKE_MAX_SAVES + 2)]);
    } finally {
        putenv('GUIDE_DATA_DIR');
        at_rrmdir($dir);
    }
});

test('intake: the real forms file is valid and holds no keys', function () {
    $raw = (string) file_get_contents(__DIR__ . '/../_guide/intake/forms.json');
    $data = json_decode($raw, true);
    ok(is_array($data['forms'] ?? null), 'forms map');
    foreach ($data['forms'] as $id => $f) {
        ok(preg_match(INTAKE_FORM_RE, $id) === 1, "form id $id");
        ok(preg_match('/^[0-9a-f]{64}$/D', $f['keyHash'] ?? '') === 1, "$id keyHash");
        ok(($f['closes'] ?? null) === null || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $f['closes']) === 1, "$id closes");
        ok(!array_key_exists('key', $f), "$id must not hold the key");
    }
    eq(count(intake_forms()), count($data['forms']), 'every form loads');
});
